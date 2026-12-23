<?php

namespace Stevebauman\Location\Drivers;

use Closure;
use GeoIp2\Database\Reader;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use MaxMind\Db\Reader\InvalidDatabaseException;
use RuntimeException;

class LocalMaxMindDatabase
{
    /**
     * Constructor.
     */
    public function __construct(
        protected string $path,
        protected ?Filesystem $disk,
        protected string $storagePath,
        protected int $ttl,
    ) {}

    /**
     * Get the directory containing the local database.
     */
    public function directory(): string
    {
        return dirname($this->path);
    }

    /**
     * Get the local path to the MaxMind database.
     */
    public function path(): string
    {
        if ($this->disk && $this->expired()) {
            rescue(fn () => $this->refresh(), null, false);
        }

        return $this->path;
    }

    /**
     * Get MaxMind's release timestamp for the installed or published database.
     */
    public function lastModified(): ?int
    {
        // Building a local disk would create the directory with private permissions before installation.
        if (! $this->disk && ! is_file($this->path)) {
            return null;
        }

        [$disk, $path] = $this->destination();

        if (! $disk->exists($path) || ! $disk->exists($path.'.last-modified')) {
            return null;
        }

        $timestamp = $disk->get($path.'.last-modified');

        return ctype_digit((string) $timestamp) ? (int) $timestamp : null;
    }

    /**
     * Get the disk and path that the updater publishes to.
     *
     * @return array{Filesystem, string}
     */
    protected function destination(): array
    {
        if ($this->disk) {
            return [$this->disk, $this->storagePath];
        }

        return [Storage::build(['driver' => 'local', 'root' => $this->directory()]), basename($this->path)];
    }

    /**
     * Ensure the local database is valid and in sync regardless of the lookup TTL.
     */
    public function sync(): void
    {
        if ($this->disk) {
            $this->refresh(force: true);
        }
    }

    /**
     * Keep a usable local database or restore it from the given file.
     */
    public function useFallback(string $path): void
    {
        $this->withLock(function () use ($path) {
            if ($this->hasValidLocalDatabase()) {
                return;
            }

            throw_unless(
                is_file($path) && is_readable($path),
                new RuntimeException('The fallback MaxMind database is missing or unreadable.')
            );

            // The fallback must not inherit the shared version of the file it replaces.
            if (is_file($this->versionPath())) {
                unlink($this->versionPath());
            }

            $this->store(fopen($path, 'rb'));

            touch($this->path.'.checked', now()->timestamp);
        });
    }

    /**
     * Install and publish a MaxMind database.
     */
    public function install(string $source, ?int $lastModified = null): void
    {
        $this->withLock(function () use ($source, $lastModified) {
            $this->store(fopen($source, 'rb'));

            if ($this->disk) {
                $this->publish();
            }

            [$disk, $path] = $this->destination();

            // A download without a release date must also clear any previous date.
            throw_unless(
                $disk->put($path.'.last-modified', (string) $lastModified),
                new RuntimeException('Failed to save the MaxMind database release timestamp.')
            );
        });
    }

    /**
     * Publish the installed database to shared storage.
     */
    protected function publish(): void
    {
        $stream = fopen($this->path, 'rb');

        try {
            throw_unless(
                $this->disk->put($this->storagePath, $stream),
                new RuntimeException('Failed to publish MaxMind database.')
            );
        } finally {
            fclose($stream);
        }

        $this->writeVersion($this->disk->lastModified($this->storagePath));
        touch($this->path.'.checked', now()->timestamp);
    }

    /**
     * Refresh the local database from shared storage.
     */
    protected function refresh(bool $force = false): void
    {
        $this->withLock(function () use ($force) {
            if (! $force && ! $this->expired()) {
                return;
            }

            try {
                $version = $this->disk->lastModified($this->storagePath);

                throw_if($version === false, new RuntimeException('Failed to read shared MaxMind database timestamp.'));

                if ($this->shouldDownload($version) || ($force && ! $this->hasValidLocalDatabase())) {
                    $this->store($this->disk->readStream($this->storagePath));
                }

                $this->writeVersion($version);
            } finally {
                if (is_file($this->path)) {
                    touch($this->path.'.checked', now()->timestamp);
                }
            }
        }, wait: $force || ! is_file($this->path));
    }

    /**
     * Coordinate database writes across local workers.
     */
    protected function withLock(Closure $callback, bool $wait = true): void
    {
        $lock = new LockableFile($this->path.'.lock', 'c');

        try {
            $lock->getExclusiveLock($wait);

            $callback();
        } finally {
            $lock->close();
        }
    }

    /**
     * Store the MaxMind database locally.
     *
     * @param  resource  $contents
     */
    protected function store(mixed $contents): void
    {
        throw_unless(is_resource($contents), new RuntimeException('Failed to read MaxMind database.'));

        $temporary = null;

        try {
            clearstatcache(true, $this->path);

            $path = realpath($this->path) ?: $this->path;
            $temporary = tempnam(dirname($path), 'maxmind-');

            throw_if($temporary === false, new RuntimeException('Failed to create temporary MaxMind database.'));
            throw_if(file_put_contents($temporary, $contents) === false, new RuntimeException('Failed to write MaxMind database.'));

            (new Reader($temporary))->close();

            chmod($temporary, 0666 & ~umask());

            throw_unless(rename($temporary, $path), new RuntimeException('Failed to replace MaxMind database.'));
        } finally {
            fclose($contents);

            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * Determine if the local database cache has expired.
     */
    protected function expired(): bool
    {
        clearstatcache(true, $this->path);
        clearstatcache(true, $checked = $this->path.'.checked');

        return ! is_file($this->path)
            || ! is_file($checked)
            || filemtime($checked) + $this->ttl <= now()->timestamp;
    }

    /**
     * Determine if the shared database should be downloaded.
     */
    protected function shouldDownload(int $version): bool
    {
        return ! is_file($this->path)
            || ! is_file($this->versionPath())
            || (int) file_get_contents($this->versionPath()) !== $version;
    }

    /**
     * Determine if the MaxMind reader can open the cached database.
     */
    protected function hasValidLocalDatabase(): bool
    {
        try {
            (new Reader($this->path))->close();

            return true;
        } catch (InvalidArgumentException|InvalidDatabaseException) {
            return false;
        }
    }

    /**
     * Write the shared database version to the local cache.
     */
    protected function writeVersion(int $version): void
    {
        File::put($this->versionPath(), (string) $version);
    }

    /**
     * Get the local database version path.
     */
    protected function versionPath(): string
    {
        return $this->path.'.version';
    }
}
