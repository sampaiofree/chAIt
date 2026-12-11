<?php

namespace App\Http\Middleware;

use App\Models\Thread;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;

class RequireConnectedChat
{
    public function handle(Request $request, Closure $next)
    {
        if (str_contains($request->path(), '/conversations')) {
            $workspace = $request->route('workspace');
            if (! $workspace instanceof Workspace) {
                $workspace = Workspace::findOrFail($workspace);
            }
            abort_unless($request->user()?->canAccessWorkspace($workspace), 403);
            $request->user()->unsetRelation('memberships');
            $member = $request->user()->membershipFor($workspace);
            $thread = $request->route('thread');
            if ($thread !== null) {
                $thread = $thread instanceof Thread ? $thread : Thread::findOrFail($thread);
                abort_unless($member->canSeeThread($thread), 404);
            } else {
                abort_unless($member->canAccessChat(), 403);
            }

        }

        return $next($request);
    }
}
