<?php

namespace Stevebauman\Location\Drivers;

interface ChecksForUpdates extends Updatable
{
    /**
     * Determine if the driver already has the latest data.
     */
    public function isUpToDate(): bool;
}
