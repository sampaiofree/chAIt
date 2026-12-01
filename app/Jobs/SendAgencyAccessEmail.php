<?php

namespace App\Jobs;

use App\Services\AgencyRegistrations\AccessEmailDelivery;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendAgencyAccessEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $deliveryId) {}

    public function handle(AccessEmailDelivery $delivery): void
    {
        $delivery->send($this->deliveryId);
    }
}
