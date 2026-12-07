<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'tindakan' => ['nullable', 'string', 'max:100'],
            'userId' => ['nullable', 'string', 'max:26'],
            'dari' => ['nullable', 'date'],
            'hingga' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'pageSize' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $page = (int) ($q['page'] ?? 1);
        $size = (int) ($q['pageSize'] ?? 50);

        $query = AuditLog::query()
            ->when($q['tindakan'] ?? null, fn ($b, $t) => $b->whereLike('tindakan', addcslashes($t, '%_').'%'))
            ->when($q['userId'] ?? null, fn ($b, $u) => $b->where('user_id', $u))
            ->when($q['dari'] ?? null, fn ($b, $d) => $b->where('created_at', '>=', $d))
            ->when($q['hingga'] ?? null, fn ($b, $d) => $b->where('created_at', '<=', $d));

        $total = (clone $query)->count();
        $rows = $query->with('user:id,name,email')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->forPage($page, $size)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'tindakan' => $l->tindakan,
                'entiti' => $l->entiti,
                'entitiId' => $l->entiti_id,
                'data' => $l->data,
                'ip' => $l->ip,
                'createdAt' => $l->created_at->toIso8601String(),
                'pengguna' => $l->user ? ['id' => $l->user->id, 'name' => $l->user->name, 'email' => $l->user->email] : null,
            ]),
            'page' => $page,
            'pageSize' => $size,
            'total' => $total,
        ]);
    }
}
