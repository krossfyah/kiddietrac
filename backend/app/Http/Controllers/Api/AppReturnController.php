<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AppReturn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /me/app-return {app_return} - the phone app, back from a Microsoft / Google sign-in, asks where to go (App\Support\AppReturn). */
class AppReturnController extends Controller
{
    public function claim(Request $r): JsonResponse
    {
        return response()->json(['url' => AppReturn::claim((string) $r->input('app_return', ''), (int) $r->user()->id)]);
    }
}
