<?php

use App\Http\Middleware\LogRequestMiddleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

test('request logging excludes secrets and personal content without changing the request', function (string $method, string $uri, array $input) {
    $request = Request::create($uri, $method, $input);
    $request->headers->set('Authorization', 'Bearer synthetic-secret');
    $request->setUserResolver(fn () => null);
    $before = $request->all();
    $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
    Log::shouldReceive('channel')->once()->with('request')->andReturn($logger);
    $logger->shouldReceive('info')->once()->with('HTTP Request', Mockery::on(function (array $context) use ($method, $request) {
        expect(array_keys($context))->toBe(['method', 'path', 'ip', 'user_id']);
        expect($context['method'])->toBe($method);
        expect($context['path'])->toBe($request->getPathInfo());
        return true;
    }));
    $response = (new LogRequestMiddleware)->handle($request, function ($forwarded) use ($before) {
        expect($forwarded->all())->toBe($before);
        expect($forwarded->bearerToken())->toBe('synthetic-secret');
        return response()->json(['ok' => true]);
    });
    expect($response->getStatusCode())->toBe(200);
})->with([
    ['POST', '/api/auth', ['credentials' => ['password' => 'synthetic-password', 'access_token' => 'synthetic-oauth-token']]],
    ['GET', '/api/registration/verify-email?token=synthetic-verification-token&id=7', []],
    ['POST', '/api/contact', ['email' => 'qa@example.invalid', 'message' => 'Private support request']],
    ['POST', '/api/conversations/1/messages', ['content' => 'Private conversation']],
]);
