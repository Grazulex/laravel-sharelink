<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Http\Controllers;

use Closure;
use Grazulex\ShareLink\Events\ShareLinkAccessed;
use Grazulex\ShareLink\Http\Resources\ShareLinkResource;
use Grazulex\ShareLink\Models\ShareLink;
use Grazulex\ShareLink\Notifications\ShareLinkAccessed as ShareLinkAccessedNotification;
use Grazulex\ShareLink\Services\ShareLinkRevoker;
use Grazulex\ShareLink\Support\ShareLinkNotifier;
use Grazulex\ShareLink\Support\ZipStream;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Response as ResponseFacade;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Throwable;

use function function_exists;

class ShareLinkController
{
    public function show(Request $request, string $token)
    {
        /** @var ShareLink $model */
        $model = $request->attributes->get('sharelink');

        // Optional password gate with throttling
        if ($model->password) {
            $pwd = $request->input('password');
            $limitEnabled = (bool) config('sharelink.limits.password.enabled', true);
            $key = 'sharelink:pwd:'.$model->token.':'.($request->ip() ?? 'unknown');
            if ($limitEnabled && RateLimiter::tooManyAttempts($key, (int) config('sharelink.limits.password.max', 5))) {
                $retry = RateLimiter::availableIn($key);

                return ResponseFacade::json([
                    'status' => 429,
                    'code' => 'password.throttled',
                    'title' => 'Too many password attempts',
                    'detail' => 'Try again in '.$retry.' seconds.',
                ], 429);
            }

            if (! is_string($pwd) || $pwd === '' || ! Hash::check($pwd, $model->password)) {
                if ($limitEnabled) {
                    RateLimiter::hit($key, (int) config('sharelink.limits.password.decay', 600));
                }

                return ResponseFacade::json([
                    'status' => 401,
                    'code' => 'password.invalid',
                    'title' => 'Password required or invalid',
                    'detail' => 'Provide a valid password to access this resource.',
                ], 401);
            }

            if ($limitEnabled) {
                RateLimiter::clear($key);
            }
        }

        // Download limit (separate from max_clicks): only applies to file deliveries
        if ($model->hasReachedDownloadLimit() && $this->isFileResource($model->resource)) {
            return $this->downloadLimitResponse();
        }

        // Burn-after-reading: the link may be used once, then it is revoked
        $burnEnabled = (bool) config('sharelink.burn.enabled', true);
        $isBurn = false;
        if ($burnEnabled) {
            $flagKey = (string) config('sharelink.burn.flag_key', 'burn_after_reading');
            $auto = (bool) config('sharelink.burn.auto_max_clicks', false);
            $isFlagged = (bool) ($model->metadata[$flagKey] ?? false);
            $isAuto = $auto && (int) ($model->max_clicks ?? 0) === 1;
            $isBurn = $isFlagged || $isAuto;
        }

        // Record the access atomically: concurrent requests cannot share the last remaining click
        $clickLimit = (int) ($model->max_clicks ?? 0) > 0 ? (int) $model->max_clicks : null;
        if ($isBurn) {
            $clickLimit = 1;
        }
        if (! $model->consumeClick($clickLimit)) {
            return $this->clickRefusedResponse($model);
        }
        $model->markAccessed($request->ip());

        if ($burnEnabled) {
            if ($isBurn && (int) $model->click_count >= 1) {
                $strategy = (string) config('sharelink.burn.strategy', 'revoke');
                if ($strategy === 'delete') {
                    // Hard delete after first access
                    $model->delete();
                } else {
                    // Default: revoke
                    (new ShareLinkRevoker())->revoke($model);
                }
            }
        }

        $res = $model->resource;
        if (is_string($res)) {
            // Local file path
            if (file_exists($res)) {
                event(new ShareLinkAccessed($model));
                // X-Sendfile / X-Accel-Redirect
                $xAccel = (string) (config('sharelink.delivery.x_accel_redirect') ?? '');
                if (config('sharelink.delivery.x_sendfile') === true) {
                    if (! $this->countDownload($request, $model)) {
                        return $this->downloadLimitResponse();
                    }

                    return ResponseFacade::make('', 200, [
                        'X-Sendfile' => $res,
                        'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($res)),
                        'Cache-Control' => 'no-store',
                    ]);
                }
                if ($xAccel !== '') {
                    if (! $this->countDownload($request, $model)) {
                        return $this->downloadLimitResponse();
                    }

                    // Map real path to internal prefix if needed; here we assume res is already under the internal location
                    return ResponseFacade::make('', 200, [
                        'X-Accel-Redirect' => mb_rtrim($xAccel, '/').'/'.mb_ltrim(basename($res), '/'),
                        'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($res)),
                        'Cache-Control' => 'no-store',
                    ]);
                }
                $mime = function_exists('mime_content_type') ? (mime_content_type($res) ?: 'application/octet-stream') : 'application/octet-stream';
                $size = @filesize($res) ?: null;

                // Handle HTTP Range for partial content when size known
                $rangeHeader = $request->headers->get('Range');
                if ($size !== null && is_string($rangeHeader) && str_starts_with($rangeHeader, 'bytes=')) {
                    if (preg_match('/bytes=(\d+)-(\d+)?/', $rangeHeader, $m) === 1) {
                        $start = (int) $m[1];
                        $end = isset($m[2]) ? (int) $m[2] : ($size - 1);
                        if ($start <= $end && $end < $size) {
                            $length = ($end - $start) + 1;

                            // Without a download limit, only the first chunk of a ranged transfer counts
                            // as a download. With a limit, every ranged request counts: otherwise the whole
                            // file could be fetched again and again with ranges that do not start at byte 0.
                            if (($start === 0 || $model->maxDownloads() !== null) && ! $this->countDownload($request, $model)) {
                                return $this->downloadLimitResponse();
                            }

                            return ResponseFacade::stream(function () use ($res, $start, $length): void {
                                $fh = @fopen($res, 'rb');
                                if ($fh === false) {
                                    return;
                                }
                                @fseek($fh, $start);
                                $remaining = $length;
                                while ($remaining > 0 && ! feof($fh)) {
                                    $chunk = fread($fh, min(8192, $remaining));
                                    if ($chunk === false) {
                                        break;
                                    }
                                    echo $chunk;
                                    $remaining -= mb_strlen($chunk, '8bit'); // byte length, not characters
                                }
                                @fclose($fh);
                            }, 206, [
                                'Content-Type' => $mime,
                                'Content-Length' => (string) $length,
                                'Content-Range' => 'bytes '.$start.'-'.$end.'/'.$size,
                                'Accept-Ranges' => 'bytes',
                                'Cache-Control' => 'no-store',
                                'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($res)),
                            ]);
                        }
                    }

                    // Invalid range -> 416
                    return ResponseFacade::make('', 416, [
                        'Content-Range' => 'bytes */'.$size,
                        'Accept-Ranges' => 'bytes',
                        'Cache-Control' => 'no-store',
                    ]);
                }

                // Full download (no Range)
                $headers = [
                    'Content-Type' => $mime,
                    'Cache-Control' => 'no-store',
                ];
                if ($size !== null) {
                    $headers['Content-Length'] = (string) $size;
                }

                if (! $this->countDownload($request, $model)) {
                    return $this->downloadLimitResponse();
                }

                $response = response()->download($res, basename($res), $headers);
                // Ensure disposition as attachment preserves filename
                $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($res));

                return $response;
            }

            // Storage disk reference: disk:path/to/file
            if (str_contains($res, ':')) {
                [$disk, $path] = explode(':', $res, 2);
                $fs = Storage::disk($disk);
                if ($fs->exists($path)) {
                    if (! $this->countDownload($request, $model)) {
                        return $this->downloadLimitResponse();
                    }

                    event(new ShareLinkAccessed($model));
                    $mime = 'application/octet-stream';
                    $filename = basename($path);
                    $stream = $fs->readStream($path);

                    $headers = [
                        'Content-Type' => $mime,
                        'Cache-Control' => 'no-store',
                    ];
                    try {
                        $size = $fs->size($path);
                        $headers['Content-Length'] = (string) $size;
                    } catch (Throwable) {
                        // ignore if driver does not support size
                    }

                    return ResponseFacade::streamDownload(function () use ($stream): void {
                        if (is_resource($stream)) {
                            stream_copy_to_stream($stream, fopen('php://output', 'wb'));
                            fclose($stream);
                        }
                    }, $filename, $headers);
                }
            }
        }

        // Several files: stream a ZIP archive generated on the fly
        if (is_array($res) && ($res['type'] ?? null) === 'files') {
            $entries = $this->resolveArchiveEntries($res);
            if ($entries !== []) {
                event(new ShareLinkAccessed($model));

                return $this->archiveResponse($request, $model, $entries, $this->archiveName($res));
            }
        }

        // Route target resource: redirect to a named route with params
        if (is_array($res)) {
            $type = (string) ($res['type'] ?? '');
            if ($type === 'route') {
                $name = (string) ($res['name'] ?? $res['route'] ?? '');
                $params = (array) ($res['params'] ?? $res['parameters'] ?? []);
                if ($name !== '') {
                    event(new ShareLinkAccessed($model));

                    return redirect()->route($name, $params);
                }
            }
            if ($type === 'model') {
                $cls = (string) ($res['class'] ?? '');
                $id = $res['id'] ?? null;
                // Defer to app-defined preview route, passing class and id
                if ($cls !== '' && $id !== null && config('app.debug')) {
                    // Fallback simple JSON when no preview route defined
                    event(new ShareLinkAccessed($model));

                    return ResponseFacade::json([
                        'status' => 200,
                        'code' => 'sharelink.model_preview',
                        'title' => 'Model preview',
                        'detail' => 'App should define a route to present this model.',
                        'model' => ['class' => $cls, 'id' => $id],
                    ], 200);
                }
            }
        }

        event(new ShareLinkAccessed($model));

        // Content negotiation: if client Accepts JSON, use Resource
        if ($request->wantsJson()) {
            return (new ShareLinkResource($model))->response()->setStatusCode(200);
        }

        return ResponseFacade::json((new ShareLinkResource($model))->toArray($request));
    }

    /**
     * Record an actual download. HEAD requests only expose headers and are not counted.
     * Returns false when the download limit was consumed in the meantime (concurrent requests).
     */
    private function countDownload(Request $request, ShareLink $model): bool
    {
        if ($request->isMethod('HEAD')) {
            return true;
        }

        if (! $model->consumeDownload()) {
            return false;
        }

        $max = $model->maxDownloads();
        if ($max !== null && $model->downloadCount() === $max) {
            $notifier = app(ShareLinkNotifier::class);
            if ($notifier->isEnabled('limit_reached')) {
                $notifier->notify($model, new ShareLinkAccessedNotification($model, ShareLinkAccessedNotification::REASON_DOWNLOAD_LIMIT));
            }
        }

        return true;
    }

    private function downloadLimitResponse(): Response
    {
        return ResponseFacade::json([
            'status' => 429,
            'code' => 'sharelink.download_limit_reached',
            'title' => 'Download limit reached',
            'detail' => 'This link has reached its maximum number of downloads.',
        ], 429);
    }

    /**
     * Response for an access refused by consumeClick(): the link was revoked or
     * deleted (e.g. burnt by a concurrent request) or its click limit was consumed.
     */
    private function clickRefusedResponse(ShareLink $model): Response
    {
        $current = ShareLink::query()->whereKey($model->getKey())->first();
        if ($current === null || $current->isRevoked()) {
            return ResponseFacade::json([
                'status' => 410,
                'code' => 'sharelink.invalid',
                'title' => 'Share link is no longer valid',
                'detail' => 'The link is expired or revoked.',
            ], 410);
        }

        return ResponseFacade::json([
            'status' => 429,
            'code' => 'sharelink.limit_reached',
            'title' => 'Usage limit reached',
            'detail' => 'This link has reached its maximum number of clicks.',
        ], 429);
    }

    /**
     * Stream the archive (HEAD requests only get the headers).
     *
     * @param  list<array{name: string, size: int|null, modified: int|null, open: Closure(): mixed}>  $entries
     */
    private function archiveResponse(Request $request, ShareLink $model, array $entries, string $filename): Response
    {
        $headers = [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ];

        if ($request->isMethod('HEAD')) {
            return ResponseFacade::make('', 200, $headers + [
                'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename, $this->asciiFallback($filename)),
            ]);
        }

        if (! $this->countDownload($request, $model)) {
            return $this->downloadLimitResponse();
        }

        return ResponseFacade::streamDownload(function () use ($entries): void {
            $zip = new ZipStream();
            foreach ($entries as $entry) {
                $stream = ($entry['open'])();
                if (! is_resource($stream)) {
                    continue;
                }

                try {
                    $zip->addStream($entry['name'], $stream, $entry['size'], $entry['modified']);
                } finally {
                    fclose($stream);
                }
            }
            $zip->finish();
        }, $filename, $headers);
    }

    /**
     * Resolve the deliverable files of a files resource; missing files are skipped.
     *
     * @param  array<array-key, mixed>  $res
     * @return list<array{name: string, size: int|null, modified: int|null, open: Closure(): mixed}>
     */
    private function resolveArchiveEntries(array $res): array
    {
        $files = $res['files'] ?? null;
        if (! is_array($files)) {
            return [];
        }

        $entries = [];
        foreach ($files as $entryName => $file) {
            if (! is_string($file) || $file === '') {
                continue;
            }

            $entry = $this->resolveArchiveEntry($file);
            if ($entry === null) {
                continue;
            }

            if (is_string($entryName) && mb_trim($entryName) !== '') {
                $entry['name'] = $entryName;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @return array{name: string, size: int|null, modified: int|null, open: Closure(): mixed}|null
     */
    private function resolveArchiveEntry(string $file): ?array
    {
        if (is_file($file) && is_readable($file)) {
            $size = @filesize($file);
            $modified = @filemtime($file);

            return [
                'name' => basename($file),
                'size' => $size === false ? null : $size,
                'modified' => $modified === false ? null : $modified,
                'open' => static fn (): mixed => @fopen($file, 'rb'),
            ];
        }

        if (! str_contains($file, ':')) {
            return null;
        }

        [$disk, $path] = explode(':', $file, 2);
        try {
            $fs = Storage::disk($disk);
            $exists = $fs->exists($path);
        } catch (Throwable) {
            return null;
        }
        if (! $exists) {
            return null;
        }

        $size = null;
        $modified = null;
        try {
            $size = $fs->size($path);
        } catch (Throwable) {
            // ignore if driver does not support size
        }
        try {
            $modified = $fs->lastModified($path);
        } catch (Throwable) {
            // ignore if driver does not support timestamps
        }

        return [
            'name' => basename($path),
            'size' => $size,
            'modified' => $modified,
            'open' => static fn (): mixed => $fs->readStream($path),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $res
     */
    private function archiveName(array $res): string
    {
        $name = $res['name'] ?? null;
        if (! is_string($name) || mb_trim($name) === '') {
            return ZipStream::DEFAULT_ARCHIVE_NAME;
        }

        $name = basename(str_replace('\\', '/', mb_trim($name)));
        if (in_array($name, ['', '.', '..'], true)) {
            return ZipStream::DEFAULT_ARCHIVE_NAME;
        }

        return str_ends_with(mb_strtolower($name), '.zip') ? $name : $name.'.zip';
    }

    /**
     * ASCII-only fallback for the Content-Disposition filename.
     */
    private function asciiFallback(string $filename): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $filename);

        return $ascii === '' ? ZipStream::DEFAULT_ARCHIVE_NAME : $ascii;
    }

    /**
     * Whether the resource resolves to a deliverable file (local path or disk:path,
     * or a files resource with at least one available file).
     */
    private function isFileResource(mixed $res): bool
    {
        if (is_array($res) && ($res['type'] ?? null) === 'files') {
            return $this->resolveArchiveEntries($res) !== [];
        }

        if (! is_string($res)) {
            return false;
        }

        if (file_exists($res)) {
            return true;
        }

        if (! str_contains($res, ':')) {
            return false;
        }

        [$disk, $path] = explode(':', $res, 2);
        try {
            return Storage::disk($disk)->exists($path);
        } catch (Throwable) {
            return false;
        }
    }
}
