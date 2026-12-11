<?php

namespace App\Jobs\Chat;

use App\Models\UazapiConnection;
use App\Queue\Middleware\LowPriorityCapacity;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Uazapi\UazapiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class CheckChatConnection implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 15;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public int $connectionId, public int $requestedAt)
    {
        $this->onConnection('redis')->onQueue('connection-checks');
    }

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function middleware(): array
    {
        return [new LowPriorityCapacity];
    }

    public function handle(ChatConnectionAccess $access, UazapiClient $client): void
    {
        $connection = UazapiConnection::find($this->connectionId);
        if (! $connection || ! $connection->instance_token || ! $access->active($connection->workspace_id) || now()->timestamp - $this->requestedAt > 240) {
            return;
        }
        $access->check($connection, $client);
    }
}
