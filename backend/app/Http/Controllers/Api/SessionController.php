<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SessionRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The device's view of the server's session rule (2026-12-01, App\Support\SessionRule).
 *   GET  /auth/session    what applies to this sign-in and the seconds left (the device counts down from these)
 *   POST /auth/heartbeat  a person really used the device: moves the idle clock (no audit row: "heartbeat")
 */
final class SessionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token || ! isset($token->id)) {
            return response()->json(['kind' => 'none', 'idle_limit' => null, 'absolute_limit' => null, 'absolute_left' => null, 'idle_left' => null, 'server_idle' => false]);
        }

        return response()->json(SessionRule::status($token));
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if ($token && isset($token->id)) {
            SessionRule::heartbeat($token);
        }

        return response()->json(['ok' => true]);
    }
}
