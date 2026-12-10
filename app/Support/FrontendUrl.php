<?php

namespace App\Support;

final class FrontendUrl
{
    public static function base(): string
    {
        $url = config('app.frontend_url') ?: config('app.url');
        $host = parse_url($url, PHP_URL_HOST);
        if (app()->environment('production') && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $url = config('app.url');
        }
        return rtrim($url, '/');
    }
}
