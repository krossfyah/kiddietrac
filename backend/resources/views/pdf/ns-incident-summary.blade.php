{{--
  NOVA SCOTIA SUMMARY REPORT - one child's copy (2026-12-05). Early Learning and Child Care Regulations s.30A(2)(b): a
  summary of the situation and the action taken, the signature of each staff person involved, and a place for the
  parent's signature; a copy in each affected child's file. Other children's names are replaced with "another child"
  (Licensee Manual A68: one form per child, others' names protected). KiddieTrac's own record - it says plainly it is not
  a government form. Dompdf: tables and simple CSS only.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Summary report</title>
<style>
  @page { margin: 34px 40px 56px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1E293B; line-height: 1.5; }
  .band { width: 100%; border-collapse: collapse; border-bottom: 2.5px solid #081C41; }
  .band td { vertical-align: middle; padding-bottom: 8px; }
  .logo { height: 40px; }
  .provider { font-size: 15px; font-weight: bold; color: #081C41; }
  .provider-sub { font-size: 10px; color: #64748B; }
  .doctype { font-size: 10px; letter-spacing: 1.2px; color: #B3261E; font-weight: bold; text-align: right; }
  h1 { font-size: 18px; color: #081C41; margin: 14px 0 2px; }
  .sub { font-size: 10px; color: #64748B; margin: 0 0 10px; }
  .notice { border: 1px solid #CBD5E1; background: #F8FAFC; padding: 7px 10px; font-size: 9.5px; color: #334155; margin: 6px 0 10px; }
  .sec { font-size: 9.5px; letter-spacing: 1.1px; text-transform: uppercase; color: #1F6FB2; font-weight: bold;
         margin: 14px 0 5px; border-bottom: 1px solid #E2E8F0; padding-bottom: 3px; }
  table.kv { width: 100%; border-collapse: collapse; }
  table.kv td { padding: 3px 0; vertical-align: top; font-size: 11px; }
  table.kv td.k { color: #64748B; width: 170px; }
  .prose { white-space: pre-wrap; margin: 2px 0 0; }
  table.steps { width: 100%; border-collapse: collapse; }
  table.steps th { text-align: left; font-size: 9px; text-transform: uppercase; color: #64748B; border-bottom: 1px solid #E2E8F0; padding: 4px 6px 4px 0; }
  table.steps td { font-size: 10.5px; padding: 5px 6px 5px 0; border-bottom: 1px solid #F1F5F9; vertical-align: top; }
  .late { color: #B3261E; font-weight: bold; }
  .ok { color: #166534; font-weight: bold; }
  table.sig { width: 100%; border-collapse: collapse; }
  table.sig td { vertical-align: bottom; padding: 8px 10px 4px 0; font-size: 10px; color: #475569; }
  .sigimg { height: 44px; }
  .rule { border-bottom: 1px solid #94A3B8; height: 34px; }
  .foot { position: fixed; bottom: -34px; left: 0; right: 0; font-size: 8.5px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 5px; }
</style>
</head>
<body>
@php
  $wall = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t instanceof \DateTimeInterface ? $t->format('Y-m-d H:i:s') : $t)->format('j M Y, g:i A') : '—';
  $iso = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->setTimezone($tz)->format('j M Y, g:i A') : '—';
  $childName = trim(($child->preferred_name ?: ($child->first_name ?? '')) . ' ' . ($child->last_name ?? ''));
  $childRef = isset($child->id) ? \App\Support\RefCode::ensureChild((int) $child->id) : null;
  $providerName = $agency->name ?? ($centre->name ?? 'Child care provider');
  $addr = trim(implode(', ', array_filter([$centre->address_line1 ?? null, $centre->city ?? null])));
  $catLabel = $sum['categories'][$sum['category']] ?? $sum['category'];
  $isSerious = $sum['category'] === 'serious';
  $ok = fn ($s) => $s === 'done';
@endphp

<table class="band"><tr>
  <td style="width:62%;">
    @if ($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
    <div class="provider">{{ $providerName }}</div>
    <div class="provider-sub">{{ $centre->name ?? '' }}@if ($addr) · {{ $addr }}@endif @if (! empty($centre->license_number)) · Licence {{ $centre->license_number }}@endif</div>
  </td>
  <td class="doctype">{{ $isSerious ? 'SERIOUS INCIDENT' : 'NOTABLE SITUATION' }}<br>SUMMARY REPORT</td>
</tr></table>

<h1>Summary report — {{ $childName ?: 'Child' }}</h1>
<div class="sub">@if ($childRef){{ $childRef }} · @endif{{ $catLabel }}@if ($sum['serious_label']) — {{ $sum['serious_label'] }}@endif</div>
<div class="notice">This child's copy for their file (Nova Scotia Early Learning and Child Care Regulations s.30A{{ $isSerious ? ' and s.30B' : '' }}). Other children's names are replaced with "another child". It is KiddieTrac's own record of these facts, not a government form.</div>

<div class="sec">What happened</div>
<table class="kv">
  <tr><td class="k">When</td><td>{{ $wall($incident->occurred_at) }}</td></tr>
  <tr><td class="k">Where</td><td>{{ $text['location'] ?: '—' }}</td></tr>
  <tr><td class="k">Type</td><td>{{ ucwords(str_replace('_', ' ', (string) $incident->incident_type)) }}@if ($incident->severity) · {{ ucfirst($incident->severity) }}@endif</td></tr>
</table>
<div class="sec">Summary of the situation</div>
<div class="prose">{{ $text['description'] ?: '—' }}</div>
<div class="sec">Action taken</div>
<div class="prose">{{ $text['action_taken'] ?: '—' }}</div>
@if ($text['follow_up'])
<div class="sec">Follow-up</div>
<div class="prose">{{ $text['follow_up'] }}</div>
@endif

<div class="sec">Who was told, and when</div>
<table class="steps">
  <tr><th>Step</th><th>Rule</th><th>Due</th><th>Done</th></tr>
  @foreach ($sum['steps'] as $st)
    @if (in_array($st['key'], ['parents', 'licensee', 'department', 'referral', 'protocol_department', 'summary_filed'], true))
    <tr>
      <td>{{ $st['label'] }}@if (! empty($st['method'])) <span style="color:#64748B;">({{ $st['method'] }}{{ ! empty($st['reference']) ? ', ' . $st['reference'] : '' }})</span>@endif @if (! empty($st['agency_label']))<br><span style="color:#64748B;">{{ $st['agency_label'] }}{{ ! empty($st['reference']) ? ' — ' . $st['reference'] : '' }}</span>@endif</td>
      <td>{{ $st['rule'] }}</td>
      <td>{{ $st['due'] ? $iso($st['due']) : (! empty($st['immediate']) ? 'Immediately' : '—') }}</td>
      <td class="{{ $ok($st['state']) ? 'ok' : ($st['state'] === 'overdue' ? 'late' : '') }}">{{ $st['done'] ? $iso($st['done']) : ($st['state'] === 'overdue' ? 'Overdue' : 'Not yet') }}</td>
    </tr>
    @endif
  @endforeach
</table>

<div class="sec">Signatures of the staff involved</div>
<table class="sig">
  @forelse ($staff as $s)
    <tr>
      <td style="width:46%;">@if (! empty($s['image']))<img class="sigimg" src="{{ $s['image'] }}" alt="">@endif<div>{{ $s['name'] }} — {{ $s['role'] }}</div></td>
      <td>{{ $s['at'] ? $s['at']->format('j M Y, g:i A') : '' }}</td>
    </tr>
  @empty
    <tr><td colspan="2">No staff signatures yet.</td></tr>
  @endforelse
</table>

<div class="sec">Parent or guardian</div>
<table class="sig">
  @if ($parent)
    <tr>
      <td style="width:46%;"><img class="sigimg" src="{{ $parent->signature_data }}" alt=""><div>{{ trim(($parent->first_name ?? '') . ' ' . ($parent->last_name ?? '')) }} — signed to say they have seen this report</div></td>
      <td>{{ $parent->signed_at ? \Illuminate\Support\Carbon::parse($parent->signed_at)->setTimezone($tz)->format('j M Y, g:i A') : '' }}</td>
    </tr>
  @elseif (! empty($rec->parent_declined_at))
    <tr><td colspan="2">The parent did not sign ({{ $iso($rec->parent_declined_at) }}): {{ $rec->parent_declined_reason }}</td></tr>
  @else
    <tr><td style="width:46%;"><div class="rule"></div>Parent or guardian signature (to confirm you have seen this report)</td><td><div class="rule"></div>Date</td></tr>
  @endif
</table>

<div class="foot">{{ $providerName }} · Summary report · {{ $childRef }} · Printed {{ now()->setTimezone($tz)->format('j M Y, g:i A') }} · Confidential: keep in the child's file</div>
</body>
</html>
