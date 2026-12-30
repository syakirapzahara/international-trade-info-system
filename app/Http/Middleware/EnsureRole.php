<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            return redirect()->route('login');
        }

        if (! in_array($user->role, $roles, true)) {
            AuditLog::record(
                'auth.forbidden_attempt',
                'Route',
                null,
                null,
                [
                    'path' => $request->path(),
                    'method' => $request->method(),
                    'user_role' => $user->role,
                    'required_roles' => $roles,
                ],
                $user->id
            );

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Forbidden. Role "' . $user->role . '" tidak memiliki hak akses untuk tindakan ini.',
                    'required_roles' => $roles,
                ], 403);
            }

            abort(403, 'Anda tidak memiliki hak akses untuk halaman atau tindakan ini.');
        }

        return $next($request);
    }
}
