<?php

// Used by ConcurrentCheckoutTest only. Credentials go through stdin, never argv.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || getenv('APP_ROLE') !== 'test'
    || getenv('DB_DATABASE') !== 'pos_test' || getenv('DB_HOST') !== 'postgres'
    || getenv('DB_URL') || getenv('DATABASE_URL') || getenv('LOGIN_SERVICE_URL') !== 'http://login-test:8000') {
    exit(2);
}

require __DIR__.'/../../vendor/autoload.php';
[$email, $password, $order] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

function sendRequest(string $path, array $payload, array $cookies = []): \Symfony\Component\HttpFoundation\Response
{
    $app = require __DIR__.'/../../bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $request = Request::create('http://127.0.0.1:18080/api/v1/'.$path, 'POST', [], $cookies, [], [
        'HTTP_ORIGIN' => 'http://127.0.0.1:3101', 'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ], json_encode($payload, JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
}

$login = sendRequest('login', compact('email', 'password'));
if (! $login->isSuccessful()) {
    exit(1);
}
$cookies = [];
foreach ($login->headers->getCookies() as $cookie) {
    $cookies[$cookie->getName()] = $cookie->getValue();
}
echo sendRequest('sales', $order, $cookies)->getStatusCode();
