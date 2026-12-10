<?php

namespace App\Http\Controllers;

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use App\Enums\JenisBahan;
use App\Enums\UserStatus;
use App\Jobs\ProsesMediaBahan;
use App\Models\AuditLog;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\User;
use App\Notifications\KeputusanSemakan;
use App\Notifications\Notifikasi;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BahanController extends Controller
{
    private const PAGE_SIZE = 24;

    public function __construct(private BahanStorage $storage) {}

    /**
     * Galeri. Tapis: q, jenis, status, eventId, daerahId, pegawaiId, kategoriId, dari/hingga (tarikh), saya=1, page.
     * Pegawai biasa hanya nampak bahan Diluluskan + bahan sendiri.
     */
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'jenis' => ['nullable', Rule::enum(JenisBahan::class)],
            'status' => ['nullable', Rule::enum(BahanStatus::class)],
            'eventId' => ['nullable', 'string', 'max:26'],
            'daerahId' => ['nullable', 'integer'],
            'pegawaiId' => ['nullable', 'string', 'max:26'],
            'kategoriId' => ['nullable', 'integer'],
            'dari' => ['nullable', 'date'],
            'hingga' => ['nullable', 'date'],
            'saya' => ['nullable', 'in:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        /** @var User $me */
        $me = $request->user();

        $query = Bahan::query()
            ->visibleTo($me)
            ->when($q['jenis'] ?? null, fn ($b, $v) => $b->where('jenis', $v))
            ->when($q['status'] ?? null, fn ($b, $v) => $b->where('status', $v), fn ($b) => $b->where('status', '!=', BahanStatus::Draf->value))
            ->when($q['eventId'] ?? null, fn ($b, $v) => $b->where('event_id', $v))
            ->when($q['daerahId'] ?? null, fn ($b, $v) => $b->where('daerah_id', $v))
            ->when($q['pegawaiId'] ?? null, fn ($b, $v) => $b->where(fn ($w) => $w
                ->where('dimuat_naik_oleh', $v)
                ->orWhereHas('pegawai', fn ($p) => $p->where('users.id', $v))))
            ->when($q['kategoriId'] ?? null, fn ($b, $v) => $b->whereHas('kategori', fn ($k) => $k->where('kategori_bahan.id', $v)))
            ->when($q['dari'] ?? null, fn ($b, $v) => $b->whereDate('tarikh', '>=', $v))
            ->when($q['hingga'] ?? null, fn ($b, $v) => $b->whereDate('tarikh', '<=', $v))
            ->when(($q['saya'] ?? null) === '1', fn ($b) => $b->where('dimuat_naik_oleh', $me->id))
            ->when(trim($q['q'] ?? ''), fn ($b, $term) => $b->where(fn ($w) => $w
                ->whereLike('tajuk', "%{$term}%")
                ->orWhereLike('keterangan', "%{$term}%")
                ->orWhereLike('tempat', "%{$term}%")
                ->orWhereHas('event', fn ($e) => $e->whereLike('nama', "%{$term}%"))));

        $page = (int) ($q['page'] ?? 1);
        $total = (clone $query)->count();
        $items = $query->with(Bahan::WITH_LIST)
            ->orderByDesc('tarikh')->orderByDesc('created_at')
            ->forPage($page, self::PAGE_SIZE)
            ->get();

        return response()->json([
            'data' => $items->map(fn (Bahan $b) => $b->toApi($me)),
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
            'total' => $total,
        ]);
    }

    /** Had saiz & jenis fail dibenarkan (untuk borang upload). */
    public function settings(): JsonResponse
    {
        $out = [];
        foreach (JenisBahan::cases() as $j) {
            $out[$j->value] = ['hadSaiz' => $j->maxBytes(), 'mime' => $j->mimes()];
        }

        return response()->json(['data' => $out]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $bahan = $this->find($id, $me);
        if (! $bahan) {
            return $this->notFound();
        }
        if ($bahan->status === BahanStatus::Diluluskan) {
            $bahan->recordAccess($me, 'paparan');
            $bahan->bil_paparan++;
        }

        return response()->json(['data' => $bahan->toApi($me, true)]);
    }

    /**
     * Cipta rekod bahan + mula upload. Pelayar kemudian PUT fail terus ke storage.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $this->validated($request, true);
        $jenis = JenisBahan::from($data['jenis']);
        $mime = strtolower($data['fail']['mime']);
        $size = (int) $data['fail']['saiz'];

        if (! $jenis->extensionFor($mime)) {
            return $this->invalid('fail.mime', 'Jenis fail ini tidak dibenarkan untuk '.$jenis->value.'.');
        }
        if ($size > $jenis->maxBytes()) {
            return $this->invalid('fail.saiz', sprintf('Saiz fail melebihi had %d MB.', $jenis->maxBytes() / 1048576));
        }
        if ($penuh = app(KuotaStoran::class)->semak($size)) {
            return $this->invalid('fail.saiz', $penuh);
        }
        $eventError = $this->checkEvent($data['eventId'] ?? null, $me);
        if ($eventError) {
            return $this->invalid('eventId', $eventError);
        }

        $bahan = new Bahan;
        $bahan->id = (string) $bahan->newUniqueId();
        $cawangan = Event::cawanganOf($me);
        $key = sprintf('%s/bahan/%s/asal.%s', $cawangan, $bahan->id, $jenis->extensionFor($mime));
        $multipart = $this->storage->isMultipart($size);
        $uploadId = $multipart ? $this->storage->createMultipart($key, $mime) : null;

        DB::transaction(function () use ($bahan, $data, $me, $cawangan, $key, $mime, $size, $uploadId) {
            $bahan->fill($this->columns($data) + [
                'cawangan_id' => $cawangan,
                'jenis' => $data['jenis'],
                'status' => BahanStatus::Draf,
                'storage_key' => $key,
                'nama_fail' => mb_substr($data['fail']['nama'], 0, 255),
                'mime' => $mime,
                'saiz' => $size,
                'upload_id' => $uploadId,
                'dimuat_naik_oleh' => $me->id,
            ])->save();
            $this->syncRelations($bahan, $data);
        });

        return response()->json([
            'data' => $bahan->fresh(Bahan::WITH_DETAIL)?->toApi($me, true),
            'upload' => $this->uploadPlan($bahan),
        ], 201);
    }

    /** Status upload (untuk sambung semula): bahagian yang sudah diterima storage. */
    public function uploadStatus(Request $request, string $id): JsonResponse
    {
        $bahan = $this->findOwnDraft($id, $request->user());
        if (! $bahan) {
            return $this->notFound();
        }

        return response()->json([
            'upload' => $this->uploadPlan($bahan),
            'selesai' => $bahan->upload_id
                ? array_map(fn ($p) => ['bahagian' => $p['bahagian'], 'saiz' => $p['saiz']], $this->storage->listParts($bahan->storage_key, $bahan->upload_id))
                : [],
        ]);
    }

    /** Presigned URL untuk bahagian tertentu (multipart) atau seluruh fail (tunggal). */
    public function uploadUrls(Request $request, string $id): JsonResponse
    {
        $bahan = $this->findOwnDraft($id, $request->user());
        if (! $bahan) {
            return $this->notFound();
        }
        if (! $bahan->upload_id) {
            return response()->json(['data' => [['bahagian' => 1, 'url' => $this->storage->presignPut($bahan->storage_key, $bahan->mime)]]]);
        }

        $count = $this->storage->partCount($bahan->saiz);
        $data = $request->validate([
            'bahagian' => ['required', 'array', 'min:1', 'max:50'],
            'bahagian.*' => ['integer', 'min:1', "max:{$count}"],
        ]);

        return response()->json(['data' => $this->storage->presignParts(
            $bahan->storage_key,
            $bahan->upload_id,
            array_values(array_unique(array_map('intval', $data['bahagian']))),
        )]);
    }

    /** Lengkapkan upload: sahkan saiz & jenis fail sebenar, hantar untuk kelulusan, proses thumbnail. */
    public function uploadComplete(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $bahan = $this->findOwnDraft($id, $me);
        if (! $bahan) {
            return $this->notFound();
        }

        if ($bahan->upload_id) {
            $parts = $this->storage->listParts($bahan->storage_key, $bahan->upload_id);
            $expected = $this->storage->partCount($bahan->saiz);
            if (count($parts) !== $expected || array_sum(array_column($parts, 'saiz')) !== $bahan->saiz) {
                return response()->json([
                    'error' => 'upload_incomplete',
                    'message' => 'Upload belum lengkap. Cuba sambung semula.',
                    'selesai' => count($parts),
                    'jumlah' => $expected,
                ], 409);
            }
            $this->storage->completeMultipart($bahan->storage_key, $bahan->upload_id, $parts);
        }

        $actual = $this->storage->size($bahan->storage_key);
        if ($actual === null || $actual !== $bahan->saiz) {
            return response()->json(['error' => 'upload_incomplete', 'message' => 'Fail belum diterima sepenuhnya. Cuba muat naik semula.'], 409);
        }

        // Jangan percaya MIME dari pelayar: semak bait pertama fail.
        $sniffed = $this->sniff($this->storage->head($bahan->storage_key));
        if (! $this->mimeMatches($bahan->jenis, $bahan->mime, $sniffed)) {
            $this->storage->delete([$bahan->storage_key]);
            $bahan->forceDelete();
            AuditLog::record($me->id, 'bahan.fail_ditolak', 'bahan', $bahan->id, ['mime' => $bahan->mime, 'sebenar' => $sniffed]);

            return response()->json([
                'error' => 'invalid_file',
                'message' => 'Kandungan fail tidak sepadan dengan jenisnya. Fail telah dibuang.',
            ], 422);
        }

        $bahan->update([
            'upload_id' => null,
            'status' => BahanStatus::Menunggu,
            'dihantar_pada' => now(),
            'media_status' => $this->needsProcessing($bahan) ? 'menunggu' : 'tiada',
        ]);
        if ($bahan->media_status === 'menunggu') {
            ProsesMediaBahan::dispatch($bahan->id)->onConnection(config('bahan.queue_connection'));
        }

        AuditLog::record($me->id, 'bahan.muat_naik', 'bahan', $bahan->id, [
            'tajuk' => $bahan->tajuk, 'jenis' => $bahan->jenis->value, 'saiz' => $bahan->saiz,
        ]);

        return response()->json(['data' => $bahan->fresh(Bahan::WITH_DETAIL)?->toApi($me, true)]);
    }

    /** Batal upload (draf): buang bahagian yang sudah dimuat naik. */
    public function uploadAbort(Request $request, string $id): JsonResponse
    {
        $bahan = $this->findOwnDraft($id, $request->user());
        if (! $bahan) {
            return $this->notFound();
        }
        $this->purge($bahan);

        return response()->json(['ok' => true]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $bahan = $this->find($id, $me);
        if (! $bahan) {
            return $this->notFound();
        }
        if (! $bahan->canEdit($me)) {
            return $this->forbidden('Bahan ini tidak boleh disunting.');
        }
        $data = $this->validated($request, false);
        $eventError = ($data['eventId'] ?? null) !== $bahan->event_id ? $this->checkEvent($data['eventId'] ?? null, $me) : null;
        if ($eventError) {
            return $this->invalid('eventId', $eventError);
        }

        $resubmit = $bahan->status === BahanStatus::Ditolak;
        DB::transaction(function () use ($bahan, $data, $resubmit) {
            $bahan->fill($this->columns($data));
            if ($resubmit) {
                $bahan->fill(['status' => BahanStatus::Menunggu, 'sebab' => null, 'disemak_oleh' => null, 'disemak_pada' => null, 'dihantar_pada' => now()]);
            }
            $bahan->save();
            $this->syncRelations($bahan, $data);
        });

        AuditLog::record($me->id, 'bahan.kemaskini', 'bahan', $bahan->id, ['tajuk' => $bahan->tajuk, 'hantarSemula' => $resubmit]);

        return response()->json(['data' => $bahan->fresh(Bahan::WITH_DETAIL)?->toApi($me, true)]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->review($request, $id, BahanStatus::Diluluskan);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->review($request, $id, BahanStatus::Ditolak);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $bahan = $this->find($id, $me);
        if (! $bahan) {
            return $this->notFound();
        }
        if (! $bahan->canDelete($me)) {
            return $this->forbidden('Bahan ini tidak boleh dipadam.');
        }

        if ($bahan->status === BahanStatus::Draf) {
            $this->purge($bahan);
        } else {
            // Soft delete: fail kekal dalam storage untuk tujuan audit.
            $bahan->delete();
        }
        AuditLog::record($me->id, 'bahan.padam', 'bahan', $bahan->id, ['tajuk' => $bahan->tajuk, 'status' => $bahan->status->value]);

        return response()->json(['ok' => true]);
    }

    /** Muat turun fail asal → ubah hala ke signed URL bertempoh. */
    public function download(Request $request, string $id): RedirectResponse|JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $bahan = $this->find($id, $me);
        if (! $bahan || ! $bahan->hasFile()) {
            return $this->notFound();
        }
        $bahan->recordAccess($me, 'muat_turun');
        if ($bahan->status === BahanStatus::Diluluskan) {
            AuditLog::record($me->id, 'bahan.muat_turun', 'bahan', $bahan->id, ['tajuk' => $bahan->tajuk]);
        }

        return redirect()->away($this->storage->presignGet($bahan->storage_key, $bahan->downloadName()));
    }

    private function review(Request $request, string $id, BahanStatus $to): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $bahan = $this->find($id, $me);
        if (! $bahan) {
            return $this->notFound();
        }
        if (! Bahan::isApprover($me)) {
            return $this->forbidden('Hanya Penyelaras Kesedaran boleh menyemak bahan.');
        }
        if (! $bahan->canReview($me)) {
            return response()->json(['error' => 'invalid_state', 'message' => 'Bahan ini tidak menunggu kelulusan.'], 409);
        }
        $data = $to === BahanStatus::Ditolak
            ? $request->validate(['sebab' => ['required', 'string', 'max:1000']], ['sebab.required' => 'Nyatakan sebab penolakan.'])
            : [];

        $bahan->update([
            'status' => $to,
            'sebab' => $data['sebab'] ?? null,
            'disemak_oleh' => $me->id,
            'disemak_pada' => now(),
        ]);
        AuditLog::record($me->id, $to === BahanStatus::Diluluskan ? 'bahan.lulus' : 'bahan.tolak', 'bahan', $bahan->id, array_filter([
            'tajuk' => $bahan->tajuk, 'sebab' => $data['sebab'] ?? null,
        ]));
        Notifikasi::kepada([User::find($bahan->dimuat_naik_oleh)], new KeputusanSemakan(
            'bahan', $bahan->tajuk, $to === BahanStatus::Diluluskan, $data['sebab'] ?? null, "/bahan/{$bahan->id}", $me->name,
        ), $me->id);

        return response()->json(['data' => $bahan->fresh(Bahan::WITH_DETAIL)?->toApi($me, true)]);
    }

    private function find(string $id, User $me): ?Bahan
    {
        $bahan = Bahan::query()->with(Bahan::WITH_DETAIL)->where('cawangan_id', Event::cawanganOf($me))->find($id);

        return $bahan && $bahan->canView($me) ? $bahan : null;
    }

    private function findOwnDraft(string $id, mixed $me): ?Bahan
    {
        /** @var User $me */
        return Bahan::query()
            ->where('cawangan_id', Event::cawanganOf($me))
            ->where('dimuat_naik_oleh', $me->id)
            ->where('status', BahanStatus::Draf->value)
            ->find($id);
    }

    /** Buang draf sepenuhnya (rekod + fail). */
    private function purge(Bahan $bahan): void
    {
        if ($bahan->upload_id) {
            $this->storage->abortMultipart($bahan->storage_key, $bahan->upload_id);
        }
        $this->storage->delete([$bahan->storage_key]);
        $bahan->forceDelete();
    }

    /** @return array<string, mixed> */
    private function uploadPlan(Bahan $bahan): array
    {
        return [
            'mod' => $bahan->upload_id ? 'multipart' : 'tunggal',
            'saizBahagian' => $this->storage->partSize(),
            'bilBahagian' => $bahan->upload_id ? $this->storage->partCount($bahan->saiz) : 1,
        ];
    }

    private function needsProcessing(Bahan $bahan): bool
    {
        return str_starts_with($bahan->mime, 'image/') || str_starts_with($bahan->mime, 'video/');
    }

    /** Kenal pasti MIME dari bait pertama (magic bytes). */
    private function sniff(string $bytes): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->buffer($bytes);

        // HEIC/HEIF: libmagic lama tak kenal; semak brand ftyp.
        if (substr($bytes, 4, 4) === 'ftyp') {
            $brand = substr($bytes, 8, 4);
            if (in_array($brand, ['heic', 'heix', 'hevc', 'heim', 'heis', 'mif1', 'msf1'], true)) {
                return 'image/heic';
            }
        }

        return $mime;
    }

    private function mimeMatches(JenisBahan $jenis, string $declared, string $sniffed): bool
    {
        $family = fn (string $m) => match (true) {
            str_starts_with($m, 'image/') => 'image',
            str_starts_with($m, 'video/'), $m === 'application/mp4' => 'video',
            $m === 'application/pdf' => 'pdf',
            default => $m,
        };
        if ($family($declared) !== $family($sniffed)) {
            return false;
        }
        // Gambar: mesti format raster yang dibenarkan (tolak SVG/HTML yang menyamar).
        if ($family($sniffed) === 'image') {
            return $jenis->extensionFor($sniffed) !== null || in_array($sniffed, ['image/heif', 'image/avif'], true);
        }

        // Bekas video (mp4/mov/3gp/mkv/webm) sering dikesan sebagai satu sama lain; cukup keluarga sama.
        return true;
    }

    private function checkEvent(?string $eventId, User $me): ?string
    {
        if (! $eventId) {
            return null;
        }
        $event = Event::query()->visibleTo($me)->find($eventId);
        if (! $event) {
            return 'Event tidak dijumpai.';
        }
        if (! in_array($event->status, [EventStatus::Diluluskan, EventStatus::Selesai], true)) {
            return 'Bahan hanya boleh dipautkan kepada event yang diluluskan atau selesai.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $activeUser = Rule::exists('users', 'id')->where('status', UserStatus::Aktif->value);

        return $request->validate([
            'tajuk' => ['required', 'string', 'max:200'],
            'jenis' => $creating ? ['required', Rule::enum(JenisBahan::class)] : ['prohibited'],
            'keterangan' => ['nullable', 'string', 'max:5000'],
            'eventId' => ['nullable', 'string', 'max:26'],
            'tarikh' => ['required', 'date_format:Y-m-d'],
            'daerahId' => ['required', 'integer', Rule::exists('daerah', 'id')],
            'lokasiId' => ['nullable', 'integer', Rule::exists('lokasi', 'id')],
            'tempat' => ['nullable', 'string', 'max:300'],
            'kebenaranGambar' => ['nullable', 'boolean'],
            'pegawaiIds' => ['nullable', 'array', 'max:50'],
            'pegawaiIds.*' => ['string', $activeUser],
            'kategoriIds' => ['required', 'array', 'min:1', 'max:10'],
            'kategoriIds.*' => ['integer', Rule::exists('kategori_bahan', 'id')->where('aktif', true)],
            'fail' => $creating ? ['required', 'array'] : ['prohibited'],
            'fail.nama' => $creating ? ['required', 'string', 'max:255'] : [],
            'fail.saiz' => $creating ? ['required', 'integer', 'min:1'] : [],
            'fail.mime' => $creating ? ['required', 'string', 'max:100'] : [],
        ], [
            'tajuk.required' => 'Isi tajuk bahan.',
            'jenis.required' => 'Pilih jenis bahan.',
            'tarikh.required' => 'Isi tarikh.',
            'daerahId.required' => 'Pilih daerah.',
            'kategoriIds.required' => 'Pilih sekurang-kurangnya satu topik.',
            'kategoriIds.min' => 'Pilih sekurang-kurangnya satu topik.',
            'pegawaiIds.*.exists' => 'Pegawai terlibat mesti pegawai aktif.',
            'fail.required' => 'Pilih fail untuk dimuat naik.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        return [
            'tajuk' => trim($data['tajuk']),
            'keterangan' => $data['keterangan'] ?? null,
            'event_id' => $data['eventId'] ?? null,
            'tarikh' => $data['tarikh'],
            'daerah_id' => $data['daerahId'],
            'lokasi_id' => $data['lokasiId'] ?? null,
            'tempat' => ($data['lokasiId'] ?? null) ? null : ($data['tempat'] ?? null),
            'kebenaran_gambar' => $data['kebenaranGambar'] ?? null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function syncRelations(Bahan $bahan, array $data): void
    {
        $bahan->pegawai()->sync(array_values(array_unique($data['pegawaiIds'] ?? [])));
        $bahan->kategori()->sync(array_values(array_unique(array_map('intval', $data['kategoriIds']))));
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'Bahan tidak dijumpai.'], 404);
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json(['error' => 'forbidden', 'message' => $message], 403);
    }
}
