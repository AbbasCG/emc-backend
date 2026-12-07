{!! $d['subject'] !!}
مركز EMC — فريق البرامج

{!! $d['greeting'] !!}

{!! $d['intro'] !!}

{!! $d['buttons']['details_label'] ?? 'فتح صفحة البرنامج' !!} «{!! $d['title'] !!}»:
{!! $d['buttons']['details_url'] !!}
@if (! empty($d['changes']))

ما الذي تغيّر؟
@foreach ($d['changes'] as $c)
@if ($c['label'])
* {!! $c['label'] !!}
@endif
@if ($c['type'] === 'changed')
@if ($c['previous'])
- كان: {!! $c['previous']['line'] !!}
@endif
- أصبح: {!! $c['current']['line'] !!}
@if ($c['current']['reference'])
  {!! $c['current']['reference'] !!}@if ($c['current']['date_differs']) (يختلف التاريخ عن تاريخك المحلي)@endif

@endif
@elseif ($c['type'] === 'added')
- لقاء جديد: {!! $c['current']['line'] !!}
@else
- أُلغي هذا اللقاء: {!! $c['previous']['line'] !!}
@endif
@endforeach
@endif
@if (count($d['meetings']) > 0)

{{ ! empty($d['changes']) || ($d['mail_kind'] ?? '') === 'updated' ? 'الجدول الحالي' : ($d['kind'] === 'workshop' ? 'موعد الورشة' : 'جدول اللقاءات') }}:
@foreach ($d['meetings'] as $m)
- @if (! empty($m['title'])){!! $m['title'] !!}: @endif{!! $m['line'] !!}
@if ($m['reference'])
  {!! $m['reference'] !!}@if ($m['date_differs']) (يختلف التاريخ عن تاريخك المحلي)@endif

@endif
@endforeach
@if (! empty($d['instructor_name']))
المدرّب: {!! $d['instructor_name'] !!}
@endif
@endif

طريقة الحضور: {!! $d['attend']['mode_label'] !!}
@foreach ($d['attend']['lines'] as $line)
- {!! $line !!}
@endforeach
@if ($d['attend']['url'])
{!! $d['attend']['url'] !!}
@endif
@if ($d['fallback_note'])

{!! $d['fallback_note'] !!}
@endif
@if ($d['buttons']['google_url'] || $d['buttons']['ics_url'])

إضافة إلى التقويم:
@if ($d['buttons']['google_url'])
- Google Calendar: {!! $d['buttons']['google_url'] !!}
@endif
@if ($d['buttons']['ics_url'])
- ملف التقويم (.ics): {!! $d['buttons']['ics_url'] !!}
@endif
أرفقنا ملف التقويم (.ics) بهذه الرسالة أيضًا.
@endif
@if ($d['manual_note'])

{!! $d['manual_note'] !!}
@endif
@if ($d['closing'])

{!! $d['closing'] !!}
@endif

مع التحية،
فريق البرامج | مركز EMC

للمساعدة تواصل مع {!! $supportName !!}: {!! $supportEmail !!}
