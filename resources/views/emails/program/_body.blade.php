@php
  $font = "'Segoe UI',Tahoma,Arial,sans-serif";
  $coverSrc = null;
  if (! empty($d['cover_embed']) && isset($message)) {
      // a local-only address cannot be reached from outside: the real send carries the picture inside the message
      $coverSrc = $message->embed($d['cover_embed']);
  } elseif (! empty($d['cover_url'])) {
      $coverSrc = $d['cover_url'];
  }
  $isWorkshop = $d['kind'] === 'workshop';
  $updated = ! empty($d['changes']) || ($d['mail_kind'] ?? '') === 'updated';
@endphp
{{-- Hidden pre-header: what the inbox list shows next to the subject --}}
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#ffffff;font-size:1px;line-height:1px;">{{ $d['preheader'] }}</div>

<h1 class="emc-title" style="color:#0C2A4B;margin:0 0 20px;font-size:22px;line-height:1.6;font-weight:800;text-align:center;font-family:{!! $font !!};">{{ $d['subject'] }}</h1>

@if ($coverSrc)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
  <tr>
    <td style="font-size:0;line-height:0;">
      <img src="{{ $coverSrc }}" alt="{{ $d['title'] }}" width="520" style="display:block;width:100%;max-width:100%;height:auto;border:0;border-radius:12px;font-size:14px;line-height:1.6;color:#0C2A4B;font-family:{!! $font !!};">
    </td>
  </tr>
</table>
@endif

<p style="color:#27384B;line-height:1.9;font-size:15px;margin:0 0 6px;font-family:{!! $font !!};">{{ $d['greeting'] }}</p>
@php
  // the program's name in the intro is a link to its EMC page (escaped first, then only «title» is turned into the link)
  $introHtml = e($d['intro']);
  $quotedTitle = e('«'.$d['title'].'»');
  if (! empty($d['buttons']['details_url']) && $d['title'] !== '' && str_contains($introHtml, $quotedTitle)) {
      $introHtml = \Illuminate\Support\Str::replaceFirst(
          $quotedTitle,
          '«<a href="'.e($d['buttons']['details_url']).'" style="color:#0077B6;font-weight:700;text-decoration:none;">'.e($d['title']).'</a>»',
          $introHtml,
      );
  }
@endphp
<p style="color:#475569;line-height:1.9;font-size:15px;margin:0 0 20px;font-family:{!! $font !!};">{!! $introHtml !!}</p>

@if (! empty($d['changes']))
{{-- What changed: before and after, in the recipient's own time --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;background:#FFFBEB;border:1px solid #FDE68A;border-right:4px solid #F28C00;border-radius:12px;">
  <tr><td style="padding:14px 18px 6px;color:#0C2A4B;font-size:16px;font-weight:800;line-height:1.7;font-family:{!! $font !!};">ما الذي تغيّر؟</td></tr>
  @foreach ($d['changes'] as $c)
  <tr>
    <td style="padding:6px 18px 10px;font-family:{!! $font !!};">
      @if ($c['label'])<div style="color:#0C2A4B;font-size:14px;font-weight:800;line-height:1.8;">{{ $c['label'] }}</div>@endif
      @if ($c['type'] === 'changed')
        @if ($c['previous'])
        <div style="color:#64748B;font-size:12px;line-height:1.8;">كان:</div>
        @include('emails.program._meeting', ['m' => array_merge($c['previous'], ['title' => null]), 'struck' => true])
        @endif
        <div style="color:#0C2A4B;font-size:12px;line-height:1.8;margin-top:4px;">أصبح:</div>
        @include('emails.program._meeting', ['m' => array_merge($c['current'], ['title' => null])])
      @elseif ($c['type'] === 'added')
        <div style="color:#0C2A4B;font-size:12px;line-height:1.8;">لقاء جديد:</div>
        @include('emails.program._meeting', ['m' => array_merge($c['current'], ['title' => null])])
      @else
        <div style="color:#B91C1C;font-size:13px;font-weight:700;line-height:1.8;">أُلغي هذا اللقاء</div>
        @include('emails.program._meeting', ['m' => array_merge($c['previous'], ['title' => null]), 'struck' => true])
      @endif
    </td>
  </tr>
  @endforeach
  <tr><td style="height:6px;line-height:6px;font-size:0;">&nbsp;</td></tr>
</table>
@endif

{{-- The schedule --}}
@if (count($d['meetings']) > 0)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;background:#F8FAFC;border:1px solid #E2E8F0;border-right:4px solid #0077B6;border-radius:12px;">
  <tr><td style="padding:14px 18px 6px;color:#0C2A4B;font-size:16px;font-weight:800;line-height:1.7;font-family:{!! $font !!};">{{ $updated ? 'الجدول الحالي' : ($isWorkshop ? 'موعد الورشة' : 'جدول اللقاءات') }}</td></tr>
  @foreach ($d['meetings'] as $m)
  <tr><td style="padding:6px 18px 8px;font-family:{!! $font !!};">@include('emails.program._meeting', ['m' => $m, 'withMeetingLinks' => $d['multi']])</td></tr>
  @endforeach
  @if (! empty($d['instructor_name']))
  <tr><td style="padding:2px 18px 8px;color:#475569;font-size:13px;line-height:1.8;font-family:{!! $font !!};">المدرّب: <strong style="color:#0C2A4B;">{{ $d['instructor_name'] }}</strong></td></tr>
  @endif
  <tr><td style="height:6px;line-height:6px;font-size:0;">&nbsp;</td></tr>
</table>
@endif

{{-- How to attend --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;background:#F8FAFC;border:1px solid #E2E8F0;border-right:4px solid #0077B6;border-radius:12px;">
  <tr><td style="padding:14px 18px 6px;color:#0C2A4B;font-size:16px;font-weight:800;line-height:1.7;font-family:{!! $font !!};">طريقة الحضور: {{ $d['attend']['mode_label'] }}</td></tr>
  @foreach ($d['attend']['lines'] as $line)
  <tr><td style="padding:2px 18px 4px;color:#27384B;font-size:14px;line-height:1.9;font-family:{!! $font !!};">{{ $line }}</td></tr>
  @endforeach
  @if ($d['attend']['url'])
  <tr><td style="padding:2px 18px 10px;word-break:break-all;font-family:{!! $font !!};"><a href="{{ $d['attend']['url'] }}" style="color:#0077B6;font-size:13px;text-decoration:none;"><span dir="ltr" style="unicode-bidi:embed;">{{ $d['attend']['url'] }}</span></a></td></tr>
  @else
  <tr><td style="height:6px;line-height:6px;font-size:0;">&nbsp;</td></tr>
  @endif
</table>

@if ($d['fallback_note'])
<p style="color:#64748B;font-size:12px;line-height:1.9;margin:0 0 20px;font-family:{!! $font !!};">{{ $d['fallback_note'] }}</p>
@endif

{{-- Two separate actions: open the program's page in EMC, and (below, its own block) add it to a calendar --}}
@include('emails.program._button', ['href' => $d['buttons']['details_url'], 'text' => $d['buttons']['details_label'] ?? ($isWorkshop ? 'فتح صفحة الورشة' : 'فتح صفحة الدورة')])

@if ($d['buttons']['google_url'] || $d['buttons']['ics_url'])
<p style="color:#27384B;font-size:14px;font-weight:700;line-height:1.8;margin:22px 0 8px;text-align:center;font-family:{!! $font !!};">إضافة إلى التقويم</p>
@if ($d['buttons']['google_url'])
@include('emails.program._button', ['href' => $d['buttons']['google_url'], 'text' => 'Google Calendar', 'bg' => '#22334A'])
@endif
@if ($d['buttons']['ics_url'])
@include('emails.program._button', ['href' => $d['buttons']['ics_url'], 'text' => 'تنزيل ملف التقويم (.ics)', 'bg' => '#22334A'])
@endif
<p style="color:#64748B;font-size:12px;line-height:1.9;margin:6px 0 18px;text-align:center;font-family:{!! $font !!};">أرفقنا ملف التقويم (.ics) بهذه الرسالة أيضًا.</p>
@endif

@if ($d['manual_note'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
  <tr>
    <td bgcolor="#FBFAF7" style="background:#FBFAF7;border:1px solid #E7E3DA;border-right:4px solid #F28C00;border-radius:12px;padding:14px 18px;">
      <p style="margin:0;color:#27384B;font-size:13px;line-height:1.9;font-family:{!! $font !!};">{{ $d['manual_note'] }}</p>
    </td>
  </tr>
</table>
@endif

@if ($d['closing'])
<p style="color:#475569;line-height:1.9;font-size:15px;margin:0 0 14px;font-family:{!! $font !!};">{{ $d['closing'] }}</p>
@endif
<p style="color:#27384B;line-height:1.9;font-size:15px;margin:0 0 20px;font-family:{!! $font !!};">
  مع التحية،<br>
  <strong>فريق البرامج | مركز EMC</strong>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr>
    <td bgcolor="#F8FAFC" style="background:#F8FAFC;border-radius:10px;padding:14px 18px;text-align:center;">
      <p style="margin:0;color:#64748B;font-size:13px;line-height:1.8;font-family:{!! $font !!};">
        للمساعدة تواصل مع {{ $supportName }}:
        <a href="mailto:{{ $supportEmail }}" style="color:#0077B6;text-decoration:none;font-weight:600;"><span dir="ltr" style="unicode-bidi:embed;">{{ $supportEmail }}</span></a>
      </p>
    </td>
  </tr>
</table>
