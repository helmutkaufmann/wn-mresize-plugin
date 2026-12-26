<?php namespace Mercator\Mresize\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Storage;
use Mercator\Mresize\Classes\ImageResizer;

class SignedResizeController extends Controller
{
    public function show(string $hash, Request $request)
    {
        if (!URL::hasValidSignature($request)) abort(403);

        /** @var ImageResizer $r */
        $r = app(ImageResizer::class);

        $defaultDisk = (string) config('mercator.mresize::config.disk', 'local');
        $extra       = (array) config('mercator.mresize::config.disks', []);
        $disks       = array_values(array_unique(array_filter(array_merge([$defaultDisk], $extra))));

        // 1) Find meta on any disk
        $relMeta = $r->nestedPath('resized', $hash, 'json');

        $meta = null;
        $metaFoundOn = null;
        foreach ($disks as $d) {
            if (Storage::disk($d)->exists($relMeta)) {
                $meta = json_decode(Storage::disk($d)->get($relMeta), true);
                $metaFoundOn = $d;
                break;
            }
        }
        if (!$meta) abort(404);

        if (in_array((string) ($meta['opts']['disk'] ?? $meta['disk'] ?? ''), (array) config('mercator.mresize::config.private_disks', ['portfolio']), true)) {
            abort(404);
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

        if ($meta !== $origMeta && $metaFoundOn) {
            try {
                Storage::disk($metaFoundOn)->put($relMeta, json_encode($meta, JSON_UNESCAPED_SLASHES));
            } catch (\Throwable $e) {
                // Non-fatal
            }
        }

        // 2) Determine format from meta
        $format = strtolower($meta['opts']['format'] ?? 'jpg');
        if ($format === 'best') $format = 'jpg'; // old meta safety

        $relImg = $r->nestedPath('resized', $hash, $format);

        // 3) Candidate disk priority:
        //    - meta['opts']['disk'] (preferred)
        //    - meta['disk'] (legacy)
        //    - disk where meta was found
        //    - all configured disks
        $preferred = [];
        if (!empty($meta['opts']['disk'])) $preferred[] = (string) $meta['opts']['disk'];
        if ($metaFoundOn) $preferred[] = $metaFoundOn;
        $preferred = array_values(array_unique(array_filter($preferred)));

        $candidates = array_values(array_unique(array_merge($preferred, $disks)));

        // 4) Find the image file across disks
        $foundDisk = null;
        foreach ($candidates as $d) {
            if (Storage::disk($d)->exists($relImg)) {
                $foundDisk = $d;
                break;
            }
        }

        // 5) If missing, do a synchronous resize (NO WORKER REQUIRED),
        //    but protect server with concurrency limiter.
        if (!$foundDisk) {

            $targetDisk = (string) (($meta['opts']['disk'] ?? null) ?? ($meta['disk'] ?? null) ?? ($metaFoundOn ?? $defaultDisk));
            if (!in_array($targetDisk, $disks, true)) {
                $targetDisk = $defaultDisk;
            }

            $r->setDisk($targetDisk);

            $didRun = $r->withResizeSlot(function () use ($r, $hash, $format, $meta) {
                $r->ensureCacheDir($hash, $format);
                $r->resizeNow($meta['src'] ?? '', $meta['w'] ?? null, $meta['h'] ?? null, $meta['opts'] ?? []);
            });

            if ($didRun && Storage::disk($targetDisk)->exists($relImg)) {
                $foundDisk = $targetDisk;
            }

            if (!$foundDisk) {
                abort(404);
            }
        }

        return Storage::disk($foundDisk)->response($relImg, null, [
            'Content-Type' => $this->mimeFromExt($format),
            'Cache-Control' => 'private, max-age=60',
            'Content-Disposition' => 'inline',
        ]);
    }

    protected function mimeFromExt(string $ext): string
    {
        return match ($ext) {
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'png'  => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            default => 'application/octet-stream'
        };
    }
}