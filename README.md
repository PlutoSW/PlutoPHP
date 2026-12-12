# PlutoPHP Framework

![PlutoPHP](https://img.shields.io/badge/PlutoPHP-v1.1.0-blue.svg)
![PHP Version](https://img.shields.io/badge/PHP-%3E%3D8.1-8892BF.svg)
![License](https://img.shields.io/badge/License-Apache%202.0-green.svg)

A lightweight, modern PHP framework designed for rapid development. PlutoPHP leverages PHP 8's latest features like Attributes for clean, co-located routing, and comes with a reactive frontend component system, making it ideal for building admin panels, dashboards, and content-driven websites with speed and consistency.

---

### Key Features

*   **Attribute-Based Routing:** Define your routes directly on your controller methods. No more separate route files!
*   **MVC Architecture:** A clean and organized structure based on the Model-View-Controller pattern.
*   **Powerful CLI Tool:** A built-in `pluto` command-line tool to generate controllers, models, views, and even full modules.
*   **Database Migrations:** Version control for your database schema.
*   **Blade-like Template Engine:** Use familiar syntax like `@extends`, `@section`, and `@yield` in your `.phtml` view files.
*   **Simple ORM & Query Builder:** An intuitive database layer for fluent query building.

### Requirements

*   PHP 8.1 or higher
*   Composer
*   MySQL Database
*   A web server (Apache, Nginx, etc.)

### Installation

1.  **Clone the repository:**
    ```bash
    git clone https://github.com/PlutoSW/PlutoPHP.git
    cd PlutoPHP
    ```

3.  **Configure your environment:**
    *   Copy the example environment file: `cp env.example .env`
    *   Open the `.env` file and update the `DB_` variables with your database credentials.

4.  **Set up your web server:**
    *   Point your web server's document root to the project's root directory where `index.php` is located.
    *   Configure URL rewriting to direct application requests to `index.php` and deny web access to configuration, source code and storage.

---

## Getting Started: The PlutoPHP Way

### 1. Routing with Attributes

In PlutoPHP, routes live where they belong: right above the controller method that handles them.

Create a controller using the CLI:
```bash
php pluto make:controller UserController
```

Now, open `app/Controllers/UserController.php` and define your routes.

```php
<?php

namespace App\Controllers;

use Pluto\Controller;
use Pluto\Route; // The Route attribute class

class UserController extends Controller
{
    /**
     * This method handles GET requests to /users
     */
    #[Route('/users', 'GET')]
    public function index()
    {
        // Fetch users from a model
        // $users = User::all();
        return view('users.index', ['users' => []]);
    }

    /**
     * This method handles GET requests for a specific user, e.g., /user/123
     * The {id} parameter is automatically injected into the $id variable.
     * You can even type-hint parameters: {<int>id}, {<str>slug}
     */
    #[Route('/user/{<int>id}', 'GET')]
    public function show(int $id)
    {
        // Find user by ID
        // $user = User::find($id);
        return view('users.show', ['userId' => $id]);
    }
}
```

### 2. Views and Templating

Views are stored in `app/Views` and use `.phtml` files with a Blade-like syntax.

Create a view file:
```bash
php pluto make:view users.index
```

**`app/Views/users/index.phtml`**
```php
@extends('app')

@section('title', 'All Users')

@section('content')
    <h1>User List</h1>
    <button>Create New User</button>
@endsection
```

### A Deeper Look at the Template Engine

PlutoPHP's template engine provides a simple yet powerful way to build your UIs with reusable layouts and components.

#### 1. Defining a Layout

A layout is a master view that other views can extend. It typically contains the `<html>`, `<head>`, and `<body>` tags, along with placeholders for content. The `pluto make:view` command can generate a default layout for you.

**`app/Views/app.phtml`** (Example Layout)
```php
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>@yield('title', 'My PlutoPHP App')</title>
    {{-- This is where page-specific CSS will be injected --}}
    @stack('css')
</head>
<body>
    @include('partials.header')

    <main>
        {{-- The main content from child views will go here --}}
        @yield('content')
    </main>

    @include('partials.footer')

    {{-- This is where page-specific JavaScript will be injected --}}
    @stack('js')
</body>
</html>
```

#### 2. Extending a Layout

You can use the `@extends` and `@section` directives in your view to use the layout.

**`app/Views/home.phtml`**
```php
{{-- Extend the main application layout --}}
@extends('app')

{{-- Define the content for the 'title' section --}}
@section('title', 'Homepage')

{{-- Define the content for the 'content' section --}}
@section('content')
    <h1>Welcome to the Homepage!</h1>
    <p>This content will be placed in the `@yield('content')` section of the layout.</p>
@endsection
```

#### 3. Pushing to Stacks (`@push` & `@stack`)

Stacks are useful for adding CSS or JavaScript from a child view to the layout's `<head>` or `<body>`.

**`app/Views/users/profile.phtml`**
```php
@extends('app')

@section('title', 'User Profile')

@section('content')
    <h2>User Profile Page</h2>
    <div id="user-profile-component"></div>
@endsection

{{-- Push a specific script to the 'js' stack in the layout --}}
@push('js')
    <script src="/js/user-profile.js"></script>
@endpush

{{-- Push specific styles to the 'css' stack in the layout --}}
@push('css')
    <link rel="stylesheet" href="/css/user-profile.css">
@endpush
```

#### 4. Including Partials (`@include`)

The `@include` directive allows you to insert a view from within another view. This is great for reusable components like headers, footers, or sidebars.

**`app/Views/partials/header.phtml`**
```php
<header>
    <nav>
        <a href="/">Home</a>
        <a href="/about">About</a>
        <a href="/contact">Contact</a>
    </nav>
</header>
```
This partial is included in the main layout using `@include('partials.header')`.

### 3. Console Commands (`pluto` CLI)

PlutoPHP includes a powerful CLI tool named `pluto` to speed up your development.

| Command                  | Description                                                  |
| ------------------------ | ------------------------------------------------------------ |
| `migrate`                | Run all pending database migrations.                         |
| `migrate:make <name>`    | Create a new migration file.                                 |
| `migrate:rollback`       | Roll back the last batch of migrations.                      |
| `make:controller <Name>` | Create a new controller in `app/Controllers`.                |
| `make:model <Name>`      | Create a new model in `app/Models`.                          |
| `make:view <name>`       | Create a new view file in `app/Views`. (e.g., `posts.show`)  |
| `make:module <Name>`     | **Powerful!** Creates a Controller, Model, and View for a new module all at once. |

**Example: Creating a "Post" module**
```bash
php pluto make:module Post
```
This command will generate:
*   `app/Models/Post.php`
*   `app/Controllers/PostController.php`
*   `app/Views/post/index.phtml`

## Core services

### Table sorting

```php
$table = (new \Pluto\Table($query))->sortable(['name', 'users.email']);
$result = $table->execute();
```

`sort` and `order` can be provided in query parameters or a JSON body. Explicit
sort columns must exactly match the allowlist; `order` must be `asc` or `desc`
(case-insensitive). Invalid requests leave the query's existing order intact.
Without an explicit sort, the default is `id ASC`, even if `id` is not listed.
Qualified columns require the query to include the appropriate table or join.
Without `sortable()`, requested columns are not restricted by an allowlist.

The application container can construct classes with class-typed dependencies:

```php
app()->bind(MyService::class, fn ($container) => new MyService(), true); // singleton
$service = app(MyService::class);
```

`response()->apiSuccess($data)` and `response()->apiError($message, 400, $details)`
return JSON envelopes. Enable the `/health` liveness endpoint with
`HEALTH_ENABLED=true`; it does not check external dependencies.
Set `SESSION_SECURE=true` when serving over HTTPS. Sessions use HTTP-only,
SameSite=Lax cookies by default. Set `HEALTH_CHECKS=mysql,redis` to have
`/health/ready` actively check configured services and return 503 when one is
unavailable; `/health` remains a liveness check. Cross-origin access is not enabled by default.
Application exceptions are written as JSON lines to `storage/logs/app.log`.

Run the dependency-free checks with `php tests/run.php`,
`php tests/core-integration.php`, `php tests/router.php`,
`php tests/orm_query_builder.php`, `php tests/template.php`,
`php tests/mail_tests.php`, `php tests/schedule_tests.php`,
`php core/Queue/tests.php`, and `php tests/queue-integration.php`.
For a local microbenchmark, run `php tests/benchmark.php 200`; results depend
on the machine and do not establish production throughput.

### Validation and security

```php
$validator = new \Pluto\Validation($input, [
    'email' => 'required|email',
    'age' => 'nullable|integer|min:18',
]);
if ($validator->fails()) {
    return response()->apiError('Validation failed', 422, $validator->errors());
}
```

Set `CSRF_ENABLED=true`, `RATE_LIMIT_ENABLED=true`, or `CORS_ENABLED=true`
to enable global protection. Global CORS requires an explicit comma-separated
`CORS_ORIGINS` list, and handles preflight requests automatically.
Rate limiting is configured by `RATE_LIMIT_REQUESTS` and `RATE_LIMIT_SECONDS`.
Alternatively, attach `\Pluto\Middleware\CsrfMiddleware::class` and
`\Pluto\Middleware\RateLimitMiddleware::class` to routes using the `Route`
attribute's `middleware` argument. Include `@csrf` inside template forms;
JSON clients can send the token in `X-CSRF-Token`. Rate limiting uses the
direct peer address and local locked files; share the storage directory across
workers and keep it inaccessible to web clients.

For cross-origin access, subclass `\Pluto\Middleware\CorsMiddleware` with a
no-argument constructor that passes an explicit list of permitted origins to
the parent, and register it on the routes that need it. Register matching
`OPTIONS` routes with this middleware for preflight requests. Do not combine
wildcard origins with credentials.

The router resolves controllers and middleware through the application
container, including their class-typed constructor dependencies. Register
bindings with `app()->bind(...)` before dispatch.

### Background jobs

Set `QUEUE_DRIVER` to `file`, `mysql`, or `redis`, then run `php pluto
queue:work` under a process supervisor (`queue:once` processes at most one job).
For scheduled tasks, return a configured `\Pluto\Schedule\Schedule` from
`app/schedule.php` and invoke `php pluto schedule:run` every minute.
See [queue documentation](core/Queue/README.md) for setup, delivery guarantees,
storage limits, mail, and driver requirements.
See [mail documentation](core/Mail/README.md) for SMTP/TLS configuration and
[scheduler documentation](core/Schedule/README.md) for cron and replay behavior.

## License

See [LICENSE](LICENSE) for the Apache 2.0 license.
