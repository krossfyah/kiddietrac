{{--
  ALBERTA HIGH-RISK INCIDENT — the on-site notice to families (2026-12-04). Posted where parents can see it within one
  business day (Alberta, since June 1, 2026). It says what kind of incident, where and when, and that it was reported —
  never the child, the staff or anything that identifies a person. Our own wording, labelled; not a government form.
  Dompdf: tables and simple CSS only.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Notice to families</title>
<style>
  @page { margin: 46px 56px 60px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 13px; color: #1E293B; line-height: 1.6; }
  .band { width: 100%; border-collapse: collapse; border-bottom: 3px solid #081C41; }
  .band td { vertical-align: middle; padding-bottom: 10px; }
  .logo { height: 46px; }
  .provider { font-size: 17px; font-weight: bold; color: #081C41; }
  .provider-sub { font-size: 11px; color: #64748B; }
  .doctype { font-size: 11px; letter-spacing: 1.4px; color: #B3261E; font-weight: bold; text-align: right; }
  h1 { font-size: 30px; color: #081C41; margin: 28px 0 6px; }
  .lead { font-size: 15px; margin: 0 0 18px; }
  table.kv { width: 100%; border-collapse: collapse; margin: 8px 0 18px; }
  table.kv td { padding: 7px 0; vertical-align: top; font-size: 14px; border-bottom: 1px solid #E2E8F0; }
  table.kv td.k { color: #64748B; width: 190px; }
  .box { border: 1px solid #CBD5E1; background: #F8FAFC; padding: 12px 14px; font-size: 12.5px; color: #334155; margin: 14px 0; }
  .small { font-size: 10px; color: #64748B; }
  .foot { position: fixed; bottom: -38px; left: 0; right: 0; font-size: 9px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 6px; }
</style>
</head>
<body>
@php
  $providerName = $agency->name ?? ($centre->name ?? 'Child care provider');
  $where = $centre->name ?? $providerName;
  $contactPhone = $centre->phone ?? ($agency->phone ?? null);
  $contactEmail = $centre->email ?? ($agency->email ?? null);
@endphp

<table class="band"><tr>
  <td style="width:62%;">
    @if($logo)<img src="{{ $logo }}" class="logo" alt=""><br>@endif
    <div class="provider">{{ $providerName }}</div>
    @if(!empty($centre->name) && $centre->name !== ($agency->name ?? null))<div class="provider-sub">{{ $centre->name }}</div>@endif
  </td>
  <td class="doctype">NOTICE TO FAMILIES<br><span style="font-weight:normal;color:#64748B;letter-spacing:0;">posted {{ \Illuminate\Support\Carbon::now($tz)->format('j M Y') }}</span></td>
</tr></table>

<h1>Notice to families</h1>
<div class="lead">We are letting every family know that a serious incident happened at {{ $where }}.</div>

<table class="kv">
  <tr><td class="k">What kind of incident</td><td><b>{{ $sum['reportable_label'] ?? 'Reportable incident' }}</b></td></tr>
  <tr><td class="k">Where</td><td>{{ $where }}</td></tr>
  <tr><td class="k">When</td><td>{{ $occurred->format('l, j F Y') }}</td></tr>
  <tr><td class="k">Reported</td><td>{{ $reported ? 'Reported to Alberta child care licensing (Child Care Connect) on ' . $reported->format('j F Y') . '.' : 'Being reported to Alberta child care licensing (Child Care Connect).' }}</td></tr>
</table>

<p>The safety of the children in our care comes first. The incident {{ $reported ? 'has been' : 'is being' }} reported as Alberta requires, and we are
  working with the authorities. To protect the privacy of the people involved, this notice does not name anyone.</p>

@if($contactPhone || $contactEmail)
<p>If you have questions, please contact us{{ $contactPhone ? ' at ' . $contactPhone : '' }}{{ $contactPhone && $contactEmail ? ' or' : '' }}{{ $contactEmail ? ' ' . $contactEmail : '' }}.</p>
@else
<p>If you have questions, please speak to us directly.</p>
@endif
<p>You can also contact Child Care Connect: {{ $sum['contact']['phone'] ?? '1-844-644-5165' }}{{ ! empty($sum['contact']['email']) ? ' · ' . $sum['contact']['email'] : '' }}.</p>

<div class="box">Alberta asks licensed programs to post a notice like this where families can see it within one business day of a
  high-risk incident (since June 1, 2026). This notice is the program's own wording, prepared in KiddieTrac; it is not a
  Government of Alberta form.</div>

<div class="foot">{{ $providerName }} · notice to families · not a Government of Alberta form</div>
</body>
</html>
