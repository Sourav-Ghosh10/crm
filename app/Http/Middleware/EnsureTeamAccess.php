<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamAccess
{
    /**
     * Restrict access between Sales (Clients) and Development (Project Management) sections.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string $section): Response
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();

        $allowed = match ($section) {
            'clients' => $user->canAccessClientsSection(),
            'project-management' => $user->canAccessProjectManagementSection(),
            default => false,
        };

        if (!$allowed) {
            abort(403, 'Unauthorized access. You do not have permission to access this section.');
        }

        return $next($request);
    }
}
