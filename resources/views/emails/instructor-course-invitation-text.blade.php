دعوة لتقديم {!! $program['kind_label'] !!} «{!! $program['title'] !!}»
مركز EMC — فريق البرامج

أهلًا بك،

{!! $program['intro'] !!}
@if ($program['excerpt'])

{!! $program['excerpt'] !!}
@endif
@if (count($program['rows']) > 0)

{!! $program['details_title'] !!}:
@foreach ($program['rows'] as $row)
- {!! $row['label'] !!}: {!! $row['value'] !!}
@endforeach
@endif

{!! $program['schedule_note'] !!}

افتح الدعوة وأكمل ملفك التدريبي بإضافة تخصصك ونبذة عن خبرتك وصورتك الشخصية، ثم عيّن كلمة مرورك. {!! $program['completion_note'] !!}

فتح الدعوة وإكمال الملف التدريبي:
{!! $inviteUrl !!}

رابط الدعوة صالح لمدة {!! $expiresText !!} ويُستخدم مرة واحدة. إذا احتجت إلى طلب رابط جديد، تواصل مع فريق البرامج في مركز EMC. لن نرسل إليك كلمة مرور بالبريد أبدًا؛ أنت من يختارها في صفحة الدعوة.

مع التحية،
فريق البرامج | مركز EMC

إذا لم تكن تتوقع هذه الدعوة فيمكنك تجاهل الرسالة؛ لن يُنشأ لك حساب إلا إذا فتحت الرابط وأكملت بياناتك.

للمساعدة تواصل مع {!! $supportName !!}: {!! $supportEmail !!}
