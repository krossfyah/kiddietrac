<?php

namespace App\Http\Middleware;

use App\Http\Concerns\ResolvesCentreContext;
use App\Support\Jurisdictions;
use Closure;
use Illuminate\Http\Request;

/**
 * A screen this agency's province or state switches off (profile 'hidden_features', App\Support\Jurisdictions::hides)
 * is a 404 on every route behind it, so the guard matches the hidden menu (2026-12-05: Ontario's CWELCC screens for a
 * Nova Scotia agency). Route use: ->middleware(\App\Http\Middleware\JurisdictionHides::class . ':cwelcc').
 * The agency is the ACTIVE one, resolved exactly as the controllers do. No agency: passes (the controller decides).
 */
class JurisdictionHides
{
    public function handle(Request $request, Closure $next, string $feature)
    {
        $resolver = new class {
            use ResolvesCentreContext;

            public function agency(Request $r): ?int
            {
                return $this->resolveAgencyId($r);
            }
        };
        $agencyId = $request->user() ? $resolver->agency($request) : null;
        abort_if($agencyId && Jurisdictions::hides((int) $agencyId, $feature), 404, 'This screen is not used in your province or state.');

        return $next($request);
    }
}
