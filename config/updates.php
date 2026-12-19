<?php

return [
    'version' => '1.3.6.1',
    'repository' => 'typzhiainia/deshuixiaozhu-erp',
    'server' => rtrim((string)env('UPDATE_SERVER','https://data.centos.club'),'/'),
    'telemetry' => (bool)env('UPDATE_TELEMETRY',false),
    'root' => rtrim((string) env('UPDATE_ROOT', ''), '/'),
];
