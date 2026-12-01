@extends('emails.base')
@section('title', 'تم إنشاء حسابك كسفير في منصة EMC')
@section('content')

<div style="text-align:center;margin-bottom:26px;">
  <div style="width:64px;height:64px;background:#EAF6FD;border-radius:50%;display:inline-block;line-height:64px;margin-bottom:14px;">
    <span style="font-size:28px;line-height:64px;">&#9733;</span>
  </div>
  <h2 style="color:#0C2A4B;margin:0;font-size:22px;font-weight:800;">تم إنشاء حسابك كسفير</h2>
</div>

<p style="color:#27384B;line-height:1.9;font-size:15px;margin:0 0 6px;">
  أهلاً <strong>{{ $name }}</strong>،
</p>
<p style="color:#475569;line-height:1.9;font-size:15px;margin:0 0 14px;">
  تمت الموافقة على طلبك للانضمام كسفير في EMC، وأنشأنا لك حسابًا على المنصة ببريدك هذا.
  لإكمال الدعوة اختر كلمة مرور لحسابك؛ وبذلك يُوثَّق بريدك ويُفعَّل ملفك كسفير.
</p>
@if($ambassadorNumber)
<p style="color:#475569;line-height:1.9;font-size:14px;margin:0 0 14px;">
  رقم السفير: <strong dir="ltr" style="unicode-bidi:embed;">{{ $ambassadorNumber }}</strong>
</p>
@endif

<div style="text-align:center;margin:28px 0;">
  <a href="{{ $inviteUrl }}"
     style="background:#0077B6;color:#ffffff;text-decoration:none;padding:14px 44px;border-radius:10px;font-weight:700;font-size:16px;display:inline-block;">
    إكمال الدعوة وتعيين كلمة المرور
  </a>
</div>

<div style="background:#FBFAF7;border:1px solid #E7E3DA;border-right:4px solid #F28C00;border-radius:12px;padding:14px 18px;margin:0 0 22px;">
  <p style="margin:0;color:#27384B;font-size:13px;line-height:1.8;">
    هذا الرابط صالح لمدة <strong>{{ $expiresText }}</strong> ويُستخدم <strong>مرة واحدة فقط</strong>. لن نرسل إليك كلمة مرور بالبريد أبدًا.
    إذا انتهت صلاحيته يمكنك طلب رابط جديد من إدارة المنصة.
  </p>
</div>

<p style="color:#64748B;font-size:12px;line-height:1.8;margin:0 0 6px;text-align:center;">
  إذا لم يعمل الزر، انسخ الرابط التالي والصقه في المتصفح:
</p>
<p style="margin:0 0 24px;text-align:center;word-break:break-all;">
  <a href="{{ $inviteUrl }}" style="color:#0077B6;font-size:12px;text-decoration:none;"><span dir="ltr" style="unicode-bidi:embed;">{{ $inviteUrl }}</span></a>
</p>

<div style="background:#F8FAFC;border-radius:10px;padding:14px 18px;text-align:center;">
  <p style="margin:0;color:#64748B;font-size:13px;line-height:1.7;">
    إذا لم تتقدّم بطلب الانضمام كسفير، يمكنك تجاهل هذه الرسالة وسيبقى الحساب غير مفعَّل.
  </p>
</div>
@endsection
