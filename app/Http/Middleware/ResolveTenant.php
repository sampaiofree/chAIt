<?php

namespace App\Http\Middleware;

use App\Models\ExternalWebhook;
use App\Models\Tenant;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        $host = strtolower($request->getHost());
        $platformHost = strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
        $tenant = $host === $platformHost ? Tenant::platform() : Tenant::where('kind', 'agency')->where('domain', $host)->first();
        abort_unless($tenant, 404);

        // Browser session cookies must never span agency domains.
        config(['session.domain' => null]);
        $context->tenant = $tenant;
        try {
            if ($request->is('webhooks/*')) {
                // Public integrations authorize with their existing secret. A
                // canonical callback may address an agency workspace without a
                // browser session; controllers still enforce the webhook key.
                $workspaceId = null;
                if ($request->route('connection')) {
                    $workspaceId = UazapiConnection::whereKey($request->route('connection'))->value('workspace_id');
                } elseif ($request->route('endpointKey')) {
                    $workspaceId = ExternalWebhook::where('endpoint_key', $request->route('endpointKey'))->value('workspace_id');
                }
                if ($workspaceId) {
                    $owner = Workspace::withoutGlobalScope('tenant')->whereKey($workspaceId)->value('tenant_id');
                    abort_if($tenant->isAgency() && (int) $owner !== $tenant->id, 404);
                    $context->tenant = Tenant::findOrFail($owner);
                }

                return $next($request);
            }

            if ($request->session()->has('login.id') && ! User::whereKey($request->session()->get('login.id'))->exists()) {
                $request->session()->forget(['login.id', 'login.remember']);
            }
            if (($user = $request->user()) && (int) $user->tenant_id !== $tenant->id) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect('/login');
            }
            if ($tenant->isAgency() && $request->is('register', 'register/*')) {
                abort(404);
            }

            return $next($request);
        } finally {
            $context->tenant = null;
        }
    }
}
