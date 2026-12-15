<?php

namespace App\Tenancy;

use App\Models\Rider;
use App\Models\User;

/** Keeps the platform login directory in step with a pharmacy's staff and riders. */
class DirectoryObserver
{
    public function __construct(private LoginDirectory $directory) {}

    public function saving(User|Rider $subject): void
    {
        $this->directory->assertAvailable($subject);
    }

    public function saved(User|Rider $subject): void
    {
        $this->directory->sync($subject);
    }

    public function deleted(User|Rider $subject): void
    {
        $this->directory->forget($subject);
    }

    public function restored(User|Rider $subject): void
    {
        $this->directory->sync($subject);
    }
}
