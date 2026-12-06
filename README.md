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

## Why Machinjiri

- **Fast to learn** — predictable conventions and a small surface area.
- **Built for real apps** — routing, middleware, views, database, queues, mail, and scheduler.
- **Developer-friendly CLI** — scaffold applications and move from idea to running code quickly.
- **PHP-first** — a familiar, dependency-light experience for PHP 8.4 developers.
- **Safe-by-default views** — template expressions are HTML-escaped automatically.

## Start building

### Requirements

| Requirement | Version |
| --- | --- |
| PHP | 8.4 or newer |
| Composer | 2.0 or newer |

Machinjiri uses common PHP extensions such as PDO, cURL, JSON, and OpenSSL. FTP and LDAP integrations require their respective PHP extensions. Database access also requires a supported PDO driver.

### Create an application

Install the Machinjiri installer:

```bash
composer global require machinjiri/installer
```

Create a project:

```bash
machinjiri create hello-machinjiri
cd hello-machinjiri
```

If the `machinjiri` command is not found, add Composer's global `bin` directory to your `PATH`.

### Run it

```bash
php artisan run:dev
```

Open <http://localhost:3000>. The development server stays attached to your terminal; press `Ctrl+C` to stop it.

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

That is enough for a first response. A named route can also be reused throughout the application:

```php
$homeUrl = Router::route('home');
```

## Controllers and views

Keep route definitions focused and move application logic into controllers.

Create `app/Http/Controllers/HomeController.php`:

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

Point the home route to the controller:

```php
use App\Http\Controllers\HomeController;

Router::get('/', [HomeController::class, 'index'], 'home');
```

Create `resources/views/home.view.php`:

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

`{{ $title }}` renders and HTML-escapes a value. Use `{!! $html !!}` only when you intentionally need to render trusted, already-sanitized HTML.

Layouts, reusable components, and named slots compose from view templates:

```php
@component('components.card', ['title' => $title])
    @slot('header')
        <p>Account details</p>
    @endslot
    <p>Card body</p>
@endcomponent
```

Component templates use the `.frag.php` extension. Their default content is available as `{{ $slot }}` and named content as `{{ $slots['header'] }}`. Slot content is trusted markup captured from the template; continue to escape ordinary data with `{{ ... }}`.

For request-specific shared values, locale, and composers, pass a `ViewContext` rather than changing process-wide defaults:

```php
$context = (new ViewContext(['account' => $account], 'fr', [
    'fr' => ['account.welcome' => 'Bonjour :name'],
]))->composer('components.*', function (View $view): void {
    $view->with('compact', true);
});

$html = View::make('account', [], $context)->render();
```

`@lang('account.welcome', ['name' => $account->name])` escapes translated output. `@choice('cart.items', $count)` supports `zero`, `one`, and `other` translation forms. `@json($value)` uses script-safe JSON flags. Views may also define custom directives with `View::directive('uppercase', fn (string $expression) => '...')`; the callback receives the original expression and must return trusted PHP source.

For production assets, configure the build output directory and its Vite-style manifest once:

```php
View::setAssetsPath('/var/www/app/public/build');
View::setAssetsUrl('/build/');
View::setAssetManifest('/var/www/app/public/build/manifest.json');
View::setCspNonce($requestNonce);
```

Then `@assetEntry('src/app.js')` emits manifest-backed stylesheet, module-preload, and module-script tags, including manifest integrity metadata where available. Existing `asset()`, `style()`, and `script()` calls remain supported.

`$view->renderTo($writer)` streams simple templates in chunks; templates using layouts, sections, components, or directives are buffered to preserve their rendering semantics. For expensive fragments, `View::rememberFragment($key, $ttl, $render, $varyBy)` caches trusted rendered HTML. Always include every user-, tenant-, and permission-specific input in `$varyBy`; the current locale and CSP nonce are included automatically.

## Routes that do more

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

Common routing options include:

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

Run these from the application directory:

```bash
# Discover available Artisan commands
php artisan list

# Start the development server
php artisan run:dev

# Run the test suite
composer test

# Check framework conventions and application code
php artisan advocate
```

## Toolkit

| Area | What you can build |
| --- | --- |
| Routing | HTTP methods, parameters, named routes, route groups, middleware, CORS |
| Views | Compiled templates, layouts, sections, includes, stacks, and directives |
| Database | Query builder, migrations, schema builder, seeders, and factories |
| Security | Sessions, cookies, password hashing, CSRF protection, encryption |
| Jobs | Queues, delayed work, bulk dispatching, and queue workers |
| Scheduling | Repeating and persistent scheduled tasks |
| Integrations | Mail, SMS, USSD, webhooks, Redis, FTP storage, and more |

Keep secrets and environment-specific configuration in `.env`, and keep application code in `app/`, routes in `routes/`, templates in `resources/views/`, and database definitions in `database/`.

## Database

Database-backed features use MySQL, PostgreSQL, or SQLite. Install the appropriate PDO driver and configure the connection in `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=machinjiri
DB_USERNAME=root
DB_PASSWORD=
```

SQLite and MySQL/PostgreSQL versions supported by Machinjiri depend on their respective PHP PDO drivers and server versions.

## Project structure

```text
app/          Application classes and HTTP logic
config/       Framework and service configuration
database/     Migrations, seeders, and factories
resources/    Views and frontend assets
routes/       Web and application route definitions
storage/      Cached, generated, and runtime files
tests/        PHPUnit tests
public/       Web document root
```

## Documentation

- [Machinjiri Wiki](https://github.com/mlangeni-group/machinjiri/wiki/)
- [Getting Started](https://github.com/mlangeni-group/machinjiri/wiki/Getting-Started)
- [Report an issue](https://github.com/mlangeni/machinjiri/issues)
- [Start a discussion](https://github.com/mlangeni/machinjiri/discussions)

## Contributing

We welcome bug reports, documentation improvements, and well-tested pull requests.

1. Fork the repository.
2. Create a focused branch.
3. Add or update tests for behavioral changes.
4. Run the relevant test suite.
5. Open a pull request with a clear description and reproduction steps.

```bash
composer install
composer test
```

Please keep pull requests narrow and preserve the framework's existing conventions.

## License

Machinjiri is distributed under a **proprietary license**. See [LICENSE](LICENSE) for full terms.

## Support

- Email: [precious.lyson@gmail.com](mailto:precious.lyson@gmail.com)
- GitHub: [@precious-lyson](https://github.com/precious-lyson)
- Organization: [Mlangeni Group](https://www.facebook.com/profile.php?id=61590389113242)
