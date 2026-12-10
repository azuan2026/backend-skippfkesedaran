<?php

namespace App\Http\Controllers;

use App\Enums\FormulaSku;
use App\Enums\JenisBahan;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\SkuPetunjuk;
use App\Models\SkuSasaran;
use App\Models\User;
use App\Services\SkuKalkulator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * SKU (Sasaran Kerja Utama) — Fasa 3. Pegawai lihat pencapaian sendiri; Penyelaras & Superadmin
 * lihat semua pegawai, urus petunjuk dan sasaran tahunan.
 */
class SkuController extends Controller
{
    public function __construct(private SkuKalkulator $kira) {}

    /** Pencapaian seorang pegawai (diri sendiri, atau sesiapa bagi Penyelaras/Superadmin). */
    public function mine(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate(['tahun' => ['nullable', 'integer', 'between:2020,2100'], 'userId' => ['nullable', 'string']]);
        $tahun = (int) ($f['tahun'] ?? now(SkuKalkulator::TZ)->year);
        $cawangan = Event::cawanganOf($me);

        $user = User::query()->findOrFail($me->id, ['id', 'name', 'jawatan']);
        if (($f['userId'] ?? $me->id) !== $me->id) {
            if (! Event::isApprover($me)) {
                return response()->json(['error' => 'forbidden', 'message' => 'Anda hanya boleh melihat SKU sendiri.'], 403);
            }
            $user = $this->pegawai($cawangan)->firstWhere('id', $f['userId']);
            if (! $user) {
                return response()->json(['error' => 'not_found', 'message' => 'Pegawai tidak dijumpai.'], 404);
            }
        }

        $petunjuk = $this->kira->petunjuk($cawangan);
        $bulanan = $this->kira->bulanan($cawangan, $tahun, $petunjuk, [$user->id]);
        $sasaran = $this->kira->sasaran($petunjuk->pluck('id')->all(), $tahun);

        return response()->json([
            'tahun' => $tahun,
            'pegawai' => ['id' => $user->id, 'name' => $user->name, 'jawatan' => $user->jawatan],
            'petunjuk' => $petunjuk->map->toApi()->values(),
            'data' => SkuKalkulator::baris($petunjuk, $bulanan, $sasaran, $user->id),
            'kebenaran' => ['semua' => Event::isApprover($me)],
        ]);
    }

    /** Pencapaian semua pegawai (Penyelaras/Superadmin). */
    public function all(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate(['tahun' => ['nullable', 'integer', 'between:2020,2100']]);
        $tahun = (int) ($f['tahun'] ?? now(SkuKalkulator::TZ)->year);
        $cawangan = Event::cawanganOf($me);

        $petunjuk = $this->kira->petunjuk($cawangan);
        $pegawai = $this->pegawai($cawangan);
        $bulanan = $this->kira->bulanan($cawangan, $tahun, $petunjuk, $pegawai->pluck('id')->all());
        $sasaran = $this->kira->sasaran($petunjuk->pluck('id')->all(), $tahun);

        return response()->json([
            'tahun' => $tahun,
            'petunjuk' => $petunjuk->map->toApi()->values(),
            'pegawai' => $pegawai->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'jawatan' => $u->jawatan,
                'nilai' => SkuKalkulator::baris($petunjuk, $bulanan, $sasaran, $u->id),
            ])->values(),
        ]);
    }

    public function indicators(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        return response()->json([
            'data' => $this->kira->petunjuk(Event::cawanganOf($me), false)->map->toApi()->values(),
            'formula' => array_map(fn (FormulaSku $f) => ['value' => $f->value, 'label' => $f->label(), 'event' => $f->forEvent()], FormulaSku::cases()),
        ]);
    }

    public function storeIndicator(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $cawangan = Event::cawanganOf($me);
        $data = $this->validateIndicator($request, $cawangan);

        $p = SkuPetunjuk::create($this->indicatorColumns($data) + [
            'cawangan_id' => $cawangan,
            'susunan' => $data['susunan'] ?? ((int) SkuPetunjuk::where('cawangan_id', $cawangan)->max('susunan') + 1),
        ]);
        AuditLog::record($me->id, 'sku.petunjuk_cipta', 'sku_petunjuk', (string) $p->id, ['kod' => $p->kod, 'nama' => $p->nama]);

        return response()->json(['data' => $p->load('jenisEvent')->toApi()], 201);
    }

    public function updateIndicator(Request $request, int $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $cawangan = Event::cawanganOf($me);
        $p = SkuPetunjuk::where('cawangan_id', $cawangan)->find($id);
        if (! $p) {
            return response()->json(['error' => 'not_found', 'message' => 'Petunjuk tidak dijumpai.'], 404);
        }
        $data = $this->validateIndicator($request, $cawangan, $p->id);

        $p->update($this->indicatorColumns($data) + ['susunan' => $data['susunan'] ?? $p->susunan]);
        AuditLog::record($me->id, 'sku.petunjuk_kemaskini', 'sku_petunjuk', (string) $p->id, ['kod' => $p->kod, 'aktif' => $p->aktif]);

        return response()->json(['data' => $p->load('jenisEvent')->toApi()]);
    }

    /** Grid sasaran: lalai + khusus setiap pegawai bagi tahun dipilih. */
    public function targets(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate(['tahun' => ['nullable', 'integer', 'between:2020,2100']]);
        $tahun = (int) ($f['tahun'] ?? now(SkuKalkulator::TZ)->year);
        $cawangan = Event::cawanganOf($me);
        $petunjuk = $this->kira->petunjuk($cawangan);
        $sasaran = $this->kira->sasaran($petunjuk->pluck('id')->all(), $tahun);

        $lalai = [];
        $khusus = [];
        foreach ($sasaran as $pid => $byUser) {
            foreach ($byUser as $uid => $n) {
                if ($uid === '*') {
                    $lalai[(string) $pid] = $n;
                } else {
                    $khusus[$uid][(string) $pid] = $n;
                }
            }
        }

        return response()->json([
            'tahun' => $tahun,
            'petunjuk' => $petunjuk->map->toApi()->values(),
            'pegawai' => $this->pegawai($cawangan)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'jawatan' => $u->jawatan])->values(),
            'lalai' => (object) $lalai,
            'khusus' => (object) $khusus,
        ]);
    }

    /** Simpan sasaran secara pukal. sasaran = null memadam nilai (pegawai kembali ke lalai). */
    public function saveTargets(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $cawangan = Event::cawanganOf($me);
        $data = $request->validate([
            'tahun' => ['required', 'integer', 'between:2020,2100'],
            'nilai' => ['required', 'array', 'max:2000'],
            'nilai.*.petunjukId' => ['required', 'integer', Rule::exists('sku_petunjuk', 'id')->where('cawangan_id', $cawangan)],
            'nilai.*.userId' => ['nullable', 'string', Rule::in($this->pegawai($cawangan)->pluck('id')->all())],
            'nilai.*.sasaran' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'nilai.*.userId.in' => 'Pegawai tidak sah.',
            'nilai.*.sasaran.min' => 'Sasaran tidak boleh negatif.',
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['nilai'] as $n) {
                $key = ['petunjuk_id' => $n['petunjukId'], 'user_id' => $n['userId'] ?? null, 'tahun' => $data['tahun']];
                if (($n['sasaran'] ?? null) === null) {
                    SkuSasaran::where($key)->delete();
                } else {
                    SkuSasaran::updateOrCreate($key, ['sasaran' => $n['sasaran']]);
                }
            }
        });
        AuditLog::record($me->id, 'sku.sasaran', 'sku_sasaran', (string) $data['tahun'], ['bilangan' => count($data['nilai'])]);

        return $this->targets($request->merge(['tahun' => $data['tahun']]));
    }

    /** @return Collection<int, User> */
    private function pegawai(string $cawangan): Collection
    {
        return User::query()->where('status', UserStatus::Aktif)
            ->where('cawangan_id', $cawangan)
            ->orderBy('name')->get(['id', 'name', 'jawatan']);
    }

    /** @return array<string, mixed> */
    private function validateIndicator(Request $request, string $cawangan, ?int $id = null): array
    {
        return $request->validate([
            'kod' => ['required', 'string', 'max:20', Rule::unique('sku_petunjuk', 'kod')->where('cawangan_id', $cawangan)->ignore($id)],
            'nama' => ['required', 'string', 'max:200'],
            'formula' => ['required', Rule::enum(FormulaSku::class)],
            'jenisEventId' => ['nullable', 'integer', 'exists:jenis_event,id'],
            'jenisBahan' => ['nullable', Rule::enum(JenisBahan::class)],
            'susunan' => ['nullable', 'integer', 'min:0', 'max:999'],
            'aktif' => ['boolean'],
        ], ['kod.unique' => 'Kod petunjuk sudah digunakan.']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function indicatorColumns(array $data): array
    {
        $formula = FormulaSku::from($data['formula']);

        return [
            'kod' => $data['kod'],
            'nama' => $data['nama'],
            'formula' => $formula,
            // penapis hanya bermakna untuk formula berkaitan
            'jenis_event_id' => $formula->forEvent() ? ($data['jenisEventId'] ?? null) : null,
            'jenis_bahan' => $formula === FormulaSku::BahanDihasilkan ? ($data['jenisBahan'] ?? null) : null,
            'aktif' => $data['aktif'] ?? true,
        ];
    }
}
