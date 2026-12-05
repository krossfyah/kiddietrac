{{--
  PROOF OF DELIVERY FOR A LICENSING NOTICE (2026-12-04, LicensingNoticeController::proof). What the agency shows licensing
  when asked for proof that a notice reached its educators and parents (Alberta FDH Standards 6D, 7D): the notice, when
  it was received, when each audience was sent it and the deadline, and every person it reached - in the app, by email
  (the mail log's status) and whether they opened or read it. Our own record, not a government form. Dompdf: tables only.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Proof of delivery — {{ $x['ref'] }}</title>
<style>
  @page { margin: 30px 34px 50px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1E293B; line-height: 1.4; }
  .band { width: 100%; border-collapse: collapse; border-bottom: 2.5px solid #081C41; }
  .band td { vertical-align: middle; padding-bottom: 6px; }
  .logo { height: 34px; }
  .provider { font-size: 14px; font-weight: bold; color: #081C41; }
  .doctype { font-size: 10px; letter-spacing: 1.1px; color: #1F6FB2; font-weight: bold; text-align: right; }
  h1 { font-size: 15px; color: #081C41; margin: 10px 0 2px; }
  h2 { font-size: 11.5px; color: #081C41; margin: 14px 0 4px; }
  .facts { width: 100%; border-collapse: collapse; margin: 6px 0 4px; }
  .facts td { padding: 3px 8px 3px 0; vertical-align: top; font-size: 9.5px; }
  .facts td.k { width: 28%; color: #64748B; }
  .notice { border: 1px solid #CBD5E1; background: #F8FAFC; padding: 6px 9px; font-size: 8.5px; color: #334155; margin: 8px 0 6px; }
  table.list { width: 100%; border-collapse: collapse; }
  table.list th { text-align: left; font-size: 7.5px; text-transform: uppercase; letter-spacing: .4px; color: #64748B; border-bottom: 1px solid #CBD5E1; padding: 4px 5px 4px 0; vertical-align: bottom; }
  table.list td { font-size: 8.5px; padding: 4px 5px 4px 0; border-bottom: 1px solid #EEF2F6; vertical-align: top; }
  .muted { color: #64748B; }
  .late { color: #B42318; font-weight: bold; }
  .ok { color: #1E8E60; font-weight: bold; }
  .sign td { padding-top: 24px; font-size: 9.5px; color: #64748B; }
  .rule { border-bottom: 1px solid #94A3B8; height: 1px; }
  .foot { position: fixed; bottom: -30px; left: 0; right: 0; font-size: 8px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 4px; }
</style>
</head>
<body>
<table class="band"><tr>
  <td style="width:60%;">@if($logo)<img src="{{ $logo }}" class="logo" alt=""><br>@endif<div class="provider">{{ $agency->name ?? 'Child care provider' }}</div></td>
  <td class="doctype">PROOF OF DELIVERY<br><span style="font-weight:normal;color:#64748B;letter-spacing:0;">{{ $x['ref'] }} · prepared {{ \Illuminate\Support\Carbon::now($tz)->format('j M Y, g:i A') }}</span></td>
</tr></table>

<h1>{{ $x['title'] }}</h1>
<table class="facts">
  <tr><td class="k">Type of notice</td><td>{{ $x['kind_label'] }}</td></tr>
  <tr><td class="k">Concerns</td><td>{{ $x['centre_name'] ?? 'The agency as a whole (every program)' }}</td></tr>
  <tr><td class="k">Received from licensing</td><td>{{ \Illuminate\Support\Carbon::parse($x['received_on'])->format('F j, Y') }}</td></tr>
  @if($x['recorded_by'])<tr><td class="k">Recorded by</td><td>{{ $x['recorded_by'] }} · {{ $fmt($x['created_at']) }}</td></tr>@endif
  @if($x['pdf_name'])<tr><td class="k">Copy of the notice sent</td><td>{{ $x['pdf_name'] }}</td></tr>@endif
  @foreach(['educators' => 'Educators', 'parents' => 'Parents and guardians'] as $who => $label)
    @php $p = $x[$who]; @endphp
    <tr><td class="k">{{ $label }}</td><td>
      @if(! $p['on']) <span class="muted">Not sent to this group</span>
      @elseif($p['sent_at']) Sent {{ $fmt($p['sent_at']) }} to {{ count($p['people']) }} {{ count($p['people']) === 1 ? 'person' : 'people' }}
        @if($p['due_on']) · due by {{ \Illuminate\Support\Carbon::parse($p['due_on'])->format('M j, Y') }}
          @if($p['state'] === 'late') <span class="late">— sent late</span> @else <span class="ok">— on time</span> @endif
        @endif
      @else <span class="late">Not sent yet</span>@if($p['due_on']) · due by {{ \Illuminate\Support\Carbon::parse($p['due_on'])->format('M j, Y') }}@endif
      @endif
    </td></tr>
  @endforeach
  @if($x['other_delivery'])<tr><td class="k">Also given</td><td>{!! nl2br(e($x['other_delivery'])) !!}</td></tr>@endif
  @if(! empty($x['minister_copy']))<tr><td class="k">Copy to the Minister</td><td>@if($x['minister_copy']['at']){{ \Illuminate\Support\Carbon::parse($x['minister_copy']['at'])->format('M j, Y g:i A') }}@if($x['minister_copy']['method']) · {{ ucfirst($x['minister_copy']['method']) }}@endif @if($x['minister_copy']['note'])<br>{{ $x['minister_copy']['note'] }}@endif @else <span class="late">Not recorded yet</span>@endif</td></tr>@endif
</table>
@if($x['summary'])<div class="notice"><b>What the notice says:</b> {!! nl2br(e($x['summary'])) !!}</div>@endif
<div class="notice">Each person below was sent the notice in the KiddieTrac app (bell and phone notification) and by email to the address on their account.
  "Email" is the mail server's record for that message; "Opened" is when the email was first opened, where their mail program reports it; "Read in the app" is when they opened it in KiddieTrac.
  @if(! empty($rules['educators_days'])) Deadlines: educators within {{ $rules['educators_days'] }} days and parents within {{ $rules['parents_days'] ?? '—' }} days of receiving the notice. @endif
  This is the agency's own record printed from KiddieTrac.</div>

@foreach(['educators' => 'Educators', 'parents' => 'Parents and guardians'] as $who => $label)
  @if($x[$who]['on'])
    <h2>{{ $label }} ({{ count($x[$who]['people']) }})</h2>
    @if(! count($x[$who]['people']))
      <div class="muted">{{ $x[$who]['sent_at'] ? 'Nobody was in this group when it was sent.' : 'Not sent yet.' }}</div>
    @else
    <table class="list">
      <thead><tr><th style="width:20%;">Name</th>@if($who === 'parents')<th style="width:13%;">Family</th>@endif<th>Email address</th><th>In the app</th><th>Read in the app</th><th>Email</th><th>Opened</th></tr></thead>
      <tbody>
      @foreach($x[$who]['people'] as $r)
        <tr>
          <td>{{ $r['name'] }}</td>@if($who === 'parents')<td>{{ $r['family'] }}</td>@endif
          <td>{{ $r['email'] ?: '—' }}</td>
          <td>{{ $fmt($r['delivered_at']) }}</td>
          <td>{{ $r['read_at'] ? $fmt($r['read_at']) : '—' }}</td>
          <td>{{ $status[$r['email_status']] ?? $r['email_status'] }}@if($r['email_at'])<br><span class="muted">{{ $fmt($r['email_at']) }}</span>@endif</td>
          <td>{{ $r['opened_at'] ? $fmt($r['opened_at']) : '—' }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
    @endif
  @endif
@endforeach

<table class="sign" style="width:100%;"><tr>
  <td style="width:45%;"><div class="rule"></div>Signature</td><td style="width:10%;"></td><td style="width:45%;"><div class="rule"></div>Date</td>
</tr></table>
<div class="foot">{{ $agency->name ?? '' }} · Licensing notice {{ $x['ref'] }} · proof of delivery · not a government form</div>
</body>
</html>
