<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => [
        'https://matchgrinder.com',
        'https://www.matchgrinder.com',
        'http://matchgrinder.com',
        'http://www.matchgrinder.com',
        'http://localhost:3000',
        'http://localhost:5173',
        'http://localhost:4173',
        'http://localhost:8080',
    ],

    'allowed_origins_patterns' => [
        '#\Aexp://#',
        '#\Aexpo://#',
        '#\Ahttp://localhost(:\d+)?\z#',
        '#\Ahttp://192\.168\.\d{1,3}\.\d{1,3}(:\d+)?\z#',
        '#\Ahttp://10\.\d{1,3}\.\d{1,3}\.\d{1,3}(:\d+)?\z#',
        '#\Ahttp://172\.\d{1,3}\.\d{1,3}\.\d{1,3}(:\d+)?\z#',
    ],

    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin', 'X-Auth-Token'],

    'exposed_headers' => [],

    'max_age' => 86400,

    'supports_credentials' => false,

];
