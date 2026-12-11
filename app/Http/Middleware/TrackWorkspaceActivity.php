<?php

namespace App\Http\Middleware;

use App\Models\Workspace;
use App\Services\Chat\ChatConnectionAccess;
use Closure;
use Illuminate\Http\Request;

class TrackWorkspaceActivity
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $human = (! $request->expectsJson() && $request->isMethod('GET'))
            || $request->is('workspaces/*/activity')
            || (! $request->isMethod('GET') && ! $request->is('workspaces/*/uazapi/*', 'workspaces/*/conversations/*/read', 'broadcasting/*'));
        if ($human && $response->getStatusCode() < 400 && ($user = $request->user())) {
            $workspace = $request->route('workspace');
            $workspace = $workspace instanceof Workspace ? $workspace : $user->currentWorkspace;
            if ($workspace && $user->canAccessWorkspace($workspace)) {
                app(ChatConnectionAccess::class)->activity($workspace->id);
            }
        }

        return $response;
    }
}
