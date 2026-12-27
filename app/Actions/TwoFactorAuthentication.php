<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorAuthentication
{
    public function __construct(private readonly Google2FA $otp, private readonly Session $session) {}

    public function challenge(User $user): void
    {
        $this->session->put('two_factor.login', [
            'id' => $user->id,
            'proof' => $user->twoFactorProof(),
            'expires' => now()->addMinutes(5)->timestamp,
        ]);
    }

    public function awaitingLogin(): bool
    {
        return $this->session->get('two_factor.login.expires', 0) > now()->timestamp;
    }

    public function verifyLogin(#[\SensitiveParameter] string $code): User
    {
        abort_unless($this->awaitingLogin(), 403);
        $challenge = $this->session->get('two_factor.login');
        [$user,$recovered] = DB::transaction(function () use ($challenge, $code): array {
            $user = User::query()->lockForUpdate()->findOrFail($challenge['id']);
            abort_unless($user->twoFactorEnabled() && $challenge['proof'] === $user->twoFactorProof(), 403);
            $recovered = $this->consume($user, $code);
            $user->save();

            return [$user, $recovered];
        }, attempts: 3);

        $this->session->forget('two_factor');
        if ($recovered) {
            $this->session->put('two_factor.recovered_until', now()->addMinutes(5)->timestamp);
        }
        $this->session->put('two_factor.proof', $user->twoFactorProof());

        return $user;
    }

    public function recentlyRecovered(): bool
    {
        return $this->session->get('two_factor.recovered_until', 0) > now()->timestamp;
    }

    public function begin(User $actor, #[\SensitiveParameter] ?string $code): void
    {
        if ($actor->twoFactorEnabled() && ! $this->recentlyRecovered()) {
            DB::transaction(function () use ($actor, $code): void {
                $user = $this->locked($actor);
                $this->consume($user, (string) $code);
                $user->save();
            }, attempts: 3);
        }

        $this->session->put('two_factor.setup', [
            'proof' => $actor->twoFactorProof(),
            'secret' => Crypt::encryptString($this->otp->generateSecretKey()),
            'expires' => now()->addMinutes(10)->timestamp,
        ]);
    }

    private function pendingSecret(User $actor): ?string
    {
        $pending = $this->session->get('two_factor.setup');
        if (! $pending || $pending['expires'] <= now()->timestamp || $pending['proof'] !== $actor->twoFactorProof()) {
            return null;
        }

        return Crypt::decryptString($pending['secret']);
    }

    /** @return array{secret:string,qr:string}|null */
    public function pairing(User $actor): ?array
    {
        $secret = $this->pendingSecret($actor);
        if ($secret === null) {
            return null;
        }
        $writer = new Writer(new ImageRenderer(new RendererStyle(240), new SvgImageBackEnd));
        $uri = $this->otp->getQRCodeUrl('Policy Lab', $actor->email, $secret);

        return ['secret' => $secret, 'qr' => base64_encode($writer->writeString($uri))];
    }

    /** @return list<string> */
    public function change(User $actor, string $operation, #[\SensitiveParameter] string $code): array
    {
        [$user,$codes] = DB::transaction(function () use ($actor, $operation, $code): array {
            $user = $this->locked($actor);
            if ($operation === 'confirm') {
                $secret = $this->pendingSecret($user);
                if ($secret === null) {
                    throw ValidationException::withMessages(['code' => 'Setup expired. Start again.']);
                }
                $user->two_factor_last_step = $this->step($secret, $code, 0);
                $user->two_factor_secret = $secret;
            } else {
                abort_unless($user->twoFactorEnabled(), 409);
                $this->consume($user, $code);
                if ($operation === 'disable') {
                    abort_if($user->requiresTwoFactor(), 403);
                    $user->two_factor_secret = null;
                    $user->two_factor_last_step = null;
                }
            }

            $codes = [];
            if ($user->twoFactorEnabled()) {
                for ($i = 0; $i < 10; $i++) {
                    $codes[] = implode('-', str_split(bin2hex(random_bytes(16)), 8));
                }
            }
            $user->two_factor_recovery_hashes = array_map(static fn (string $value): string => hash('sha256', $value), $codes);
            $user->two_factor_version = (string) Str::uuid();
            $user->save();
            if ($operation !== 'regenerate') {
                $user->tokens()->delete();
            }

            return [$user, $codes];
        }, attempts: 3);

        $actor->setRawAttributes($user->getAttributes(), true);
        $this->session->forget('two_factor');
        $this->session->regenerate(true);
        $this->session->put('two_factor.proof', $user->twoFactorProof());

        return $codes;
    }

    private function locked(User $actor): User
    {
        $user = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless($user->twoFactorProof() === $actor->twoFactorProof(), 409);

        return $user;
    }

    private function consume(User $user, #[\SensitiveParameter] string $code): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $code)) {
            $user->two_factor_last_step = $this->step($user->two_factor_secret, $code, $user->two_factor_last_step ?? 0);

            return false;
        }

        $hashes = $user->two_factor_recovery_hashes ?? [];
        $candidate = hash('sha256', strtolower($code));
        foreach ($hashes as $index => $hash) {
            if (hash_equals($hash, $candidate)) {
                unset($hashes[$index]);
                $user->two_factor_recovery_hashes = array_values($hashes);

                return true;
            }
        }
        throw $this->invalidCode();
    }

    private function step(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $previous): int
    {
        $step = $this->otp->verifyKeyNewer($secret, $code, $previous, 1, intdiv(now()->timestamp, 30));
        if (! is_int($step)) {
            throw $this->invalidCode();
        }

        return $step;
    }

    private function invalidCode(): ValidationException
    {
        return ValidationException::withMessages(['code' => 'Invalid or already used code. Try the next authenticator code or an unused recovery code.']);
    }
}
