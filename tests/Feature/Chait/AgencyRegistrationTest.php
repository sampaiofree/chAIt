<?php

use App\Jobs\SendAgencyAccessEmail;
use App\Models\AgencyAccessDelivery;
use App\Models\AgencyRegistrationOperation;
use App\Models\AgencyRegistrationReceipt;
use App\Models\AgencyRegistrationWebhook;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\AgencyResetPassword;
use App\Services\AgencyRegistrations\AccessEmailDelivery;
use App\Services\ExternalWebhooks\PayloadFields;
use App\Services\Tenancy\TenantMailer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->withoutVite();
    Queue::fake([SendAgencyAccessEmail::class]);
});

function registrationPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'purchase' => ['id' => 'order-1', 'status' => 'approved'],
        'customer' => ['name' => 'Maria', 'email' => 'maria@example.test', 'ddd' => '11', 'phone' => '999999999'],
    ], $overrides);
}

function registrationFixture(string $domain = 'signup.example.test'): array
{
    $tenant = Tenant::create(['kind' => 'agency', 'name' => 'Agência Cadastro', 'domain' => $domain, 'smtp_settings' => [
        'host' => 'smtp.example.test', 'port' => 587, 'security' => 'tls', 'username' => 'test', 'password' => 'smtp-test-password',
        'from_address' => 'acesso@example.test', 'from_name' => 'Agência Cadastro',
    ]]);
    $admin = User::factory()->create(['tenant_id' => $tenant->id]);
    $tenant->update(['principal_user_id' => $admin->id]);
    $secret = bin2hex(random_bytes(32));
    $config = [
        'name' => 'Compras', 'status' => 'active',
        'mappings' => ['name' => ['customer', 'name'], 'email' => ['customer', 'email'], 'external_id' => ['purchase', 'id']],
        'phone_parts' => [['text' => '55'], ['source_path' => ['customer', 'ddd']], ['source_path' => ['customer', 'phone']]],
        'condition' => ['source_path' => ['purchase', 'status'], 'value' => 'approved'],
    ];
    $sample = json_encode(registrationPayload());
    $webhook = AgencyRegistrationWebhook::create([
        'tenant_id' => $tenant->id, 'secret' => $secret, 'secret_hash' => hash('sha256', $secret),
        'sample_payload' => $sample, 'payload_fields' => app(PayloadFields::class)->extract(json_decode($sample)), ...$config,
    ]);

    return ['tenant' => $tenant->fresh(), 'admin' => $admin->fresh(), 'webhook' => $webhook, 'config' => $config,
        'url' => $tenant->baseUrl().'/webhooks/agencia-cadastros/'.$secret,
        'editor' => $tenant->baseUrl().'/agencia/cadastros-automaticos/'.$webhook->id];
}

test('agency admin manages multiple secret URLs and other tenants cannot access them', function () {
    $f = registrationFixture();
    $other = registrationFixture('other.example.test');
    $this->actingAs($f['admin'])->postJson($f['tenant']->baseUrl().'/agencia/cadastros-automaticos', ['name' => 'Outra plataforma'])->assertCreated();
    $this->get($f['tenant']->baseUrl().'/agencia/cadastros-automaticos')->assertOk()->assertInertia(fn ($page) => $page->has('webhooks', 2));
    expect($f['webhook']->getRawOriginal('secret'))->not->toBe($f['webhook']->secret);
    $this->actingAs($other['admin'])->get($other['tenant']->baseUrl().'/agencia/cadastros-automaticos/'.$f['webhook']->id)->assertNotFound();
    $this->postJson($other['tenant']->baseUrl().'/webhooks/agencia-cadastros/'.$f['webhook']->secret, registrationPayload())->assertNotFound();
    $this->postJson('/webhooks/agencia-cadastros/'.$f['webhook']->secret, registrationPayload())->assertNotFound();
});

test('configuration requires complete mappings a phone field and agency SMTP before activation', function () {
    $f = registrationFixture();
    $f['tenant']->update(['smtp_settings' => null]);
    $this->actingAs($f['admin'])->putJson($f['editor'], [...$f['config'], 'mappings' => [], 'phone_parts' => [['text' => '5511999999999']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['smtp', 'mappings.name', 'mappings.email', 'mappings.external_id', 'phone_parts']);
    $this->putJson($f['editor'], [...$f['config'], 'status' => 'test'])->assertOk();
});

test('test capture and simulation do not provision accounts or consume operation IDs', function () {
    $f = registrationFixture();
    $f['webhook']->update(['status' => 'test']);
    $this->actingAs($f['admin'])->postJson($f['editor'].'/capture')->assertOk();
    $this->postJson($f['url'], registrationPayload())->assertOk()->assertJsonPath('data.status', 'captured');
    expect(AgencyRegistrationOperation::count())->toBe(0)->and(Workspace::count())->toBe(0)->and(User::count())->toBe(1);
    $this->postJson($f['editor'].'/simulate', [...$f['config'], 'payload' => json_encode(registrationPayload())])
        ->assertOk()->assertJsonPath('data.status', 'simulated')->assertJsonPath('data.fields.phone', '5511999999999');
    expect(AgencyRegistrationOperation::count())->toBe(0)->and(AgencyAccessDelivery::count())->toBe(0);
    $this->putJson($f['editor'], $f['config'])->assertOk();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
});

test('new registration creates owner workspace agency membership and an encrypted email outbox', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated()->assertJsonPath('data.status', 'created')
        ->assertJsonPath('data.user_created', true)->assertJsonMissingPath('data.password');
    $user = User::where('email', 'maria@example.test')->sole();
    $workspace = Workspace::sole();
    $delivery = AgencyAccessDelivery::sole();
    $password = $delivery->temporary_password;
    expect($workspace->name)->toBe('Workspace de Maria')->and($user->phone)->toBe('5511999999999')
        ->and($user->must_change_password)->toBeTrue()->and($user->current_workspace_id)->toBe($workspace->id)
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and($delivery->getRawOriginal('temporary_password'))->not->toBe($password)
        ->and($user->membershipFor($workspace)->role)->toBe('owner')
        ->and($f['admin']->canAccessWorkspace($workspace))->toBeTrue();
    $this->actingAs($f['admin'])->getJson($f['editor'].'/snapshot')->assertOk()->assertDontSee($password)
        ->assertJsonMissingPath('data.receipts.0.delivery.temporary_password');
});

test('duplicate IDs are idempotent and conflicting email addresses are rejected', function () {
    $f = registrationFixture();
    $first = $this->postJson($f['url'], registrationPayload())->assertCreated()->json('data.workspace_id');
    $this->postJson($f['url'], registrationPayload())->assertOk()->assertJsonPath('data.status', 'duplicate')->assertJsonPath('data.workspace_id', $first);
    $this->postJson($f['url'], registrationPayload(['customer' => ['email' => 'other@example.test']]))->assertConflict()->assertJsonPath('error.code', 'operation_conflict');
    expect(Workspace::count())->toBe(1)->and(AgencyAccessDelivery::count())->toBe(1);
});

test('different IDs preserve an existing account and number repeated workspace names', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $user = User::where('email', 'maria@example.test')->sole();
    $password = $user->password;
    $selected = $user->current_workspace_id;
    foreach (['order-2', 'order-3'] as $id) {
        $this->postJson($f['url'], registrationPayload(['purchase' => ['id' => $id], 'customer' => ['name' => 'Nome diferente', 'email' => 'MARIA@example.test']]))
            ->assertCreated()->assertJsonPath('data.user_created', false);
    }
    expect($user->fresh()->name)->toBe('Maria')->and($user->fresh()->password)->toBe($password)
        ->and($user->fresh()->current_workspace_id)->toBe($selected)
        ->and(Workspace::orderBy('id')->pluck('name')->all())->toBe(['Workspace de Maria', 'Workspace de Maria (2)', 'Workspace de Maria (3)'])
        ->and(AgencyAccessDelivery::where('kind', 'workspace_added')->whereNull('temporary_password')->count())->toBe(2);
});

test('ignored conditions invalid payloads and disabled hooks never consume an ID', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], ['purchase' => ['id' => 'order-1', 'status' => 'pending']])->assertOk()->assertJsonPath('data.status', 'ignored');
    $this->postJson($f['url'], registrationPayload(['customer' => ['email' => 'invalid']]))->assertUnprocessable();
    $f['webhook']->update(['status' => 'inactive']);
    $this->postJson($f['url'], registrationPayload())->assertOk()->assertJsonPath('data.status', 'ignored');
    expect(AgencyRegistrationOperation::count())->toBe(0);
    $f['webhook']->update(['status' => 'active']);
    $this->postJson($f['url'], registrationPayload())->assertCreated();
});

test('invalid phones missing IDs malformed JSON and unsupported formats are rejected', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload(['customer' => ['phone' => 'not-a-phone']]))->assertUnprocessable();
    $this->postJson($f['url'], registrationPayload(['purchase' => ['id' => '']]))->assertUnprocessable();
    $this->postJson($f['url'], [registrationPayload()])->assertUnprocessable();
    $this->call('POST', $f['url'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{bad json')->assertStatus(400);
    $this->post($f['url'], registrationPayload())->assertStatus(415);
    expect(Workspace::count())->toBe(0);
});

test('secret rotation preserves completed IDs and invalidates the old URL', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $response = $this->actingAs($f['admin'])->postJson($f['editor'].'/rotate')->assertOk();
    $this->postJson($f['url'], registrationPayload())->assertNotFound();
    $this->postJson($response->json('data.url'), registrationPayload())->assertOk()->assertJsonPath('data.status', 'duplicate');
});

test('identical operation IDs in different webhooks remain independent', function () {
    $f = registrationFixture();
    $secret = bin2hex(random_bytes(32));
    $other = $f['webhook']->replicate();
    $other->secret = $secret;
    $other->secret_hash = hash('sha256', $secret);
    $other->save();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $this->postJson($other->endpointUrl(), registrationPayload())->assertCreated();
    expect(Workspace::count())->toBe(2)->and(User::where('email', 'maria@example.test')->count())->toBe(1);
});

test('blocked accounts are not reactivated or given another workspace', function () {
    $f = registrationFixture();
    $user = User::factory()->create(['tenant_id' => $f['tenant']->id, 'email' => 'maria@example.test', 'access_blocked_at' => now()]);
    $this->postJson($f['url'], registrationPayload())->assertConflict()->assertJsonPath('error.code', 'account_unavailable');
    expect(Workspace::count())->toBe(0)->and($user->fresh()->access_blocked_at)->not->toBeNull();
});

test('history cleanup preserves operations and repeat protection', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    AgencyRegistrationReceipt::query()->update(['created_at' => now()->subDays(31)]);
    expect(Artisan::call('agency-registrations:prune-receipts'))->toBe(0)->and(AgencyRegistrationReceipt::count())->toBe(0);
    $this->postJson($f['url'], registrationPayload())->assertOk()->assertJsonPath('data.status', 'duplicate');
});

test('new accounts must change their temporary password before accessing pages APIs or realtime', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $delivery = AgencyAccessDelivery::sole();
    $password = $delivery->temporary_password;
    $user = User::where('email', 'maria@example.test')->sole();
    $this->post($f['tenant']->baseUrl().'/login', ['email' => $user->email, 'password' => $password])->assertRedirect('/primeiro-acesso/senha');
    $marker = session('temporary_access');
    $this->get($f['tenant']->baseUrl().'/dashboard')->assertRedirect('/primeiro-acesso/senha');
    $this->getJson($f['tenant']->baseUrl().'/workspaces/'.$user->current_workspace_id.'/leads')->assertStatus(423)->assertJsonPath('code', 'password_change_required');
    $this->postJson($f['tenant']->baseUrl().'/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-chat.user.'.$user->id])->assertStatus(423);
    $this->post($f['tenant']->baseUrl().'/primeiro-acesso/senha', ['password' => $password, 'password_confirmation' => $password])->assertSessionHasErrors('password');
    $this->post($f['tenant']->baseUrl().'/primeiro-acesso/senha', ['password' => 'nova-senha-123', 'password_confirmation' => 'nova-senha-123'])->assertRedirect('/dashboard');
    expect($user->fresh()->must_change_password)->toBeFalse()->and($delivery->fresh()->temporary_password)->toBeNull();
    $this->get($f['tenant']->baseUrl().'/dashboard')->assertOk();
    $this->actingAs($user->fresh())->withSession(['temporary_access' => $marker])->get($f['tenant']->baseUrl().'/dashboard')->assertRedirect('/login');
    $this->assertGuest();
});

test('normal password recovery clears temporary access and cancels stale credentials', function () {
    Notification::fake();
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $user = User::where('email', 'maria@example.test')->sole();
    $this->post($f['tenant']->baseUrl().'/forgot-password', ['email' => $user->email])->assertSessionHas('status');
    $token = Notification::sent($user, AgencyResetPassword::class)->first()->token;
    $this->post($f['tenant']->baseUrl().'/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'recuperada-123', 'password_confirmation' => 'recuperada-123'])->assertRedirect();
    expect($user->fresh()->must_change_password)->toBeFalse()->and(AgencyAccessDelivery::sole()->status)->toBe('superseded');
});

test('email failures retry automatically with the same secret and allow a manual retry after exhaustion', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $delivery = AgencyAccessDelivery::sole();
    $password = $delivery->temporary_password;
    $this->mock(TenantMailer::class)->shouldReceive('send')->times(5)->andThrow(new RuntimeException('Do not log this password'));
    $emails = app(AccessEmailDelivery::class);
    foreach ([60, 300, 1800, 7200, null] as $index => $delay) {
        $emails->send($delivery->id);
        $delivery->refresh();
        expect($delivery->attempts)->toBe($index + 1)->and($delivery->temporary_password)->toBe($password);
        if ($delay) {
            expect($delivery->status)->toBe('pending');
            $this->travel($delay)->seconds();
        }
    }
    expect($delivery->status)->toBe('failed')->and(Workspace::count())->toBe(1);
    $this->mock(TenantMailer::class)->shouldReceive('send')->once()->withArgs(function ($tenant, $recipient, $subject, $body, $html) use ($password) {
        expect($body)->toContain(e($password), 'Agência Cadastro', 'https://signup.example.test/login')->not->toContain('chAIt');

        return $recipient === 'maria@example.test' && $html;
    });
    $this->actingAs($f['admin'])->postJson($f['editor'].'/deliveries/'.$delivery->id.'/retry')->assertOk();
    $emails->send($delivery->id);
    expect($delivery->fresh()->status)->toBe('sent')->and($delivery->fresh()->temporary_password)->toBeNull();
    $emails->send($delivery->id);
});

test('existing accounts receive a workspace notice without a password', function () {
    $f = registrationFixture();
    User::factory()->create(['tenant_id' => $f['tenant']->id, 'email' => 'maria@example.test']);
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    $this->mock(TenantMailer::class)->shouldReceive('send')->once()->withArgs(function ($tenant, $email, $subject, $body) {
        expect($body)->toContain('sua senha atual')->not->toContain('Sua senha temporária');

        return true;
    });
    app(AccessEmailDelivery::class)->send(AgencyAccessDelivery::sole()->id);
    expect(AgencyAccessDelivery::sole()->status)->toBe('sent');
});

test('email recovery scans durable outbox records when dispatch did not run', function () {
    $f = registrationFixture();
    $this->postJson($f['url'], registrationPayload())->assertCreated();
    expect(app(AccessEmailDelivery::class)->recover())->toBe(1)->and(AgencyAccessDelivery::sole()->status)->toBe('pending');
});

test('parallel calls across hooks share one account and repeated IDs create only one workspace', function () {
    $schema = 'chait_registration_'.bin2hex(random_bytes(12));
    $original = DB::getDefaultConnection();
    $base = config('database.connections.pgsql');
    config(['database.connections.registration_admin' => $base, 'database.connections.registration_parallel' => [...$base, 'search_path' => $schema]]);
    $admin = DB::connection('registration_admin');
    $admin->statement('CREATE SCHEMA "'.$schema.'"');
    try {
        expect(Artisan::call('migrate', ['--database' => 'registration_parallel', '--force' => true]))->toBe(0);
        DB::setDefaultConnection('registration_parallel');
        $f = registrationFixture();
        $other = $f['webhook']->replicate();
        $secret = bin2hex(random_bytes(32));
        $other->secret = $secret;
        $other->secret_hash = hash('sha256', $secret);
        $other->save();
        $env = [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'chait_test',
            'DB_HOST' => $base['host'], 'DB_PORT' => (string) $base['port'], 'DB_USERNAME' => $base['username'],
            'DB_PASSWORD' => $base['password'], 'DB_SCHEMA' => $schema, 'DB_URL' => '', 'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BCRYPT_ROUNDS' => '4',
        ];
        $run = function (array $ids, array $payload) use ($env): array {
            $barrier = sys_get_temp_dir().'/chait_registration_barrier_'.bin2hex(random_bytes(12));
            mkdir($barrier, 0700);
            try {
                $processes = array_map(fn ($id) => new Process([
                    PHP_BINARY, base_path('tests/Support/registration-worker.php'), (string) $id, base64_encode(json_encode($payload)), $barrier,
                ], base_path(), $env), $ids);
                foreach ($processes as $process) {
                    $process->setTimeout(20);
                    $process->start();
                }
                $results = [];
                foreach ($processes as $process) {
                    $process->wait();
                    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
                    $results[] = json_decode(trim($process->getOutput()), true, 32, JSON_THROW_ON_ERROR);
                }

                return $results;
            } finally {
                foreach (glob($barrier.'/*') as $file) {
                    unlink($file);
                }
                rmdir($barrier);
            }
        };
        $results = $run([$f['webhook']->id, $other->id], registrationPayload());
        expect(array_column($results, 'status'))->toBe(['created', 'created'])
            ->and(User::where('email', 'maria@example.test')->count())->toBe(1)
            ->and(Workspace::count())->toBe(2)
            ->and(AgencyAccessDelivery::where('kind', 'new_account')->count())->toBe(1);
        $results = $run([$f['webhook']->id, $f['webhook']->id], registrationPayload(['purchase' => ['id' => 'race-2']]));
        $statuses = array_column($results, 'status');
        sort($statuses);
        expect($statuses)->toBe(['created', 'duplicate'])->and(Workspace::count())->toBe(3)
            ->and(Workspace::orderBy('id')->pluck('name')->all())->toBe(['Workspace de Maria', 'Workspace de Maria (2)', 'Workspace de Maria (3)']);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('registration_parallel');
        $admin->statement('DROP SCHEMA "'.$schema.'" CASCADE');
        DB::purge('registration_admin');
    }
});
