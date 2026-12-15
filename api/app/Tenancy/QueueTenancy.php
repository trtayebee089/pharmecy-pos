<?php

namespace App\Tenancy;

use App\Models\Central\Tenant;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * A queued job runs for the pharmacy that dispatched it: the payload carries
 * `tenant_id`, the worker selects that pharmacy before handling, and gives back
 * whatever was selected before (sync jobs run inside a request).
 */
class QueueTenancy
{
    /** @var array<int, ?Tenant> */
    private array $previous = [];

    public function __construct(private TenantContext $context) {}

    public function register(): void
    {
        Queue::createPayloadUsing(fn () => ($t = $this->context->current()) ? ['tenant_id' => $t->id] : []);
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => $this->before($e->job->payload()['tenant_id'] ?? null));
        Event::listen(JobProcessed::class, fn () => $this->after());
        Event::listen(JobFailed::class, fn () => $this->after());
    }

    private function before(?int $tenantId): void
    {
        $this->previous[] = $this->context->current();
        $tenant = $tenantId ? Tenant::find($tenantId) : null;
        $tenant ? $this->context->initialize($tenant) : $this->context->end();
    }

    private function after(): void
    {
        if ($this->previous === []) {
            return;
        }
        $previous = array_pop($this->previous);
        $previous ? $this->context->initialize($previous) : $this->context->end();
    }
}
