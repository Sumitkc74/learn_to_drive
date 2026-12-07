<?php

// All persistent files live on Cloudflare R2: the public bucket
// (AWS_BUCKET) for media, the private bucket
// (AWS_LEARNING_CONTENT_BUCKET) for protected/learning/payment files.
// Local disks are a dev/test fallback only — in production a missing
// R2 configuration must fail loudly instead of silently writing to
// Render's ephemeral disk, where deploys wipe the files.
$r2Configured = env('AWS_BUCKET') && env('AWS_LEARNING_CONTENT_BUCKET')
    && env('AWS_ACCESS_KEY_ID') && env('AWS_SECRET_ACCESS_KEY') && env('AWS_ENDPOINT');
if (env('APP_ENV') === 'production' && !$r2Configured) {
    throw new RuntimeException(
        'R2 storage is not configured: set AWS_BUCKET, AWS_LEARNING_CONTENT_BUCKET, '
        .'AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY and AWS_ENDPOINT. '
        .'Refusing to fall back to the ephemeral local disk in production.'
    );
}

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DISK') ?: (env('AWS_BUCKET') ? 's3' : 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been set up for each driver as an example of the required values.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [
        // Question images: private R2 bucket (same as learning-content,
        // under protected-media/) when configured, so deploys on
        // Render's ephemeral disk cannot wipe them; local fallback for
        // dev/tests without R2. No 'url': served only via controller.
        'protected-media' => env('AWS_LEARNING_CONTENT_BUCKET') ? [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_LEARNING_CONTENT_BUCKET'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'root' => 'protected-media',
            'throw' => true,
            'options' => ['CacheControl' => 'private, no-store'],
        ] : ['driver'=>'local','root'=>storage_path('app/private/media'),'visibility'=>'private','throw'=>true],

        /*
         | Learning-content review copies live in their own PRIVATE R2
         | bucket (AWS_LEARNING_CONTENT_BUCKET), separate from the public
         | media bucket. R2 enforces visibility at the bucket level only —
         | it has no per-object ACLs — so a prefix inside the public
         | bucket would still leave these files fetchable through the
         | public R2 URL. This disk therefore has no 'url' key (no public
         | URL can ever be generated for a review copy) and no
         | 'visibility' key (no ACL headers are sent; the bucket being
         | private is what keeps the files private). Files are served
         | only through the authenticated admin routes, which stream
         | them from this disk. Create the bucket in Cloudflare with
         | public access OFF and give the R2 token Object Read & Write
         | on it; the endpoint and credentials are shared with the
         | media disk.
         */
        'learning-content' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_LEARNING_CONTENT_BUCKET'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => true,
            // Every object written here is a private review copy, so it
            // is stored with no-store metadata: nothing downstream may
            // cache it, whatever serves it later.
            'options' => ['CacheControl' => 'private, no-store'],
        ],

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

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
