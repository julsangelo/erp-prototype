<?php

namespace App\Http\Middleware;

use App\Inventory\Enums\Feature;
use App\Models\InventorySetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `feature:manufacturing` – answers 404 while the company has the feature switched off.
 */
class EnsureFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless(InventorySetting::current()->enabled(Feature::from($feature)), 404);

        return $next($request);
    }
}
