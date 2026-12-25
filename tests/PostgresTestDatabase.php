<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PostgresTestDatabase
{
    public static function assertEnvironment(): void
    {
        if (getenv('APP_ENV') !== 'testing'
            || getenv('AUTHZ_POSTGRES_TEST') !== '1'
            || getenv('DB_CONNECTION') !== 'pgsql'
            || getenv('DB_HOST') !== '127.0.0.1'
            || getenv('DB_URL') !== ''
            || ! preg_match('/\Aauthz_stage6_[a-z0-9]+\z/', (string) getenv('DB_DATABASE'))
        ) {
            throw new RuntimeException('The PostgreSQL test suite requires an isolated local authz_stage6 database.');
        }
    }

    public static function assertConnected(): void
    {
        self::assertEnvironment();
        if (config('database.default') !== 'pgsql'
            || config('database.connections.pgsql.database') !== getenv('DB_DATABASE')
            || config('database.connections.pgsql.host') !== '127.0.0.1'
            || config('database.connections.pgsql.url') !== ''
        ) {
            throw new RuntimeException('The application configuration differs from the PostgreSQL test environment.');
        }

        $server = DB::selectOne('select current_database() as database_name, host(inet_server_addr()) as hostname');
        if ($server->database_name !== getenv('DB_DATABASE') || $server->hostname !== '127.0.0.1') {
            throw new RuntimeException('The connected server differs from the isolated test database.');
        }
    }

    public static function mutationProcess(string $url, string $token, string $key, string $name, string $worker): Process
    {
        return new Process(
            [PHP_BINARY, '-r', "require 'vendor/autoload.php'; Tests\\PostgresTestDatabase::serveMutation();"],
            dirname(__DIR__),
            input: json_encode(compact('url', 'token', 'key', 'name', 'worker'), JSON_THROW_ON_ERROR),
            timeout: 60,
        );
    }

    public static function serveMutation(): void
    {
        self::assertEnvironment();
        $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
        self::assertConnected();
        DB::selectOne('select set_config(?, ?, false)', ['application_name', $input['worker']]);

        $request = Request::create($input['url'], 'POST', server: [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
            'HTTP_IDEMPOTENCY_KEY' => $input['key'],
        ], content: json_encode(['name' => $input['name']], JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent()], JSON_THROW_ON_ERROR);
    }
}
