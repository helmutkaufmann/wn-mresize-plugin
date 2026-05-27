<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Concurrency Limit
    |--------------------------------------------------------------------------
    |
    | The maximum number of simultaneous image resize jobs that can run across 
    | all workers at any given time. This uses a semaphore lock to prevent 
    | overwhelming server CPU/memory during bulk processing.
    |
    */
    'concurrency' => (int) env('IMAGE_RESIZE_CONCURRENCY', 3),

    /*
    |--------------------------------------------------------------------------
    | Concurrency Lock (sync rendering)
    |--------------------------------------------------------------------------
    |
    | When a requested resize is missing, the /mresize/{hash} route renders
    | it synchronously. These settings control how that route waits for a free
    | concurrency slot.
    |
    */
    'lock_wait'    => (int) env('IMAGE_RESIZE_LOCK_WAIT', 60),
    'lock_poll_us' => (int) env('IMAGE_RESIZE_LOCK_POLL_US', 200_000),

    /*
    |--------------------------------------------------------------------------
    | Image driver
    |--------------------------------------------------------------------------
    |
    | The Intervention Image driver to use: "gd" or "imagick".
    |
    */
    'driver' => env('IMAGE_RESIZE_DRIVER', 'imagick'),

    /*
    |--------------------------------------------------------------------------
    | Default storage disk
    |--------------------------------------------------------------------------
    |
    | Default filesystem disk used by the plugin when no per-call "disk"
    | option is provided. It is used for:
    | - reading originals
    | - writing resized images
    | - writing resize metadata (JSON)
    | - default lookup by /mresize/{hash}
    |
    */
    'disk' => env('IMAGE_RESIZE_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Additional lookup disks
    |--------------------------------------------------------------------------
    |
    | Extra disks that /mresize/{hash} will also search (in addition to
    | the default disk) when resolving metadata/images. Needed when you use
    | per-call disk overrides.
    |
    */
    'disks' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('IMAGE_RESIZE_DISKS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Default quality
    |--------------------------------------------------------------------------
    |
    | Fallback JPEG / WebP quality when none is provided in the options.
    | This is optional; if you don't wire it into the code, you can remove it.
    |
    */
    // Per-format default quality (0-100)
    'jpg_quality'  => (int) env('IMAGE_RESIZE_JPG_QUALITY', 75),
    'webp_quality' => (int) env('IMAGE_RESIZE_WEBP_QUALITY', 70),
    'avif_quality' => (int) env('IMAGE_RESIZE_AVIF_QUALITY', 50),

    // Backward-compatible fallback (used only if per-format keys are missing)
    'quality' => (int) env('IMAGE_RESIZE_QUALITY', 80),

    /*
    |--------------------------------------------------------------------------
    | Disable AVIF output
    |--------------------------------------------------------------------------
    |
    | If true, the plugin will never generate AVIF images (even when the client
    | supports it). "best" will fall back to WebP, then JPEG.
    |
    */
    'disable_avif' => (bool) env('IMAGE_RESIZE_DISABLE_AVIF', true),

    /*
    |--------------------------------------------------------------------------
    | Allow remote image sources
    |--------------------------------------------------------------------------
    |
    | When false (default), passing an http:// or https:// URL as the image
    | source is rejected. This prevents Server-Side Request Forgery (SSRF)
    | attacks where a misconfigured template or API endpoint could be tricked
    | into fetching arbitrary remote URLs.
    |
    | Set to true only if you intentionally resize images from external URLs.
    |
    */
    'allow_remote_src' => (bool) env('IMAGE_RESIZE_ALLOW_REMOTE', false),

];
