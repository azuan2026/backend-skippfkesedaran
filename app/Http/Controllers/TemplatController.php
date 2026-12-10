<?php

namespace App\Http\Controllers;

use App\Enums\KategoriTemplat;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Templat;
use App\Models\TemplatVersi;
use App\Models\User;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Repositori templat dokumen (Fasa 2). Penyelaras & Superadmin urus; semua pengguna aktif muat turun.
 */
class TemplatController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'kategori' => ['nullable', Rule::enum(KategoriTemplat::class)],
        ]);

        $rows = Templat::query()->with('semasa.user')
            ->where('cawangan_id', Event::cawanganOf($me))
            ->when($f['kategori'] ?? null, fn (Builder $q, string $k) => $q->where('kategori', $k))
            ->when($f['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $q->where(fn (Builder $w) => $w->where('tajuk', 'ilike', $like)->orWhere('keterangan', 'ilike', $like));
            })
            ->orderBy('kategori')->orderBy('tajuk')->get();

        return response()->json([
            'data' => $rows->map(fn (Templat $t) => $t->toApi($me))->values(),
            'kebenaran' => ['urus' => Templat::canManage($me)],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $t = $this->find($me, $id);

        return $t ? response()->json(['data' => $t->toApi($me, true)]) : $this->notFound();
    }

    public function store(Request $request, BahanStorage $storage): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $request->validate($this->metaRules() + $this->fileRules(), $this->messages());
        $file = $request->file('fail');
        if ($err = $this->checkFile($file)) {
            return $err;
        }

        $t = DB::transaction(function () use ($me, $data, $file, $storage) {
            $t = Templat::create([
                'cawangan_id' => Event::cawanganOf($me),
                'tajuk' => $data['tajuk'],
                'kategori' => $data['kategori'],
                'keterangan' => $data['keterangan'] ?? null,
                'versi' => 1,
                'dicipta_oleh' => $me->id,
            ]);
            $this->storeVersion($t, 1, $file, $data['catatan'] ?? null, $me, $storage);
            AuditLog::record($me->id, 'templat.cipta', 'templat', $t->id, ['tajuk' => $t->tajuk]);

            return $t;
        });

        return response()->json(['data' => $this->fresh($t)->toApi($me, true)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $t = $this->find($me, $id);
        if (! $t) {
            return $this->notFound();
        }
        $data = $request->validate($this->metaRules(), $this->messages());
        $t->update(['tajuk' => $data['tajuk'], 'kategori' => $data['kategori'], 'keterangan' => $data['keterangan'] ?? null]);
        AuditLog::record($me->id, 'templat.kemaskini', 'templat', $t->id, ['tajuk' => $t->tajuk]);

        return response()->json(['data' => $this->fresh($t)->toApi($me, true)]);
    }

    /** Muat naik versi baharu. */
    public function addVersion(Request $request, string $id, BahanStorage $storage): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $t = $this->find($me, $id);
        if (! $t) {
            return $this->notFound();
        }
        $data = $request->validate($this->fileRules(), $this->messages());
        $file = $request->file('fail');
        if ($err = $this->checkFile($file)) {
            return $err;
        }

        DB::transaction(function () use ($t, $file, $data, $me, $storage) {
            $locked = Templat::query()->lockForUpdate()->findOrFail($t->id);
            $n = $locked->versi + 1;
            $this->storeVersion($locked, $n, $file, $data['catatan'] ?? null, $me, $storage);
            $locked->update(['versi' => $n]);
            AuditLog::record($me->id, 'templat.versi', 'templat', $t->id, ['tajuk' => $t->tajuk, 'versi' => $n]);
        });

        return response()->json(['data' => $this->fresh($t)->toApi($me, true)]);
    }

    /** URL muat turun bertandatangan (versi terkini atau ?versi=n). */
    public function download(Request $request, string $id, BahanStorage $storage): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $t = $this->find($me, $id);
        if (! $t) {
            return $this->notFound();
        }
        $n = (int) $request->query('versi', (string) $t->versi);
        $v = $t->semuaVersi->firstWhere('versi', $n);
        if (! $v) {
            return response()->json(['error' => 'not_found', 'message' => 'Versi tidak dijumpai.'], 404);
        }
        $t->timestamps = false;
        $t->increment('muat_turun');

        $name = Str::limit(preg_replace('/[\\\\\/:*?"<>|]+/', '', $t->tajuk) ?? 'templat', 120, '').
            ($n > 1 ? " v{$n}" : '').'.'.$v->extension();

        return response()->json(['data' => ['url' => $storage->presignGet($v->storage_key, $name, $v->mime), 'namaFail' => $name]]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $t = $this->find($me, $id);
        if (! $t) {
            return $this->notFound();
        }
        // Soft delete: fail dikekalkan untuk audit.
        $t->delete();
        AuditLog::record($me->id, 'templat.padam', 'templat', $t->id, ['tajuk' => $t->tajuk]);

        return response()->json(['ok' => true]);
    }

    // ── Pembantu ───────────────────────────────────────────────────────────

    /** @return array<string, list<mixed>> */
    private function metaRules(): array
    {
        return [
            'tajuk' => ['required', 'string', 'max:200'],
            'kategori' => ['required', Rule::enum(KategoriTemplat::class)],
            'keterangan' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function fileRules(): array
    {
        return [
            'fail' => ['required', 'file', 'max:'.(config('templat.had_mb') * 1024)],
            'catatan' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'tajuk.required' => 'Isi tajuk templat.',
            'kategori.required' => 'Pilih kategori.',
            'fail.required' => 'Pilih fail templat.',
            'fail.max' => 'Fail melebihi '.config('templat.had_mb').' MB.',
        ];
    }

    private function checkFile(UploadedFile $file): ?JsonResponse
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $allowed = array_keys(config('templat.jenis_fail'));
        $real = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file->getRealPath());
        $family = config('templat.keluarga_ikut_sambungan')[$ext] ?? null;
        if (! in_array($ext, $allowed, true) || ! $family || ! in_array($real, config("templat.keluarga.{$family}"), true)) {
            $msg = 'Format fail tidak disokong. Dibenarkan: '.strtoupper(implode(', ', $allowed)).'.';

            return response()->json(['message' => $msg, 'errors' => ['fail' => [$msg]]], 422);
        }
        if ($penuh = app(KuotaStoran::class)->semak((int) $file->getSize())) {
            return response()->json(['message' => $penuh, 'errors' => ['fail' => [$penuh]]], 422);
        }

        return null;
    }

    private function storeVersion(Templat $t, int $n, UploadedFile $file, ?string $catatan, User $me, BahanStorage $storage): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $mime = config('templat.jenis_fail')[$ext];
        $key = "templat/{$t->id}/v{$n}-".Str::lower((string) Str::ulid()).".{$ext}";
        $storage->upload((string) $file->getRealPath(), $key, $mime);
        TemplatVersi::create([
            'templat_id' => $t->id, 'versi' => $n, 'storage_key' => $key,
            'nama_fail' => Str::limit($file->getClientOriginalName(), 250, ''), 'mime' => $mime,
            'saiz' => (int) $file->getSize(), 'catatan' => $catatan, 'user_id' => $me->id,
        ]);
    }

    private function fresh(Templat $t): Templat
    {
        return Templat::query()->with(['semasa.user', 'semuaVersi.user'])->findOrFail($t->id);
    }

    private function find(User $me, string $id): ?Templat
    {
        return Templat::query()->with(['semasa.user', 'semuaVersi.user'])
            ->where('cawangan_id', Event::cawanganOf($me))->find($id);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'Templat tidak dijumpai.'], 404);
    }
}
