<?php

$version = env('CLOUDWAYS_API_VERSION', 'v2') === 'v1' ? 'v1' : 'v2';

return [
    'access_token' => env('CLOUDWAYS_ACCESS_TOKEN'),
    'api_version' => $version,
    'base_url' => env('CLOUDWAYS_API_BASE', 'https://api.cloudways.com/api/'.$version),
    'ssh_port' => (int) env('CLOUDWAYS_SSH_PORT', 22),
    'ssh_timeout' => (int) env('CLOUDWAYS_SSH_TIMEOUT', 10),
    'ssh_credentials' => [
        [
            'labels' => ['publimedia', 'publimedia01'],
            'user' => env('CLOUDWAYS_PUBLIMEDIA_SSH_USER'),
            'password' => env('CLOUDWAYS_PUBLIMEDIA_SSH_PASSWORD'),
        ],
        [
            'labels' => ['publimedia02'],
            'user' => env('CLOUDWAYS_PUBLIMEDIA02_SSH_USER'),
            'password' => env('CLOUDWAYS_PUBLIMEDIA02_SSH_PASSWORD'),
        ],
    ],
];
