<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Services;

use DateTimeInterface;
use Grazulex\ShareLink\Events\ShareLinkCreated;
use Grazulex\ShareLink\Models\ShareLink as ShareLinkModel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

class ShareLinkManager
{
    /**
     * Create a new share link for a resource.
     *
     * A list of files (local paths or disk:path references) is shared as a
     * single ZIP archive generated on the fly; it is a shorthand for
     * ['type' => 'files', 'files' => [...]].
     *
     * @param  string|array<array-key, mixed>  $resource  File path, list of files, or array (route/model/files definition)
     */
    public function create(string|array $resource): PendingShareLink
    {
        return new PendingShareLink($resource);
    }

    public function resolveUrl(ShareLinkModel $model): string
    {
        return URL::to('/share/'.$model->token);
    }

    public function signedUrl(ShareLinkModel $model, ?int $minutes = null): string
    {
        $params = ['token' => $model->token];
        $ttl = $minutes ?? (int) config('sharelink.signed.ttl', 15);

        return URL::temporarySignedRoute('sharelink.show', now()->addMinutes($ttl), $params);
    }

    /**
     * Extend the expiration by N hours (or set to a specific future time if $hours is null and $until provided).
     */
    public function extend(ShareLinkModel $model, ?int $hours = null, ?DateTimeInterface $until = null): ShareLinkModel
    {
        if ($until instanceof DateTimeInterface) {
            $model->expires_at = \Illuminate\Support\Carbon::instance(\Carbon\Carbon::parse($until->format(DATE_ATOM)));
        } else {
            $add = $hours ?? 1;
            $model->expires_at = ($model->expires_at ?? now())->copy()->addHours($add);
        }
        $model->save();

        return $model;
    }
}

class PendingShareLink
{
    protected array $data;

    private ?int $maxDownloads = null;

    private bool $maxDownloadsSet = false;

    /**
     * @param  string|array<array-key, mixed>  $resource  File path, list of files, or array (route/model/files definition)
     */
    public function __construct(string|array $resource)
    {
        if (is_array($resource)) {
            $resource = $this->normalizeArrayResource($resource);
            $this->validateArrayResource($resource);
        }

        $this->data = [
            'resource' => $resource,
            'click_count' => 0,
        ];
    }

    public function expiresIn(int $hours = 1): self
    {
        $this->data['expires_at'] = now()->addHours($hours);

        return $this;
    }

    public function maxClicks(?int $max = null): self
    {
        $this->data['max_clicks'] = $max;

        return $this;
    }

    /**
     * Limit the number of actual file downloads (counted separately from clicks).
     * Null removes the per-link limit (global config applies); 0 means unlimited.
     */
    public function maxDownloads(?int $max = null): self
    {
        $this->maxDownloads = $max;
        $this->maxDownloadsSet = true;

        return $this;
    }

    public function withPassword(?string $password): self
    {
        $this->data['password'] = ! in_array($password, [null, '', '0'], true) ? Hash::make($password) : null;

        return $this;
    }

    public function metadata(array $meta): self
    {
        $this->data['metadata'] = $meta;

        return $this;
    }

    public function burnAfterReading(bool $on = true): self
    {
        if ($on) {
            $this->data['max_clicks'] = 1;
            $key = (string) config('sharelink.burn.flag_key', 'burn_after_reading');
            $meta = (array) ($this->data['metadata'] ?? []);
            $meta[$key] = true;
            $this->data['metadata'] = $meta;
        }

        return $this;
    }

    public function generate(): ShareLinkModel
    {
        if (! isset($this->data['token']) || $this->data['token'] === '') {
            $this->data['token'] = \Illuminate\Support\Str::random(32);
        }
        if ($this->maxDownloadsSet) {
            if ($this->maxDownloads !== null) {
                $meta = (array) ($this->data['metadata'] ?? []);
                $meta['max_downloads'] = $this->maxDownloads;
                $this->data['metadata'] = $meta;
            } elseif (is_array($this->data['metadata'] ?? null)) {
                unset($this->data['metadata']['max_downloads']);
            }
        }
        $model = ShareLinkModel::create($this->data);
        event(new ShareLinkCreated($model));

        return $model;
    }

    /**
     * Normalize aliased keys of a route resource to their canonical names.
     *
     * Canonical keys are "name" and "params"; "route" and "parameters" are
     * accepted as aliases. When both are given, the canonical key wins.
     * A plain list of files is expanded to a files resource.
     *
     * @param  array<array-key, mixed>  $resource
     * @return array<array-key, mixed>
     */
    private function normalizeArrayResource(array $resource): array
    {
        // Shorthand: a plain list of files is shared as a ZIP archive
        if ($resource !== [] && array_is_list($resource)) {
            $resource = ['type' => 'files', 'files' => $resource];
        }

        if (($resource['type'] ?? null) === 'files') {
            return $this->normalizeFilesResource($resource);
        }

        if (($resource['type'] ?? null) !== 'route') {
            return $resource;
        }

        foreach (['route' => 'name', 'parameters' => 'params'] as $alias => $canonical) {
            if (array_key_exists($alias, $resource)) {
                if (! array_key_exists($canonical, $resource)) {
                    $resource[$canonical] = $resource[$alias];
                }
                unset($resource[$alias]);
            }
        }

        return $resource;
    }

    /**
     * Normalize the archive name of a files resource (basename, ".zip" suffix).
     *
     * @param  array<array-key, mixed>  $resource
     * @return array<array-key, mixed>
     */
    private function normalizeFilesResource(array $resource): array
    {
        if (! array_key_exists('name', $resource) || $resource['name'] === null) {
            unset($resource['name']);

            return $resource;
        }

        if (! is_string($resource['name']) || mb_trim($resource['name']) === '') {
            throw new InvalidArgumentException('Files resource "name" must be a non-empty string.');
        }

        $name = basename(str_replace('\\', '/', mb_trim($resource['name'])));
        if (in_array($name, ['', '.', '..'], true)) {
            throw new InvalidArgumentException('Files resource "name" must be a non-empty string.');
        }
        if (! str_ends_with(mb_strtolower($name), '.zip')) {
            $name .= '.zip';
        }
        $resource['name'] = $name;

        return $resource;
    }

    /**
     * Validate array resource structure.
     *
     * @param  array<array-key, mixed>  $resource
     *
     * @throws InvalidArgumentException
     */
    private function validateArrayResource(array $resource): void
    {
        $type = $resource['type'] ?? null;

        if ($type === null) {
            throw new InvalidArgumentException('Array resource must have a "type" key.');
        }

        if ($type === 'route') {
            if (! isset($resource['name']) || ! is_string($resource['name']) || $resource['name'] === '') {
                throw new InvalidArgumentException('Route resource must have a non-empty "name" key (or its alias "route").');
            }
            if (isset($resource['params']) && ! is_array($resource['params'])) {
                throw new InvalidArgumentException('Route resource "params" (or its alias "parameters") must be an array.');
            }
        } elseif ($type === 'model') {
            if (! isset($resource['class']) || ! is_string($resource['class']) || $resource['class'] === '') {
                throw new InvalidArgumentException('Model resource must have a non-empty "class" key.');
            }
            if (! isset($resource['id'])) {
                throw new InvalidArgumentException('Model resource must have a non-null "id" key.');
            }
        } elseif ($type === 'files') {
            $files = $resource['files'] ?? null;
            if (! is_array($files) || $files === []) {
                throw new InvalidArgumentException('Files resource must have a non-empty "files" array.');
            }
            foreach ($files as $entryName => $file) {
                if (! is_string($file) || mb_trim($file) === '') {
                    throw new InvalidArgumentException('Files resource entries must be non-empty strings (local path or disk:path).');
                }
                if (is_string($entryName) && mb_trim($entryName) === '') {
                    throw new InvalidArgumentException('Files resource entry names must be non-empty strings.');
                }
            }
        } else {
            throw new InvalidArgumentException('Array resource type must be "route", "model" or "files". Got: '.$type);
        }
    }
}
