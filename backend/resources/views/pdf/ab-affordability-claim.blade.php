{{--
  ALBERTA AFFORDABILITY GRANT CLAIM SHEET (2026-12-04, AlbertaFundingController::export). One location, one month: what
  the agency transcribes into the Child Care Licensing Portal, from the claims records the guide asks programs to keep
  (birthdate, registered hours, attendance, parent fees, parents' contact). Our own working sheet, not a government
  form. Dompdf: tables only.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Affordability Grant claim — {{ $centre->name }} — {{ $monthLabel }}</title>
<style>
  @page { margin: 26px 30px 44px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #1E293B; line-height: 1.35; }
  .band { width: 100%; border-collapse: collapse; border-bottom: 2.5px solid #081C41; }
  .band td { vertical-align: middle; padding-bottom: 6px; }
  .logo { height: 30px; }
  .provider { font-size: 13px; font-weight: bold; color: #081C41; }
  .doctype { font-size: 10px; letter-spacing: 1.1px; color: #1F6FB2; font-weight: bold; text-align: right; }
  h1 { font-size: 14px; color: #081C41; margin: 8px 0 2px; }
  .sum { width: 100%; border-collapse: collapse; margin: 6px 0 8px; }
  .sum td { border: 1px solid #E2E8F0; padding: 4px 6px; text-align: center; font-size: 8px; color: #64748B; }
  .sum b { display: block; font-size: 12px; color: #081C41; }
  table.list { width: 100%; border-collapse: collapse; }
  table.list th { text-align: left; font-size: 7px; text-transform: uppercase; letter-spacing: .3px; color: #64748B; border-bottom: 1px solid #CBD5E1; padding: 3px 4px 3px 0; vertical-align: bottom; }
  table.list td { font-size: 8px; padding: 3px 4px 3px 0; border-bottom: 1px solid #EEF2F6; vertical-align: top; }
  .num { text-align: right; }
  .muted { color: #64748B; }
  .warn { color: #B42318; }
  .note { border: 1px solid #F5D0A9; background: #FFF7ED; padding: 5px 8px; font-size: 8px; color: #7C2D12; margin: 8px 0 0; }
  .foot { position: fixed; bottom: -28px; left: 0; right: 0; font-size: 7.5px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 4px; }
</style>
</head>
<body>
<table class="band"><tr>
  <td style="width:60%;">@if($logo)<img src="{{ $logo }}" class="logo" alt=""><br>@endif<div class="provider">{{ $agency->name ?? 'Child care provider' }}</div></td>
  <td class="doctype">AFFORDABILITY GRANT CLAIM SHEET<br><span style="font-weight:normal;color:#64748B;letter-spacing:0;">prepared {{ \Illuminate\Support\Carbon::now($tz)->format('j M Y, g:i A') }}</span></td>
</tr></table>
<h1>{{ $centre->name }} · {{ $monthLabel }}</h1>
<div class="muted">Licence {{ $centre->license_number ?: '—' }}. Enter these figures in the Child Care Licensing Portal; this sheet is the program's claims record for the month.</div>
@php $t = $sheet['totals']; @endphp
<table class="sum"><tr>
  <td><b>{{ $t['children'] }}</b>children</td>
  <td><b>{{ $t['full'] }}</b>full time</td>
  <td><b>{{ $t['part'] }}</b>part time</td>
  @if($t['preschool'])<td><b>{{ $t['preschool'] }}</b>preschool</td>@endif
  @if($t['approved_absence'])<td><b>{{ $t['approved_absence'] }}</b>approved absence</td>@endif
  <td><b>{{ $t['zero'] }}</b>zero attendance</td>
  <td><b>{{ $t['not_eligible'] }}</b>not eligible</td>
  <td><b>{{ $t['not_set'] }}</b>hours not set</td>
  <td><b>{{ $t['over_cap'] }}</b>fees to check</td>
  <td><b>${{ number_format($t['estimated_total'], 2) }}</b>estimated grant*</td>
</tr></table>
<table class="list">
  <tr><th>Child</th><th>Birthdate</th><th>Age category</th><th class="num">Reg. hours</th><th>Category</th><th>Claim</th>
      <th class="num">Days</th><th class="num">Hours</th><th class="num">Parent fee</th><th class="num">Supplemental</th><th class="num">Limit</th><th class="num">Est. grant*</th><th>Parent / guardian</th><th>Notes</th></tr>
  @foreach($sheet['lines'] as $l)
    @php $p = $l['parents'][0] ?? null; @endphp
    <tr>
      <td><b>{{ $l['name'] }}</b>@if($l['ref'])<br><span class="muted">{{ $l['ref'] }}</span>@endif</td>
      <td style="white-space:nowrap;">{{ $l['date_of_birth'] ? \Illuminate\Support\Carbon::parse($l['date_of_birth'])->format('M j, Y') : '—' }}</td>
      <td>{{ $l['age_label'] }}</td>
      <td class="num">{{ $l['registered_hours'] ?? '—' }}</td>
      <td>{{ $catLabel[$l['hours_category']] ?? '—' }}</td>
      <td>{{ $statusLabel[$l['status']] ?? $l['status'] }}</td>
      <td class="num">{{ $l['attended_days'] }}</td>
      <td class="num">{{ number_format($l['attended_hours'], 1) }}</td>
      <td class="num">${{ number_format($l['parent_fee'], 2) }}</td>
      <td class="num">${{ number_format($l['supplemental_fees'], 2) }}</td>
      <td class="num">{{ $l['fee_cap'] === null ? '—' : '$' . number_format($l['fee_cap'], 2) }}</td>
      <td class="num">{{ $l['estimated_grant'] === null ? '—' : '$' . number_format($l['estimated_grant'], 2) }}</td>
      <td>@if($p){{ $p['name'] }}<br><span class="muted">{{ $p['phone'] }}@if($p['phone'] && $p['email']) · @endif{{ $p['email'] }}</span>@else<span class="warn">No parent on file</span>@endif</td>
      <td class="{{ $l['flags'] ? 'warn' : 'muted' }}">{{ implode(' ', $l['flags']) }}</td>
    </tr>
  @endforeach
  @if(! $sheet['lines'])<tr><td colspan="14" class="muted">No children enrolled at this location in {{ $monthLabel }}.</td></tr>@endif
</table>
<div class="muted" style="margin-top:6px;">* Estimate — the portal's figure is final. From the location's Schedule A fees in KiddieTrac less the flat parent fee@if($sheet['totals']['no_schedule']); {{ $sheet['totals']['no_schedule'] }} claimed {{ $sheet['totals']['no_schedule'] === 1 ? 'child has' : 'children have' }} no fee on file for their age category@endif.</div>
@if($unconfirmed)
  <div class="note"><b>To be confirmed:</b> {{ implode('; ', $unconfirmed) }}. These figures are settings in KiddieTrac and have not been checked against a published source.</div>
@endif
<div class="foot">Figures from {{ $source }}. Keep claims records for six years after the agreement ends. KiddieTrac does not submit claims; the licensing portal is the record of what was claimed.</div>
</body>
</html>
