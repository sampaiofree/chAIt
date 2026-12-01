<?php

use App\Enums\WorkspaceRole;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Notifications\AgencyResetPassword;
use App\Services\CreateUserWorkspace;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantMailer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;

function testAgency(string $domain = 'alpha.example.test', array $userFields = []): Tenant
{
    $agency = Tenant::create(['kind' => 'agency', 'name' => 'Agência Alpha', 'domain' => $domain]);
    $admin = User::factory()->create(['tenant_id' => $agency->id, ...$userFields]);
    $agency->update(['principal_user_id' => $admin->id]);

    return $agency->fresh();
}

function agencyClientFields(array $overrides = []): array
{
    return [
        'workspace_name' => 'Pizzaria', 'name' => 'Administrador da pizzaria',
        'email' => 'cliente@example.test', 'phone' => '5511999999999',
        'password' => 'senha-inicial-123', 'password_confirmation' => 'senha-inicial-123',
        ...$overrides,
    ];
}

test('platform admin provisions an agency without a personal workspace', function () {
    $admin = User::factory()->create(['email' => User::SYSTEM_ADMIN_EMAIL]);
    $before = Workspace::count();
    $this->actingAs($admin)->post('/admin/agencias', [
        'name' => 'Alpha', 'domain' => 'CHAT.ALPHA.EXAMPLE.TEST.',
        'principal_name' => 'Dona Alpha', 'principal_email' => 'dona@example.test',
        'principal_phone' => '5511999999999', 'password' => 'senha-inicial-123', 'password_confirmation' => 'senha-inicial-123',
    ])->assertRedirect('/admin/agencias')->assertSessionHasNoErrors();
    $agency = Tenant::where('kind', 'agency')->sole();
    expect($agency->domain)->toBe('chat.alpha.example.test')
        ->and($agency->principal->tenant_id)->toBe($agency->id)
        ->and($agency->principal->current_workspace_id)->toBeNull()
        ->and(Workspace::count())->toBe($before)
        ->and($agency->principal->isAgencyAdmin())->toBeTrue();
    $this->get('/admin/agencias')->assertOk();
});

test('agency domains cannot replace the platform domain or duplicate another agency', function () {
    $admin = User::factory()->create(['email' => User::SYSTEM_ADMIN_EMAIL]);
    $agency = testAgency();
    foreach ([$agency->domain, parse_url(config('app.url'), PHP_URL_HOST), 'https://other.example.test/path'] as $domain) {
        $this->actingAs($admin)->post('/admin/agencias', [
            'name' => 'Beta', 'domain' => $domain, 'principal_name' => 'Dona', 'principal_email' => 'dona@example.test',
            'principal_phone' => '5511999999999', 'password' => 'senha-inicial-123', 'password_confirmation' => 'senha-inicial-123',
        ])->assertSessionHasErrors('domain');
    }
});

test('unknown domains fail closed and agency registration is unavailable', function () {
    $agency = testAgency();
    $this->get('https://unknown.example.test/login')->assertNotFound();
    $this->get($agency->baseUrl().'/register')->assertNotFound();
    $this->post($agency->baseUrl().'/register', [])->assertNotFound();
    $this->get($agency->baseUrl().'/login')->assertOk()->assertInertia(fn ($page) => $page
        ->where('brand.name', $agency->name)->where('brand.is_agency', true)->where('canRegister', false));
    expect(app(TenantContext::class)->tenant)->toBeNull();
});

test('the same email authenticates with independent passwords in each environment', function () {
    $email = 'mesma@example.test';
    $direct = User::factory()->create(['email' => $email, 'password' => 'senha-direta']);
    $alpha = testAgency(userFields: ['email' => $email, 'password' => 'senha-alpha']);
    $beta = testAgency('beta.example.test', ['email' => $email, 'password' => 'senha-beta']);
    $this->post($alpha->baseUrl().'/login', ['email' => $email, 'password' => 'senha-direta'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post($alpha->baseUrl().'/login', ['email' => $email, 'password' => 'senha-alpha'])->assertRedirect('/agencia/clientes');
    $this->assertAuthenticatedAs($alpha->principal);
    $this->post($alpha->baseUrl().'/logout');
    $this->post($beta->baseUrl().'/login', ['email' => $email, 'password' => 'senha-beta'])->assertRedirect('/agencia/clientes');
    $this->assertAuthenticatedAs($beta->principal);
    expect($direct->fresh()->tenant_id)->toBe(Tenant::platform()->id);
});

test('sessions and pending two factor challenges cannot cross agency domains', function () {
    $alpha = testAgency();
    $beta = testAgency('beta.example.test');
    $this->actingAs($alpha->principal)->get($beta->baseUrl().'/agencia/clientes')->assertRedirect('/login');
    $this->assertGuest();
    $this->withSession(['login.id' => $alpha->principal_user_id, 'login.remember' => true])
        ->get($beta->baseUrl().'/two-factor-challenge')->assertRedirect('/login');
    $this->assertGuest();
});

test('an agency account with the system admin email has no platform privileges', function () {
    $agency = testAgency(userFields: ['email' => User::SYSTEM_ADMIN_EMAIL]);
    expect($agency->principal->isSystemAdmin())->toBeFalse();
    $this->actingAs($agency->principal)->get($agency->baseUrl().'/admin/agencias')->assertForbidden();
    $this->get($agency->baseUrl().'/admin/usuarios')->assertForbidden();
});

test('empty agencies can manage their portfolio and settings without a workspace', function () {
    $agency = testAgency();
    $this->actingAs($agency->principal)->get($agency->baseUrl().'/agencia/clientes')->assertOk()
        ->assertInertia(fn ($page) => $page->where('isAgencyAdmin', true)->where('currentWorkspace', null)->has('clients.data', 0));
    $this->get($agency->baseUrl().'/agencia/configuracoes')->assertOk();
    $this->get($agency->baseUrl().'/dashboard')->assertRedirect('/agencia/clientes');
});

test('an agency creates a client and both administrators can operate its workspace', function () {
    $agency = testAgency();
    $this->actingAs($agency->principal)->post($agency->baseUrl().'/agencia/clientes', agencyClientFields())
        ->assertRedirect('/agencia/clientes')->assertSessionHasNoErrors();
    $workspace = Workspace::sole();
    $client = User::where('email', 'cliente@example.test')->sole();
    expect($workspace->tenant_id)->toBe($agency->id)
        ->and($client->tenant_id)->toBe($agency->id)
        ->and($client->current_workspace_id)->toBe($workspace->id)
        ->and($agency->principal->canAccessWorkspace($workspace, WorkspaceRole::Admin))->toBeTrue()
        ->and($client->canAccessWorkspace($workspace, WorkspaceRole::Admin))->toBeTrue();
    $this->get($agency->baseUrl().'/agencia/clientes')->assertInertia(fn ($page) => $page->has('clients.data', 1));
    $this->post($agency->baseUrl().'/workspaces/'.$workspace->id.'/current')->assertRedirect($agency->baseUrl().'/dashboard');
    expect($agency->principal->fresh()->current_workspace_id)->toBe($workspace->id);
    $this->get($agency->baseUrl().'/dashboard')->assertOk();
    $this->actingAs($client)->get($agency->baseUrl().'/settings/team')->assertOk();
    $this->get($agency->baseUrl().'/agencia/clientes')->assertForbidden();
});

test('linking an existing agency user preserves credentials and allows multiple workspaces', function () {
    $agency = testAgency();
    $existing = User::factory()->create(['tenant_id' => $agency->id, 'email' => 'cliente@example.test']);
    $password = $existing->password;
    foreach (['Pizzaria', 'Filial'] as $name) {
        $this->actingAs($agency->principal)->post($agency->baseUrl().'/agencia/clientes', [
            'workspace_name' => $name, 'email' => 'CLIENTE@example.test', 'password' => 'ignored',
        ])->assertSessionHasNoErrors();
    }
    expect($existing->fresh()->password)->toBe($password)
        ->and($existing->availableWorkspaces())->toHaveCount(2)
        ->and($agency->principal->availableWorkspaces())->toHaveCount(2);
});

test('agency client creation does not discover or link a user from another environment', function () {
    $other = User::factory()->create(['email' => 'cliente@example.test']);
    $agency = testAgency();
    $this->actingAs($agency->principal)->post($agency->baseUrl().'/agencia/clientes', ['workspace_name' => 'Pizzaria', 'email' => $other->email])
        ->assertSessionHasErrors(['name', 'phone', 'password']);
    $this->post($agency->baseUrl().'/agencia/clientes', agencyClientFields())->assertSessionHasNoErrors();
    expect(User::where('email', $other->email)->count())->toBe(2)
        ->and($other->fresh()->availableWorkspaces())->toHaveCount(1);
});

test('workspace URLs switching and membership creation enforce tenant boundaries', function () {
    $alpha = testAgency();
    $beta = testAgency('beta.example.test');
    $foreign = app(CreateUserWorkspace::class)->create($beta->principal, 'Beta');
    $this->actingAs($alpha->principal)->get($alpha->baseUrl().'/workspaces/'.$foreign->id.'/leads')->assertNotFound();
    $this->post($alpha->baseUrl().'/workspaces/'.$foreign->id.'/current')->assertNotFound();
    expect($alpha->principal->canAccessWorkspace($foreign))->toBeFalse();
    expect(fn () => WorkspaceMembership::create(['workspace_id' => $foreign->id, 'user_id' => $alpha->principal_user_id, 'role' => 'admin']))
        ->toThrow(AuthorizationException::class);
});

test('password reset tokens and password changes are isolated for equal email addresses', function () {
    Notification::fake();
    $alpha = testAgency(userFields: ['email' => 'same@example.test']);
    $beta = testAgency('beta.example.test', ['email' => 'same@example.test']);
    $this->post($alpha->baseUrl().'/forgot-password', ['email' => 'same@example.test'])->assertSessionHas('status');
    Notification::assertSentTo($alpha->principal, AgencyResetPassword::class);
    Notification::assertNotSentTo($beta->principal, AgencyResetPassword::class);
    $token = Notification::sent($alpha->principal, AgencyResetPassword::class)->first()->token;
    $betaToken = Password::createToken($beta->principal);
    expect(Password::tokenExists($alpha->principal, $token))->toBeTrue()
        ->and(Password::tokenExists($beta->principal, $betaToken))->toBeTrue()
        ->and(Password::tokenExists($beta->principal, $token))->toBeFalse();
    $payload = ['email' => 'same@example.test', 'token' => $token, 'password' => 'nova-senha-123', 'password_confirmation' => 'nova-senha-123'];
    $this->post($beta->baseUrl().'/reset-password', $payload)->assertSessionHasErrors('email');
    $this->post($alpha->baseUrl().'/reset-password', $payload)->assertRedirect($alpha->baseUrl().'/login');
    expect(Hash::check('nova-senha-123', $alpha->principal->fresh()->password))->toBeTrue()
        ->and(Hash::check('password', $beta->principal->fresh()->password))->toBeTrue();
});

test('agency password recovery does not reveal accounts or fall back to platform SMTP', function () {
    $agency = testAgency();
    $this->mock(TenantMailer::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP indisponível'));
    $this->post($agency->baseUrl().'/forgot-password', ['email' => $agency->principal->email])->assertSessionHas('status');
    $status = session('status');
    $this->post($agency->baseUrl().'/forgot-password', ['email' => 'missing@example.test'])->assertSessionHas('status', $status);
});

test('branding SMTP and documents are managed by the agency without exposing secrets', function () {
    Storage::fake('public');
    $agency = testAgency();
    $this->actingAs($agency->principal)->post($agency->baseUrl().'/agencia/configuracoes', [
        'name' => 'Marca Alpha', 'support_email' => 'suporte@alpha.example.test',
        'terms_url' => 'https://alpha.example.test/termos', 'privacy_url' => 'https://alpha.example.test/privacidade',
        'logo' => UploadedFile::fake()->image('logo.png'), 'favicon' => UploadedFile::fake()->image('favicon.png'),
        'domain' => 'injetado.example.test',
    ])->assertSessionHasNoErrors();
    $smtp = ['host' => 'smtp.example.test', 'port' => 587, 'security' => 'tls', 'username' => 'alpha', 'password' => 'segredo-smtp-alpha', 'from_address' => 'noreply@alpha.example.test', 'from_name' => 'Marca Alpha'];
    $this->put($agency->baseUrl().'/agencia/configuracoes/smtp', $smtp)->assertSessionHasNoErrors();
    $agency->refresh();
    expect($agency->domain)->toBe('alpha.example.test')
        ->and($agency->getRawOriginal('smtp_settings'))->not->toContain('segredo-smtp-alpha')
        ->and($agency->smtp_settings['password'])->toBe('segredo-smtp-alpha');
    Storage::disk('public')->assertExists($agency->logo_path);
    $this->get($agency->baseUrl().'/agencia/configuracoes')->assertInertia(fn ($page) => $page
        ->where('brand.name', 'Marca Alpha')->where('smtpConfigured', true)->missing('smtp.password')->missing('agency.smtp_settings'));
    $this->put($agency->baseUrl().'/agencia/configuracoes/smtp', [...$smtp, 'password' => ''])->assertSessionHasNoErrors();
    expect($agency->fresh()->smtp_settings['password'])->toBe('segredo-smtp-alpha');
    $this->get($agency->baseUrl().'/termos')->assertRedirect('https://alpha.example.test/termos');
    $this->get($agency->baseUrl().'/suporte')->assertInertia(fn ($page) => $page->where('brand.support_email', 'suporte@alpha.example.test'));
});

test('agency action emails contain only the correct brand and trusted domain', function () {
    $agency = testAgency();
    $mail = (new AgencyResetPassword('test-token'))->toMail($agency->principal);
    $html = (string) $mail->render();
    expect($html)->toContain('Agência Alpha', 'https://alpha.example.test/reset-password/test-token')
        ->not->toContain('chAIt', 'http://localhost');
});

test('the sole agency administrator cannot orphan its agency through account deletion', function () {
    $agency = testAgency();
    $this->actingAs($agency->principal)->delete($agency->baseUrl().'/settings/profile', ['password' => 'password'])
        ->assertSessionHasErrors('email');
    expect($agency->principal->fresh()->access_blocked_at)->toBeNull();
});
