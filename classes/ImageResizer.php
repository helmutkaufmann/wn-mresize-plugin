<?php namespace Mercator\Mresize\Classes;

use Illuminate\Support\Facades\Storage;
use Illuminate\Http\File as HttpFile;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImDriver;
use Imagick;
use League\Glide\ServerFactory;
use Symfony\Component\Console\Style\OutputStyle;
use Log;

class ImageResizer
{
    /**
     * Options that must NOT affect the resize hash because they do not change
     * the resulting pixels. These are typically URL-signing or request-control
     * parameters used by msresize / signed routes.
     */
    protected static function hashableOptions(array $opts): array
    {
        // Strip signing / URL-only keys.
        unset(
            $opts['expires'],
            $opts['signature'],
            $opts['signed'],
            // Legacy: do not let "quality" affect hashing (we use Glide's "q").
            $opts['quality'],
            // Non-pixel controls sometimes passed through helpers.
            $opts['render'],
            $opts['meta']
        );

        return self::normalizeOptions($opts);
    }

    /**
     * Canonicalize Mercator Secret signed URLs so that changing signatures/expiries
     * do not change the resize hash for the same underlying target.
     *
     * Supported Secret route: /mercator-secret-download?t=<encrypted>
     * Payload formats (see mercator/secret):
     *  - storage: {mode:"storage", p:"path", d:"disk", del:0|1}
     *  - url:     {mode:"url", u:"https://..."}
     */
    protected function canonicalSrc(string $src): string
    {
        // Fast path: only attempt when it looks like a Secret download URL
        if (!str_contains($src, "mercator-secret-download")) {
            return $src;
        }

        $parts = parse_url($src);
        if (!$parts || !isset($parts["query"])) {
            return $src;
        }

        parse_str($parts["query"], $q);
        if (empty($q["t"])) {
            return $src;
        }

        try {
            $json = \Illuminate\Support\Facades\Crypt::decryptString($q["t"]);
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            return $src;
        }

        $mode = $payload["mode"] ?? "storage";

        if ($mode === "storage") {
            $disk = isset($payload["d"]) ? (string) $payload["d"] : "";
            $path = isset($payload["p"]) ? trim((string) $payload["p"]) : "";
            return "secret-storage:{$disk}:{$path}";
        }

        if ($mode === "url") {
            $url = isset($payload["u"]) ? trim((string) $payload["u"]) : "";
            return "secret-url:{$url}";
        }

        return $src;
    }

    protected string $disk;
    protected ImageManager $manager;

    public function __construct()
    {
        $drv = strtolower((string) config("mercator.mresize::config.driver", "gd"));
        $driver = $drv === "imagick" ? new ImDriver() : new GdDriver();

        $this->manager = new ImageManager($driver);
        // Default disk from config
        $this->disk = (string) config("mercator.mresize::config.disk", "local");
    }

    public function setDisk(string $disk): void
    {
        $this->disk = $disk;
    }

    public function getDisk(): string
    {
        return $this->disk;
    }

    /**
     * Normalize options for stable hashing and JSON metadata.
     *
     * Sort keys recursively so semantically identical option sets produce the
     * same hash / metadata regardless of insertion order.
     */
    public static function normalizeOptions(array $opts): array
    {
        $sortRecursive = function (&$value) use (&$sortRecursive): void {
            if (!is_array($value)) {
                return;
            }

            foreach ($value as $k => &$v) {
                if (is_array($v)) {
                    $sortRecursive($v);
                }
            }
            unset($v);

            // Only sort associative arrays (leave numeric-index arrays as-is).
            $isAssoc = array_keys($value) !== range(0, count($value) - 1);
            if ($isAssoc) {
                ksort($value);
            }
        };

        $sortRecursive($opts);
        return $opts;
    }

    /**
     * Normalize a source URL/path to a storage-relative path for a given disk.
     *
     * If the input is already a relative storage path, it is returned as-is.
     * If it is a full disk URL (e.g. Storage::disk()->url()), the disk base
     * URL is stripped and the remaining path is returned.
     */
    public static function normalizeSrcForDisk(string $src, string $disk): string
    {
        $src = (string) $src;
        try {
            $marker = "__qresize_marker__";
            $probeUrl = Storage::disk($disk)->url($marker);
            $pos = strpos($probeUrl, $marker);
            $diskBase = $pos !== false ? substr($probeUrl, 0, $pos) : $probeUrl;
            $diskBase = rtrim((string) $diskBase, "/");

            if ($diskBase !== "" && str_starts_with($src, $diskBase)) {
                $rel = substr($src, strlen($diskBase));
                return rawurldecode(ltrim((string) $rel, "/"));
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return rawurldecode(ltrim($src, "/"));
    }

    /**
     * Returns configured disks (default + extras) in deterministic order.
     */
    public function configuredDisks(): array
    {
        $defaultDisk = (string) config("mercator.mresize::config.disk", "local");
        $extra = (array) config("mercator.mresize::config.disks", []);
        return array_values(array_unique(array_filter(array_merge([$defaultDisk], $extra))));
    }

    /**
     * Concurrency config for synchronous rendering.
     *
     * Supports current env/config (IMAGE_RESIZE_CONCURRENCY) and legacy env
     * (IMAGE_RESIZE_MAX_CONCURRENCY) as fallback.
     */
    public function concurrencyConfig(): array
    {
        $cfgConcurrency = (int) config("mercator.mresize::config.concurrency", 2);
        $legacyEnv = (int) env("IMAGE_RESIZE_MAX_CONCURRENCY", 0);

        $concurrency = $cfgConcurrency;
        if ($concurrency <= 0 && $legacyEnv > 0) {
            $concurrency = $legacyEnv;
        }
        if ($legacyEnv > 0) {
            // If legacy is explicitly set, prefer the smaller of both to avoid surprises.
            $concurrency = $concurrency > 0 ? min($concurrency, $legacyEnv) : $legacyEnv;
        }

        return [
            "concurrency" => max(1, (int) $concurrency),
            "lock_wait" => max(0, (int) config("mercator.mresize::config.lock_wait", 60)),
            "lock_poll_us" => max(10_000, (int) config("mercator.mresize::config.lock_poll_us", 200_000)),
        ];
    }

    /**
     * Run $fn while holding a resize concurrency slot.
     * Returns false when no slot could be acquired within wait time.
     */
    public function withResizeSlot(callable $fn): bool
    {
        $cfg = $this->concurrencyConfig();
        [$slotFp, $handles] = $this->acquireResizeSlot($cfg["concurrency"], $cfg["lock_wait"], $cfg["lock_poll_us"]);

        if (!$slotFp) {
            return false;
        }

        try {
            $fn();
            return true;
        } finally {
            $this->releaseResizeSlot($slotFp, $handles);
        }
    }

    protected function acquireResizeSlot(int $slots, int $waitSeconds, int $pollMicros): array
    {
        $start = time();

        while (true) {
            for ($i = 1; $i <= $slots; $i++) {
                $fp = fopen(storage_path("app/qresize-slot-{$i}.lock"), 'c');
                if ($fp && flock($fp, LOCK_EX | LOCK_NB)) {
                    // Slot acquired — return only this handle.
                    // No other handles are kept open.
                    return [$fp, []];
                }
                // Did not acquire this slot — close its handle immediately
                // rather than holding it open for the entire wait duration.
                if (is_resource($fp)) {
                    fclose($fp);
                }
            }

            if (time() - $start >= $waitSeconds) {
                return [null, null];
            }

            usleep($pollMicros);
        }
    }

    protected function releaseResizeSlot($acquiredFp, $allHandles): void
    {
        if (is_resource($acquiredFp)) {
            flock($acquiredFp, LOCK_UN);
            fclose($acquiredFp);
        }
        // $allHandles is always [] now; kept for signature compatibility.
        if (is_array($allHandles)) {
            foreach ($allHandles as $fp) {
                if (is_resource($fp)) {
                    fclose($fp);
                }
            }
        }
    }

    /**
     * Normalize options, apply defaults, and sync this resizer to the intended disk.
     */
    public function normalizeAndFillOptions(array $opts): array
    {
        $disk = (string) ($opts["disk"] ?? $this->disk);
        if ($disk === "") {
            $disk = $this->disk;
        }
        $this->setDisk($disk);
        $opts["disk"] = $disk;

        $opts["mode"] = $opts["mode"] ?? "auto";

        $format = strtolower((string) ($opts["format"] ?? "best"));
        if ($format === "jpeg") {
            $format = "jpg";
        }

        $disableAvif = (bool) config("mercator.mresize::config.disable_avif", false);

        // "best" prefers AVIF, then WebP, then JPEG.
        if ($format === "best") {
            if (!$disableAvif && $this->client_supports_avif() && $this->server_supports_avif()) {
                $format = "avif";
            } elseif ($this->client_supports_webp()) {
                $format = "webp";
            } else {
                $format = "jpg";
            }
        }

        // Explicit AVIF request: only honor when enabled and supported server-side.
        if ($format === "avif" && ($disableAvif || !$this->server_supports_avif())) {
            $format = $this->client_supports_webp() ? "webp" : "jpg";
        }

        $opts["format"] = $format;

        // Quality handling: use Glide's "q" everywhere.
        // "quality" is ignored (removed) to keep the API single-source-of-truth.
        unset($opts['quality']);

        if (!array_key_exists('q', $opts) || $opts['q'] === null || $opts['q'] === '') {
            // Per-format default qualities (with fallback)
            $fallback = (int) config('mercator.mresize::config.quality', 80);
            if ($format === 'avif') {
                $opts['q'] = (int) config('mercator.mresize::config.avif_quality', $fallback);
            } elseif ($format === 'webp') {
                $opts['q'] = (int) config('mercator.mresize::config.webp_quality', $fallback);
            } else {
                $opts['q'] = (int) config('mercator.mresize::config.jpg_quality', $fallback);
            }
        }

        // Clamp
        $opts['q'] = max(1, min(100, (int) $opts['q']));


        return self::normalizeOptions($opts);
    }

    /**
     * Resolve format for special mode: best_existing.
     *
     * Rules:
     *  - AVIF is returned ONLY if it already exists for the *exact* same request
     *    parameters (hash includes all options). AVIF is never generated here.
     *  - Otherwise fall back to WebP (if client supports) or JPG.
     *  - For WebP/JPG: if the exact variant already exists, it will be reused
     *    (i.e. not re-created). If missing, it may be generated.
     *
     * Returns the resolved format string: 'avif'|'webp'|'jpg'.
     */
    protected function resolveBestExistingFormat(
        string $src,
        ?int $W,
        ?int $H,
        array $opts,
        ?int $mtime,
        ?int $size
    ): string {
        $disableAvif = (bool) config('mercator.mresize::config.disable_avif', false);

        // Candidate: AVIF (only if enabled + client/server support)
        if (!$disableAvif && $this->server_supports_avif() && $this->client_supports_avif()) {
            $optsAvif = $opts;
            $optsAvif['format'] = 'avif';
            $optsAvif = $this->normalizeAndFillOptions($optsAvif);

            $hashAvif = $this->hash($src, $W, $H, $optsAvif, $mtime, $size);
            $relAvif  = $this->nestedPath('resized', $hashAvif, 'avif');
            if (Storage::disk($this->disk)->exists($relAvif)) {
                return 'avif';
            }
        }

        return $this->client_supports_webp() ? 'webp' : 'jpg';
    }

    /**
     * Retrieves file stats. Uses Storage abstraction to work on both S3 and Local.
     */
    public function getSourceStats(string $src): array
    {
        if (str_starts_with($src, "http://") || str_starts_with($src, "https://")) {
            return ["mtime" => null, "size" => null];
        }

        $storage = Storage::disk($this->disk);

        try {
            if ($storage->exists($src)) {
                // Log::info("... exists");
                return [
                    "mtime" => $storage->lastModified($src),
                    "size" => $storage->size($src),
                ];
            }
        } catch (\Exception $e) {
            \Log::debug("qresize: Stats failed for $src on disk {$this->disk}: " . $e->getMessage());
        }

        // Fallback for absolute paths outside of Storage management.
        // Restricted to paths inside the application root to prevent filesystem probing.
        $real = realpath((string) $src);
        $appRoot = realpath(base_path());
        if ($real !== false && $appRoot !== false
            && str_starts_with($real, $appRoot . DIRECTORY_SEPARATOR)) {
            return ['mtime' => filemtime($real), 'size' => filesize($real)];
        }

        Log::info("mresize $src does not exist");

        return ["mtime" => null, "size" => null];
    }

    public function hash(string $src, ?int $w, ?int $h, array $opts = [], ?int $mtime = null, ?int $size = null): string
    {
        if (!array_key_exists("disk", $opts) || $opts["disk"] === null || $opts["disk"] === "") {
            $opts["disk"] = $this->disk;
        }
        $opts["mode"] = $opts["mode"] ?? "auto";
        $opts = self::hashableOptions($opts);

        $src = $this->canonicalSrc($src);

        return sha1(
            $src . "|" . (int) $w . "|" . (int) $h . "|" . (int) $mtime . "|" . (int) $size . "|" . json_encode($opts)
        );
    }

    public function hashDirs(string $hash): array
    {
        $h = strtolower(preg_replace("/[^a-f0-9]/i", "", $hash));
        $a = substr($h, 0, 2) ?: "00";
        $b = substr($h, 2, 2) ?: "00";
        $c = substr($h, 4, 2) ?: "00";
        return [$a, $b, $c];
    }

    public function nestedPath(string $base, string $hash, string $ext): string
    {
        [$a, $b, $c] = $this->hashDirs($hash);
        // Use the sanitised hex-only form for the filename (defence-in-depth;
        // hash() always returns a SHA1 hex string so this is a no-op in practice,
        // but prevents any path component from leaking into the filename).
        $safe = strtolower(preg_replace('/[^a-f0-9]/i', '', $hash)) ?: ($a . $b . $c);
        return trim($base, '/') . "/{$a}/{$b}/{$c}/{$safe}.{$ext}";
    }

    public function cachedPathFromHash(string $hash, string $ext = "jpg"): string
    {
        // path() only works on local drivers.
        // For remote, we rely on the relative path in Storage calls.
        try {
            return Storage::disk($this->disk)->path($this->nestedPath("resized", $hash, $ext));
        } catch (\Exception $e) {
            return $this->nestedPath("resized", $hash, $ext);
        }
    }

    public function cachedUrl(string $hash): string
    {
        return url("/mresize/" . $hash);
    }

    public function ensureCacheDir(string $hash, string $ext = "jpg"): void
    {
        // Cache directories only make sense on local disks
        if (config("filesystems.disks.{$this->disk}.driver") !== "local") {
            return;
        }

        try {
            $path = Storage::disk($this->disk)->path($this->nestedPath("resized", $hash, $ext));
            $dir = \dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        } catch (\Exception $e) {
        }
    }

    public function exists(string $hash, string $ext = "jpg"): bool
    {
        $rel = $this->nestedPath("resized", $hash, $ext);
        return Storage::disk($this->disk)->exists($rel);
    }

    protected function client_supports_avif(): bool
    {
        static $result = null;
        if ($result !== null) return $result;

        if (app()->runningInConsole()) return $result = true;

        // The Accept header is the authoritative and precise signal for format support.
        // UA sniffing is unreliable: e.g. Safari ≤ 16.3 does NOT support AVIF and does
        // not include image/avif in its Accept header. Using $_SERVER directly also
        // bypasses trusted-proxy middleware and breaks testability.
        return $result = str_contains(request()->header('Accept', ''), 'image/avif');
    }

    protected function client_supports_webp(): bool
    {
        static $result = null;
        if ($result !== null) return $result;

        if ($this->client_supports_avif()) return $result = true;
        if (app()->runningInConsole()) return $result = true;

        return $result = str_contains(request()->header('Accept', ''), 'image/webp');
    }

    /**
     * Public wrappers for capability checks.
     *
     * These are used by Twig helpers to choose a format before hashing.
     */
    public function clientSupportsAvif(): bool
    {
        return $this->client_supports_avif();
    }

    public function clientSupportsWebp(): bool
    {
        return $this->client_supports_webp();
    }

    public function serverSupportsAvif(): bool
    {
        return $this->server_supports_avif();
    }

    protected function server_supports_avif(): bool
    {
        $drv = strtolower((string) config("mercator.mresize::config.driver", "gd"));

        if ($drv === "imagick") {
            if (!class_exists(Imagick::class)) {
                return false;
            }
            try {
                $fmts = Imagick::queryFormats("AVIF");
                return is_array($fmts) && count($fmts) > 0;
            } catch (\Throwable $e) {
                return false;
            }
        }

        // GD
        return function_exists("imageavif");
    }

    /**
     * Reads the source. Returns path string for Local (efficient),
     * or binary blob for Cloud (S3).
     */
    protected function readSource(string $src)
    {
        if (str_starts_with($src, 'http://') || str_starts_with($src, 'https://')) {
            if (!config('mercator.mresize::config.allow_remote_src', false)) {
                throw new \RuntimeException(
                    "mresize: remote image sources are disabled. " .
                    "Set IMAGE_RESIZE_ALLOW_REMOTE=true in .env to enable."
                );
            }
            return $src;
        }

        $storage = Storage::disk($this->disk);

        // Local optimization: use path instead of loading content
        if (config("filesystems.disks.{$this->disk}.driver") === "local") {
            try {
                $fullPath = $storage->path($src);
                if (file_exists($fullPath)) {
                    return $fullPath;
                }
            } catch (\Exception $e) {
            }
        }

        // Remote/Cloud Disks: load binary blob
        try {
            if ($storage->exists($src)) {
                return $storage->get($src);
            }
        } catch (\Exception $e) {
        }

        // Last-resort fallback: restrict to paths inside the application root.
        $real = realpath((string) $src);
        $appRoot = realpath(base_path());
        if ($real !== false && $appRoot !== false
            && str_starts_with($real, $appRoot . DIRECTORY_SEPARATOR)) {
            return $real;
        }

        throw new \RuntimeException("Source not found: $src on disk {$this->disk}");
    }


    /**
     * Best-effort cleanup of empty directories in the local Glide tmp cache.
     */
    protected function pruneEmptyGlideTmpDirs(string $glideCacheRel): void
    {
        if (config("filesystems.disks.{$this->disk}.driver") !== "local") {
            return;
        }
        if (!str_starts_with($glideCacheRel, 'resized_glide_tmp/')) {
            return;
        }

        try {
            $storage = Storage::disk($this->disk);
            $full = $storage->path($glideCacheRel);
            $base = $storage->path('resized_glide_tmp');

            $dir = dirname($full);
            $base = rtrim($base, DIRECTORY_SEPARATOR);

            while ($dir && str_starts_with($dir, $base) && $dir !== $base) {
                // Stop if directory is not empty
                $items = @scandir($dir);
                if ($items === false) {
                    break;
                }
                $items = array_values(array_diff($items, ['.', '..']));
                if (count($items) > 0) {
                    break;
                }
                @rmdir($dir);
                $dir = dirname($dir);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    public function resizeNow(string $src, ?int $w, ?int $h, array $opts): string
    {
        $W = $w && $w > 0 ? $w : null;
        $H = $h && $h > 0 ? $h : null;

        $force = !empty($opts["force"]);
        unset($opts["force"]);

        // Select disk early (needed for stats / best_existing checks)
        $disk = (string) ($opts["disk"] ?? $this->disk);
        if ($disk === "") {
            $disk = $this->disk;
        }
        $this->setDisk($disk);
        $opts["disk"] = $disk;

        // Source stats (used for cache hash)
        ["mtime" => $mtime, "size" => $size] = $this->getSourceStats($src);
        // Special mode: best_existing
        // Resolve to a concrete format BEFORE normalization/hashing so that url()/ensureMeta()
        // and resizeNow() are consistent.
        $requestedFormat = strtolower((string) ($opts["format"] ?? "best"));
        if ($requestedFormat === "best_existing") {
            $opts["format"] = $this->resolveBestExistingFormat($src, $W, $H, $opts, $mtime, $size);
        }

        // Normalize options
        // Normalize options and sync internal disk
        $opts = $this->normalizeAndFillOptions($opts);
        $format = (string) $opts["format"];

        $srcPathForExt = parse_url($src, PHP_URL_PATH) ?? $src;
        $srcExt = strtolower(pathinfo($srcPathForExt, PATHINFO_EXTENSION));

        $hash = $this->hash($src, $W, $H, $opts, $mtime, $size);
        $relPath = $this->nestedPath("resized", $hash, $format);

        // Cache Check
        if (!$force && Storage::disk($this->disk)->exists($relPath)) {
            return $this->cachedPathFromHash($hash, $format);
        }

        $this->ensureCacheDir($hash, $format);
        $input = $this->readSource($src);
        $pdfTempFile = null;

        // PDF Handling (Imagick)
        if ($srcExt === "pdf") {
            if (!class_exists(Imagick::class)) {
                throw new \RuntimeException("Imagick needed for PDF.");
            }
            $imagick = new Imagick();
            $pdfTempFile = tempnam(sys_get_temp_dir(), "pdf_qres_");

            try {
                $imagick->setResolution(72, 72);
                $imagick->setBackgroundColor("white");
                if (@is_file($input)) {
                    $imagick->readImage($input . "[0]");
                } else {
                    $imagick->readImageBlob($input);
                    $imagick->setIteratorIndex(0);
                }
                $imagick = $imagick->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $imagick->setImageFormat("jpeg");
                $imagick->setImageCompressionQuality(90);
                $imagick->writeImage($pdfTempFile);

                $input = $pdfTempFile;
                $imagick->clear();
                $imagick->destroy();
            } catch (\Exception $e) {
                if (file_exists($pdfTempFile)) {
                    @unlink($pdfTempFile);
                }
                throw $e;
            }
        }

        $mode = $opts["mode"] ?? "auto";
        $q = (int) ($opts['q'] ?? 80);

        // Prefer Glide for normal image sources on Storage disks.
        // Fallback to Intervention for:
        //  - remote URLs
        //  - absolute paths outside of Storage
        //  - PDFs (already converted to a temp JPEG)
        $isUrl = str_starts_with($src, "http://") || str_starts_with($src, "https://");
        $isAbsolutePath = str_starts_with($src, "/") || preg_match('~^[A-Za-z]:\\\\~', $src) === 1;

        $canUseGlide = !$isUrl
            && !$isAbsolutePath
            && $srcExt !== "pdf";

        // Glide's built-in orientation rotation ("or") only supports auto/0/90/180/270.
        // If callers pass an arbitrary "rot" degree value, we need to fall back to
        // Intervention so the request actually rotates.
        $rot = $opts["rot"] ?? null;
        if ($canUseGlide && $rot !== null) {
            $rotVal = is_string($rot) ? strtolower(trim($rot)) : $rot;
            $allowed = ["auto", 0, 90, 180, 270, "0", "90", "180", "270"];
            if (!in_array($rotVal, $allowed, true)) {
                $canUseGlide = false;
            }
        }

        if ($canUseGlide) {
            $drv = strtolower((string) config("mercator.mresize::config.driver", "gd"));

            // Pass through *all* Glide parameters supplied via $opts (except
            // internal mresize keys), so callers can use the full Glide API.
            //
            // Internal keys (not Glide params): disk/mode/format/quality/force
            // plus any internal bookkeeping keys.
            $params = $opts;
            unset(
                $params["disk"],
                $params["mode"],
                $params["format"],
                $params["force"],
                $params["signed"],
                $params["expires"],
                $params["signature"]
            );

            // Allow callers to pass "rot" like in other image APIs.
            // Glide's built-in rotation/orientation parameter is "or" and only supports:
            // auto/0/90/180/270.
            if (array_key_exists('rot', $params) && !array_key_exists('or', $params)) {
                $rotVal = $params['rot'];
                $rotNorm = is_string($rotVal) ? strtolower(trim($rotVal)) : $rotVal;
                $allowed = ['auto', 0, 90, 180, 270, '0', '90', '180', '270'];
                if (in_array($rotNorm, $allowed, true)) {
                    $params['or'] = $rotNorm;
                }
            }
            unset($params['rot']);

            // Dimensions: only set if caller didn't explicitly provide them.
            if ($W && !array_key_exists("w", $params)) $params["w"] = $W;
            if ($H && !array_key_exists("h", $params)) $params["h"] = $H;

            // Fit/crop defaults from mresize mode, unless caller overrides.
            if (!array_key_exists("fit", $params)) {
                if ($mode === "crop" && $W && $H) {
                    // Glide: cover (= crop) + crop position.
                    $params["fit"] = "cover";
                    if (!array_key_exists("crop", $params)) {
                        $params["crop"] = "center";
                    }
                } else {
                    // Like scaleDown: don't upscale.
                    $params["fit"] = "max";
                }
            }

            // Output format/quality: map mresize keys to Glide keys if not set.
            if (!array_key_exists("fm", $params)) {
                $params["fm"] = $format;
            }
            if (!array_key_exists("q", $params)) {
                $params["q"] = max(1, min(100, $q));
            }

            // Use same disk for source and cache, but keep Glide cache separate.
            $storage = Storage::disk($this->disk);

            $server = ServerFactory::create([
                'source' => $storage->getDriver(),
                'cache'  => $storage->getDriver(),
                'source_path_prefix' => '',
                'cache_path_prefix'  => 'resized_glide_tmp',
                'driver' => $drv === 'imagick' ? 'imagick' : 'gd',
            ]);

            // makeImage returns the cache path of the generated image.
            $glideCacheRel = $server->makeImage($src, $params);

            // Move into our stable, hash-based location expected by /mresize/{hash}.
            // For local disks this is a rename() — zero memory copy, O(1).
            // For cloud disks Flysystem does a server-side copy+delete, so no large
            // blob is loaded into PHP memory.
            try {
                $storage->move($glideCacheRel, $relPath);
            } catch (\Throwable $e) {
                // Fallback: read+write+delete if move fails (e.g. cross-driver quirks).
                $content = $storage->get($glideCacheRel);
                $storage->put($relPath, $content);
                try { $storage->delete($glideCacheRel); } catch (\Throwable $e2) {}
            }
            // Prune empty Glide tmp directories left behind after the move.
            $this->pruneEmptyGlideTmpDirs($glideCacheRel);

        } else {
            // Intervention fallback
            $img = $this->manager->decode($input);

            // Arbitrary rotation in degrees.
            // Note: This is *not* a Glide feature; Glide's built-in rotation is
            // limited to auto/0/90/180/270 via "or".
            if (array_key_exists('rot', $opts) && is_numeric($opts['rot'])) {
                try {
                    $img = $img->rotate((float) $opts['rot']);
                } catch (\Throwable $e) {
                    // ignore rotate failures and continue
                }
            }


            if ($mode === "crop" && $W && $H) {
                $img = $img->cover($W, $H, "center");
            } else {
                $img = $img->scaleDown($W, $H);
            }

            $tempFile = tempnam(sys_get_temp_dir(), "qres_out_");
            try {
                switch ($format) {
                    case "avif":
                        $img->encodeUsingFormat(\Intervention\Image\Format::AVIF, quality: (int) $q)->save($tempFile);
                        break;
                    case "webp":
                        $img->encodeUsingFormat(\Intervention\Image\Format::WEBP, quality: (int) $q)->save($tempFile);
                        break;
                    case "png":
                        $img->encodeUsingFormat(\Intervention\Image\Format::PNG)->save($tempFile);
                        break;
                    case "jpg":
                    default:
                        $img->encodeUsingFormat(\Intervention\Image\Format::JPEG, quality: (int) $q)->save($tempFile);
                        break;
                }
                // Move file to target disk
                Storage::disk($this->disk)->putFileAs(dirname($relPath), new HttpFile($tempFile), basename($relPath));
            } finally {
                if (file_exists($tempFile)) {
                    @unlink($tempFile);
                }
                if ($pdfTempFile && file_exists($pdfTempFile)) {
                    @unlink($pdfTempFile);
                }
            }
        }

        // Write Metadata (JSON)
        $metaRel = $this->nestedPath("resized", $hash, "json");
        // Disk is stored in opts only.
        $opts["disk"] = $this->disk;
        $opts = self::hashableOptions($opts);
        Storage::disk($this->disk)->put(
            $metaRel,
            json_encode(
                [
                    "src" => $src,
                    "w" => $W,
                    "h" => $H,
                    "opts" => $opts,
                    "mtime" => $mtime,
                    "size" => $size,
                ],
                JSON_UNESCAPED_SLASHES
            )
        );

        return $this->cachedPathFromHash($hash, $format);
    }

    /**
     * Ensure that the JSON metadata for a requested resize exists.
     * Returns the computed hash.
     */
    public function ensureMeta(string $src, ?int $w, ?int $h, array $opts): string
    {
        $W = $w && $w > 0 ? $w : null;
        $H = $h && $h > 0 ? $h : null;

        // Source stats (used for cache hash)
        ["mtime" => $mtime, "size" => $size] = $this->getSourceStats($src);

        // Resolve special format before hashing
        $requestedFormat = strtolower((string) ($opts["format"] ?? "best"));
        if ($requestedFormat === "best_existing") {
            $opts["format"] = $this->resolveBestExistingFormat($src, $W, $H, $opts, $mtime, $size);
        }

        $opts = $this->normalizeAndFillOptions($opts);

        $hash = $this->hash($src, $W, $H, $opts, $mtime, $size);

        $metaRel = $this->nestedPath("resized", $hash, "json");
        if (!Storage::disk($this->disk)->exists($metaRel)) {
            $this->ensureCacheDir($hash, $opts["format"]);
            Storage::disk($this->disk)->put(
                $metaRel,
                json_encode(
                    [
                        "src" => $src,
                        "w" => $W,
                        "h" => $H,
                        "opts" => self::hashableOptions($opts),
                        "mtime" => $mtime,
                        "size" => $size,
                    ],
                    JSON_UNESCAPED_SLASHES
                )
            );
        }

        return $hash;
    }

    /**
     * Batch-register resize metadata for all images in a directory (or for a single file's directory).
     *
     * Disk selection is driven by $opts['disk'] (or plugin config default).
     *
     * Backward compatibility:
     *   Older calls passed $disk as a 6th argument. If present and $opts['disk'] is not set,
     *   the value is treated as the disk.
     */
    public function qresizePath(
        string $path,
        ?int $w,
        ?int $h,
        array $opts = [],
        bool $recursive = false,
        ...$rest
    ): int {
        if (
            (!isset($opts["disk"]) || $opts["disk"] === null || $opts["disk"] === "") &&
            isset($rest[0]) &&
            $rest[0] !== null &&
            $rest[0] !== ""
        ) {
            $opts["disk"] = (string) $rest[0];
        }

        $disk = (string) ($opts["disk"] ?? $this->disk);
        $this->setDisk($disk);
        $storage = Storage::disk($disk);
        $targetPath = $path;

        if ($storage->exists($path) && !$storage->isDirectory($path)) {
            $targetPath = dirname($path);
            if ($targetPath === "." || empty($targetPath)) {
                $targetPath = "";
            }
        }

        if (!$storage->isDirectory($targetPath) && !empty($targetPath)) {
            return 0;
        }

        $scanPath = empty($targetPath) ? "" : $targetPath;
        $files = $recursive ? $storage->allFiles($scanPath) : $storage->files($scanPath);
        $allowed = ["jpg", "jpeg", "png", "gif", "webp", "pdf", "avif"];

        $count = 0;
        foreach ($files as $file) {
            if (str_contains($file, "resized/")) {
                continue;
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed)) {
                continue;
            }

            $this->ensureMeta($file, $w, $h, $opts);
            $count++;
        }
        return $count;
    }

    public function batchResizeDirectory(
        string $path,
        array $dims,
        array $formats,
        array $baseOpts,
        bool $recursive,
        ?OutputStyle $output = null
    ) {
        $storage = Storage::disk($this->disk);
        if ($output) {
            $output->write("Scanning files on disk [{$this->disk}]... ");
        }

        $files = $recursive ? $storage->allFiles($path) : $storage->files($path);
        $allowed = ["jpg", "jpeg", "png", "gif", "webp", "pdf", "avif"];

        $targetFiles = array_filter($files, function ($f) use ($allowed) {
            if (str_contains($f, "resized/")) {
                return false;
            }
            return in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), $allowed);
        });

        $total = count($targetFiles);
        if ($output) {
            $output->writeln("Found $total images.");
            $bar = $output->createProgressBar($total);
            $bar->start();
        }

        $count = 0;
        foreach ($targetFiles as $file) {
            // if ($output) $output->writeln(" Processing: " . $file);
            foreach ($dims as $dim) {
                foreach ($formats as $fmt) {
                    $opts = $baseOpts;
                    $opts["format"] = trim($fmt);
                    try {
                        $this->resizeNow($file, $dim["w"], $dim["h"], $opts);
                        $count++;
                    } catch (\Exception $e) {
                        if ($output) {
                            $output->writeln(" Error: " . $e->getMessage());
                        }
                    }
                }
            }
            if ($output) {
                $bar->advance();
            }
            if ($count % 50 === 0) {
                gc_collect_cycles();
            }
        }
        if ($output) {
            $bar->finish();
            $output->newLine();
        }
        return $count;
    }

    public function prune(bool $dryRun, ?OutputStyle $output = null)
    {
        $storage = Storage::disk($this->disk);
        $allFiles = $storage->allFiles("resized");

        $deleted = 0;
        foreach ($allFiles as $file) {
            if (!str_ends_with($file, ".json")) {
                continue;
            }

            try {
                $meta = json_decode($storage->get($file), true);
                if (!$meta || !isset($meta["src"])) {
                    continue;
                }

                $src = $meta["src"];
                $srcExists = true;
                if (!str_starts_with($src, "http")) {
                    $srcExists = $storage->exists($src);
                }

                if (!$srcExists) {
                    $format = $meta["opts"]["format"] ?? "jpg";
                    $hash = pathinfo($file, PATHINFO_FILENAME);
                    $imagePath = $this->nestedPath("resized", $hash, $format);

                    if ($output) {
                        $output->writeln(($dryRun ? "[DRY] " : "") . "Pruning orphan: $src ($file)");
                    }

                    if (!$dryRun) {
                        $storage->delete($file);
                        $storage->delete($imagePath);
                    }
                    $deleted++;
                }
            } catch (\Exception $e) {
            }
        }
        return $deleted;
    }

    public function clearCache(array $filters, bool $dryRun, ?OutputStyle $output = null)
    {
        $storage = Storage::disk($this->disk);
        $allFiles = $storage->allFiles("resized");

        $deleted = 0;
        foreach ($allFiles as $file) {
            if (!str_ends_with($file, ".json")) {
                continue;
            }

            $content = $storage->get($file);
            $meta = json_decode($content, true);
            if (!$meta) {
                continue;
            }

            $matches = true;
            if (isset($filters["w"]) && ($meta["w"] ?? null) != $filters["w"]) {
                $matches = false;
            }
            if (isset($filters["h"]) && ($meta["h"] ?? null) != $filters["h"]) {
                $matches = false;
            }
            if (isset($filters["path"]) && !str_contains($meta["src"] ?? "", $filters["path"])) {
                $matches = false;
            }

            if ($matches) {
                $format = $meta["opts"]["format"] ?? "jpg";
                $hash = pathinfo($file, PATHINFO_FILENAME);
                $imagePath = $this->nestedPath("resized", $hash, $format);

                if ($output) {
                    $output->writeln(($dryRun ? "[DRY] " : "") . "Deleting: " . ($meta["src"] ?? "unknown"));
                }

                if (!$dryRun) {
                    $storage->delete($file);
                    $storage->delete($imagePath);
                }
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * Build the /mresize/<hash>
     * URL for a resize WITHOUT rendering the image.
     *
     * By default this writes the JSON metadata (ensureMeta) so the controller
     * can render later. If you pass ['meta' => false] it will not write JSON.
     * If you pass ['render' => true] it will render immediately.
     */
    public function url(string $src, ?int $w, ?int $h, array $opts = []): string
    {
        // Support legacy usage where caller passes full/leading slash paths
        $src = ltrim(rawurldecode($src), "/");

        // Optional controls
        $render = (bool) ($opts["render"] ?? false);
        $meta = array_key_exists("meta", $opts) ? (bool) $opts["meta"] : true;
        unset($opts["render"], $opts["meta"]);

        // Compute source stats early (needed for best_existing resolution + stable hash)
        ["mtime" => $mtime, "size" => $size] = $this->getSourceStats($src);

        // Resolve special format before hashing
        $W = $w && $w > 0 ? $w : null;
        $H = $h && $h > 0 ? $h : null;
        $requestedFormat = strtolower((string) ($opts["format"] ?? "best"));
        if ($requestedFormat === "best_existing") {
            $opts["format"] = $this->resolveBestExistingFormat($src, $W, $H, $opts, $mtime, $size);
        }

        // Normalize options + sync disk
        $opts = $this->normalizeAndFillOptions($opts);

        $hash = $this->hash($src, $w ?? 0, $h ?? 0, $opts, $mtime, $size);

        // Optionally ensure metadata JSON exists (recommended)
        if ($meta) {
            $this->ensureMeta($src, $w, $h, $opts);
        }

        // Optional immediate render (NOT recommended for Twig / API responses)
        if ($render) {
            $this->resizeNow($src, $w, $h, $opts);
        }

        return $this->cachedUrl($hash);
    }
}
