<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string $role): Response
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();

        // Super Admin has unrestricted access across all role-gated routes
        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        // Check if user has the required role
        if (!$user->hasRole($role)) {
            $roles = explode('|', $role);
            $hasOfficeAdminMatch = $user->isOfficeAdmin() && (in_array('Admin', $roles, true) || in_array('office-admin', $roles, true));

            if (!$hasOfficeAdminMatch && !$user->hasAnyRole($roles)) {
                abort(403, 'Unauthorized access. You do not have permission to access this resource.');
            }
        }

        return $next($request);
    }
}
