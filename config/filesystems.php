<?php

return [
    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    | Nóminas, documentos de empleado y facturas.
    | El disco Laravel se llama "private". El bucket de Cloud puede tener otro nombre.
    | PRIVATE_DOCUMENTS_DRIVER=local solo en desarrollo y pruebas.
    | R2 no admite ACL por objeto: el disco S3 no fija visibility.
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
                'throw' => true,
            ]
            : [
                'driver' => 's3',
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_DEFAULT_REGION', env('AWS_REGION', 'auto')),
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT', env('AWS_ENDPOINT_URL')),
                'use_path_style_endpoint' => filter_var(env('AWS_USE_PATH_STYLE_ENDPOINT', true), FILTER_VALIDATE_BOOL),
                'throw' => true,
            ],
    ],
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
