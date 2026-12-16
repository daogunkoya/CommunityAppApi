<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LogRequestMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $userId = optional($request->user())->id;

        // Allowlist operational metadata: bodies and queries can contain credentials
        // or private content, including nested fields and verification tokens.
        Log::channel('request')->info('HTTP Request', [
            'method'  => $request->getMethod(),
            'path'    => $request->getPathInfo(),
            'ip'      => $request->ip(),
            'user_id' => $userId,
        ]);

        return $next($request);
    }
}
