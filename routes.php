<?php

use Illuminate\Support\Facades\Route;
use Mercator\Mresize\Classes\ImageResizer;
use Illuminate\Support\Facades\Storage;

// Public resize endpoint (sync-render on cache miss).
Route::get('/mresize/{hash}', function (string $hash) {
    /** @var ImageResizer $r */
    $r = app(ImageResizer::class);

    $defaultDisk = (string) config('mercator.mresize::config.disk', 'local');
    $extra = (array) config('mercator.mresize::config.disks', []);
    $disks = array_values(array_unique(array_filter(array_merge([$defaultDisk], $extra))));

    $relMeta = $r->nestedPath('resized', $hash, 'json');

    // 1) Find meta on any disk
    $meta = null;
    $metaDiskFoundOn = null; // The disk where we *found* the meta
    foreach ($disks as $d) {
        if (Storage::disk($d)->exists($relMeta)) {
            $meta = json_decode(Storage::disk($d)->get($relMeta), true);
            $metaDiskFoundOn = $d;
            break;
        }
    }

    if (!$meta) {
        \Log::warning('mresize: No meta file found for hash.', ['hash' => $hash]);
        return response('Not Found', 404);
    }

    if (in_array((string) ($meta['opts']['disk'] ?? $meta['disk'] ?? ''), (array) config('mercator.mresize::config.private_disks', ['portfolio']), true)) {
        return response('Not Found', 404);
    }

    // Upgrade legacy / incomplete meta in-place (disk should live in opts, and opts should include default quality)
    $origMeta = $meta;
    $meta['opts'] = is_array($meta['opts'] ?? null) ? $meta['opts'] : [];

    // Legacy: disk at top-level
    if (isset($meta['disk']) && (!isset($meta['opts']['disk']) || $meta['opts']['disk'] === null || $meta['opts']['disk'] === '')) {
        $meta['opts']['disk'] = (string) $meta['disk'];
    }
    unset($meta['disk']);

    // Fill defaults and sort options deterministically (also adds default quality if missing)
    $meta['opts'] = $r->normalizeAndFillOptions($meta['opts']);

    if ($meta !== $origMeta && $metaDiskFoundOn) {
        try {
            Storage::disk($metaDiskFoundOn)->put($relMeta, json_encode($meta, JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            // Non-fatal: continue serving
        }
    }

    // 2) We have meta. The *intended* disk is stored in opts['disk'] (preferred)
    //    with a legacy fallback to meta['disk'].
    $intendedDisk = (string) (($meta['opts']['disk'] ?? null) ?? $defaultDisk);
    if (!in_array($intendedDisk, $disks, true)) {
        $intendedDisk = $defaultDisk;
    }
    $r->setDisk($intendedDisk);

    // Determine format from meta
    $format = strtolower($meta['opts']['format'] ?? 'jpg');
    $relImg = $r->nestedPath('resized', $hash, $format);

    // 3) Check if image exists on its *intended* disk
    if (Storage::disk($intendedDisk)->exists($relImg)) {
        return Storage::disk($intendedDisk)->response(
            $relImg,
            null, // name
            ['Cache-Control' => 'public, max-age=31536000, immutable']
        );
    }
    
    /**
     * 4) Image does not exist. Render it synchronously, but cap concurrent
     *    resize operations (protects CPU/RAM).
     */
    $src = $meta['src'] ?? '';
    if ($src === '' || !Storage::disk($intendedDisk)->exists($src)) {
        \Log::warning('mresize: Source image not found.', ['hash' => $hash, 'src' => $src, 'disk' => $intendedDisk]);
        return response('Not Found', 404);
    }

    $didRun = $r->withResizeSlot(function () use ($r, $intendedDisk, $relImg, $meta, $src) {
        if (!Storage::disk($intendedDisk)->exists($relImg)) {
            $r->resizeNow($src, $meta['w'] ?? null, $meta['h'] ?? null, $meta['opts'] ?? []);
        }
    });

    if (!$didRun) {
        // Server busy: ask client to retry
        return response('Busy', 503)->header('Retry-After', '5');
    }

    // 5) Serve if created now
    if (Storage::disk($intendedDisk)->exists($relImg)) {
        return Storage::disk($intendedDisk)->response(
            $relImg,
            null,
            ['Cache-Control' => 'public, max-age=31536000, immutable']
        );
    }

    \Log::error('mresize: Sync render OK, but file still not found.', [
        'hash' => $hash,
        'disk' => $intendedDisk,
        'path' => $relImg
    ]);

    return response('Processing Error', 500);
});

Route::get('/qsresize/{hash}', [
    \Mercator\Mresize\Controllers\SignedResizeController::class,
    'show'
])->name('mercator.qsresize');