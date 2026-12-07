<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'q' => ['nullable', 'string', 'max:200'],
        ]);

        $users = User::query()
            ->with('roleRows')
            ->when($q['status'] ?? null, fn ($b, $s) => $b->where('status', $s))
            ->when(trim($q['q'] ?? ''), fn ($b, $term) => $b->where(
                fn ($w) => $w->whereLike('name', "%{$term}%")->orWhereLike('email', "%{$term}%"),
            ))
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $users->map->toAdminApi()]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $target = User::with('roleRows')->find($id);
        if (! $target) {
            return response()->json(['error' => 'not_found', 'message' => 'Pengguna tidak dijumpai.'], 404);
        }

        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(UserStatus::class)],
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => [Rule::enum(Role::class)],
            'jawatan' => ['sometimes', 'nullable', 'string', 'max:200'],
            'gred' => ['sometimes', 'nullable', 'string', 'max:20'],
        ], [
            'roles.min' => 'Sekurang-kurangnya satu peranan.',
        ]);

        if ($data === []) {
            return response()->json(['error' => 'validation', 'message' => 'Tiada perubahan.'], 422);
        }

        if ($target->id === $me->id) {
            if (isset($data['status']) && $data['status'] !== UserStatus::Aktif->value) {
                return response()->json(['error' => 'self_lockout', 'message' => 'Anda tidak boleh nyahaktif akaun sendiri.'], 400);
            }
            if (isset($data['roles']) && ! in_array(Role::Superadmin->value, $data['roles'], true)) {
                return response()->json(['error' => 'self_lockout', 'message' => 'Anda tidak boleh buang peranan superadmin sendiri.'], 400);
            }
        }

        $before = ['status' => $target->status->value, 'jawatan' => $target->jawatan, 'gred' => $target->gred];
        $prevRoles = $target->roles();

        DB::transaction(function () use ($target, $data, $prevRoles) {
            $target->fill(array_intersect_key($data, array_flip(['status', 'jawatan', 'gred'])))->save();

            // Aktifkan tanpa peranan → beri peranan asas `pegawai`.
            $roles = $data['roles'] ?? null;
            if ($roles === null && ($data['status'] ?? null) === UserStatus::Aktif->value && $prevRoles === []) {
                $roles = [Role::Pegawai->value];
            }
            if ($roles !== null) {
                $target->syncRoles($roles);
            }

            // Nyahaktif → tamatkan semua sesi serta-merta.
            if (($data['status'] ?? null) === UserStatus::Nyahaktif->value) {
                $target->terminateSessions();
            }
        });

        if (isset($data['status']) && $data['status'] !== $before['status']) {
            AuditLog::record($me->id, "pengguna.status.{$data['status']}", 'user', $target->id, [
                'dari' => $before['status'], 'ke' => $data['status'], 'email' => $target->email,
            ]);
        }
        if (isset($data['roles'])) {
            AuditLog::record($me->id, 'pengguna.peranan.tukar', 'user', $target->id, [
                'dari' => $prevRoles, 'ke' => array_values(array_unique($data['roles'])), 'email' => $target->email,
            ]);
        }
        if (array_key_exists('jawatan', $data) || array_key_exists('gred', $data)) {
            AuditLog::record($me->id, 'pengguna.kemaskini', 'user', $target->id, [
                'dari' => ['jawatan' => $before['jawatan'], 'gred' => $before['gred']],
                'ke' => array_intersect_key($data, array_flip(['jawatan', 'gred'])),
                'email' => $target->email,
            ]);
        }

        return response()->json(['ok' => true]);
    }
}
