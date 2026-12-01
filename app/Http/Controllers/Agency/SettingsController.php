<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SettingsController extends Controller
{
    public function edit(Request $request, TenantContext $context)
    {
        $tenant = $context->current();

        return Inertia::render('agency/settings', [
            'agency' => $tenant->only(['name', 'domain', 'support_email', 'terms_url', 'privacy_url']) + $tenant->publicBrand(),
            'smtp' => Arr::except($tenant->smtp_settings ?? [], ['password']),
            'smtpConfigured' => filled($tenant->smtp_settings['password'] ?? null),
            'success' => $request->session()->get('success'),
        ]);
    }

    public function update(Request $request, TenantContext $context)
    {
        $tenant = $context->current();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'support_email' => ['nullable', 'email', 'max:255'],
            'terms_url' => ['nullable', 'url:https', 'max:2048'], 'privacy_url' => ['nullable', 'url:https', 'max:2048'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'favicon' => ['nullable', 'image', 'mimes:png', 'max:512'],
            'remove_logo' => ['sometimes', 'boolean'], 'remove_favicon' => ['sometimes', 'boolean'],
        ]);
        $paths = [];
        $old = [];
        try {
            foreach (['logo', 'favicon'] as $key) {
                if ($request->hasFile($key) || $request->boolean('remove_'.$key)) {
                    $old[] = $tenant->{$key.'_path'};
                    $paths[$key.'_path'] = $request->file($key)?->store('tenants/'.$tenant->id.'/brand', 'public');
                }
            }
            $tenant->update([...Arr::only($data, ['name', 'support_email', 'terms_url', 'privacy_url']), ...$paths]);
        } catch (\Throwable $error) {
            foreach (array_filter($paths) as $path) {
                Storage::disk('public')->delete($path);
            }
            throw $error;
        }
        foreach (array_filter($old) as $path) {
            Storage::disk('public')->delete($path);
        }

        return back()->with('success', 'Dados da agência atualizados.');
    }

    public function smtp(Request $request, TenantContext $context)
    {
        $tenant = $context->current();
        $data = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/^[a-zA-Z0-9.-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'], 'security' => ['required', Rule::in(['tls', 'ssl'])],
            'username' => ['required', 'string', 'max:255'],
            'password' => [empty($tenant->smtp_settings['password']) ? 'required' : 'nullable', 'string', 'max:1024'],
            'from_address' => ['required', 'email', 'max:255'], 'from_name' => ['required', 'string', 'max:255'],
        ]);
        $data['password'] = filled($data['password'] ?? null) ? $data['password'] : $tenant->smtp_settings['password'];
        $tenant->update(['smtp_settings' => $data]);

        return back()->with('success', 'SMTP salvo. Envie um teste para verificar a conexão.');
    }

    public function test(Request $request, TenantContext $context, TenantMailer $mailer)
    {
        $tenant = $context->current();
        if (! $mailer->safelySend($tenant, $request->user()->email, 'Teste de e-mail — '.$tenant->name, 'O envio de e-mails de '.$tenant->name.' está funcionando.')) {
            throw ValidationException::withMessages(['smtp' => 'Não foi possível enviar. Confira o servidor, a segurança, as credenciais e o remetente.']);
        }

        return back()->with('success', 'E-mail de teste enviado ao seu endereço de administrador.');
    }
}
