<?php namespace Mercator\Mresize\Classes;

use Illuminate\Support\Facades\URL;

class QSignedResizeTwig
{
    public function qsresize($src, $w = null, $h = null, $opts = [], ...$rest)
    {
        // Backward compatibility for older Twig calls:
        //   {{ src|qsresize(w,h,disk) }}
        //   {{ src|qsresize(w,h,opts,disk) }}
        if (!is_array($opts)) {
            $opts = ['disk' => (string) $opts];
        } elseif ((!isset($opts['disk']) || $opts['disk'] === null || $opts['disk'] === '')
            && isset($rest[0]) && $rest[0] !== null && $rest[0] !== '') {
            $opts['disk'] = (string) $rest[0];
        }

        $defaultMinutes = (int) config('mercator.secret::config.expiry', 15);
        $minutes = array_key_exists('expires', $opts) ? (int) $opts['expires'] : $defaultMinutes;
        unset($opts['expires']);

        /** @var ImageResizer $r */
        $r = app(ImageResizer::class);

        $W = ($w && $w > 0) ? (int) $w : null;
        $H = ($h && $h > 0) ? (int) $h : null;

        $disk = (string) ($opts['disk'] ?? config('mercator.mresize::config.disk', 'local'));
        $src = ImageResizer::normalizeSrcForDisk((string) $src, $disk);

        $opts['disk'] = $disk;
        $format = strtolower((string) ($opts['format'] ?? 'best'));

        // Special mode: like "best", but AVIF is only used when it already exists.
        if ($format === 'best_existing') {
            $disableAvif = (bool) config('mercator.mresize::config.disable_avif', false);

            $candidates = [];
            if (!$disableAvif && $r->clientSupportsAvif() && $r->serverSupportsAvif()) {
                $candidates[] = 'avif';
            }
            if ($r->clientSupportsWebp()) {
                $candidates[] = 'webp';
            }
            $candidates[] = 'jpg';

            foreach ($candidates as $fmt) {
                $o = $opts;
                $o['format'] = $fmt;
                $o = $r->normalizeAndFillOptions($o);

                $hash = $r->ensureMeta($src, $W, $H, $o);

                if ($fmt === 'avif') {
                    if ($r->exists($hash, 'avif')) {
                        return URL::temporarySignedRoute(
                            'mercator.qsresize',
                            now()->addMinutes($minutes),
                            ['hash' => $hash]
                        );
                    }
                    // Do not generate AVIF in this mode; try next.
                    continue;
                }

                // WebP/JPG: generate on demand like the default path.
                if (!$r->exists($hash, $fmt)) {
                    $r->withResizeSlot(function () use ($r, $hash, $fmt, $src, $W, $H, $o) {
                        if (!$r->exists($hash, $fmt)) {
                            $r->resizeNow($src, $W, $H, $o);
                        }
                    });
                }

                return URL::temporarySignedRoute(
                    'mercator.qsresize',
                    now()->addMinutes($minutes),
                    ['hash' => $hash]
                );
            }
        }

        $opts = $r->normalizeAndFillOptions($opts);

        $hash = $r->ensureMeta($src, $W, $H, $opts);
        $format = (string) ($opts['format'] ?? 'jpg');

        if (!$r->exists($hash, $format)) {
            $r->withResizeSlot(function () use ($r, $hash, $format, $src, $W, $H, $opts) {
                if (!$r->exists($hash, $format)) {
                    $r->resizeNow($src, $W, $H, $opts);
                }
            });
        }

        return URL::temporarySignedRoute(
            'mercator.qsresize',
            now()->addMinutes($minutes),
            ['hash' => $hash]
        );
    }
}
