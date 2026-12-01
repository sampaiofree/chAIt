<?php

namespace App\Http\Controllers\Agency;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workspace;
use App\Rules\InternationalPhone;
use App\Services\CreateUserWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class ClientController extends Controller
{
    public function index(Request $request)
    {
        return Inertia::render('agency/clients', [
            'clients' => Workspace::with(['memberships' => fn ($q) => $q->where('role', WorkspaceRole::Owner->value)->with('user')])
                ->orderBy('name')->paginate(20)->through(fn ($workspace) => [
                    'id' => $workspace->id, 'name' => $workspace->name, 'icon_url' => $workspace->icon_url,
                    'owner' => $workspace->memberships->first()?->user?->only(['name', 'email']),
                ]),
            'success' => $request->session()->get('success'),
        ]);
    }

    public function store(Request $request, CreateUserWorkspace $creator)
    {
        $request->merge(['email' => strtolower(trim((string) $request->email))]);
        $data = $request->validate([
            'workspace_name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255'],
        ]);
        DB::transaction(function () use ($request, $data, $creator): void {
            $user = User::whereRaw('LOWER(email) = ?', [$data['email']])->first();
            if (! $user) {
                $fields = $request->validate([
                    'name' => ['required', 'string', 'max:255'], 'phone' => ['required', new InternationalPhone],
                    'password' => ['required', 'string', Password::default(), 'confirmed'],
                ]);
                $user = User::create(['email' => $data['email'], ...$fields]);
            }
            $creator->create($user, trim($data['workspace_name']), $user->current_workspace_id === null);
        });

        return redirect('/agencia/clientes')->with('success', 'Cliente cadastrado com seu workspace.');
    }
}
