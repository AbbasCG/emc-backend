{{-- One meeting as the recipient reads it. $m (row), $struck (bool: shown as cancelled / previous) --}}
@php $font = "'Segoe UI',Tahoma,Arial,sans-serif"; @endphp
@if (! empty($m['title']))
<div style="color:#0C2A4B;font-size:14px;font-weight:800;line-height:1.8;font-family:{!! $font !!};">{{ $m['title'] }}</div>
@endif
<div style="color:#0C2A4B;font-size:14px;font-weight:700;line-height:1.9;font-family:{!! $font !!};{{ ! empty($struck) ? 'text-decoration:line-through;color:#64748B;' : '' }}">{{ $m['line'] }}</div>
@if ($m['reference'])
<div style="color:#64748B;font-size:12px;line-height:1.8;font-family:{!! $font !!};">{{ $m['reference'] }}@if ($m['date_differs']) (يختلف التاريخ عن تاريخك المحلي)@endif</div>
@endif
@if (! empty($m['google_url']) && ! empty($withMeetingLinks))
<div style="margin-top:2px;"><a href="{{ $m['google_url'] }}" style="color:#0077B6;font-size:12px;text-decoration:none;font-family:{!! $font !!};">إضافة هذا اللقاء إلى Google Calendar</a></div>
@endif
