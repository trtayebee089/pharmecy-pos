<?php

namespace App\Tenancy;

use App\Models\Rider;
use App\Models\User;
use Closure;

/**
 * Keeps the platform login directory in step with a pharmacy's staff and riders.
 * Only saves that change what the directory records touch it (a rider's location
 * updates and a sign-in's last_login_at do not), and the write waits until the
 * pharmacy's transaction commits, so a rolled-back save leaves the directory as it was.
 */
class DirectoryObserver
{
    /** Attributes the directory depends on (logins, app access, active flag). */
    private const TRACKED = ['email', 'phone', 'password', 'is_active', 'status'];

    public function __construct(private LoginDirectory $directory) {}

    public function saving(User|Rider $subject): void
    {
        if (! $subject->exists || $subject->isDirty(self::TRACKED)) {
            $this->directory->assertAvailable($subject);
        }
    }

    public function created(User|Rider $subject): void
    {
        $this->afterCommit($subject, fn () => $this->directory->sync($subject));
    }

    public function updated(User|Rider $subject): void
    {
        if ($subject->wasChanged(self::TRACKED)) {
            $this->afterCommit($subject, fn () => $this->directory->sync($subject));
        }
    }

    public function deleted(User|Rider $subject): void
    {
        $this->afterCommit($subject, fn () => $this->directory->forget($subject));
    }

    public function restored(User|Rider $subject): void
    {
        $this->afterCommit($subject, fn () => $this->directory->sync($subject));
    }

    /** Runs now outside a transaction; otherwise once the pharmacy's transaction commits (never on rollback). */
    private function afterCommit(User|Rider $subject, Closure $write): void
    {
        $tenant = tenant();
        $subject->getConnection()->afterCommit(function () use ($tenant, $write) {
            // The pharmacy may have changed by the time an outer transaction commits.
            $tenant && tenant()?->id !== $tenant->id ? app(TenantContext::class)->run($tenant, $write) : $write();
        });
    }
}
