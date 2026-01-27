<?php namespace Mercator\Mresize;

use App;
use Log;
use System\Classes\PluginBase;
use Mercator\Mresize\Classes\ImageResizer;

class Plugin extends PluginBase
{
    public function pluginDetails()
    {
        return [
            'name'        => 'MResize',
            'description' => 'Image resizing and batch generatiom of resized images.',
            'author'      => 'Helmut Kaufmann (software@mercator.li)',
            'icon'        => 'icon-image',
        ];
    }

    public function register()
    {
        $this->registerConsoleCommand('mresize.warmup', \Mercator\Mresize\Console\WarmUp::class);
        $this->registerConsoleCommand('mresize.prune', \Mercator\Mresize\Console\Prune::class);
        $this->registerConsoleCommand('mresize.clear', \Mercator\Mresize\Console\Clear::class);
        
        // Backward compatible alias (old name)
        App::bind('queuedresize_path', function() {
            return app(ImageResizer::class)->qresizePath(...func_get_args());
        });

        // Preferred name
        App::bind('mresize_path', function() {
            return app(ImageResizer::class)->qresizePath(...func_get_args());
        });
    }

 public function registerMarkupTags()
{
    return [
        'filters' => [
            'mresize'  => [$this, 'mResize'],
            'msresize' => function ($src, $w = null, $h = null, $opts = [], ...$rest) {
                $twig = new \Mercator\Mresize\Classes\QSignedResizeTwig();
                return $twig->qsresize($src, $w, $h, $opts, ...$rest);
            },
        ],
        'functions' => [
            'mresize' => [$this, 'mResize'],
        ],
    ];
}


    public function mResize($src, $w = null, $h = null, $opts = [], ...$rest)
    {
        // Backward compatibility for older Twig calls:
        //   {{ src|qresize(w,h,disk) }}
        //   {{ src|qresize(w,h,opts,disk) }}
        // Disk selection is now options-only via opts['disk'].
        if (!is_array($opts)) {
            // 3rd argument used to be disk
            $opts = ['disk' => (string) $opts];
        } elseif ((!isset($opts['disk']) || $opts['disk'] === null || $opts['disk'] === '')
            && isset($rest[0]) && $rest[0] !== null && $rest[0] !== '') {
            // 4th argument used to be disk
            $opts['disk'] = (string) $rest[0];
        }

        $resizer = app(ImageResizer::class);
        $W = ($w && $w > 0) ? (int) $w : null;
        $H = ($h && $h > 0) ? (int) $h : null;

        $disk = (string) ($opts['disk'] ?? config('mercator.mresize::config.disk', 'local'));
        $src = ImageResizer::normalizeSrcForDisk((string) $src, $disk);

        $opts['disk'] = $disk;

        $format = strtolower((string) ($opts['format'] ?? 'best'));

        // Special mode: like "best", but AVIF is only used when it already exists.
        // If no cached AVIF is present, it will fall back to WebP (then JPG) and may
        // generate those formats on demand.
        if ($format === 'best_existing') {
            $disableAvif = (bool) config('mercator.mresize::config.disable_avif', false);

            $candidates = [];
            if (!$disableAvif && $resizer->clientSupportsAvif() && $resizer->serverSupportsAvif()) {
                $candidates[] = 'avif';
            }
            if ($resizer->clientSupportsWebp()) {
                $candidates[] = 'webp';
            }
            $candidates[] = 'jpg';

            foreach ($candidates as $fmt) {
                $o = $opts;
                $o['format'] = $fmt;
                $o = $resizer->normalizeAndFillOptions($o);
                $hash = $resizer->ensureMeta($src, $W, $H, $o);

                if ($fmt === 'avif') {
                    if ($resizer->exists($hash, 'avif')) {
                        return $resizer->cachedUrl($hash);
                    }
                    // Do not generate AVIF in this mode; try next.
                    continue;
                }

                return $resizer->cachedUrl($hash);
            }
        }

        $opts = $resizer->normalizeAndFillOptions($opts);
        $hash = $resizer->ensureMeta($src, $W, $H, $opts);
        return $resizer->cachedUrl($hash);
    }
}