@extends('emails.base')
@section('title', 'دعوة لإكمال ملفك التدريبي في EMC')
@section('head')
  <style>
    @media only screen and (max-width: 520px) {
      .emc-outer { padding: 12px 8px !important; }
      .emc-body { padding: 26px 18px 22px !important; }
      .emc-cta a { display: block !important; padding: 15px 12px !important; }
      .emc-cta { width: 100% !important; }
    }
  </style>
@endsection
@section('content')
{{-- Hidden pre-header: what the inbox list shows next to the subject --}}
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#ffffff;font-size:1px;line-height:1px;">
  افتح الدعوة لإضافة بياناتك وصورتك وتعيين كلمة مرورك، ثم أكمل ملفك التدريبي في دورة «{{ $courseTitle }}».
</div>

<div style="text-align:center;margin-bottom:24px;">
  <div style="width:64px;height:64px;background:#EAF6FD;border-radius:50%;display:inline-block;line-height:64px;margin-bottom:14px;">
    <span style="font-size:28px;line-height:64px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">&#9998;</span>
  </div>
  <h2 style="color:#0C2A4B;margin:0;font-size:22px;line-height:1.5;font-weight:800;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">أكمل ملفك التدريبي</h2>
</div>

<p style="color:#27384B;line-height:1.9;font-size:15px;margin:0 0 6px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
  أهلًا بك،
</p>
<p style="color:#475569;line-height:1.9;font-size:15px;margin:0 0 18px;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
  ندعوك للانضمام إلى منصة EMC مدربًا لدورة <strong style="color:#0C2A4B;">«{{ $courseTitle }}»</strong>.
  افتح الدعوة لإضافة بياناتك وصورتك وتعيين كلمة مرورك.
</p>

{{-- Course card: the one thing the invitation is about, readable even with images off --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 26px;">
  <tr>
    <td style="background:#F8FAFC;border:1px solid #E2E8F0;border-right:4px solid #0077B6;border-radius:12px;padding:14px 18px;">
      <div style="color:#64748B;font-size:12px;line-height:1.6;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">الدورة</div>
      <div style="color:#0C2A4B;font-size:17px;font-weight:800;line-height:1.7;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">{{ $courseTitle }}</div>
    </td>
  </tr>
</table>

{{-- Bulletproof button: a table cell with its own background, so it stays a button when the link CSS is stripped --}}
<table role="presentation" class="emc-cta" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto 26px;">
  <tr>
    <td align="center" bgcolor="#0077B6" style="border-radius:10px;background:#0077B6;">
      <a href="{{ $inviteUrl }}"
         style="background:#0077B6;color:#ffffff;text-decoration:none;padding:15px 48px;border-radius:10px;font-weight:700;font-size:16px;display:inline-block;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
        إكمال ملف المدرب
      </a>
    </td>
  </tr>
</table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
  <tr>
    <td style="background:#FBFAF7;border:1px solid #E7E3DA;border-right:4px solid #F28C00;border-radius:12px;padding:14px 18px;">
      <p style="margin:0;color:#27384B;font-size:13px;line-height:1.9;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
        هذا الرابط صالح لمدة <strong>{{ $expiresText }}</strong> ويُستخدم <strong>مرة واحدة فقط</strong>.
        لن نرسل إليك كلمة مرور بالبريد أبدًا؛ أنت من يختارها في صفحة الدعوة.
        إذا انتهت صلاحية الرابط فاطلب من فريق البرامج إرسال رابط جديد.
      </p>
    </td>
  </tr>
</table>

<p style="color:#64748B;font-size:12px;line-height:1.8;margin:0 0 6px;text-align:center;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
  إذا لم يعمل الزر، انسخ الرابط التالي والصقه في المتصفح:
</p>
<p style="margin:0 0 24px;text-align:center;word-break:break-all;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
  <a href="{{ $inviteUrl }}" style="color:#0077B6;font-size:12px;text-decoration:none;"><span dir="ltr" style="unicode-bidi:embed;">{{ $inviteUrl }}</span></a>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr>
    <td style="background:#F8FAFC;border-radius:10px;padding:14px 18px;text-align:center;">
      <p style="margin:0 0 6px;color:#64748B;font-size:13px;line-height:1.8;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
        إذا لم تكن تتوقع هذه الدعوة فيمكنك تجاهل الرسالة؛ لن يُنشأ لك حساب إلا إذا فتحت الرابط وأكملت بياناتك.
      </p>
      <p style="margin:0;color:#64748B;font-size:13px;line-height:1.8;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">
        للمساعدة تواصل مع {{ $supportName }}:
        <a href="mailto:{{ $supportEmail }}" style="color:#0077B6;text-decoration:none;font-weight:600;"><span dir="ltr" style="unicode-bidi:embed;">{{ $supportEmail }}</span></a>
      </p>
    </td>
  </tr>
</table>
@endsection
