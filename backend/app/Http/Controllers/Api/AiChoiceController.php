<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AiOptOut;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * My settings → AI (2026-12-04, App\Support\AiOptOut): a parent's "Don't use AI for my child".
 * GET  /me/ai-choice  - each of the signed-in parent's families: the answer, the children, who may change it.
 * POST /me/ai-choice  - {family_id, ai_opt_out}. Only a parent of that family who decides (primary parent, or any
 *                       parent when none is primary); never someone viewing as them. Staff have no route here.
 */
class AiChoiceController extends Controller
{
    public function mine(Request $request): JsonResponse
    {
        $uid = (int) $request->user()->id;
        $fams = DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
            ->where('g.user_id', $uid)->whereNull('f.deleted_at')
            ->get(['f.id', 'f.family_name', 'f.ai_opt_out', 'f.ai_opt_out_at', 'f.ai_opt_out_by'])->unique('id')->values();
        $kids = DB::table('children')->whereIn('family_id', $fams->pluck('id')->all() ?: [0])->whereNull('deleted_at')->whereNull('withdrawn_at')
            ->orderBy('first_name')->get(['family_id', 'first_name', 'preferred_name'])->groupBy('family_id');
        $out = $fams->map(function ($f) use ($kids, $uid) {
            $ds = AiOptOut::deciders((int) $f->id);
            $can = in_array($uid, $ds, true);
            $by = $f->ai_opt_out_by ? DB::table('users')->where('id', $f->ai_opt_out_by)->value('first_name') : null;
            $tz = \App\Support\AgencyTime::tz(DB::table('centres')->where('id', DB::table('families')->where('id', $f->id)->value('centre_id'))->value('agency_id'));

            return [
                'family_id' => (int) $f->id,
                'children' => ($kids[$f->id] ?? collect())->map(fn ($k) => $k->preferred_name ?: $k->first_name)->values(),
                'ai_opt_out' => (bool) $f->ai_opt_out,
                'can_change' => $can,
                'chosen_by' => $can ? null : DB::table('users')->whereIn('id', $ds ?: [0])->pluck('first_name')->filter()->values(),
                'changed' => $f->ai_opt_out_at ? trim(\App\Support\AgencyTime::fmt($f->ai_opt_out_at, $tz, 'M j, Y g:i A') . ($by ? ' by ' . $by : '')) : null,
            ];
        })->values();

        return response()->json(['families' => $out, 'viewing_as' => $this->viewingAs($request)]);
    }

    public function save(Request $request): JsonResponse
    {
        abort_if($this->viewingAs($request), 403, 'Only the parent can change this, not someone viewing as them.');
        $data = $request->validate(['family_id' => ['required', 'integer'], 'ai_opt_out' => ['required', 'boolean']]);
        $uid = (int) $request->user()->id;
        $fid = (int) $data['family_id'];
        abort_unless(DB::table('guardians')->where('user_id', $uid)->where('family_id', $fid)->exists(), 403, 'You can only choose for your own family.');
        abort_unless(in_array($uid, AiOptOut::deciders($fid), true), 403, 'Only the primary parent can change this for your family.');
        $on = (bool) $data['ai_opt_out'];
        $before = (bool) DB::table('families')->where('id', $fid)->value('ai_opt_out');
        if ($before !== $on) {
            DB::table('families')->where('id', $fid)->update(['ai_opt_out' => $on, 'ai_opt_out_at' => now(), 'ai_opt_out_by' => $uid, 'updated_at' => now()]);
            AiOptOut::forget($fid);
            try {
                $agency = DB::table('families as f')->join('centres as c', 'c.id', '=', 'f.centre_id')->where('f.id', $fid)->value('c.agency_id');
                Audit::write(['user_id' => $uid, 'agency_id' => $agency ? (int) $agency : null, 'action' => $on ? 'family.ai_opt_out' : 'family.ai_opt_in',
                    'entity_type' => 'family', 'entity_id' => $fid,
                    'payload' => json_encode(['summary' => $on ? 'Asked that AI is not used for their children' : 'Allowed AI to be used for their children again']),
                    'created_at' => now()]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->mine($request);
    }

    private function viewingAs(Request $request): bool
    {
        $pat = method_exists($request->user(), 'currentAccessToken') ? $request->user()->currentAccessToken() : null;

        return $pat && isset($pat->name) && str_starts_with((string) $pat->name, 'impersonation:');
    }
}
