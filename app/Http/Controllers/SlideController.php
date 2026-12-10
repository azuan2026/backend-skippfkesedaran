<?php

namespace App\Http\Controllers;

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use App\Enums\JenisBahan;
use App\Jobs\JanaSlide;
use App\Models\AuditLog;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\SlideJob;
use App\Models\SlideTema;
use App\Models\User;
use App\Notifications\Masa;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use App\Services\PenjanaSlide;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Jana slide pembentangan .pptx (Fasa 3) & tema slide. */
class SlideController extends Controller
{
    private const MAKS_EVENT = 60;

    private const MAKS_SERENTAK = 3;

    public function __construct(private BahanStorage $storage) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $jobs = SlideJob::query()->where('user_id', $me->id)->latest()->limit(20)->get();

        return response()->json(['data' => $jobs->map->toApi()->values()]);
    }

    /** Event yang boleh dipilih (Diluluskan / Selesai, boleh dilihat pengguna). */
    public function events(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $rows = $this->eventQuery($me)
            ->when($f['q'] ?? null, fn (Builder $q, string $t) => $q->where('nama', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $t).'%'))
            ->withCount(['bahan as bilangan_bahan' => fn (Builder $q) => $q->where('status', BahanStatus::Diluluskan->value)])
            ->orderByDesc('mula')->limit(50)->get();

        return response()->json(['data' => $rows->map(fn (Event $e) => $this->eventRingkas($e) + ['bilanganBahan' => (int) $e->getAttribute('bilangan_bahan')])->values()]);
    }

    /** Event & media calon bagi wizard (langkah pilih gambar). */
    public function candidates(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $events = $this->resolveEvents($request, $me);
        $media = Bahan::query()->whereIn('event_id', $events->pluck('id'))
            ->where('status', BahanStatus::Diluluskan->value)->where('media_status', 'siap')
            ->whereIn('jenis', [JenisBahan::Gambar->value, JenisBahan::Poster->value, JenisBahan::Video->value])
            ->orderBy('tarikh')->orderBy('created_at')->get()->groupBy('event_id');

        return response()->json([
            'data' => $events->map(fn (Event $e) => $this->eventRingkas($e) + [
                'media' => $media->get($e->id, collect())->map(fn (Bahan $b) => [
                    'id' => $b->id,
                    'tajuk' => $b->tajuk,
                    'jenis' => $b->jenis->value,
                    'saiz' => $b->saiz,
                    'thumbUrl' => $b->thumbnail_key ? $this->storage->presignGet($b->thumbnail_key) : null,
                    'bolehBenam' => $b->jenis === JenisBahan::Video && $b->mime === 'video/mp4' && $b->saiz <= PenjanaSlide::VIDEO_MAX,
                ])->values(),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $request->validate([
            'tajuk' => ['required', 'string', 'max:200'],
            'bahanIds' => ['nullable', 'array', 'max:300'],
            'bahanIds.*' => ['string'],
            'video' => ['boolean'],
            'statistik' => ['boolean'],
        ] + $this->scopeRules(), ['tajuk.required' => 'Nyatakan tajuk slide.']);

        $aktif = SlideJob::where('user_id', $me->id)->whereIn('status', ['menunggu', 'diproses'])->count();
        if ($aktif >= self::MAKS_SERENTAK) {
            return response()->json(['error' => 'terlalu_banyak', 'message' => 'Tunggu slide sebelum ini siap dahulu.'], 429);
        }
        $events = $this->resolveEvents($request, $me);
        if ($events->isEmpty()) {
            return response()->json(['error' => 'tiada_event', 'message' => 'Tiada event dalam pilihan ini.', 'errors' => ['eventIds' => ['Tiada event dalam pilihan ini.']]], 422);
        }
        $bahanIds = isset($data['bahanIds'])
            ? Bahan::query()->whereIn('id', $data['bahanIds'])->whereIn('event_id', $events->pluck('id'))
                ->where('status', BahanStatus::Diluluskan->value)->pluck('id')->all()
            : null;

        $job = SlideJob::create([
            'cawangan_id' => Event::cawanganOf($me),
            'user_id' => $me->id,
            'tajuk' => $data['tajuk'],
            'status' => 'menunggu',
            'parameter' => array_filter([
                'mod' => $request->input('mod'),
                'eventIds' => $events->pluck('id')->all(),
                'dari' => $request->input('dari'),
                'hingga' => $request->input('hingga'),
                'bahanIds' => $bahanIds,
                'video' => (bool) ($data['video'] ?? true),
                'statistik' => (bool) ($data['statistik'] ?? true),
            ], fn ($v) => $v !== null),
        ]);
        JanaSlide::dispatch($job->id)->onConnection(config('bahan.queue_connection'));
        AuditLog::record($me->id, 'slide.jana', 'slide', $job->id, ['tajuk' => $job->tajuk, 'event' => $events->count()]);

        return response()->json(['data' => $job->toApi()], 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $job = $this->find($request, $id);

        return $job ? response()->json(['data' => $job->toApi()]) : $this->notFound();
    }

    public function download(Request $request, string $id): JsonResponse|RedirectResponse
    {
        $job = $this->find($request, $id);
        if (! $job) {
            return $this->notFound();
        }
        if ($job->status !== 'siap' || ! $job->output_key) {
            return response()->json(['error' => 'belum_siap', 'message' => 'Slide belum siap.'], 409);
        }
        $nama = Str::limit(preg_replace('/[\\\\\/:*?"<>|]+/', '-', $job->tajuk) ?? 'slide', 120, '').'.pptx';

        $url = $this->storage->presignGet($job->output_key, $nama, 'application/vnd.openxmlformats-officedocument.presentationml.presentation');

        return $request->expectsJson() ? response()->json(['url' => $url, 'namaFail' => $nama]) : redirect()->away($url);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $job = $this->find($request, $id);
        if (! $job) {
            return $this->notFound();
        }
        if ($job->status === 'diproses') {
            return response()->json(['error' => 'diproses', 'message' => 'Slide sedang dijana.'], 409);
        }
        if ($job->output_key) {
            $this->storage->delete([$job->output_key]);
        }
        $job->delete();

        return response()->json(null, 204);
    }

    // ── Tema ─────────────────────────────────────────────────────────────────

    public function theme(Request $request): JsonResponse
    {
        $tema = SlideTema::untuk($this->cawangan($request));

        return response()->json(['data' => $tema->toApi($tema->logo_key ? $this->storage->presignGet($tema->logo_key) : null)]);
    }

    public function updateTheme(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $hex = ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];
        $data = $request->validate([
            'warnaUtama' => $hex,
            'warnaAksen' => $hex,
            'organisasi' => ['required', 'string', 'max:200'],
        ], ['warnaUtama.regex' => 'Warna mesti dalam format #RRGGBB.', 'warnaAksen.regex' => 'Warna mesti dalam format #RRGGBB.']);
        $tema = SlideTema::untuk($this->cawangan($request));
        $tema->fill([
            'warna_utama' => strtoupper($data['warnaUtama']), 'warna_aksen' => strtoupper($data['warnaAksen']),
            'organisasi' => $data['organisasi'], 'dikemaskini_oleh' => $me->id,
        ])->save();
        AuditLog::record($me->id, 'slide.tema', 'slide_tema', $tema->cawangan_id, $data);

        return $this->theme($request);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:2048']], [
            'logo.mimes' => 'Logo mesti PNG atau JPG.', 'logo.max' => 'Logo maksimum 2 MB.',
        ]);
        $file = $request->file('logo');
        if ($penuh = app(KuotaStoran::class)->semak((int) $file->getSize())) {
            throw ValidationException::withMessages(['logo' => $penuh]);
        }
        $tema = SlideTema::untuk($this->cawangan($request));
        $ext = $file->guessExtension() === 'png' ? 'png' : 'jpg';
        $key = "tema/{$tema->cawangan_id}/logo-".Str::ulid().".{$ext}";
        $this->storage->upload($file->getRealPath(), $key, $ext === 'png' ? 'image/png' : 'image/jpeg');
        $lama = $tema->logo_key;
        $tema->fill(['logo_key' => $key, 'dikemaskini_oleh' => $me->id])->save();
        if ($lama) {
            $this->storage->delete([$lama]);
        }
        AuditLog::record($me->id, 'slide.logo', 'slide_tema', $tema->cawangan_id, []);

        return $this->theme($request);
    }

    public function deleteLogo(Request $request): JsonResponse
    {
        $tema = SlideTema::untuk($this->cawangan($request));
        if ($tema->logo_key) {
            $this->storage->delete([$tema->logo_key]);
            $tema->fill(['logo_key' => null])->save();
        }

        return $this->theme($request);
    }

    // ── Bantuan ──────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function scopeRules(): array
    {
        return [
            'mod' => ['required', Rule::in(['event', 'julat'])],
            'eventIds' => ['required_if:mod,event', 'array', 'max:'.self::MAKS_EVENT],
            'eventIds.*' => ['string'],
            'dari' => ['required_if:mod,julat', 'nullable', 'date_format:Y-m-d'],
            'hingga' => ['required_if:mod,julat', 'nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
        ];
    }

    /** @return Collection<int, Event> */
    private function resolveEvents(Request $request, User $me): Collection
    {
        $f = $request->validate($this->scopeRules(), [
            'eventIds.required_if' => 'Pilih sekurang-kurangnya satu event.',
            'hingga.after_or_equal' => 'Tarikh akhir mesti selepas tarikh mula.',
        ]);
        $q = $this->eventQuery($me)->with(['jenisEvent', 'daerah', 'lokasi', 'pic', 'laporan'])->orderBy('mula');
        if ($f['mod'] === 'event') {
            return $q->whereIn('id', $f['eventIds'] ?? [])->get();
        }
        $mula = Carbon::parse($f['dari'], 'Asia/Kuala_Lumpur')->startOfDay()->utc();
        $tamat = Carbon::parse($f['hingga'], 'Asia/Kuala_Lumpur')->addDay()->startOfDay()->utc();

        // Laporan berkala: event Selesai sahaja
        return $q->where('status', EventStatus::Selesai->value)
            ->where('mula', '>=', $mula)->where('mula', '<', $tamat)->limit(self::MAKS_EVENT)->get();
    }

    /** @return Builder<Event> */
    private function eventQuery(User $me): Builder
    {
        return Event::query()->visibleTo($me)
            ->whereIn('status', [EventStatus::Diluluskan->value, EventStatus::Selesai->value]);
    }

    /** @return array<string, mixed> */
    private function eventRingkas(Event $e): array
    {
        return [
            'id' => $e->id,
            'nama' => $e->nama,
            'status' => $e->status->value,
            'tarikh' => Masa::julat($e->mula, $e->tamat),
            'mula' => $e->mula->toIso8601String(),
            'peserta' => $e->relationLoaded('laporan') ? $e->laporan?->peserta_sebenar : null,
        ];
    }

    private function find(Request $request, string $id): ?SlideJob
    {
        /** @var User $me */
        $me = $request->user();

        return SlideJob::query()->where('user_id', $me->id)->find($id);
    }

    private function cawangan(Request $request): string
    {
        /** @var User $me */
        $me = $request->user();

        return Event::cawanganOf($me);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'Slide tidak dijumpai.'], 404);
    }
}
