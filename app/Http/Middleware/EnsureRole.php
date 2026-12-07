<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Wajib salah satu peranan. Guna: `role:superadmin,penyelaras`. Mesti selepas `auth.api`. */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        /** @var User|null $user */
        $user = Auth::user();
        $allowed = array_map(fn (string $r) => Role::from($r), $roles);

        if (! $user || ! $user->hasRole(...$allowed)) {
            return response()->json(['error' => 'forbidden', 'message' => 'Anda tiada kebenaran.'], 403);
        }

        return $next($request);
    }
}
