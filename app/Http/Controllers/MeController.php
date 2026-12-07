<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('cawangan', 'roleRows');

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'image' => $user->avatar,
                'status' => $user->status->value,
                'jawatan' => $user->jawatan,
                'gred' => $user->gred,
                'cawangan' => $user->cawangan ? ['id' => $user->cawangan->id, 'nama' => $user->cawangan->nama] : null,
            ],
            'roles' => $user->roles(),
        ]);
    }
}
