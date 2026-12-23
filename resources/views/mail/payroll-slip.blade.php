<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $template['subject'] }}</title></head>
<body style="margin:0;padding:24px 12px;background:#f1f5f9;color:#1e293b;font:15px/1.7 Arial,sans-serif">
<table role="presentation" style="width:100%;max-width:640px;margin:auto;border-spacing:0;background:#fff;border:1px solid #e2e8f0;border-radius:16px;overflow:hidden">
<tr><td style="padding:24px 28px;background:{{ $template['header_background'] ?? '#17345b' }};color:{{ $template['header_text_color'] ?? '#ffffff' }}"><strong style="font-size:23px">{{ $template['header_title'] ?? 'BKK Jateng · SIMPEG' }}</strong><br><span>{{ $template['header_subtitle'] ?? 'Informasi Penggajian Pegawai' }}</span></td></tr>
<tr><td style="padding:28px;background:{{ $template['body_background'] ?? '#ffffff' }};color:{{ $template['body_text_color'] ?? '#1e293b' }}">
@if($isPreview ?? false)<p style="padding:12px;background:#eff6ff;color:#1e40af">Pratinjau email. Belum ada email yang dikirim melalui tampilan ini.</p>
@elseif($isTest)<p style="padding:12px;background:#fef3c7;color:#78350f">Pratinjau template dengan data contoh. Email uji ini tidak memuat slip atau data gaji pegawai.</p>@endif
{!! $template['body'] !!}
@if(($template['button_enabled'] ?? false) && $template['button_label'] !== '')
<p style="margin:24px 0"><a href="{{ url('/files') }}" style="display:inline-block;padding:11px 20px;border-radius:8px;background:{{ $template['button_color'] ?? '#105de5' }};color:#fff;text-decoration:none;font-weight:bold">{{ $template['button_label'] }}</a></p>
@endif
<p>{!! nl2br(e($template['signature'])) !!}</p></td></tr>
<tr><td style="padding:18px 28px;border-top:1px solid #e2e8f0;background:#f8fafc;font-size:12px;color:#64748b">Bersifat pribadi dan rahasia. Email dan lampiran ini hanya diperuntukkan bagi penerima yang dituju. Mohon tidak meneruskan informasi penggajian kepada pihak lain.</td></tr>
</table></body></html>
