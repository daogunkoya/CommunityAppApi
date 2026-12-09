<?php

use App\Enums\AuthType;
use App\Services\Auth\AuthProviderFactory;
use App\Services\Auth\Providers\FacebookAuthAdapter;
use App\Services\Auth\Providers\GoogleAuthAdapter;

test('disabled providers cannot be instantiated by the authentication factory', function (AuthType $type) {
    expect(fn () => (new AuthProviderFactory())->create($type))
        ->toThrow(InvalidArgumentException::class);
})->with([AuthType::FACEBOOK, AuthType::APPLE]);

test('facebook token verification fails closed', function () {
    expect((new FacebookAuthAdapter())->verifyToken('untrusted-token'))->toBeFalse();
});

test('google provider remains available', function () {
    $container = new \Illuminate\Container\Container();
    $container->instance('config', new \Illuminate\Config\Repository());
    \Illuminate\Container\Container::setInstance($container);
    expect((new AuthProviderFactory())->create(AuthType::GOOGLE))->toBeInstanceOf(GoogleAuthAdapter::class);
});
