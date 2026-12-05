{{-- Bulletproof button: a table cell with its own background, so it stays a button when the link CSS is stripped. $href, $text, $bg (default blue) --}}
<table role="presentation" class="emc-cta" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto 12px;">
  <tr>
    <td align="center" bgcolor="{{ $bg ?? '#0077B6' }}" style="border-radius:10px;background:{{ $bg ?? '#0077B6' }};">
      <a href="{{ $href }}" style="background:{{ $bg ?? '#0077B6' }};color:#ffffff;text-decoration:none;padding:13px 34px;border-radius:10px;font-weight:700;font-size:15px;display:inline-block;font-family:'Segoe UI',Tahoma,Arial,sans-serif;">{{ $text }}</a>
    </td>
  </tr>
</table>
