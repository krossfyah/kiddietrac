{{--
  THE MONTH'S COMPLAINTS (2026-12-04, ComplaintController::monthlyRecord). For an Alberta family day home agency this is the
  month's Complaint Record the ministry asks for (FDH Program Standard 2) — as OUR OWN record, labelled so: the ministry's
  form is not public and this never copies its look. Elsewhere it is simply the agency's complaints record for the month.
  Dompdf: tables and simple CSS only. Landscape.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{{ $title }} — {{ $monthLabel }}</title>
<style>
  @page { margin: 30px 34px 50px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1E293B; line-height: 1.4; }
  .band { width: 100%; border-collapse: collapse; border-bottom: 2.5px solid #081C41; }
  .band td { vertical-align: middle; padding-bottom: 6px; }
  .logo { height: 34px; }
  .provider { font-size: 14px; font-weight: bold; color: #081C41; }
  .doctype { font-size: 10px; letter-spacing: 1.1px; color: #1F6FB2; font-weight: bold; text-align: right; }
  h1 { font-size: 16px; color: #081C41; margin: 10px 0 2px; }
  .sub { font-size: 9.5px; color: #64748B; margin: 0 0 8px; }
  .notice { border: 1px solid #CBD5E1; background: #F8FAFC; padding: 6px 9px; font-size: 8.5px; color: #334155; margin: 4px 0 10px; }
  table.list { width: 100%; border-collapse: collapse; }
  table.list th { text-align: left; font-size: 8px; text-transform: uppercase; letter-spacing: .4px; color: #64748B; border-bottom: 1px solid #CBD5E1; padding: 4px 5px 4px 0; vertical-align: bottom; }
  table.list td { font-size: 9px; padding: 5px 5px 5px 0; border-bottom: 1px solid #EEF2F6; vertical-align: top; }
  .muted { color: #64748B; }
  .none { padding: 4px 0 18px; color: #64748B; font-size: 11px; }
  .nil { margin-top: 14px; padding: 16px 18px; border: 1.5px solid #CBD5E1; border-radius: 6px; background: #F8FAFC; font-size: 18px; font-weight: bold; color: #081C41; }
  .sign td { padding-top: 24px; font-size: 9.5px; color: #64748B; }
  .rule { border-bottom: 1px solid #94A3B8; height: 1px; }
  .foot { position: fixed; bottom: -30px; left: 0; right: 0; font-size: 8px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 4px; }
</style>
</head>
<body>
@php $providerName = $agency->name ?? 'Child care provider'; @endphp
<table class="band"><tr>
  <td style="width:60%;">@if($logo)<img src="{{ $logo }}" class="logo" alt=""><br>@endif<div class="provider">{{ $providerName }}</div></td>
  <td class="doctype">{{ strtoupper($title) }}<br><span style="font-weight:normal;color:#64748B;letter-spacing:0;">{{ $monthLabel }} · prepared {{ \Illuminate\Support\Carbon::now($tz)->format('j M Y, g:i A') }}</span></td>
</tr></table>

<h1>{{ $title }} — {{ $monthLabel }}</h1>
<div class="sub">{{ count($list) ? count($list) . ' complaint' . (count($list) === 1 ? '' : 's') . ' received this month' . ($scoped ? ' at your locations' : '') . '.' : 'No complaints this month' . ($scoped ? ' at your locations' : '') . '.' }}</div>
@if($opt['monthly_record'])
<div class="notice">This is the agency's own record, prepared in KiddieTrac. It is <b>not</b> the Government of Alberta Complaint Record form.
  Every complaint is documented here and sent to {{ $opt['submit_to'] ?? 'the ministry, monthly' }}; each is followed up by a home visit or interview
  and the outcome given to the complainant, and to the parent when the complainant is someone else.</div>
@endif

@if(!count($list))
  {{-- A nil month is still a record (Anthony, 2026-12-04: keep the monthly reminder even with no complaints). --}}
  <div class="nil">No complaints this month</div>
  <div class="none">No complaints were received in {{ $monthLabel }}{{ $scoped ? ' at your locations' : '' }}.</div>
@else
<table class="list">
  <tr>
    <th style="width:8%;">Ref / received</th><th style="width:11%;">Location · child</th><th style="width:10%;">Who · how</th>
    <th style="width:22%;">Complaint</th><th style="width:17%;">Follow-up</th><th style="width:20%;">Outcome · action</th><th style="width:12%;">Told</th>
  </tr>
  @foreach($list as $c)
  <tr>
    <td><b>{{ $c['ref'] }}</b><br><span class="muted">{{ $fmt($c['received_at']) }}</span></td>
    <td>{{ $c['centre_name'] ?? 'Agency-wide' }}@if($c['child_name'])<br><span class="muted">{{ $c['child_name'] }}</span>@endif</td>
    <td>{{ $labels['who'][$c['complainant_type']] ?? $c['complainant_type'] }}@if($c['complainant_name'])<br>{{ $c['complainant_name'] }}@endif
      @if($c['how_received'])<br><span class="muted">{{ $labels['how'][$c['how_received']] ?? $c['how_received'] }}</span>@endif</td>
    <td><b>{{ $labels['category'][$c['category']] ?? $c['category'] }}</b><br>{{ $c['summary'] }}</td>
    <td>@if($c['investigated_at']){{ $labels['method'][$c['investigation_method']] ?? 'Followed up' }} · {{ $fmt($c['investigated_at']) }}@if($c['investigated_by'])<br><span class="muted">by {{ $c['investigated_by'] }}</span>@endif
      @if($c['investigation_notes'])<br>{{ $c['investigation_notes'] }}@endif @else<span class="muted">Not yet</span>@endif</td>
    <td>@if($c['outcome'])<b>{{ $labels['outcome'][$c['outcome']] ?? $c['outcome'] }}</b>@if($c['outcome_notes'])<br>{{ $c['outcome_notes'] }}@endif @else<span class="muted">Not reached</span>@endif
      @if($c['action_taken'])<br><span class="muted">Action:</span> {{ $c['action_taken'] }}@endif
      @if($c['referred_to'])<br><span class="muted">Referred to:</span> {{ $c['referred_to'] }}@endif</td>
    <td>@if($c['complainant_told_at'])Complainant {{ $fmt($c['complainant_told_at']) }}@else<span class="muted">Complainant not yet</span>@endif
      @if($c['child_id'] && $c['complainant_type'] !== 'parent')<br>@if($c['parent_told_at'])Parent {{ $fmt($c['parent_told_at']) }}@else<span class="muted">Parent not yet</span>@endif @endif
      <br><span class="muted">{{ $labels['status'][$c['status']] ?? $c['status'] }}</span></td>
  </tr>
  @endforeach
</table>
@endif

<table class="sign" style="width:100%;"><tr>
  <td style="width:48%;"><div class="rule"></div>Prepared by (name and signature)</td><td style="width:4%;"></td><td style="width:48%;"><div class="rule"></div>Date sent</td>
</tr></table>
<div class="foot">{{ $providerName }} · {{ $title }} · {{ $monthLabel }}{{ $opt['monthly_record'] ? ' · not the Government of Alberta form' : '' }} · times in {{ $tz }}</div>
</body>
</html>
