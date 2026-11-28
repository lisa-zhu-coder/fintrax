<?php

return [
    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    | Nóminas, documentos de empleado y facturas.
    | El nombre del disco es "private". En Laravel Cloud el bucket debe crearse
    | con ese mismo nombre y visibilidad privada.
    | PRIVATE_DOCUMENTS_DRIVER=local solo sirve en desarrollo y pruebas.
    */
    'private_documents_disk' => env('PRIVATE_DOCUMENTS_DISK', 'private'),
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'throw' => false,
        ],
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],
        'private' => env('PRIVATE_DOCUMENTS_DRIVER', 's3') === 'local'
            ? [
                'driver' => 'local',
                'root' => storage_path('app/private'),
                'visibility' => 'private',
                'throw' => true,
            ]
            : [
                'driver' => 's3',
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_DEFAULT_REGION', 'auto'),
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT'),
                'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
                'visibility' => 'private',
                'throw' => true,
            ],
    ],
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
