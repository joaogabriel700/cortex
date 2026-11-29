<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\SessionResource;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Runs inside the tenant transaction. Only the name changes for now; the e-mail never does here. */
class ProfileController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = Fields::check($request->json()->all(), ['name' => Values::text(120)]);
        $user = $request->user();
        $user->update($data);

        return SessionResource::respond($user);
    }
}
