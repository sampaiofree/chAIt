<?php

namespace App\Services\Chat;

class TransportContext
{
    public bool $direct = false;

    public bool $background = false;

    public ?int $executionId = null;
}
