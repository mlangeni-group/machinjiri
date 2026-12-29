# Machinjiri - Cinnamon

**A modern PHP framework for people who want to ship.**

Machinjiri gives you the structure to build web apps and APIs without drowning in boilerplate: expressive routing, a focused MVC layer, a compiled template engine, database tools, background jobs, scheduling, and integrations in one PHP-native toolkit.

[![PHP ^8.4](https://img.shields.io/badge/PHP-%5E8.4-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Composer](https://img.shields.io/badge/Composer-2.0%2B-885630?logo=composer&logoColor=white)](https://getcomposer.org/)
[![License](https://img.shields.io/badge/license-proprietary-lightgrey)](LICENSE)

```php
Router::get('/', [HomeController::class, 'index'], 'home');
Router::get('/hello/{name}', [HomeController::class, 'greeting'], 'greeting');

Router::dispatch();
```

## Contents

- [Why Machinjiri](#why-machinjiri)
- [Quick start](#quick-start)
- [Your first request](#your-first-request)
- [Controllers and views](#controllers-and-views)
- [Routing in depth](#routing-in-depth)
- [Everyday commands](#everyday-commands)
- [Toolkit](#toolkit)
- [Database](#database)
- [Project structure](#project-structure)
- [Advanced topics](#advanced-topics)
- [Documentation](#documentation)
- [Contributing](#contributing)
- [License & support](#license--support)

## Why Machinjiri

- **Fast to learn** — predictable conventions and a small surface area.
- **Built for real apps** — routing, middleware, views, database, queues, mail, and scheduler.
- **Developer-friendly CLI** — scaffold applications and move from idea to running code quickly.
- **PHP-first** — a familiar, dependency-light experience for PHP 8.4 developers.
- **Safe-by-default views** — template expressions are HTML-escaped automatically.

## Quick start

### Requirements

| Requirement | Version |
| --- | --- |
| PHP | 8.4 or newer |
| Composer | 2.0 or newer |

Common PHP extensions: PDO, cURL, JSON, OpenSSL. FTP/LDAP integrations need their extensions. Database access needs a supported PDO driver.

### Create an application

```bash
composer global require machinjiri/installer
machinjiri create hello-machinjiri
cd hello-machinjiri
```

If `machinjiri` is not found, add Composer's global `bin` directory to your `PATH`.

### Run it

```bash
php artisan run:dev
```

Open <http://localhost:3000>. The dev server stays attached; press `Ctrl+C` to stop.

## Your first request

Add a route in `routes/web.php`:

```php
<?php

use Mlangeni\Machinjiri\Core\Routing\Router;

Router::get('/', function () {
    return '<h1>Hello from Machinjiri!</h1>';
}, 'home');

Router::dispatch();
```

Reuse named routes anywhere:

```php
$homeUrl = Router::route('home');
```

## Controllers and views

Keep routes thin; move logic into controllers.

`app/Http/Controllers/HomeController.php`:

```php
<?php

namespace App\Http\Controllers;

use Mlangeni\Machinjiri\Core\Artisans\Base\AbstractController;
use Mlangeni\Machinjiri\Core\Http\HttpRequest;
use Mlangeni\Machinjiri\Core\Http\HttpResponse;

class HomeController extends AbstractController
{
    public function index(HttpRequest $request, HttpResponse $response): string
    {
        return $this->view('home', [
            'title' => 'Hello, Machinjiri',
            'message' => 'Your first page is live.',
        ]);
    }
}
```

Point the route to it:

```php
use App\Http\Controllers\HomeController;

Router::get('/', [HomeController::class, 'index'], 'home');
```

`resources/views/home.view.php`:

```html
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body>
    <main>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
    </main>
</body>
</html>
```

`{{ $title }}` renders and HTML-escapes. Use `{!! $html !!}` only for trusted, already-sanitized HTML.

Layouts, components, and named slots:

```php
@component('components.card', ['title' => $title])
    @slot('header')
        <p>Account details</p>
    @endslot
    <p>Card body</p>
@endcomponent
```

Component templates use `.frag.php`. Default content is `{{ $slot }}`; named content is `{{ $slots['header'] }}`. Slot content is trusted markup captured from the template; escape ordinary data with `{{ ... }}`.

Request-specific shared values, locale, composers via `ViewContext`:

```php
$context = (new ViewContext(['account' => $account], 'fr', [
    'fr' => ['account.welcome' => 'Bonjour :name'],
]))->composer('components.*', function (View $view): void {
    $view->with('compact', true);
});

$html = View::make('account', [], $context)->render();
```

`@lang('account.welcome', ['name' => $account->name])` escapes translated output. `@choice('cart.items', $count)` supports `zero`, `one`, `other`. `@json($value)` uses script-safe JSON flags. Custom directives: `View::directive('uppercase', fn (string $expression) => '...')` — callback receives the original expression and must return trusted PHP source.

Production assets:

```php
View::setAssetsPath('/var/www/app/public/build');
View::setAssetsUrl('/build/');
View::setAssetManifest('/var/www/app/public/build/manifest.json');
View::setCspNonce($requestNonce);
```

Then `@assetEntry('src/app.js')` emits manifest-backed stylesheet, module-preload, and module-script tags (with integrity metadata where available). `asset()`, `style()`, `script()` remain supported.

`$view->renderTo($writer)` streams simple templates in chunks; templates using layouts/sections/components/directives are buffered. `View::rememberFragment($key, $ttl, $render, $varyBy)` caches trusted rendered HTML. Include all user/tenant/permission inputs in `$varyBy`; current locale and CSP nonce are included automatically.

## Routing in depth

Route parameters are passed to controller methods:

```php
class HomeController extends AbstractController
{
    public function greeting(
        HttpRequest $request,
        HttpResponse $response,
        string $name
    ): string {
        return $this->view('greeting', ['name' => $name]);
    }
}

Router::get('/hello/{name}', [HomeController::class, 'greeting'], 'greeting');
```

Visit <http://localhost:3000/hello/Ada>.

Common options:

```php
Router::get('/users', $handler);
Router::post('/users', $handler);
Router::put('/users/{id}', $handler);
Router::delete('/users/{id}', $handler);
Router::group(['prefix' => '/api'], function () {
    Router::get('/status', $handler);
});
Router::fallback($handler);
Router::resource('posts', PostsController::class);
```

## Everyday commands

From the application directory:

```bash
php artisan list          # discover Artisan commands
php artisan run:dev       # dev server
composer test             # test suite
php artisan advocate      # conventions check
```

## Toolkit

| Area | What you can build |
| --- | --- |
| Routing | HTTP methods, parameters, named routes, groups, middleware, CORS |
| Views | Compiled templates, layouts, sections, includes, stacks, directives |
| Database | Query builder, migrations, schema builder, seeders, factories |
| Security | Sessions, cookies, password hashing, CSRF, encryption |
| Jobs | Queues, delayed work, bulk dispatching, workers |
| Scheduling | Repeating and persistent scheduled tasks |
| Integrations | Mail, SMS, USSD, webhooks, Redis, FTP storage, and more |

Keep secrets and env config in `.env`; app code in `app/`, routes in `routes/`, templates in `resources/views/`, database in `database/`.

## Database

Database features use MySQL, PostgreSQL, or SQLite. Install the right PDO driver and configure `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=machinjiri
DB_USERNAME=root
DB_PASSWORD=
```

Supported versions depend on the PDO driver and server.

## Project structure

```text
app/          Application classes and HTTP logic
config/       Framework and service configuration
database/     Migrations, seeders, factories
resources/    Views and frontend assets
routes/       Web and app route definitions
storage/      Cached, generated, runtime files
tests/        PHPUnit tests
public/       Web document root
```

## Advanced topics

- **Middleware & CORS**: attach to routes/groups for auth, throttling, cross-origin.
- **Queues**: dispatch jobs, delay execution, run workers for background processing.
- **Scheduler**: define repeating/persistent tasks in one place.
- **Security**: hashed passwords, CSRF tokens, encrypted cookies/sessions.
- **View caching**: `rememberFragment` for expensive fragments; vary by user/tenant/permissions.
- **Asset pipeline**: Vite-style manifest with integrity metadata and CSP nonces.
- **Custom directives**: extend the template compiler with trusted PHP source.

For deeper coverage see the wiki and source under `src/Machinjiri/`.

## Documentation

- [Machinjiri Wiki](https://github.com/mlangeni-group/machinjiri/wiki/)
- [Getting Started](https://github.com/mlangeni-group/machinjiri/wiki/Getting-Started)
- [Report an issue](https://github.com/mlangeni/machinjiri/issues)
- [Start a discussion](https://github.com/mlangeni/machinjiri/discussions)

## Contributing

Bug reports, docs improvements, and well-tested PRs welcome.

1. Fork the repository.
2. Create a focused branch.
3. Add/update tests for behavioral changes.
4. Run the relevant test suite.
5. Open a PR with a clear description and reproduction steps.

```bash
composer install
composer test
```

Keep PRs narrow and preserve existing conventions.

## License & support

Machinjiri is distributed under a **proprietary license**. See [LICENSE](LICENSE).

- Email: [precious.lyson@gmail.com](mailto:precious.lyson@gmail.com)
- GitHub: [@precious-lyson](https://github.com/precious-lyson)
- Organization: [Mlangeni Group](https://www.facebook.com/profile.php?id=61590389113242)