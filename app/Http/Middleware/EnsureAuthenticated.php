<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wajib log masuk (401 JSON jika tidak). Status selain `aktif` ditolak (403),
 * kecuali laluan diberi parameter `allow-inactive` (cth. /api/me).
 */
class EnsureAuthenticated
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user) {
            return response()->json(['error' => 'unauthenticated', 'message' => 'Sila log masuk.'], 401);
        }

        if ($mode !== 'allow-inactive' && ! $user->isActive()) {
            return response()->json([
                'error' => 'inactive',
                'status' => $user->status->value,
                'message' => 'Akaun belum diaktifkan.',
            ], 403);
        }

        return $next($request);
    }
}
