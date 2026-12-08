<?php

namespace App\Http\Controllers;

use App\Enums\EventStatus;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Notifications\KeputusanSemakan;
use App\Notifications\Notifikasi;
use App\Services\Pemberitahu;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EventController extends Controller
{
    /**
     * Senarai event yang boleh dilihat.
     * Tapis: dari/hingga (bertindih julat), status, saya=1 (saya terlibat), q (nama/tempat), menunggu=1 (cadangan).
     */
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'dari' => ['nullable', 'date'],
            'hingga' => ['nullable', 'date', 'after:dari'],
            'status' => ['nullable', Rule::enum(EventStatus::class)],
            'saya' => ['nullable', 'in:1'],
            'q' => ['nullable', 'string', 'max:200'],
        ]);
        /** @var User $me */
        $me = $request->user();

        $events = Event::query()
            ->visibleTo($me)
            ->with(Event::WITH_LIST)
            ->when($q['dari'] ?? null, fn ($b, $d) => $b->where('tamat', '>', Carbon::parse($d)->utc()))
            ->when($q['hingga'] ?? null, fn ($b, $d) => $b->where('mula', '<', Carbon::parse($d)->utc()))
            ->when($q['status'] ?? null, fn ($b, $s) => $b->where('status', $s))
            ->when(($q['saya'] ?? null) === '1', fn ($b) => $b->involving($me->id))
            ->when(trim($q['q'] ?? ''), fn ($b, $term) => $b->where(
                fn ($w) => $w->whereLike('nama', "%{$term}%")->orWhereLike('tempat', "%{$term}%"),
            ))
            ->orderBy('mula')
            ->limit(500)
            ->get();

        return response()->json(['data' => $events->map(fn (Event $e) => $e->toApi($me))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $event = $this->find($id, $me);
        if (! $event) {
            return $this->notFound();
        }

        return response()->json(['data' => $event->toApi($me, true)]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $this->validated($request);

        $event = DB::transaction(function () use ($data, $me) {
            $event = Event::create($this->columns($data) + [
                'cawangan_id' => Event::cawanganOf($me),
                'status' => EventStatus::Cadangan,
                'dicipta_oleh' => $me->id,
            ]);
            $event->pegawai()->sync($this->officerIds($data));

            return $event;
        });

        AuditLog::record($me->id, 'event.cipta', 'event', $event->id, ['nama' => $event->nama]);
        app(Pemberitahu::class)->tugasan($event, null, [], $me->id);

        return response()->json([
            'data' => $event->fresh(Event::WITH_DETAIL)?->toApi($me, true),
            'pertindihan' => $this->conflictsFor($event),
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $event = $this->find($id, $me);
        if (! $event) {
            return $this->notFound();
        }
        if (! $event->canEdit($me)) {
            return $this->forbidden('Event ini tidak boleh disunting.');
        }

        $data = $this->validated($request);
        $resubmit = $event->status === EventStatus::Ditolak;
        $picLama = $event->pic_id;
        $pegawaiLama = $event->pegawai()->pluck('users.id')->all();

        DB::transaction(function () use ($event, $data, $resubmit) {
            $event->fill($this->columns($data));
            if ($resubmit) {
                // Disunting selepas ditolak → dihantar semula untuk semakan.
                $event->fill(['status' => EventStatus::Cadangan, 'sebab' => null, 'disemak_oleh' => null, 'disemak_pada' => null]);
            }
            $event->save();
            $event->pegawai()->sync($this->officerIds($data));
        });

        AuditLog::record($me->id, 'event.kemaskini', 'event', $event->id, [
            'nama' => $event->nama, 'hantarSemula' => $resubmit,
        ]);
        app(Pemberitahu::class)->tugasan($event->fresh() ?? $event, $picLama, $pegawaiLama, $me->id);

        return response()->json([
            'data' => $event->fresh(Event::WITH_DETAIL)?->toApi($me, true),
            'pertindihan' => $this->conflictsFor($event),
        ]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->review($request, $id, EventStatus::Diluluskan);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->review($request, $id, EventStatus::Ditolak);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $event = $this->find($id, $me);
        if (! $event) {
            return $this->notFound();
        }
        if (! $event->canCancel($me)) {
            return $this->forbidden('Event ini tidak boleh dibatalkan.');
        }
        $data = $request->validate(['sebab' => ['required', 'string', 'max:1000']], ['sebab.required' => 'Nyatakan sebab pembatalan.']);

        $from = $event->status->value;
        $event->update(['status' => EventStatus::Dibatalkan, 'sebab' => $data['sebab']]);
        AuditLog::record($me->id, 'event.batal', 'event', $event->id, [
            'nama' => $event->nama, 'dari' => $from, 'sebab' => $data['sebab'],
        ]);

        return response()->json(['data' => $event->fresh(Event::WITH_DETAIL)?->toApi($me, true)]);
    }

    public function report(Request $request, string $id): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $event = $this->find($id, $me);
        if (! $event) {
            return $this->notFound();
        }
        if (! $event->canReport($me)) {
            return $this->forbidden($event->status === EventStatus::Diluluskan && $event->tamat->isFuture()
                ? 'Laporan hanya boleh dihantar selepas event tamat.'
                : 'Anda tidak boleh menghantar laporan untuk event ini.');
        }

        $data = $request->validate([
            'pesertaSebenar' => ['required', 'integer', 'min:0', 'max:1000000'],
            'ringkasan' => ['required', 'string', 'max:5000'],
            'isu' => ['nullable', 'string', 'max:5000'],
        ], [
            'pesertaSebenar.required' => 'Isi bilangan peserta.',
            'ringkasan.required' => 'Tulis ringkasan event.',
        ]);

        DB::transaction(function () use ($event, $data, $me) {
            $event->laporan()->create([
                'peserta_sebenar' => $data['pesertaSebenar'],
                'ringkasan' => $data['ringkasan'],
                'isu' => $data['isu'] ?? null,
                'dihantar_oleh' => $me->id,
            ]);
            $event->update(['status' => EventStatus::Selesai]);
        });

        AuditLog::record($me->id, 'event.laporan', 'event', $event->id, [
            'nama' => $event->nama, 'pesertaSebenar' => $data['pesertaSebenar'],
        ]);

        return response()->json(['data' => $event->fresh(Event::WITH_DETAIL)?->toApi($me, true)]);
    }

    /** Semak pertindihan jadual sebelum simpan (untuk amaran dalam borang). */
    public function conflicts(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $data = $request->validate([
            'mula' => ['required', 'date'],
            'tamat' => ['required', 'date', 'after:mula'],
            'picId' => ['nullable', 'string'],
            'pegawaiIds' => ['nullable', 'array', 'max:50'],
            'pegawaiIds.*' => ['string'],
            'kecualiId' => ['nullable', 'string'],
        ]);

        return response()->json(['data' => Event::conflicts(
            Event::cawanganOf($me),
            [$data['picId'] ?? '', ...($data['pegawaiIds'] ?? [])],
            Carbon::parse($data['mula'])->utc(),
            Carbon::parse($data['tamat'])->utc(),
            $data['kecualiId'] ?? null,
        )]);
    }

    private function review(Request $request, string $id, EventStatus $to): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $event = $this->find($id, $me);
        if (! $event) {
            return $this->notFound();
        }
        if (! Event::isApprover($me)) {
            return $this->forbidden('Hanya Penyelaras Kesedaran boleh menyemak event.');
        }
        if (! $event->canReview($me)) {
            return response()->json(['error' => 'invalid_state', 'message' => 'Event ini bukan lagi cadangan.'], 409);
        }

        $data = $to === EventStatus::Ditolak
            ? $request->validate(['sebab' => ['required', 'string', 'max:1000']], ['sebab.required' => 'Nyatakan sebab penolakan.'])
            : [];

        $event->update([
            'status' => $to,
            'sebab' => $data['sebab'] ?? null,
            'disemak_oleh' => $me->id,
            'disemak_pada' => now(),
        ]);

        AuditLog::record($me->id, $to === EventStatus::Diluluskan ? 'event.lulus' : 'event.tolak', 'event', $event->id, array_filter([
            'nama' => $event->nama, 'sebab' => $data['sebab'] ?? null,
        ]));
        Notifikasi::kepada([User::find($event->dicipta_oleh)], new KeputusanSemakan(
            'event', $event->nama, $to === EventStatus::Diluluskan, $data['sebab'] ?? null, "/event/{$event->id}", $me->name,
        ), $me->id);

        return response()->json(['data' => $event->fresh(Event::WITH_DETAIL)?->toApi($me, true)]);
    }

    private function find(string $id, User $me): ?Event
    {
        $event = Event::query()->with(Event::WITH_DETAIL)->where('cawangan_id', Event::cawanganOf($me))->find($id);

        return $event && $event->canView($me) ? $event : null;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $activeUser = Rule::exists('users', 'id')->where('status', UserStatus::Aktif->value);

        return $request->validate([
            'nama' => ['required', 'string', 'max:200'],
            'jenisEventId' => ['required', 'integer', Rule::exists('jenis_event', 'id')->where('aktif', true)],
            'mula' => ['required', 'date'],
            'tamat' => ['required', 'date', 'after:mula'],
            'daerahId' => ['required', 'integer', Rule::exists('daerah', 'id')],
            'lokasiId' => ['nullable', 'integer', Rule::exists('lokasi', 'id')],
            'tempat' => ['nullable', 'required_without:lokasiId', 'string', 'max:300'],
            'penganjur' => ['nullable', 'string', 'max:300'],
            'sasaranPeserta' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'barangDiperlukan' => ['nullable', 'string', 'max:2000'],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'picId' => ['required', 'string', $activeUser],
            'pegawaiIds' => ['nullable', 'array', 'max:50'],
            'pegawaiIds.*' => ['string', $activeUser],
        ], [
            'nama.required' => 'Isi nama event.',
            'jenisEventId.required' => 'Pilih jenis event.',
            'mula.required' => 'Isi tarikh dan masa mula.',
            'tamat.required' => 'Isi tarikh dan masa tamat.',
            'tamat.after' => 'Masa tamat mesti selepas masa mula.',
            'daerahId.required' => 'Pilih daerah.',
            'tempat.required_without' => 'Pilih lokasi atau tulis nama tempat.',
            'picId.required' => 'Pilih pegawai in-charge (PIC).',
            'picId.exists' => 'PIC mesti pegawai aktif.',
            'pegawaiIds.*.exists' => 'Pegawai terlibat mesti pegawai aktif.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        return [
            'nama' => trim($data['nama']),
            'jenis_event_id' => $data['jenisEventId'],
            'mula' => Carbon::parse($data['mula'])->utc(),
            'tamat' => Carbon::parse($data['tamat'])->utc(),
            'daerah_id' => $data['daerahId'],
            'lokasi_id' => $data['lokasiId'] ?? null,
            'tempat' => $data['tempat'] ?? null,
            'penganjur' => $data['penganjur'] ?? null,
            'sasaran_peserta' => $data['sasaranPeserta'] ?? null,
            'barang_diperlukan' => $data['barangDiperlukan'] ?? null,
            'catatan' => $data['catatan'] ?? null,
            'pic_id' => $data['picId'],
        ];
    }

    /**
     * Pegawai terlibat, tanpa PIC (PIC disimpan berasingan).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function officerIds(array $data): array
    {
        return array_values(array_diff(array_unique($data['pegawaiIds'] ?? []), [$data['picId']]));
    }

    /** @return list<array<string, mixed>> */
    private function conflictsFor(Event $event): array
    {
        return Event::conflicts(
            $event->cawangan_id,
            [$event->pic_id, ...$event->pegawai()->pluck('users.id')->all()],
            $event->mula,
            $event->tamat,
            $event->id,
        );
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'Event tidak dijumpai.'], 404);
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json(['error' => 'forbidden', 'message' => $message], 403);
    }
}
