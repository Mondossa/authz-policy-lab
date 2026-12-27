<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Application authorization API

A trusted backend can ask Policy Lab whether one of its authenticated users may perform an action on a resource. An operator can issue a dedicated token after applying the migrations. Replace `1` with the organization ID and `documents-backend` with the application name.

```sh
php artisan authz:application-token 1 documents-backend --no-interaction
```

The command prints the token once and reports its ID. Store the token in the backend's secret configuration. It expires after 30 days and can only check decisions in the selected organization. To revoke it, pass the token ID as `--revoke=TOKEN_ID` with the same organization ID and application name.

The backend sends `POST /api/v1/organizations/{organization}/resources/{resource}/authorize` with its bearer token and a JSON body containing `subject_id` and `action`. Use the Policy Lab user ID mapped from the backend's authenticated identity. Resolve the resource from the backend's own records and select the action in server code.

```php
use Illuminate\Support\Facades\Http;

$decision = Http::baseUrl(config('services.policy_lab.url'))
    ->withToken(config('services.policy_lab.token'))
    ->acceptJson()
    ->connectTimeout(2)
    ->timeout(3)
    ->post("/api/v1/organizations/{$organizationId}/resources/{$resourceId}/authorize", [
        'subject_id' => $signedInUser->policy_lab_user_id,
        'action' => 'write',
    ]);

abort_unless($decision->ok() && $decision->json('data.allowed') === true, 403);

$document->update(['body' => $validatedBody]);
```

In the consuming Laravel app, define those configuration values under `services.policy_lab` and inject the token from its secret store. The write requires a fresh `200` response with `data.allowed` set to the boolean `true`. A denial, credential error, or timeout leaves the document untouched. The application token grants access to the decision endpoint only.

Run the end-to-end example with `php artisan test --compact tests/Feature/ApplicationAuthorizationTest.php --no-interaction`. It submits an audited write grant as the owner, checks access with the application token, and verifies that the consuming backend writes for the member while rejecting the viewer.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
