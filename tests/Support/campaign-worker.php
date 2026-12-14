<?php

use App\Models\Campaign;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Campaigns\CampaignScheduler;
use App\Services\Campaigns\CampaignService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.pgsql.database') !== 'chait_test'
    || config('database.connections.pgsql.url') || ! preg_match('/\Achait_campaign_[a-f0-9]{24}\z/', config('database.connections.pgsql.search_path'))) {
    throw new RuntimeException('An isolated campaign test schema is required.');
}
$barrier = $argv[4];
if (! preg_match('/\Achait_campaign_barrier_[a-f0-9]{24}\z/', basename($barrier)) || ! is_dir($barrier)) {
    throw new RuntimeException('Invalid barrier.');
}
Queue::fake();
config(['campaigns.enabled' => true]);
Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00', 'UTC'));
touch($barrier.'/ready-'.getmypid());
$deadline = microtime(true) + 10;
while (count(glob($barrier.'/ready-*')) < 2) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Barrier timeout.');
    }
    usleep(10000);
}
$workspaceId = (int) $argv[1];
$campaignId = (int) $argv[2];
if ($argv[3] === 'dispatch') {
    app(CampaignScheduler::class)->execute($workspaceId);
} else {
    $c = Campaign::findOrFail($campaignId);
    app(CampaignService::class)->control(Workspace::findOrFail($workspaceId), User::findOrFail($c->created_by), $campaignId, $argv[3]);
}
echo "ok\n";
