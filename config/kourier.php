<?php

return [
    'demo' => in_array(env('APP_ENV'), ['local', 'testing'], true) && env('KOURIER_DEMO', false),
    'export' => [
        'max_items' => (int) env('DATASET_EXPORT_MAX_ITEMS', 100),
        'max_bytes' => (int) env('DATASET_EXPORT_MAX_BYTES', 268435456),
    ],
    'storage' => [
        'disk' => env('DATASET_FILESYSTEM_DISK', env('FILESYSTEM_DISK', 'local')),
        'artifact_path' => 'datasets/artifacts',
        'export_path' => 'datasets/exports',
    ],
];
