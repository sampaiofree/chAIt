<!DOCTYPE html>
<html lang="pt-BR">
<head><meta charset="utf-8"><title>{{ $brand['name'] }}</title></head>
<body style="font:16px/1.6 sans-serif;color:#172033;background:#f8fafc;padding:32px">
<main style="max-width:560px;margin:auto;padding:28px;background:white;border-radius:12px">
    @if($brand['logo_url'])<img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" style="max-width:180px;max-height:80px">@else<h1>{{ $brand['name'] }}</h1>@endif
    <p>Olá!</p><p>{{ $body }}</p>
    <p><a href="{{ $actionUrl }}">{{ $actionText }}</a></p>
    <p>Se você não solicitou esta mensagem, pode ignorá-la.</p>
    <p>{{ $brand['name'] }}</p>
</main>
</body></html>
