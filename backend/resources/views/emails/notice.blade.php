<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $subjectLine }}</title></head>
<body style="margin:0;background:#F3F5F9;font-family:Arial,Helvetica,sans-serif;color:#15202E">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px">
  <tr><td align="center">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #E4E8EF;border-radius:14px;overflow:hidden">
      <tr><td style="background:{{ $brandColor }};color:#ffffff;padding:18px 24px;font-size:18px;font-weight:bold">{{ $brandName }}</td></tr>
      <tr><td style="padding:24px">
        <h1 style="font-size:20px;margin:0 0 14px">{{ $title }}</h1>
        @foreach ($lines as $line)
          <p style="font-size:15px;line-height:1.5;margin:0 0 12px">{{ $line }}</p>
        @endforeach
        @if ($code)
          <p style="font-size:30px;letter-spacing:8px;font-weight:bold;margin:18px 0;text-align:center">{{ $code }}</p>
        @endif
        @if ($actionUrl)
          <p style="margin:22px 0;text-align:center"><a href="{{ $actionUrl }}" style="background:{{ $brandColor }};color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:bold;display:inline-block">{{ $actionText }}</a></p>
          <p style="font-size:12px;color:#5B6676;margin:0;word-break:break-all">Si el botón no funciona, copia esta dirección en tu navegador:<br>{{ $actionUrl }}</p>
        @endif
      </td></tr>
      <tr><td style="padding:14px 24px;font-size:12px;color:#5B6676;border-top:1px solid #F0F2F6">Si no esperabas este correo, puedes ignorarlo. Nunca te pediremos tu contraseña por correo.</td></tr>
    </table>
  </td></tr>
</table>
</body>
</html>
