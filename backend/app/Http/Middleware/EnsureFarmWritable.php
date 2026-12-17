<?php

namespace App\Http\Middleware;

use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Billing\Support\ReadOnlyFarms;
use App\Domains\Farms\Models\Farm;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web-app routes under /farms/{farm}: a read-only farm (subscription ended) can be
 * viewed but not changed.
 */
class EnsureFarmWritable
{
    public function __construct(private readonly FarmBillingStatus $status) {}

    public function handle(Request $request, Closure $next): Response
    {
        $farm = $request->route('farm');
        if (! $request->isMethodSafe() && $farm instanceof Farm && ! $request->user()?->is_platform_admin
            && $this->status->isReadOnly($farm)) {
            throw ReadOnlyFarms::exception();
        }

        return $next($request);
    }
}
