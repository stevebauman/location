<?php

namespace Stevebauman\Location\Commands;

use Illuminate\Console\Command;
use MaxMind\Db\Reader\InvalidDatabaseException;
use RuntimeException;
use Stevebauman\Location\Drivers\LocalMaxMindDatabase;

class Cache extends Command
{
    /**
     * The signature of the console command.
     *
     * @var string
     */
    protected $signature = 'location:cache {--fallback= : Path to a local MaxMind database to use if the sync fails}';

    /**
     * The description of the console command.
     *
     * @var string
     */
    protected $description = 'Cache the MaxMind database locally from shared storage.';

    /**
     * Execute the console command.
     */
    public function handle(LocalMaxMindDatabase $database): int
    {
        if (! config('location.maxmind.storage.disk')) {
            $this->error('Configure a shared disk in [location.maxmind.storage.disk] before caching the MaxMind database.');

            return static::FAILURE;
        }

        try {
            $database->sync();
        } catch (RuntimeException|InvalidDatabaseException $e) {
            if (! $fallback = $this->option('fallback')) {
                throw $e;
            }

            $database->useFallback($fallback);

            $this->warn('Unable to sync from shared storage. Using a local MaxMind database that may be out of date.');

            return static::SUCCESS;
        }

        $this->info('The local MaxMind database is in sync with shared storage.');

        return static::SUCCESS;
    }
}
