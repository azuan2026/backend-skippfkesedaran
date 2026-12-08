<?php

namespace App\Http\Controllers;

use App\Enums\UserStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Direktori pegawai aktif dalam cawangan (untuk pilih PIC / pegawai terlibat). */
class PegawaiController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $users = User::query()
            ->where('status', UserStatus::Aktif)
            ->where('cawangan_id', Event::cawanganOf($me))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'jawatan']);

        return response()->json(['data' => $users->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'jawatan' => $u->jawatan,
        ])]);
    }
}
