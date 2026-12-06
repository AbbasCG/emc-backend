@extends('emails.base')
@section('title', 'قيّم '.$noun.' «'.$programTitle.'» — مركز EMC')
@section('head')
  <style>
    @media only screen and (max-width: 520px) {
      .emc-outer { padding: 12px 8px !important; }
      .emc-body { padding: 24px 16px 20px !important; }
      .emc-head { padding: 22px 16px !important; }
      .emc-title { font-size: 20px !important; }
      .emc-cta a { display: block !important; padding: 15px 12px !important; }
      .emc-cta { width: 100% !important; }
    }
  </style>
@endsection

{{-- The official header: the real logo on the dark band, and the centre's name as TEXT so it still shows with images blocked. --}}
@section('header')
          <tr>
            <td class="emc-head" bgcolor="#22334A" align="center" style="background-color:#22334A;background-image:linear-gradient(135deg,#22334A 0%,#2691C2 100%);padding:28px 32px;text-align:center;">
              <img src="{{ $logoUrl }}" alt="مركز EMC" width="150" style="display:inline-block;border:0;outline:none;text-decoration:none;width:150px;max-width:60%;height:auto;color:#ffffff;font-size:22px;font-weight:800;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
              <div style="color:#ffffff;font-size:15px;font-weight:700;line-height:1.6;margin-top:10px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">مركز EMC</div>
              <div style="color:#D6E6F2;font-size:12px;line-height:1.6;margin-top:2px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">فريق البرامج</div>
            </td>
          </tr>
@endsection

@section('content')
@php
  $coverSrc = null;
  if (! empty($coverEmbed) && isset($message)) {
      // a local-only address cannot be reached from outside: the real send carries the picture inside the message
      $coverSrc = $message->embed($coverEmbed);
  } elseif (! empty($coverUrl)) {
      $coverSrc = $coverUrl;
  }
  $font = "'Segoe UI',Tahoma,Arial,sans-serif";
@endphp
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#ffffff;font-size:1px;line-height:1px;">
  شكرًا لحضورك {{ $noun }} «{{ $programTitle }}». رأيك يساعدنا على التحسين، وتقييمك يستغرق دقائق قليلة.
</div>

<h1 class="emc-title" style="color:#0C2A4B;margin:0 0 20px;font-size:23px;line-height:1.6;font-weight:800;text-align:center;font-family:{!! $font !!};">
  كيف كانت {{ $noun }} «{{ $programTitle }}»؟
</h1>

@if ($coverSrc)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
  <tr>
    <td style="font-size:0;line-height:0;">
      <img src="{{ $coverSrc }}" alt="{{ $programTitle }}" width="520" style="display:block;width:100%;max-width:100%;height:auto;border:0;border-radius:12px;font-size:14px;line-height:1.6;color:#0C2A4B;font-family:{!! $font !!};">
    </td>
  </tr>
</table>
@endif

<p style="color:#27384B;line-height:1.9;font-size:15px;margin:0 0 6px;font-family:{!! $font !!};">
  {{ $recipientName ? 'أهلًا '.$recipientName.'،' : 'أهلًا بك،' }}
</p>
<p style="color:#475569;line-height:1.9;font-size:15px;margin:0 0 {{ $excerpt ? '10' : '22' }}px;font-family:{!! $font !!};">
  شكرًا لحضورك {{ $noun }} «{{ $programTitle }}» في مركز EMC. يهمّنا رأيك في المحتوى والمدرّب والتنظيم، وتقييمك لا يستغرق سوى دقائق قليلة.
</p>
@if ($excerpt)
<p style="color:#64748B;line-height:1.9;font-size:14px;margin:0 0 22px;padding:0 12px 0 0;border-right:3px solid #E2E8F0;font-family:{!! $font !!};">
  {{ $excerpt }}
</p>
@endif

{{-- Bulletproof button: a table cell with its own background, so it stays a button when the link CSS is stripped --}}
<table role="presentation" class="emc-cta" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto 24px;">
  <tr>
    <td align="center" bgcolor="#0077B6" style="border-radius:10px;background:#0077B6;">
      <a href="{{ $evaluateUrl }}"
         style="background:#0077B6;color:#ffffff;text-decoration:none;padding:15px 40px;border-radius:10px;font-weight:700;font-size:16px;display:inline-block;font-family:{!! $font !!};">
        {{ $buttonLabel }}
      </a>
    </td>
  </tr>
</table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
  <tr>
    <td bgcolor="#FBFAF7" style="background:#FBFAF7;border:1px solid #E7E3DA;border-right:4px solid #F28C00;border-radius:12px;padding:14px 18px;">
      <p style="margin:0;color:#27384B;font-size:13px;line-height:1.9;font-family:{!! $font !!};">
        @if ($validUntilText)
        الرابط خاص بحسابك وصالح حتى <strong><span dir="ltr" style="unicode-bidi:embed;">{{ $validUntilText }}</span> بتوقيت هولندا</strong> ويقبل تقييمًا <strong>واحدًا فقط</strong>. سجّل الدخول بالحساب الذي وصلته عليه الدعوة، ولا تشاركه مع غيرك.
        @else
        الرابط خاص بحسابك و<strong>بدون موعد انتهاء</strong> ويقبل تقييمًا <strong>واحدًا فقط</strong>. سجّل الدخول بالحساب الذي وصلته عليه الدعوة، ولا تشاركه مع غيرك.
        @endif
      </p>
    </td>
  </tr>
</table>

<p style="color:#64748B;font-size:12px;line-height:1.8;margin:0 0 6px;text-align:center;font-family:{!! $font !!};">
  إذا لم يعمل الزر، انسخ الرابط التالي والصقه في المتصفح:
</p>
<p style="margin:0 0 24px;text-align:center;word-break:break-all;font-family:{!! $font !!};">
  <a href="{{ $evaluateUrl }}" style="color:#0077B6;font-size:12px;text-decoration:none;"><span dir="ltr" style="unicode-bidi:embed;">{{ $evaluateUrl }}</span></a>
</p>

<p style="color:#27384B;line-height:1.9;font-size:15px;margin:0;font-family:{!! $font !!};">
  مع التحية،<br>
  <strong>فريق البرامج | مركز EMC</strong>
</p>
@endsection
