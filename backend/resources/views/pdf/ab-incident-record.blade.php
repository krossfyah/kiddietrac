{{--
  ALBERTA REPORTABLE INCIDENT — our own record (2026-12-04). The ministry's Incident Report form is not public, so this
  is a KiddieTrac record carrying the facts the Family Day Home standards and agency handbook ask for: who, where, when,
  what happened, what was done, who was told and when, and the Child Care Connect steps. It says plainly that it is not
  the government form and never borrows its look. Dompdf: tables and simple CSS only.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Alberta reportable incident record</title>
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
  .sign td { padding-top: 26px; font-size: 10px; color: #64748B; }
  .rule { border-bottom: 1px solid #94A3B8; height: 1px; }
  .foot { position: fixed; bottom: -34px; left: 0; right: 0; font-size: 8.5px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 5px; }
</style>
</head>
<body>
@php
  $tz = $sum['tz'] ?? 'America/Edmonton';
  $wall = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t instanceof \DateTimeInterface ? $t->format('Y-m-d H:i:s') : $t)->format('j M Y, g:i A') : '—';
  $inst = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t, 'UTC')->setTimezone($tz)->format('j M Y, g:i A') : '—';
  $iso = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->setTimezone($tz)->format('j M Y, g:i A') : '—';
  $childName = trim(($child->first_name ?? '') . ' ' . ($child->last_name ?? ''));
  $childRef = isset($child->id) ? \App\Support\RefCode::ensureChild((int) $child->id) : null;
  $dob = $child->date_of_birth ?? null;
  $age = $dob ? \Illuminate\Support\Carbon::parse($dob)->diff(\App\Support\AlbertaIncidents::occurredAt($incident, $tz)) : null;
  $ageText = $age ? ($age->y ? $age->y . ' y ' : '') . $age->m . ' m' : '—';
  $providerName = $agency->name ?? ($centre->name ?? 'Child care provider');
  $addr = trim(implode(', ', array_filter([$centre->address_line1 ?? null, $centre->address_line2 ?? null, $centre->city ?? null, $centre->province ?? null, $centre->postal_code ?? null])));
  $recName = $recorder ? trim(($recorder->first_name ?? '') . ' ' . ($recorder->last_name ?? '')) : '—';
  $repName = $reporter ? trim(($reporter->first_name ?? '') . ' ' . ($reporter->last_name ?? '')) : null;
  $methods = ['phone' => 'Phone', 'email' => 'Email', 'online' => 'Online', 'other' => 'Other'];
  $who = ['parent' => 'Parent / guardian', 'educator' => 'Educator', 'director' => 'Director', 'other' => 'Other'];
@endphp

<table class="band"><tr>
  <td style="width:62%;">
    @if($logo)<img src="{{ $logo }}" class="logo" alt=""><br>@endif
    <div class="provider">{{ $providerName }}</div>
    @if(!empty($centre->name) && $centre->name !== ($agency->name ?? null))<div class="provider-sub">{{ $centre->name }}</div>@endif
  </td>
  <td class="doctype">REPORTABLE INCIDENT RECORD<br><span style="font-weight:normal;color:#64748B;letter-spacing:0;">Alberta · prepared {{ \Illuminate\Support\Carbon::now($tz)->format('j M Y, g:i A') }}</span></td>
</tr></table>

<h1>{{ $sum['reportable_label'] ?? 'Reportable incident' }}</h1>
<div class="sub">{{ $childName ?: 'Child' }}{{ $childRef ? ' · ' . $childRef : '' }} · happened {{ $wall($incident->occurred_at) }}</div>
<div class="notice">This is the provider's own record, prepared in KiddieTrac. It is <b>not</b> the Government of Alberta Incident Report form.
  Use it to complete or attach to the ministry's form, and keep it with the program's records (at least 2 years).</div>

<div class="sec">Program</div>
<table class="kv">
  <tr><td class="k">Agency / program</td><td>{{ $providerName }}</td></tr>
  <tr><td class="k">Day home / location</td><td>{{ $centre->name ?? '—' }}</td></tr>
  <tr><td class="k">Address</td><td>{{ $addr ?: '—' }}</td></tr>
  @if(!empty($centre->license_number))<tr><td class="k">Licence number</td><td>{{ $centre->license_number }}</td></tr>@endif
</table>

<div class="sec">Child</div>
<table class="kv">
  <tr><td class="k">Name</td><td>{{ $childName ?: '—' }}</td></tr>
  <tr><td class="k">Date of birth / age then</td><td>{{ $dob ? \Illuminate\Support\Carbon::parse($dob)->format('j M Y') : '—' }} · {{ $ageText }}</td></tr>
</table>

<div class="sec">The incident</div>
<table class="kv">
  <tr><td class="k">Type (Alberta)</td><td>{{ $sum['reportable_label'] ?? '—' }}</td></tr>
  <tr><td class="k">Date and time</td><td>{{ $wall($incident->occurred_at) }}</td></tr>
  <tr><td class="k">Where</td><td>{{ $incident->location ?: '—' }}</td></tr>
  <tr><td class="k">Recorded by</td><td>{{ $recName }}</td></tr>
</table>
<div class="sec">What happened</div>
<div class="prose">{{ $incident->description }}</div>
<div class="sec">Action taken</div>
<div class="prose">{{ $incident->action_taken ?: '—' }}</div>
@if($incident->follow_up_required)
<div class="sec">Follow-up</div>
<div class="prose">{{ $incident->follow_up_required }}</div>
@endif

<div class="sec">Who was told, and when</div>
<table class="kv">
  <tr><td class="k">Agency told (report submitted)</td><td>{{ $inst($incident->submitted_at) }}</td></tr>
  <tr><td class="k">Parent notified</td><td>{{ $inst($incident->parent_notified_at) }}</td></tr>
  <tr><td class="k">Child Care Connect</td><td>{{ $inst($incident->reported_to_ministry_at) }}@if($incident->ministry_report_method) · {{ $methods[$incident->ministry_report_method] ?? $incident->ministry_report_method }}@endif @if($incident->ministry_reference) · ref {{ $incident->ministry_reference }}@endif @if($repName) · by {{ $repName }}@endif</td></tr>
  <tr><td class="k">Written report sent</td><td>{{ $inst($incident->ministry_written_at) }}</td></tr>
  @if(!empty($sum['police_or_cis']))<tr><td class="k">Police / Child Intervention</td><td>Required immediately for this type — record the call below as a logged contact.</td></tr>@endif
</table>
@if(count($contacts))
<table class="steps" style="margin-top:6px;">
  <tr><th>When</th><th>Spoke to</th><th>How</th><th>What was said</th></tr>
  @foreach($contacts as $c)
  <tr><td>{{ $inst($c->created_at) }}</td><td>{{ ($who[$c->contact_with] ?? 'Other') . ($c->contact_name ? ' — ' . $c->contact_name : '') }}</td>
      <td>{{ str_replace('_', ' ', (string) $c->contact_method) }}</td><td>{{ $c->note }}</td></tr>
  @endforeach
</table>
@endif

<div class="sec">Child Care Connect deadlines</div>
<table class="steps">
  <tr><th>Step</th><th>Rule</th><th>Due</th><th>Done</th></tr>
  @foreach(($sum['steps'] ?? []) as $s)
  <tr><td>{{ $s['label'] }}</td><td>{{ $s['rule'] ?? '' }}</td><td>{{ $iso($s['due']) }}</td>
      <td class="{{ $s['state'] === 'done' ? 'ok' : ($s['state'] === 'overdue' ? 'late' : '') }}">{{ ! empty($s['not_needed']) ? 'Not needed (' . $iso($s['done']) . ')' : ($s['done'] ? $iso($s['done']) : ($s['state'] === 'overdue' ? 'OVERDUE' : 'Not yet')) }}</td></tr>
  @endforeach
</table>

<table class="sign" style="width:100%;"><tr>
  <td style="width:48%;"><div class="rule"></div>Completed by (name and signature)</td><td style="width:4%;"></td>
  <td style="width:48%;"><div class="rule"></div>Date</td>
</tr></table>

<div class="foot">{{ $providerName }} · Alberta reportable incident record · not the Government of Alberta form · times in {{ $tz }}</div>
</body>
</html>
