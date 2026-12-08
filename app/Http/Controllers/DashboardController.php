<?php

namespace App\Http\Controllers;

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Dashboard asas (Fasa 1).
 * - Semua pegawai: event akan datang saya, tugasan tertunggak, bahan terbaru.
 * - Penyelaras/Superadmin: + menunggu kelulusan (event & bahan), event minggu ini, laporan lewat.
 */
class DashboardController extends Controller
{
    private const LIMIT = 5;

    private const TZ = 'Asia/Kuala_Lumpur';

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $cawangan = Event::cawanganOf($me);
        $now = now();

        $upcoming = Event::query()->with(Event::WITH_LIST)
            ->where('cawangan_id', $cawangan)
            ->involving($me->id)
            ->whereIn('status', $this->values(EventStatus::scheduled()))
            ->where('tamat', '>', $now)
            ->orderBy('mula')->limit(self::LIMIT)->get();

        $tasks = [
            ...$this->events(
                Event::query()->where('cawangan_id', $cawangan)->where('pic_id', $me->id)
                    ->where('status', EventStatus::Diluluskan->value)->where('tamat', '<=', $now)->orderBy('tamat'),
                'laporan',
                $me,
            ),
            ...$this->events(
                Event::query()->where('cawangan_id', $cawangan)->where('dicipta_oleh', $me->id)
                    ->where('status', EventStatus::Ditolak->value)->latest('disemak_pada'),
                'event_ditolak',
                $me,
            ),
            ...$this->bahan(
                Bahan::query()->where('cawangan_id', $cawangan)->where('dimuat_naik_oleh', $me->id)
                    ->where('status', BahanStatus::Ditolak->value)->latest('disemak_pada'),
                'bahan_ditolak',
                $me,
            ),
            ...$this->bahan(
                Bahan::query()->where('cawangan_id', $cawangan)->where('dimuat_naik_oleh', $me->id)
                    ->where('status', BahanStatus::Draf->value)->latest(),
                'upload_tak_siap',
                $me,
            ),
        ];

        $latest = Bahan::query()->with(Bahan::WITH_LIST)
            ->where('cawangan_id', $cawangan)->where('status', BahanStatus::Diluluskan->value)
            ->latest('disemak_pada')->limit(4)->get();

        $out = [
            'eventAkanDatang' => $upcoming->map(fn (Event $e) => $e->toApi($me))->values(),
            'tugasan' => $tasks,
            'bahanTerbaru' => $latest->map(fn (Bahan $b) => $b->toApi($me))->values(),
            'penyelaras' => null,
        ];

        if (Event::isApprover($me)) {
            $out['penyelaras'] = $this->approver($me, $cawangan, $now);
        }

        return response()->json(['data' => $out]);
    }

    /** @return array<string, mixed> */
    private function approver(User $me, string $cawangan, Carbon $now): array
    {
        $eventsPending = Event::query()->where('cawangan_id', $cawangan)->where('status', EventStatus::Cadangan->value);
        $bahanPending = Bahan::query()->where('cawangan_id', $cawangan)->where('status', BahanStatus::Menunggu->value);
        $lateReports = Event::query()->where('cawangan_id', $cawangan)
            ->where('status', EventStatus::Diluluskan->value)->where('tamat', '<=', $now);

        // Minggu semasa (Isnin–Ahad) waktu Malaysia
        $local = $now->copy()->setTimezone(self::TZ);
        $weekStart = $local->copy()->startOfWeek(Carbon::MONDAY)->utc();
        $weekEnd = $local->copy()->endOfWeek(Carbon::SUNDAY)->utc();
        $week = Event::query()->with(Event::WITH_LIST)->where('cawangan_id', $cawangan)
            ->whereIn('status', $this->values([EventStatus::Diluluskan, EventStatus::Selesai]))
            ->where('mula', '<=', $weekEnd)->where('tamat', '>=', $weekStart)
            ->orderBy('mula')->limit(20)->get();

        return [
            'eventMenunggu' => [
                'jumlah' => (clone $eventsPending)->count(),
                'senarai' => (clone $eventsPending)->with(Event::WITH_LIST)->oldest()->limit(self::LIMIT)->get()
                    ->map(fn (Event $e) => $e->toApi($me))->values(),
            ],
            'bahanMenunggu' => [
                'jumlah' => (clone $bahanPending)->count(),
                'senarai' => (clone $bahanPending)->with(Bahan::WITH_LIST)->oldest('dihantar_pada')->limit(self::LIMIT)->get()
                    ->map(fn (Bahan $b) => $b->toApi($me))->values(),
            ],
            'laporanLewat' => [
                'jumlah' => (clone $lateReports)->count(),
                'senarai' => (clone $lateReports)->with(Event::WITH_LIST)->orderBy('tamat')->limit(self::LIMIT)->get()
                    ->map(fn (Event $e) => $e->toApi($me))->values(),
            ],
            'eventMingguIni' => $week->map(fn (Event $e) => $e->toApi($me))->values(),
        ];
    }

    /**
     * @param  Builder<Event>  $query
     * @return list<array<string, mixed>>
     */
    private function events(Builder $query, string $jenis, User $me): array
    {
        /** @var Collection<int, Event> $rows */
        $rows = $query->with(Event::WITH_LIST)->limit(10)->get();

        return $rows->map(fn (Event $e) => ['jenis' => $jenis, 'event' => $e->toApi($me), 'bahan' => null])->values()->all();
    }

    /**
     * @param  Builder<Bahan>  $query
     * @return list<array<string, mixed>>
     */
    private function bahan(Builder $query, string $jenis, User $me): array
    {
        /** @var Collection<int, Bahan> $rows */
        $rows = $query->with(Bahan::WITH_LIST)->limit(10)->get();

        return $rows->map(fn (Bahan $b) => ['jenis' => $jenis, 'event' => null, 'bahan' => $b->toApi($me)])->values()->all();
    }

    /**
     * @param  list<EventStatus>  $statuses
     * @return list<string>
     */
    private function values(array $statuses): array
    {
        return array_map(fn (EventStatus $s) => $s->value, $statuses);
    }
}
