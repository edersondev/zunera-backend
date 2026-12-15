<?php

return [
    'local_origins' => [
        'http://localhost:8001',
        'http://localhost:5173',
        'http://localhost:4173',
    ],
    'tunnel_origin_file' => storage_path('app/private/active-tunnel-origin.json'),
    'tunnel_lease_seconds' => 60,
];
