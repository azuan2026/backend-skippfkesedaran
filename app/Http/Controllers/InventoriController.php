<?php

namespace App\Http\Controllers;

use App\Enums\JenisItem;
use App\Enums\UnitStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\InventoriItem;
use App\Models\InventoriPergerakan;
use App\Models\InventoriUnit;
use App\Models\KategoriInventori;
use App\Models\User;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Inventori stor (Fasa 2): semua pegawai boleh lihat; Pengurus Stor / Superadmin urus.
 */
class InventoriController extends Controller
{
    private const PAGE_SIZE = 24;

    public function index(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'kategoriId' => ['nullable', 'integer'],
            'jenis' => ['nullable', Rule::enum(JenisItem::class)],
            'status' => ['nullable', Rule::in(['tersedia', 'dipinjam', 'penyelenggaraan', 'hilang'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = InventoriItem::query()->with('kategori')->withUnitCounts()
            ->where('cawangan_id', Event::cawanganOf($me))
            ->when($f['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $q->where(fn (Builder $w) => $w->where('nama', 'ilike', $like)
                    ->orWhere('kod', 'ilike', $like)
                    ->orWhere('lokasi_simpanan', 'ilike', $like)
                    ->orWhereHas('units', fn (Builder $u) => $u->where('kod', 'ilike', $like)));
            })
            ->when($f['kategoriId'] ?? null, fn (Builder $q, int $id) => $q->where('kategori_inventori_id', $id))
            ->when($f['jenis'] ?? null, fn (Builder $q, string $j) => $q->where('jenis', $j))
            ->when($f['status'] ?? null, function (Builder $q, string $status) {
                if ($status === 'tersedia') {
                    $q->where(fn (Builder $w) => $w
                        ->where(fn (Builder $p) => $p->where('jenis', JenisItem::Pukal->value)->where('kuantiti', '>', 0))
                        ->orWhereHas('units', fn (Builder $u) => $u->where('status', UnitStatus::DalamStor->value)));
                } else {
                    $q->whereHas('units', fn (Builder $u) => $u->where('status', $status));
                }
            });

        $total = (clone $query)->count();
        $page = (int) ($f['page'] ?? 1);
        $rows = $query->orderBy('kod')->forPage($page, self::PAGE_SIZE)->get();

        return response()->json([
            'data' => $rows->map(fn (InventoriItem $i) => $i->toApi($me))->values(),
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
            'total' => $total,
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        $item->load(['kategori', 'units']);

        return response()->json(['data' => $item->toApi($me, true)]);
    }

    /** Sejarah pergerakan item (terbaru dahulu). */
    public function history(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        $rows = $item->pergerakan()->with(['unit', 'user'])->limit(200)->get();

        return response()->json(['data' => $rows->map->toApi()->values()]);
    }

    /** Selesaikan kod yang diimbas (item atau unit) → id. */
    public function resolve(Request $request, string $kod): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $kod = strtoupper(trim($kod));
        $cawangan = Event::cawanganOf($me);

        $unit = InventoriUnit::query()->with('item')->where('kod', $kod)
            ->whereHas('item', fn (Builder $q) => $q->where('cawangan_id', $cawangan))->first();
        if ($unit) {
            return response()->json(['data' => ['itemId' => $unit->item_id, 'unitId' => $unit->id, 'kod' => $unit->kod]]);
        }
        $item = InventoriItem::query()->where('cawangan_id', $cawangan)->where('kod', $kod)->first();
        if ($item) {
            return response()->json(['data' => ['itemId' => $item->id, 'unitId' => null, 'kod' => $item->kod]]);
        }

        return response()->json(['error' => 'not_found', 'message' => "Kod {$kod} tidak dijumpai."], 404);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $request->validate($this->rules(false), $this->messages());
        $jenis = JenisItem::from($data['jenis']);
        $count = (int) ($data['kuantiti'] ?? 0);
        if ($jenis === JenisItem::Berunit && $count > (int) config('inventori.max_unit_sekali')) {
            return $this->invalid('kuantiti', 'Maksimum '.config('inventori.max_unit_sekali').' unit sekali daftar.');
        }

        $item = DB::transaction(function () use ($me, $data, $jenis, $count) {
            $item = $this->create($me, $data, $jenis, $count);
            AuditLog::record($me->id, 'inventori.cipta', 'inventori_item', $item->id, ['kod' => $item->kod, 'nama' => $item->nama]);

            return $item;
        });
        $item->load(['kategori', 'units']);

        return response()->json(['data' => $item->toApi($me, true)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        $data = $request->validate($this->rules(true), $this->messages());
        $before = $item->only(['nama', 'kategori_inventori_id', 'lokasi_simpanan', 'nilai', 'keterangan']);
        $item->fill($this->columns($data))->save();
        $changes = array_intersect_key($item->getChanges(), $before);
        if ($changes !== []) {
            AuditLog::record($me->id, 'inventori.kemaskini', 'inventori_item', $item->id, [
                'dari' => array_intersect_key($before, $changes), 'ke' => $changes,
            ]);
        }
        $item->load(['kategori', 'units']);

        return response()->json(['data' => $item->toApi($me, true)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        if ($item->units()->where('status', UnitStatus::Dipinjam->value)->exists()) {
            return response()->json(['error' => 'conflict', 'message' => 'Item ini sedang dipinjam.'], 409);
        }
        $item->delete();
        AuditLog::record($me->id, 'inventori.padam', 'inventori_item', $item->id, ['kod' => $item->kod, 'nama' => $item->nama]);

        return response()->json(['ok' => true]);
    }

    /** Tambah unit kepada item berunit. */
    public function addUnits(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        if ($item->jenis !== JenisItem::Berunit) {
            return $this->invalid('bilangan', 'Item pukal tiada unit. Guna pelarasan stok.');
        }
        $data = $request->validate(
            ['bilangan' => ['required', 'integer', 'min:1', 'max:'.config('inventori.max_unit_sekali')]],
            ['bilangan.required' => 'Bilangan unit diperlukan.'],
        );
        DB::transaction(fn () => $item->addUnits((int) $data['bilangan'], $me->id));
        AuditLog::record($me->id, 'inventori.unit_tambah', 'inventori_item', $item->id, ['bilangan' => $data['bilangan']]);
        $item->load(['kategori', 'units']);

        return response()->json(['data' => $item->toApi($me, true)]);
    }

    /** Tukar status unit secara manual (penyelenggaraan, hilang, dilupus, kembali ke stor). */
    public function updateUnit(Request $request, string $unitId): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $unit = InventoriUnit::query()->with('item')->find($unitId);
        if (! $unit || $unit->item->cawangan_id !== Event::cawanganOf($me)) {
            return $this->notFound();
        }
        $data = $request->validate([
            'status' => ['required', Rule::in(array_map(fn ($s) => $s->value, UnitStatus::manual()))],
            'catatan' => ['nullable', 'string', 'max:500'],
        ], ['status.in' => 'Status tidak sah.']);

        if ($unit->status === UnitStatus::Dipinjam) {
            return response()->json([
                'error' => 'conflict', 'message' => 'Unit sedang dipinjam. Rekod pemulangan melalui pinjaman.',
            ], 409);
        }

        $from = $unit->status;
        $to = UnitStatus::from($data['status']);
        DB::transaction(function () use ($unit, $from, $to, $data, $me) {
            $unit->fill(['status' => $to, 'catatan' => $data['catatan'] ?? $unit->catatan])->save();
            if ($from !== $to) {
                InventoriPergerakan::create([
                    'item_id' => $unit->item_id, 'unit_id' => $unit->id, 'jenis' => 'status',
                    'dari' => $from->value, 'ke' => $to->value, 'catatan' => $data['catatan'] ?? null, 'user_id' => $me->id,
                ]);
                AuditLog::record($me->id, 'inventori.unit_status', 'inventori_unit', $unit->id, [
                    'kod' => $unit->kod, 'dari' => $from->value, 'ke' => $to->value,
                ]);
            }
        });

        return response()->json(['data' => $unit->fresh()?->toApi()]);
    }

    /** Pelarasan stok item pukal (+ tambah stok, − rosak/hilang/terpakai). */
    public function adjustStock(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        if ($item->jenis !== JenisItem::Pukal) {
            return $this->invalid('perubahan', 'Hanya untuk item pukal.');
        }
        $data = $request->validate([
            'perubahan' => ['required', 'integer', 'not_in:0', 'between:-100000,100000'],
            'catatan' => ['required', 'string', 'max:500'],
        ], [
            'perubahan.not_in' => 'Perubahan tidak boleh 0.',
            'catatan.required' => 'Nyatakan sebab pelarasan.',
        ]);

        $result = DB::transaction(function () use ($item, $data, $me) {
            $locked = InventoriItem::query()->lockForUpdate()->findOrFail($item->id);
            $new = $locked->kuantiti + (int) $data['perubahan'];
            if ($new < 0) {
                return null;
            }
            $from = $locked->kuantiti;
            $locked->update(['kuantiti' => $new]);
            InventoriPergerakan::create([
                'item_id' => $locked->id, 'jenis' => 'stok', 'kuantiti' => (int) $data['perubahan'],
                'dari' => (string) $from, 'ke' => (string) $new, 'catatan' => $data['catatan'], 'user_id' => $me->id,
            ]);
            AuditLog::record($me->id, 'inventori.stok', 'inventori_item', $locked->id, [
                'dari' => $from, 'ke' => $new, 'catatan' => $data['catatan'],
            ]);

            return $locked;
        });
        if (! $result) {
            return $this->invalid('perubahan', "Stok tidak mencukupi (ada {$item->kuantiti}).");
        }
        $result->load('kategori');

        return response()->json(['data' => $result->toApi($me, true)]);
    }

    public function uploadImage(Request $request, string $id, BahanStorage $storage): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        $request->validate(
            ['gambar' => ['required', 'file', 'max:'.(config('inventori.gambar_had_mb') * 1024)]],
            ['gambar.required' => 'Pilih gambar.', 'gambar.max' => 'Gambar melebihi '.config('inventori.gambar_had_mb').' MB.'],
        );
        $file = $request->file('gambar');
        $path = $file->getRealPath();
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! in_array($mime, config('inventori.gambar_mime'), true)) {
            return $this->invalid('gambar', 'Format gambar tidak disokong (JPG, PNG atau WEBP sahaja).');
        }
        if ($penuh = app(KuotaStoran::class)->semak((int) $file->getSize())) {
            return $this->invalid('gambar', $penuh);
        }

        $dir = sys_get_temp_dir().'/inv-'.Str::random(12);
        mkdir($dir);
        try {
            $manager = new ImageManager(new Driver);
            $main = "{$dir}/gambar.jpg";
            $thumb = "{$dir}/thumb.jpg";
            $manager->decodePath($path)->scaleDown(config('inventori.gambar_max_px'), config('inventori.gambar_max_px'))
                ->encode(new JpegEncoder(quality: 82))->save($main);
            $manager->decodePath($main)->scaleDown(config('inventori.thumbnail_max_px'), config('inventori.thumbnail_max_px'))
                ->encode(new JpegEncoder(quality: 78))->save($thumb);

            $base = "inventori/{$item->id}/".Str::lower((string) Str::ulid());
            $storage->upload($main, "{$base}.jpg", 'image/jpeg');
            $storage->upload($thumb, "{$base}-thumb.jpg", 'image/jpeg');
        } catch (Throwable $e) {
            report($e);

            return $this->invalid('gambar', 'Gambar tidak dapat diproses. Cuba gambar lain.');
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }

        $old = [$item->gambar_key, $item->thumbnail_key];
        $item->update(['gambar_key' => "{$base}.jpg", 'thumbnail_key' => "{$base}-thumb.jpg"]);
        $storage->delete($old);
        AuditLog::record($me->id, 'inventori.gambar', 'inventori_item', $item->id);
        $item->load(['kategori', 'units']);

        return response()->json(['data' => $item->toApi($me, true)]);
    }

    public function deleteImage(Request $request, string $id, BahanStorage $storage): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $item = $this->find($me, $id);
        if (! $item) {
            return $this->notFound();
        }
        $storage->delete([$item->gambar_key, $item->thumbnail_key]);
        $item->update(['gambar_key' => null, 'thumbnail_key' => null]);
        $item->load(['kategori', 'units']);

        return response()->json(['data' => $item->toApi($me, true)]);
    }

    /** Data label QR untuk item dipilih (item pukal: satu label; berunit: satu label setiap unit aktif). */
    public function labels(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['string']]);
        $items = InventoriItem::query()->with(['kategori', 'units'])
            ->where('cawangan_id', Event::cawanganOf($me))->whereKey($data['ids'])->orderBy('kod')->get();

        $labels = [];
        foreach ($items as $item) {
            $units = $item->units->filter(fn (InventoriUnit $u) => $u->status !== UnitStatus::Dilupus);
            if ($item->jenis === JenisItem::Berunit && $units->isNotEmpty()) {
                foreach ($units as $u) {
                    $labels[] = ['kod' => $u->kod, 'nama' => $item->nama, 'kategori' => $item->kategori?->nama];
                }
            } else {
                $labels[] = ['kod' => $item->kod, 'nama' => $item->nama, 'kategori' => $item->kategori?->nama];
            }
        }

        return response()->json(['data' => $labels]);
    }

    /**
     * Import pukal dari hamparan (baris sudah dihurai oleh frontend).
     * `simpan: false` = semak sahaja. Semua atau tiada: jika ada ralat, tiada apa disimpan.
     */
    public function import(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $max = (int) config('inventori.import_max_baris');
        $payload = $request->validate([
            'baris' => ['required', 'array', 'min:1', "max:{$max}"],
            'baris.*' => ['array'],
            'simpan' => ['required', 'boolean'],
            'kategoriBaharu' => ['sometimes', 'boolean'],
        ], ['baris.max' => "Maksimum {$max} baris sekali import.", 'baris.min' => 'Tiada baris untuk diimport.']);

        $kategori = KategoriInventori::query()->pluck('id', 'nama')
            ->mapWithKeys(fn ($id, $nama) => [mb_strtolower(trim((string) $nama)) => (int) $id])->all();
        $createMissing = (bool) ($payload['kategoriBaharu'] ?? false);

        $rows = [];
        $errors = [];
        $missing = [];
        foreach ($payload['baris'] as $i => $raw) {
            $line = $i + 2; // baris 1 = tajuk lajur
            $r = $this->parseRow($raw);
            $rowErrors = [];
            if ($r['nama'] === '') {
                $rowErrors[] = 'Nama kosong';
            }
            if ($r['jenis'] === null) {
                $rowErrors[] = 'Jenis mesti "berunit" atau "pukal"';
            }
            if ($r['kuantiti'] === null || $r['kuantiti'] < 0) {
                $rowErrors[] = 'Kuantiti mesti nombor 0 atau lebih';
            } elseif ($r['jenis'] === JenisItem::Berunit && $r['kuantiti'] > (int) config('inventori.max_unit_sekali')) {
                $rowErrors[] = 'Terlalu banyak unit (maks '.config('inventori.max_unit_sekali').')';
            }
            if ($r['nilai'] === false) {
                $rowErrors[] = 'Nilai bukan nombor';
            }
            $key = mb_strtolower($r['kategori']);
            if ($r['kategori'] === '') {
                $rowErrors[] = 'Kategori kosong';
            } elseif (! isset($kategori[$key])) {
                if ($createMissing) {
                    $missing[$key] = $r['kategori'];
                } else {
                    $rowErrors[] = "Kategori \"{$r['kategori']}\" tiada";
                }
            }
            if ($rowErrors !== []) {
                $errors[] = ['baris' => $line, 'nama' => $r['nama'], 'mesej' => implode('; ', $rowErrors)];
            }
            $rows[] = $r;
        }

        $summary = [
            'jumlahBaris' => count($rows),
            'ralat' => $errors,
            'kategoriBaharu' => array_values($missing),
            'unit' => array_sum(array_map(fn ($r) => $r['jenis'] === JenisItem::Berunit ? (int) $r['kuantiti'] : 0, $rows)),
            'dicipta' => 0,
            'kategoriSah' => KategoriInventori::query()->where('aktif', true)->orderBy('nama')->pluck('nama')->all(),
        ];
        if ($errors !== [] || ! $payload['simpan']) {
            return response()->json(['data' => $summary], $errors !== [] && $payload['simpan'] ? 422 : 200);
        }

        $created = DB::transaction(function () use ($rows, $missing, $kategori, $me) {
            $now = now();
            foreach ($missing as $key => $nama) {
                $kategori[$key] = (int) DB::table('kategori_inventori')->insertGetId([
                    'nama' => $nama, 'aktif' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $n = 0;
            foreach ($rows as $r) {
                /** @var JenisItem $jenis */
                $jenis = $r['jenis'];
                $this->create($me, [
                    'nama' => $r['nama'], 'kategoriId' => $kategori[mb_strtolower($r['kategori'])],
                    'lokasiSimpanan' => $r['lokasi'] ?: null, 'nilai' => $r['nilai'], 'keterangan' => $r['keterangan'] ?: null,
                ], $jenis, (int) $r['kuantiti'], 'import');
                $n++;
            }

            return $n;
        });
        AuditLog::record($me->id, 'inventori.import', 'inventori_item', null, [
            'bilangan' => $created, 'kategoriBaharu' => array_values($missing),
        ]);
        $summary['dicipta'] = $created;

        return response()->json(['data' => $summary], 201);
    }

    // ── Pembantu ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(User $me, array $data, JenisItem $jenis, int $count, string $jenisPergerakan = 'daftar'): InventoriItem
    {
        $cawangan = Event::cawanganOf($me);
        $item = InventoriItem::create([
            ...$this->columns($data),
            'cawangan_id' => $cawangan,
            'kod' => InventoriItem::nextKod($cawangan),
            'jenis' => $jenis,
            'kuantiti' => $jenis === JenisItem::Pukal ? $count : 0,
            'dicipta_oleh' => $me->id,
        ]);
        if ($jenis === JenisItem::Berunit) {
            $item->addUnits($count, $me->id, $jenisPergerakan);
        } else {
            InventoriPergerakan::create([
                'item_id' => $item->id, 'jenis' => $jenisPergerakan, 'kuantiti' => $count, 'user_id' => $me->id,
            ]);
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{nama: string, kategori: string, jenis: JenisItem|null, kuantiti: int|null, lokasi: string, nilai: string|null|false, keterangan: string}
     */
    private function parseRow(array $raw): array
    {
        $s = fn (string $k) => trim((string) ($raw[$k] ?? ''));
        $jenis = match (mb_strtolower($s('jenis'))) {
            'berunit', 'unit', 'u' => JenisItem::Berunit,
            'pukal', 'p', 'kuantiti' => JenisItem::Pukal,
            default => null,
        };
        $qty = $s('kuantiti');
        $nilai = str_replace([',', 'RM', 'rm', ' '], '', $s('nilai'));

        return [
            'nama' => mb_substr($s('nama'), 0, 200),
            'kategori' => mb_substr($s('kategori'), 0, 200),
            'jenis' => $jenis,
            'kuantiti' => $qty === '' ? ($jenis === JenisItem::Berunit ? 1 : null) : (ctype_digit($qty) ? (int) $qty : null),
            'lokasi' => mb_substr($s('lokasiSimpanan'), 0, 200),
            'nilai' => $nilai === '' ? null : (is_numeric($nilai) && (float) $nilai >= 0 ? number_format((float) $nilai, 2, '.', '') : false),
            'keterangan' => mb_substr($s('keterangan'), 0, 2000),
        ];
    }

    private function find(User $me, string $id): ?InventoriItem
    {
        return InventoriItem::query()->where('cawangan_id', Event::cawanganOf($me))->find($id);
    }

    /** @return array<string, mixed> */
    private function rules(bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $rules = [
            'nama' => [$req, 'string', 'max:200'],
            'kategoriId' => [$req, 'integer', Rule::exists('kategori_inventori', 'id')->where('aktif', true)],
            'lokasiSimpanan' => ['sometimes', 'nullable', 'string', 'max:200'],
            'nilai' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'keterangan' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
        if (! $partial) {
            $rules['jenis'] = ['required', Rule::enum(JenisItem::class)];
            $rules['kuantiti'] = ['required', 'integer', 'min:0', 'max:1000000'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'nama.required' => 'Nama item diperlukan.',
            'kategoriId.required' => 'Pilih kategori.',
            'kategoriId.exists' => 'Kategori tidak sah.',
            'jenis.required' => 'Pilih jenis item.',
            'kuantiti.required' => 'Kuantiti diperlukan.',
            'kuantiti.min' => 'Kuantiti tidak boleh negatif.',
            'nilai.numeric' => 'Nilai mesti nombor.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        $map = [
            'nama' => 'nama', 'kategoriId' => 'kategori_inventori_id', 'lokasiSimpanan' => 'lokasi_simpanan',
            'nilai' => 'nilai', 'keterangan' => 'keterangan',
        ];
        $out = [];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $data)) {
                $out[$col] = $data[$in];
            }
        }

        return $out;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'Item tidak dijumpai.'], 404);
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
