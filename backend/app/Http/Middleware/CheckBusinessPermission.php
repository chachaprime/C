<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBusinessPermission
{
    public function handle(
        Request $request,
        Closure $next,
        string $permission,
        string $parameter = 'business'
    ): Response {
        $user = $request->user();

        if (!$user) {
            abort(401);
        }

        $business = $request->route($parameter);

        if (is_object($business) && method_exists($business, 'getKey')) {
            $businessId = $business->getKey();
        } elseif (is_numeric($business)) {
            $businessId = (int) $business;
        } else {
            abort(404, 'Business not found.');
        }

        if (!$user->hasBusinessMembership($businessId)) {
            abort(404, 'Business not found.');
        }

        if (!$user->hasBusinessPermission($businessId, $permission)) {
            abort(403, 'Business permission denied.');
        }

        return $next($request);
    }
}
