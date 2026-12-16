<?php

declare(strict_types=1);

// Router bridge for the disposable benchmark server. The real callback remains the handler.
$root = getenv('YASB_BENCH_CHECKOUT');
$mode = getenv('YASB_BENCH_STACK');
$dependencies = getenv('YASB_BENCH_DEPENDENCIES');
$callbackPath = '/payment/rialit.php';
if ($mode === 'slim') {
    require $dependencies . '/slim/vendor/autoload.php';
    $container = (new DI\ContainerBuilder())->build();
    $app = Slim\Factory\AppFactory::create(container: $container);
    $app->addRoutingMiddleware();
    $app->addErrorMiddleware(false, false, false);
    $app->post($callbackPath, fn ($request, $response) => $response->withStatus(204));
    $request = Slim\Psr7\Factory\ServerRequestFactory::createFromGlobals();
    $response = $app->handle($request);
    $status = $response->getStatusCode();
} elseif ($mode === 'laravel') {
    require $dependencies . '/laravel/vendor/autoload.php';
    $app = Illuminate\Foundation\Application::configure(basePath: $root . '/.yasb-laravel-bootstrap')
        ->withRouting(using: static function () use ($callbackPath): void {
            Illuminate\Support\Facades\Route::post($callbackPath, static fn () =>
                new Symfony\Component\HttpFoundation\Response('', 204));
        })
        ->withMiddleware()
        ->withExceptions()
        ->create();
    $frontController = array_replace($_SERVER, [
        'SCRIPT_NAME' => '/index.php',
        'PHP_SELF' => '/index.php',
        'SCRIPT_FILENAME' => $root . '/index.php',
    ]);
    $request = Illuminate\Http\Request::create(
        $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], [], $_COOKIE, $_FILES,
        $frontController, file_get_contents('php://input'),
    );
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $kernel->terminate($request, $response);
} else {
    http_response_code(500);
    return;
}

if ($status !== 204) {
    http_response_code($status);
    return;
}
require $root . $callbackPath;
