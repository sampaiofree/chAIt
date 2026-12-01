<?php

use App\Models\Tenant;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\CreateUserWorkspace;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantMailer;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

test('each SMTP send uses an independent transport and preserves platform configuration', function () {
    $original = config('mail');
    $manager = $this->mock(MailManager::class);
    foreach (['alpha', 'beta'] as $index => $name) {
        $tenant = Tenant::create(['kind' => 'agency', 'name' => $name, 'domain' => $name.'.example.test', 'smtp_settings' => [
            'host' => '8.8.8.8', 'port' => 587, 'security' => 'tls', 'username' => $name,
            'password' => 'secret-'.$name, 'from_address' => $name.'@example.test', 'from_name' => $name,
        ]]);
        $transport = new EsmtpTransport('8.8.8.8', 587, false);
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('getSymfonyTransport')->andReturn($transport);
        $mailer->shouldReceive('raw')->once()->withArgs(function ($body, $callback) use ($name): bool {
            $email = new Email;
            $callback(new Message($email));
            expect($email->getFrom()[0]->getAddress())->toBe($name.'@example.test')
                ->and($email->getSubject())->toBe('Mensagem '.$name)
                ->and($email->getTo()[0]->getAddress())->toBe('recipient@example.test');

            return $body === 'Body '.$name;
        });
        $manager->shouldReceive('build')->once()->withArgs(fn ($config) => $config['username'] === $name && $config['password'] === 'secret-'.$name && $config['host'] === '8.8.8.8')->andReturn($mailer);
        app(TenantMailer::class)->send($tenant, 'recipient@example.test', 'Mensagem '.$name, 'Body '.$name);
    }
    expect(config('mail'))->toBe($original);
});

test('SMTP cannot connect to private network addresses or use a central fallback', function () {
    $tenant = Tenant::create(['kind' => 'agency', 'name' => 'Alpha', 'domain' => 'alpha.example.test', 'smtp_settings' => [
        'host' => '127.0.0.1', 'port' => 587, 'security' => 'tls', 'username' => 'alpha',
        'password' => 'secret', 'from_address' => 'alpha@example.test', 'from_name' => 'Alpha',
    ]]);
    $manager = $this->mock(MailManager::class);
    $manager->shouldNotReceive('build');
    $manager->shouldNotReceive('mailer');
    expect(fn () => app(TenantMailer::class)->send($tenant, 'recipient@example.test', 'Teste', 'Teste'))
        ->toThrow(RuntimeException::class, 'O SMTP deve usar um endereço público.');
});

test('tenant migration preserves existing users workspaces memberships and reset tokens', function () {
    (require database_path('migrations/2026_11_25_000002_create_agency_registration_webhooks.php'))->down();
    $migration = require database_path('migrations/2026_11_25_000001_create_tenants.php');
    $migration->down();
    $password = password_hash('existing-password', PASSWORD_BCRYPT);
    $user = DB::table('users')->insertGetId(['name' => 'Existente', 'email' => 'existing@example.test', 'password' => $password, 'created_at' => now(), 'updated_at' => now()]);
    $workspace = DB::table('workspaces')->insertGetId(['name' => 'Existente', 'slug' => 'existing-migration', 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('users')->where('id', $user)->update(['current_workspace_id' => $workspace]);
    DB::table('workspace_memberships')->insert(['user_id' => $user, 'workspace_id' => $workspace, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('password_reset_tokens')->insert(['email' => 'existing@example.test', 'token' => 'existing-hash', 'created_at' => now()]);
    $migration->up();
    $platform = Tenant::platform();
    expect(DB::table('users')->where('id', $user)->value('tenant_id'))->toBe($platform->id)
        ->and(DB::table('users')->where('id', $user)->value('password'))->toBe($password)
        ->and(DB::table('users')->where('id', $user)->value('current_workspace_id'))->toBe($workspace)
        ->and(DB::table('workspaces')->where('id', $workspace)->value('tenant_id'))->toBe($platform->id)
        ->and(DB::table('workspace_memberships')->where('user_id', $user)->value('workspace_id'))->toBe($workspace)
        ->and(DB::table('password_reset_tokens')->where('tenant_id', $platform->id)->value('token'))->toBe('existing-hash');
});

test('tenant migration refuses ambiguous legacy emails before changing the schema', function () {
    (require database_path('migrations/2026_11_25_000002_create_agency_registration_webhooks.php'))->down();
    $migration = require database_path('migrations/2026_11_25_000001_create_tenants.php');
    $migration->down();
    foreach (['Legacy@example.test', 'legacy@example.test'] as $email) {
        DB::table('users')->insert(['name' => 'Legacy', 'email' => $email, 'password' => 'hash']);
    }
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Existem e-mails equivalentes');
    expect(Schema::hasTable('tenants'))->toBeFalse();
});

test('a canonical WhatsApp callback resolves the agency without a browser session', function () {
    Queue::fake();
    $tenant = Tenant::create(['kind' => 'agency', 'name' => 'Alpha', 'domain' => 'alpha.example.test']);
    $other = Tenant::create(['kind' => 'agency', 'name' => 'Beta', 'domain' => 'beta.example.test']);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $workspace = app(CreateUserWorkspace::class)->create($user, 'Alpha');
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'webhook_secret_hash' => hash('sha256', 'valid-secret')]);
    $path = '/webhooks/uazapi/'.$connection->id.'/valid-secret';
    $this->postJson($path, ['EventType' => 'connection', 'status' => 'connected'])->assertOk()->assertJsonPath('ok', true);
    $this->postJson($other->baseUrl().$path, ['EventType' => 'connection', 'status' => 'connected'])->assertNotFound();
    expect(app(TenantContext::class)->tenant)->toBeNull();
});
