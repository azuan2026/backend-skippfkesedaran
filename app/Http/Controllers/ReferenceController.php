<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\RefItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferenceController extends Controller
{
    public function types(): JsonResponse
    {
        return response()->json(['data' => array_keys(RefItem::TYPES)]);
    }

    /** Senarai aktif. `?semua=1` (superadmin sahaja) termasuk yang tidak aktif. */
    public function index(Request $request, string $jenis): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $all = $request->query('semua') === '1' && $user->hasRole(Role::Superadmin);

        $rows = RefItem::ofType($jenis)
            ->when(! $all, fn ($q) => $q->where('aktif', true))
            ->orderBy('nama')
            ->get();

        return response()->json(['data' => $rows->map->toApi()]);
    }

    public function store(Request $request, string $jenis): JsonResponse
    {
        $data = $request->validate($this->rules($jenis, false), $this->messages());

        if ($this->duplicate($jenis, $data['nama'])) {
            return response()->json(['error' => 'duplicate', 'message' => 'Nama sudah wujud.'], 409);
        }

        $item = RefItem::forType($jenis);
        $item->fill($this->toColumns($data))->save();

        AuditLog::record($request->user()?->getAuthIdentifier(), 'rujukan.cipta', $jenis, $item->id, $data);

        return response()->json(['data' => $item->toApi()], 201);
    }

    public function update(Request $request, string $jenis, int $id): JsonResponse
    {
        $item = RefItem::ofType($jenis)->find($id);
        if (! $item) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $data = $request->validate($this->rules($jenis, true), $this->messages());

        if (isset($data['nama']) && $this->duplicate($jenis, $data['nama'], $id)) {
            return response()->json(['error' => 'duplicate', 'message' => 'Nama sudah wujud.'], 409);
        }

        $item->fill($this->toColumns($data))->save();

        AuditLog::record($request->user()?->getAuthIdentifier(), 'rujukan.kemaskini', $jenis, $id, $data);

        return response()->json(['data' => $item->toApi()]);
    }

    /** @return array<string, mixed> */
    private function rules(string $jenis, bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $rules = [
            'nama' => [$req, 'string', 'max:200'],
            'aktif' => ['sometimes', 'boolean'],
        ];
        if ($jenis === 'lokasi') {
            $rules['daerahId'] = ['sometimes', 'nullable', 'integer', 'exists:daerah,id'];
            $rules['alamat'] = ['sometimes', 'nullable', 'string', 'max:500'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['nama.required' => 'Nama diperlukan.', 'daerahId.exists' => 'Daerah tidak sah.'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function toColumns(array $data): array
    {
        if (array_key_exists('daerahId', $data)) {
            $data['daerah_id'] = $data['daerahId'];
            unset($data['daerahId']);
        }

        return $data;
    }

    private function duplicate(string $jenis, string $nama, ?int $exceptId = null): bool
    {
        return RefItem::ofType($jenis)
            ->whereRaw('lower(nama) = ?', [mb_strtolower(trim($nama))])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }
}
