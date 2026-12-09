<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveOrganization
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            // 1. Enforce active user status (Prevent zombie bearer tokens or sessions if user is deactivated)
            if ($user->status !== 'active') {
                $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
                if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
                    $token->delete();
                } elseif (\Illuminate\Support\Facades\Auth::guard('web')->check()) {
                    \Illuminate\Support\Facades\Auth::guard('web')->logout();
                }

                $message = 'Akun Anda dinonaktifkan. Silakan hubungi admin.';
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $message,
                    ], 403);
                }

                abort(403, $message);
            }

            // 2. Enforce active organization status for non-Super Admin users
            if (!$user->hasRole('Super Admin')) {
                $hasTenantRole = $user->hasAnyRole(['Admin Organisasi', 'Editor', 'Kontributor']);
                if ($hasTenantRole && !$user->organization_id) {
                    $message = 'Akun Anda belum terhubung dengan organisasi yang valid.';
                    if ($request->expectsJson() || $request->is('api/*')) {
                        return response()->json([
                            'status' => 'error',
                            'message' => $message,
                        ], 403);
                    }

                    abort(403, $message);
                }

                if ($user->organization_id) {
                    $organization = $user->organization;
                    if (!$organization || $organization->status !== 'active') {
                        $message = 'Organisasi Anda sedang dinonaktifkan oleh Super Admin. Akses dashboard dan manajemen internal tidak tersedia.';
                        if ($request->expectsJson() || $request->is('api/*')) {
                            return response()->json([
                                'status' => 'error',
                                'message' => $message,
                            ], 403);
                        }

                        abort(403, $message);
                    }
                }
            }
        }

        return $next($request);
    }
}
