<?php

namespace App\Http\Controllers;

use App\Enums\EventStatus;
use App\Enums\JenisItem;
use App\Enums\PinjamanStatus;
use App\Enums\UnitStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\InventoriItem;
use App\Models\InventoriPergerakan;
use App\Models\InventoriUnit;
use App\Models\Pinjaman;
use App\Models\PinjamanItem;
use App\Models\PinjamanUnit;
use App\Models\User;
use App\Notifications\KeputusanSemakan;
use App\Notifications\Notifikasi;
use App\Services\BahanStorage;
use App\Services\Ketersediaan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pinjaman barang stor (Fasa 2).
 * Dimohon → Diluluskan/Ditolak (Penyelaras) → Dikeluarkan (Pengurus Stor, imbas QR) → Dipulangkan (+ Lewat automatik).
 */
class PinjamanController extends Controller
{
    private const PAGE_SIZE = 20;

    private const TZ = 'Asia/Kuala_Lumpur';

    public function __construct(private readonly Ketersediaan $ketersediaan) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate([
            'paparan' => ['nullable', Rule::in(['saya', 'semua', 'semakan', 'keluarkan', 'aktif'])],
            'status' => ['nullable', Rule::enum(PinjamanStatus::class)],
            'eventId' => ['nullable', 'string'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Pinjaman::query()->with(Pinjaman::WITH_LIST)->visibleTo($me);
        match ($f['paparan'] ?? 'saya') {
            'saya' => $query->where('pemohon_id', $me->id),
            'semakan' => $query->where('status', PinjamanStatus::Dimohon->value),
            'keluarkan' => $query->where('status', PinjamanStatus::Diluluskan->value),
            'aktif' => $query->whereIn('status', PinjamanStatus::values(PinjamanStatus::out())),
            default => null,
        };
        $query->when($f['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($f['eventId'] ?? null, fn (Builder $q, string $id) => $q->where('event_id', $id))
            ->when($f['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $q->where(fn (Builder $w) => $w->where('kod', 'ilike', $like)->orWhere('tujuan', 'ilike', $like)
                    ->orWhereHas('pemohon', fn (Builder $u) => $u->where('name', 'ilike', $like))
                    ->orWhereHas('event', fn (Builder $e) => $e->where('nama', 'ilike', $like)));
            });

        $total = (clone $query)->count();
        $page = (int) ($f['page'] ?? 1);
        $order = in_array($f['paparan'] ?? 'saya', ['semakan', 'keluarkan', 'aktif'], true);
        $rows = ($order ? $query->orderBy('tarikh_ambil')->orderBy('kod') : $query->latest())
            ->forPage($page, self::PAGE_SIZE)->get();

        return response()->json([
            'data' => $rows->map(fn (Pinjaman $p) => $p->toApi($me))->values(),
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
            'total' => $total,
        ]);
    }

    /** Item stor dengan ketersediaan bagi julat tarikh (untuk borang permohonan). */
    public function availability(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate([
            'dari' => ['required', 'date_format:Y-m-d'],
            'hingga' => ['required', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'q' => ['nullable', 'string', 'max:100'],
            'kecualiId' => ['nullable', 'string'],
        ], ['hingga.after_or_equal' => 'Tarikh pulang mesti selepas tarikh ambil.']);

        $items = InventoriItem::query()->with('kategori')
            ->where('cawangan_id', Event::cawanganOf($me))
            ->when($f['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $q->where(fn (Builder $w) => $w->where('nama', 'ilike', $like)->orWhere('kod', 'ilike', $like));
            })
            ->orderBy('nama')->limit(100)->get();

        $avail = $this->ketersediaan->forItems(
            $items->pluck('id')->all(), Carbon::parse($f['dari']), Carbon::parse($f['hingga']), $f['kecualiId'] ?? null,
        );
        $storage = app(BahanStorage::class);

        return response()->json(['data' => $items->map(fn (InventoriItem $i) => [
            'id' => $i->id,
            'kod' => $i->kod,
            'nama' => $i->nama,
            'jenis' => $i->jenis->value,
            'kategori' => $i->kategori?->brief(),
            'thumbnailUrl' => $i->thumbnail_key ? $storage->presignGet($i->thumbnail_key) : null,
            ...$avail[$i->id],
        ])->values()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $p = $this->find($me, $id);
        if (! $p) {
            return $this->notFound();
        }

        return response()->json(['data' => $p->toApi($me, true)]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $this->validated($request, $me);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $p = DB::transaction(function () use ($me, $data) {
            $cawangan = Event::cawanganOf($me);
            $p = Pinjaman::create([
                'cawangan_id' => $cawangan,
                'kod' => Pinjaman::nextKod($cawangan),
                'pemohon_id' => $me->id,
                'event_id' => $data['eventId'] ?? null,
                'tujuan' => $data['tujuan'] ?? null,
                'tarikh_ambil' => $data['tarikhAmbil'],
                'tarikh_pulang' => $data['tarikhPulang'],
                'catatan' => $data['catatan'] ?? null,
                'status' => PinjamanStatus::Dimohon,
            ]);
            foreach ($data['item'] as $line) {
                PinjamanItem::create(['pinjaman_id' => $p->id, 'item_id' => $line['itemId'], 'kuantiti' => $line['kuantiti']]);
            }
            AuditLog::record($me->id, 'pinjaman.mohon', 'pinjaman', $p->id, ['kod' => $p->kod]);

            return $p;
        });

        return response()->json(['data' => $p->fresh(Pinjaman::WITH_DETAIL)?->toApi($me, true)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $p = $this->find($me, $id);
        if (! $p) {
            return $this->notFound();
        }
        if (! $p->canEdit($me)) {
            return $this->forbidden('Permohonan ini tidak boleh diubah lagi.');
        }
        $data = $this->validated($request, $me, $p->id);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $resubmit = $p->status === PinjamanStatus::Ditolak;
        DB::transaction(function () use ($p, $data, $me, $resubmit) {
            $p->update([
                'event_id' => $data['eventId'] ?? null,
                'tujuan' => $data['tujuan'] ?? null,
                'tarikh_ambil' => $data['tarikhAmbil'],
                'tarikh_pulang' => $data['tarikhPulang'],
                'catatan' => $data['catatan'] ?? null,
                'status' => PinjamanStatus::Dimohon,
                ...($resubmit ? ['sebab' => null, 'disemak_oleh' => null, 'disemak_pada' => null] : []),
            ]);
            $p->baris()->delete();
            foreach ($data['item'] as $line) {
                PinjamanItem::create(['pinjaman_id' => $p->id, 'item_id' => $line['itemId'], 'kuantiti' => $line['kuantiti']]);
            }
            AuditLog::record($me->id, $resubmit ? 'pinjaman.hantar_semula' : 'pinjaman.kemaskini', 'pinjaman', $p->id);
        });

        return response()->json(['data' => $p->fresh(Pinjaman::WITH_DETAIL)?->toApi($me, true)]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $p = $this->find($me, $id);
        if (! $p) {
            return $this->notFound();
        }
        if (! $p->canReview($me)) {
            return $this->forbidden('Hanya Penyelaras boleh meluluskan permohonan yang sedang dimohon.');
        }

        // Kelulusan disirikan supaya dua kelulusan serentak tidak menempah unit yang sama.
        $short = DB::transaction(function () use ($p, $me) {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["pinjaman_tempah:{$p->cawangan_id}"]);
            $short = $this->shortages($p->baris->map(fn (PinjamanItem $b) => [
                'itemId' => $b->item_id, 'kuantiti' => $b->kuantiti,
            ])->all(), $p->tarikh_ambil, $p->tarikh_pulang, $p->id);
            if ($short !== []) {
                return $short;
            }
            $p->update(['status' => PinjamanStatus::Diluluskan, 'disemak_oleh' => $me->id, 'disemak_pada' => now()]);
            AuditLog::record($me->id, 'pinjaman.lulus', 'pinjaman', $p->id, ['kod' => $p->kod]);

            return [];
        });

        if ($short !== []) {
            return response()->json([
                'error' => 'tidak_tersedia',
                'message' => 'Tidak cukup barang untuk tarikh ini: '.implode('; ', array_column($short, 'mesej')),
                'kekurangan' => $short,
            ], 409);
        }
        $this->notifyDecision($p, true, null, $me);

        return response()->json(['data' => $p->fresh(Pinjaman::WITH_DETAIL)?->toApi($me, true)]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->close($request, $id, PinjamanStatus::Ditolak);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->close($request, $id, PinjamanStatus::Dibatalkan);
    }

    /**
     * Pengurus Stor keluarkan barang. Unit berunit dikenal pasti dengan imbasan QR.
     * Body: { unitIds: string[], pukal: [{ barisId, kuantiti }], catatan? }
     */
    public function issue(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $p = $this->find($me, $id);
        if (! $p) {
            return $this->notFound();
        }
        if (! $p->canIssue($me)) {
            return $this->forbidden('Hanya Pengurus Stor boleh mengeluarkan barang bagi pinjaman yang diluluskan.');
        }
        $data = $request->validate([
            'unitIds' => ['present', 'array', 'max:500'],
            'unitIds.*' => ['string', 'distinct'],
            'pukal' => ['present', 'array'],
            'pukal.*.barisId' => ['required', 'integer'],
            'pukal.*.kuantiti' => ['required', 'integer', 'min:0'],
        ]);

        $result = DB::transaction(function () use ($p, $data, $me) {
            $baris = $p->baris()->with('item')->lockForUpdate()->get()->keyBy('item_id');
            $units = InventoriUnit::query()->whereKey($data['unitIds'])->lockForUpdate()->get()->keyBy('id');
            $errors = [];
            $perLine = [];

            foreach ($data['unitIds'] as $uid) {
                $u = $units->get($uid);
                $line = $u ? $baris->get($u->item_id) : null;
                if (! $u || ! $line) {
                    $errors[] = ($u->kod ?? 'Unit').' bukan sebahagian daripada pinjaman ini.';

                    continue;
                }
                if ($u->status !== UnitStatus::DalamStor) {
                    $errors[] = "{$u->kod} tidak berada dalam stor (status: {$u->status->value}).";

                    continue;
                }
                $perLine[$line->id][] = $u;
            }
            foreach ($perLine as $lineId => $lineUnits) {
                /** @var PinjamanItem $line */
                $line = $baris->firstWhere('id', $lineId);
                if (count($lineUnits) > $line->kuantiti) {
                    $errors[] = "{$line->item->nama}: diminta {$line->kuantiti}, diimbas ".count($lineUnits).'.';
                }
            }
            /** @var array<int, array{barisId: int, kuantiti: int}> $pukalRows */
            $pukalRows = $data['pukal'];
            $pukal = collect($pukalRows)->keyBy('barisId');
            foreach ($pukal as $lineId => $row) {
                $line = $baris->firstWhere('id', (int) $lineId);
                if (! $line || $line->item->jenis !== JenisItem::Pukal) {
                    $errors[] = 'Baris pukal tidak sah.';

                    continue;
                }
                $item = InventoriItem::query()->lockForUpdate()->findOrFail($line->item_id);
                if ($row['kuantiti'] > $line->kuantiti) {
                    $errors[] = "{$item->nama}: melebihi kuantiti diminta ({$line->kuantiti}).";
                } elseif ($row['kuantiti'] > $item->kuantiti) {
                    $errors[] = "{$item->nama}: stok dalam stor hanya {$item->kuantiti}.";
                }
            }
            $total = count($data['unitIds']) + $pukal->sum('kuantiti');
            if ($errors === [] && $total === 0) {
                $errors[] = 'Tiada barang diimbas atau dipilih.';
            }
            if ($errors !== []) {
                return $errors;
            }

            $now = now();
            foreach ($perLine as $lineId => $lineUnits) {
                foreach ($lineUnits as $u) {
                    PinjamanUnit::create(['pinjaman_item_id' => $lineId, 'unit_id' => $u->id, 'keluar_pada' => $now]);
                    $u->update(['status' => UnitStatus::Dipinjam]);
                    InventoriPergerakan::create([
                        'item_id' => $u->item_id, 'unit_id' => $u->id, 'jenis' => 'keluar', 'dari' => 'dalam_stor',
                        'ke' => 'dipinjam', 'pinjaman_id' => $p->id, 'user_id' => $me->id, 'catatan' => $p->kod,
                    ]);
                }
            }
            foreach ($pukal as $lineId => $row) {
                if ($row['kuantiti'] === 0) {
                    continue;
                }
                /** @var PinjamanItem $line */
                $line = $baris->firstWhere('id', (int) $lineId);
                $line->update(['kuantiti_keluar' => $row['kuantiti']]);
                InventoriItem::query()->whereKey($line->item_id)->decrement('kuantiti', $row['kuantiti']);
                InventoriPergerakan::create([
                    'item_id' => $line->item_id, 'jenis' => 'keluar', 'kuantiti' => -$row['kuantiti'],
                    'pinjaman_id' => $p->id, 'user_id' => $me->id, 'catatan' => $p->kod,
                ]);
            }
            $p->update([
                'status' => PinjamanStatus::Dikeluarkan, 'dikeluarkan_oleh' => $me->id, 'dikeluarkan_pada' => $now,
            ]);
            AuditLog::record($me->id, 'pinjaman.keluar', 'pinjaman', $p->id, [
                'kod' => $p->kod, 'unit' => count($data['unitIds']), 'pukal' => $pukal->sum('kuantiti'),
            ]);

            return [];
        });

        if ($result !== []) {
            return response()->json(['message' => $result[0], 'errors' => ['keluar' => $result]], 422);
        }

        return response()->json(['data' => $p->fresh(Pinjaman::WITH_DETAIL)?->toApi($me, true)]);
    }

    /**
     * Rekod pemulangan (boleh berperingkat).
     * Body: { unit: [{ unitId, keadaan: baik|rosak|hilang, catatan? }], pukal: [{ barisId, kuantiti, catatan? }] }
     */
    public function return(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $p = $this->find($me, $id);
        if (! $p) {
            return $this->notFound();
        }
        if (! $p->canReturn($me)) {
            return $this->forbidden('Hanya Pengurus Stor boleh merekod pemulangan.');
        }
        $data = $request->validate([
            'unit' => ['present', 'array'],
            'unit.*.unitId' => ['required', 'string', 'distinct'],
            'unit.*.keadaan' => ['required', Rule::in(['baik', 'rosak', 'hilang'])],
            'unit.*.catatan' => ['nullable', 'string', 'max:500'],
            'pukal' => ['present', 'array'],
            'pukal.*.barisId' => ['required', 'integer'],
            'pukal.*.kuantiti' => ['required', 'integer', 'min:0'],
            'pukal.*.catatan' => ['nullable', 'string', 'max:500'],
        ], ['unit.*.keadaan.in' => 'Keadaan mesti baik, rosak atau hilang.']);

        $errors = DB::transaction(function () use ($p, $data, $me) {
            $baris = $p->baris()->with(['item', 'units'])->lockForUpdate()->get();
            $open = PinjamanUnit::query()->whereIn('pinjaman_item_id', $baris->pluck('id'))
                ->whereNull('pulang_pada')->with('unit')->lockForUpdate()->get()->keyBy('unit_id');
            $errors = [];
            foreach ($data['unit'] as $row) {
                if (! $open->has($row['unitId'])) {
                    $kod = InventoriUnit::query()->whereHas('item', fn ($q) => $q->where('cawangan_id', $p->cawangan_id))->find($row['unitId'])->kod ?? '';
                    $errors[] = trim("Unit {$kod}").' tiada dalam senarai barang yang belum dipulangkan.';
                }
            }
            foreach ($data['pukal'] as $row) {
                $line = $baris->firstWhere('id', $row['barisId']);
                if (! $line || $line->item->jenis !== JenisItem::Pukal || $line->selesai || $line->kuantiti_keluar === 0) {
                    $errors[] = 'Baris pukal tidak sah atau sudah dipulangkan.';
                } elseif ($row['kuantiti'] > $line->kuantiti_keluar) {
                    $errors[] = "{$line->item->nama}: dipulangkan melebihi yang dikeluarkan ({$line->kuantiti_keluar}).";
                }
            }
            if ($errors === [] && $data['unit'] === [] && $data['pukal'] === []) {
                $errors[] = 'Tiada barang dipilih untuk dipulangkan.';
            }
            if ($errors !== []) {
                return $errors;
            }

            $now = now();
            foreach ($data['unit'] as $row) {
                /** @var PinjamanUnit $pu */
                $pu = $open->get($row['unitId']);
                $to = match ($row['keadaan']) {
                    'rosak' => UnitStatus::Penyelenggaraan,
                    'hilang' => UnitStatus::Hilang,
                    default => UnitStatus::DalamStor,
                };
                $pu->update([
                    'pulang_pada' => $now, 'keadaan_pulang' => $row['keadaan'],
                    'catatan' => $row['catatan'] ?? null, 'dipulangkan_kepada' => $me->id,
                ]);
                $pu->unit->update(['status' => $to, 'catatan' => $row['keadaan'] === 'baik' ? $pu->unit->catatan : ($row['catatan'] ?? $pu->unit->catatan)]);
                InventoriPergerakan::create([
                    'item_id' => $pu->unit->item_id, 'unit_id' => $pu->unit_id, 'jenis' => 'pulang', 'dari' => 'dipinjam',
                    'ke' => $to->value, 'pinjaman_id' => $p->id, 'user_id' => $me->id,
                    'catatan' => trim($p->kod.($row['keadaan'] !== 'baik' ? " · {$row['keadaan']}" : '').(($row['catatan'] ?? null) ? ': '.$row['catatan'] : '')),
                ]);
            }
            foreach ($data['pukal'] as $row) {
                /** @var PinjamanItem $line */
                $line = $baris->firstWhere('id', $row['barisId']);
                $line->update(['kuantiti_pulang' => $row['kuantiti'], 'selesai' => true, 'catatan_pulang' => $row['catatan'] ?? null]);
                if ($row['kuantiti'] > 0) {
                    InventoriItem::query()->whereKey($line->item_id)->increment('kuantiti', $row['kuantiti']);
                }
                $used = $line->kuantiti_keluar - $row['kuantiti'];
                InventoriPergerakan::create([
                    'item_id' => $line->item_id, 'jenis' => 'pulang', 'kuantiti' => $row['kuantiti'],
                    'pinjaman_id' => $p->id, 'user_id' => $me->id,
                    'catatan' => $p->kod.($used > 0 ? " · {$used} tidak dipulangkan (terpakai/hilang)" : '').(($row['catatan'] ?? null) ? ': '.$row['catatan'] : ''),
                ]);
            }

            $p->load('baris.item', 'baris.units');
            $done = $p->allReturned();
            if ($done) {
                $p->update(['status' => PinjamanStatus::Dipulangkan, 'dipulangkan_pada' => $now]);
            }
            AuditLog::record($me->id, 'pinjaman.pulang', 'pinjaman', $p->id, [
                'kod' => $p->kod, 'unit' => count($data['unit']), 'selesai' => $done,
            ]);

            return [];
        });

        if ($errors !== []) {
            return response()->json(['message' => $errors[0], 'errors' => ['pulang' => $errors]], 422);
        }

        return response()->json(['data' => $p->fresh(Pinjaman::WITH_DETAIL)?->toApi($me, true)]);
    }

    /** Papan "Item Bergerak Semasa": semua pinjaman yang barangnya di luar stor. */
    public function moving(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $rows = Pinjaman::query()->with(Pinjaman::WITH_DETAIL)
            ->where('cawangan_id', Event::cawanganOf($me))
            ->whereIn('status', PinjamanStatus::values(PinjamanStatus::out()))
            ->orderBy('tarikh_pulang')->get();

        return response()->json(['data' => $rows->map(fn (Pinjaman $p) => [
            ...$p->toApi($me),
            'baris' => $p->baris->filter->outstanding()->map->toApi()->values()->all(),
            'dikeluarkanPada' => $p->dikeluarkan_pada?->toIso8601String(),
        ])->values()]);
    }

    /** Pinjaman aktif bagi unit yang diimbas (untuk aliran pemulangan). */
    public function forUnit(Request $request, string $unitId): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $pu = PinjamanUnit::query()->with('baris.pinjaman')->where('unit_id', $unitId)->whereNull('pulang_pada')->latest('id')->first();
        $p = $pu?->baris->pinjaman;
        if (! $p || ! $p->canView($me)) {
            return response()->json(['error' => 'not_found', 'message' => 'Unit ini tiada dalam pinjaman aktif.'], 404);
        }

        return response()->json(['data' => ['id' => $p->id, 'kod' => $p->kod]]);
    }

    // ── Pembantu ───────────────────────────────────────────────────────────

    private function close(Request $request, string $id, PinjamanStatus $to): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $p = $this->find($me, $id);
        if (! $p) {
            return $this->notFound();
        }
        $allowed = $to === PinjamanStatus::Ditolak ? $p->canReview($me) : $p->canCancel($me);
        if (! $allowed) {
            return $this->forbidden($to === PinjamanStatus::Ditolak
                ? 'Hanya Penyelaras boleh menolak permohonan yang sedang dimohon.'
                : 'Pinjaman ini tidak boleh dibatalkan.');
        }
        $data = $request->validate(
            ['sebab' => [$to === PinjamanStatus::Ditolak ? 'required' : 'nullable', 'string', 'max:1000']],
            ['sebab.required' => 'Nyatakan sebab.'],
        );
        $p->update([
            'status' => $to, 'sebab' => $data['sebab'] ?? null,
            ...($to === PinjamanStatus::Ditolak ? ['disemak_oleh' => $me->id, 'disemak_pada' => now()] : []),
        ]);
        AuditLog::record($me->id, $to === PinjamanStatus::Ditolak ? 'pinjaman.tolak' : 'pinjaman.batal', 'pinjaman', $p->id, [
            'kod' => $p->kod, 'sebab' => $data['sebab'] ?? null,
        ]);
        if ($to === PinjamanStatus::Ditolak) {
            $this->notifyDecision($p, false, $data['sebab'] ?? null, $me);
        }

        return response()->json(['data' => $p->fresh(Pinjaman::WITH_DETAIL)?->toApi($me, true)]);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function validated(Request $request, User $me, ?string $exceptId = null): array|JsonResponse
    {
        $today = now(self::TZ)->toDateString();
        $data = $request->validate([
            'eventId' => ['nullable', 'string'],
            'tujuan' => ['nullable', 'string', 'max:500', 'required_without:eventId'],
            'tarikhAmbil' => ['required', 'date_format:Y-m-d', "after_or_equal:{$today}"],
            'tarikhPulang' => ['required', 'date_format:Y-m-d', 'after_or_equal:tarikhAmbil'],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'item' => ['required', 'array', 'min:1', 'max:50'],
            'item.*.itemId' => ['required', 'string', 'distinct'],
            'item.*.kuantiti' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'tujuan.required_without' => 'Pilih event atau nyatakan tujuan pinjaman.',
            'tarikhAmbil.after_or_equal' => 'Tarikh ambil tidak boleh sebelum hari ini.',
            'tarikhPulang.after_or_equal' => 'Tarikh pulang mesti sama atau selepas tarikh ambil.',
            'item.required' => 'Pilih sekurang-kurangnya satu item.',
            'item.min' => 'Pilih sekurang-kurangnya satu item.',
            'item.*.itemId.distinct' => 'Item yang sama dipilih dua kali.',
        ]);

        $cawangan = Event::cawanganOf($me);
        if (! empty($data['eventId'])) {
            $event = Event::query()->visibleTo($me)->find($data['eventId']);
            if (! $event || ! in_array($event->status, [EventStatus::Cadangan, EventStatus::Diluluskan], true)) {
                return $this->invalid('eventId', 'Event tidak sah (mesti cadangan atau diluluskan).');
            }
        }
        $ids = array_column($data['item'], 'itemId');
        $found = InventoriItem::query()->where('cawangan_id', $cawangan)->whereKey($ids)->count();
        if ($found !== count($ids)) {
            return $this->invalid('item', 'Ada item yang tidak wujud.');
        }

        $short = $this->shortages($data['item'], Carbon::parse($data['tarikhAmbil']), Carbon::parse($data['tarikhPulang']), $exceptId);
        if ($short !== []) {
            return response()->json([
                'error' => 'tidak_tersedia',
                'message' => 'Tidak cukup barang untuk tarikh ini: '.implode('; ', array_column($short, 'mesej')),
                'errors' => ['item' => array_column($short, 'mesej')],
                'kekurangan' => $short,
            ], 422);
        }

        return $data;
    }

    /**
     * @param  array<int, array{itemId: string, kuantiti: int}>  $lines
     * @return list<array{itemId: string, diminta: int, tersedia: int, mesej: string}>
     */
    private function shortages(array $lines, Carbon $dari, Carbon $hingga, ?string $exceptId): array
    {
        $avail = $this->ketersediaan->forItems(array_column($lines, 'itemId'), $dari, $hingga, $exceptId);
        $names = InventoriItem::query()->whereKey(array_column($lines, 'itemId'))->pluck('nama', 'id');
        $out = [];
        foreach ($lines as $l) {
            $have = $avail[$l['itemId']]['tersedia'] ?? 0;
            if ($l['kuantiti'] > $have) {
                $out[] = [
                    'itemId' => $l['itemId'], 'diminta' => (int) $l['kuantiti'], 'tersedia' => $have,
                    'mesej' => "{$names[$l['itemId']]} (diminta {$l['kuantiti']}, tersedia {$have})",
                ];
            }
        }

        return $out;
    }

    private function notifyDecision(Pinjaman $p, bool $lulus, ?string $sebab, User $me): void
    {
        $tajuk = $p->kod.' ('.($p->event->nama ?? $p->tujuan).')';
        Notifikasi::kepada([$p->pemohon], new KeputusanSemakan('pinjaman', $tajuk, $lulus, $sebab, "/pinjaman/{$p->id}", $me->name), $me->id);
    }

    private function find(User $me, string $id): ?Pinjaman
    {
        $p = Pinjaman::query()->with(Pinjaman::WITH_DETAIL)->where('cawangan_id', Event::cawanganOf($me))->find($id);

        return $p && $p->canView($me) ? $p : null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'Pinjaman tidak dijumpai.'], 404);
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json(['error' => 'forbidden', 'message' => $message], 403);
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
