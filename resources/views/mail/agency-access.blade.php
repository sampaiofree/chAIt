<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="utf-8"><title>{{ $brand['name'] }}</title></head>
<body style="font:16px/1.6 sans-serif;color:#172033;background:#f8fafc;padding:24px">
<main style="max-width:560px;margin:auto;padding:28px;background:white;border-radius:12px">
@if($brand['logo_url'])<img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" style="max-width:180px;max-height:80px">@else<h1>{{ $brand['name'] }}</h1>@endif
<p>Olá!</p><p>O workspace <strong>{{ $workspaceName }}</strong> está disponível na sua conta.</p>
<p>E-mail de acesso: {{ $email }}</p>
@if($newAccount)
<p>Sua senha temporária: <strong>{{ $temporaryPassword }}</strong></p>
<p>No primeiro acesso, você deverá criar sua senha definitiva antes de utilizar o sistema. A senha temporária vale até ser trocada.</p>
@else
<p>Entre com sua senha atual e selecione o novo workspace no menu de ambientes.</p>
@endif
<p><a href="{{ $loginUrl }}">Acessar {{ $brand['name'] }}</a></p>
<p>{{ $brand['name'] }}</p>
</main></body></html>
