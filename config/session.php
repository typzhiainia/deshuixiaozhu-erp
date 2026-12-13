<?php
return [
    'driver' => env('SESSION_DRIVER', 'file'),
    'lifetime' => 120,
    'secure' => env('SESSION_SECURE_COOKIE', false),
    'same_site' => 'lax',
    'http_only' => true,
    'cookie' => 'veggie_session',
];
