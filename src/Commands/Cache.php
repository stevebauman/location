<?php

namespace Stevebauman\Location\Commands;

use Illuminate\Console\Command;
use Stevebauman\Location\Drivers\LocalMaxMindDatabase;

class Cache extends Command
{
    /**
     * The signature of the console command.
     *
     * @var string
     */
    protected $signature = 'location:cache';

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

        $database->sync();

        $this->info('The local MaxMind database is in sync with shared storage.');

        return static::SUCCESS;
    }
}
