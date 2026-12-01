<?php

use App\Jobs\SendAgencyAccessEmail;
use App\Models\AgencyRegistrationWebhook;
use App\Services\AgencyRegistrations\RegistrationProcessor;
use App\Services\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $error): void {
    fwrite(STDERR, 'Registration concurrency worker failed: '.$error::class."\n");
    exit(1);
});
if (! $app->environment('testing') || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'chait_test'
    || config('database.connections.pgsql.url')
    || ! preg_match('/\Achait_registration_[a-f0-9]{24}\z/', config('database.connections.pgsql.search_path'))) {
    throw new RuntimeException('An isolated registration test schema is required.');
}
$barrier = $argv[3];
if (! preg_match('/\Achait_registration_barrier_[a-f0-9]{24}\z/', basename($barrier)) || ! is_dir($barrier)) {
    throw new RuntimeException('Invalid test barrier.');
}
Queue::fake([SendAgencyAccessEmail::class]);
$webhook = AgencyRegistrationWebhook::findOrFail((int) $argv[1]);
app(TenantContext::class)->tenant = $webhook->tenant;
$payload = json_decode(base64_decode($argv[2]), false, 32, JSON_THROW_ON_ERROR);
touch($barrier.'/ready-'.getmypid());
$deadline = microtime(true) + 10;
while (count(glob($barrier.'/ready-*')) < 2) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Test barrier timed out.');
    }
    usleep(10000);
}
$result = app(RegistrationProcessor::class)->process($webhook, $payload);
echo json_encode(['status' => $result['status'], 'workspace_id' => $result['workspace_id'], 'user_created' => $result['user_created']]), "\n";
