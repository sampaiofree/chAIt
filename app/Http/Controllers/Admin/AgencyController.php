<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\AgencyDomain;
use App\Rules\InternationalPhone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AgencyController extends Controller
{
    public function index(Request $request, ?Tenant $agency = null)
    {
        abort_if($agency && ! $agency->isAgency(), 404);

        return Inertia::render('admin/agencies', [
            'agencies' => Tenant::where('kind', 'agency')->with('principal')->withCount('workspaces')->orderBy('name')->paginate(20)
                ->through(fn ($item) => $this->data($item) + ['workspaces_count' => $item->workspaces_count]),
            'editingAgency' => $agency ? $this->data($agency->load('principal')) : null,
            'success' => $request->session()->get('success'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validate($request);
        DB::transaction(function () use ($data): void {
            $agency = Tenant::create(['kind' => 'agency', 'name' => $data['name'], 'domain' => $data['domain']]);
            $principal = new User;
            $principal->forceFill([
                'tenant_id' => $agency->id, 'name' => $data['principal_name'], 'email' => $data['principal_email'],
                'phone' => $data['principal_phone'], 'password' => $data['password'],
            ])->save();
            $agency->update(['principal_user_id' => $principal->id]);
        });

        return redirect('/admin/agencias')->with('success', 'Agência cadastrada. Configure o domínio antes do primeiro acesso.');
    }

    public function update(Request $request, Tenant $agency)
    {
        abort_unless($agency->isAgency(), 404);
        $data = $this->validate($request, $agency);
        $principal = $agency->principal;
        if (User::withoutGlobalScope('tenant')->where('tenant_id', $agency->id)->whereRaw('LOWER(email) = ?', [$data['principal_email']])->whereKeyNot($principal->id)->exists()) {
            throw ValidationException::withMessages(['principal_email' => 'Este e-mail já está cadastrado nesta agência.']);
        }
        DB::transaction(function () use ($agency, $principal, $data): void {
            $agency->update(['name' => $data['name'], 'domain' => $data['domain']]);
            $principal->fill(['name' => $data['principal_name'], 'email' => $data['principal_email'], 'phone' => $data['principal_phone']]);
            if ($principal->isDirty('email')) {
                $principal->email_verified_at = null;
            }
            if (filled($data['password'] ?? null)) {
                $principal->password = $data['password'];
                $principal->remember_token = null;
            }
            $principal->save();
        });

        return redirect('/admin/agencias')->with('success', 'Agência atualizada.');
    }

    private function validate(Request $request, ?Tenant $agency = null): array
    {
        $request->merge([
            'domain' => strtolower(rtrim(trim((string) $request->domain), '.')),
            'principal_email' => strtolower(trim((string) $request->principal_email)),
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'domain' => ['required', 'string', 'max:253', new AgencyDomain($agency?->id)],
            'principal_name' => ['required', 'string', 'max:255'],
            'principal_email' => ['required', 'email', 'max:255'],
            'principal_phone' => ['required', new InternationalPhone],
            'password' => [$agency ? 'nullable' : 'required', 'string', Password::default(), 'confirmed'],
        ]);
    }

    private function data(Tenant $agency): array
    {
        return $agency->only(['id', 'name', 'domain']) + [
            'principal_name' => $agency->principal?->name,
            'principal_email' => $agency->principal?->email,
            'principal_phone' => $agency->principal?->phone,
        ];
    }
}
