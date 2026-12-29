<?php

return [
    'url' => env('VPS_PROMETHEUS_URL'),
    'node_name' => env('VPS_NODE_NAME'),
    'instance' => env('VPS_NODE_INSTANCE'),
    'demo' => env('VPS_DEMO', false),
    'ids' => array_filter(array_map('trim', explode(',', (string) env('VPS_ADMIN_IDS', '')))),
];
