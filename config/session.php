<?php
return [
    'driver' => env('SESSION_DRIVER', 'file'),
    'lifetime' => (int) env('SESSION_LIFETIME', 120),
    'secure' => env('SESSION_SECURE_COOKIE', false),
    'same_site' => 'lax',
    'http_only' => true,
    'cookie' => env('SESSION_COOKIE', 'veggie_session'),
];
