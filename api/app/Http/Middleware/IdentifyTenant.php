<?php

namespace App\Http\Middleware;

use App\Models\Central\Domain;
use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the pharmacy for every API request, before sessions and auth:
 * - on the shared link (tenancy.app_host) from the `X-Tenant` header the POS and rider app send after sign-in;
 *   without it only the sign-in routes are reachable;
 * - on any other host (website subdomains, custom domains) from the central `domains` table; X-Tenant is ignored there.
 * The token is then looked up in that pharmacy's own database, so a token from another pharmacy never matches.
 */
class IdentifyTenant
{
    /** Reachable on the shared link before the pharmacy is known (the sign-in finds it). */
    private const SIGN_IN = ['api/pos/v1/auth/login', 'api/rider/v1/login'];

    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $onSharedLink = strcasecmp($request->getHost(), (string) config('tenancy.app_host')) === 0;
        $tenant = $onSharedLink ? $this->byCode($request->header('X-Tenant')) : $this->byHost($request->getHost());

        if (! $tenant) {
            if ($onSharedLink && ! $request->hasHeader('X-Tenant') && $request->is(...self::SIGN_IN)) {
                return $next($request); // the sign-in selects the pharmacy it finds
            }

            return $this->refuse(404, 'tenant_not_found', 'Pharmacy not found.');
        }
        if ($tenant->status === 'cancelled') {
            return $this->refuse(403, 'tenant_cancelled', 'This pharmacy is no longer on the platform.');
        }
        if (in_array($tenant->status, ['provisioning', 'provisioning_failed'], true)) {
            return $this->refuse(503, 'tenant_not_ready', 'This pharmacy is still being set up.');
        }

        $this->context->initialize($tenant);

        return $next($request);
    }

    private function byCode(?string $code): ?Tenant
    {
        return filled($code) ? Tenant::where('code', mb_strtolower(trim($code)))->first() : null;
    }

    private function byHost(string $host): ?Tenant
    {
        $host = mb_strtolower($host);
        $id = Cache::remember("domain:{$host}", 60, fn () => Domain::where('host', $host)->value('tenant_id') ?? 0);

        return $id ? Tenant::find($id) : null;
    }

    private function refuse(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
