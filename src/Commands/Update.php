<?php

namespace Stevebauman\Location\Commands;

use Illuminate\Console\Command;
use Stevebauman\Location\Drivers\ChecksForUpdates;
use Stevebauman\Location\Drivers\Driver;
use Stevebauman\Location\Drivers\Updatable;
use Stevebauman\Location\Facades\Location;

class Update extends Command
{
    /**
     * The signature of the console command.
     *
     * @var string
     */
    protected $signature = 'location:update {--force : Skip checking for newer data before updating}';

    /**
     * The description of the console command.
     *
     * @var string
     */
    protected $description = 'Update the configured drivers.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        foreach ($this->drivers() as $driver) {
            if (! $this->option('force') && $driver instanceof ChecksForUpdates && $driver->isUpToDate()) {
                $this->line(sprintf('Driver [%s] is already up to date.', $driver::class));

                continue;
            }

            $this->line(sprintf('Updating driver [%s]...', $driver::class));

            $driver->update($this);

            $this->line(sprintf('Successfully updated driver [%s].', $driver::class));

            $this->newLine();
        }

        $this->line('All configured drivers are up to date.');

        return static::SUCCESS;
    }

    /**
     * Get the drivers that should be updated.
     *
     * @return array<class-string, Updatable>
     */
    protected function drivers(): array
    {
        return array_filter(
            Location::drivers(),
            fn (Driver $driver) => $driver instanceof Updatable
        );
    }
}
