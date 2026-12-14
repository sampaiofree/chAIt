<?php

namespace App\Services\Flows;

class AiTurnBudget
{
    private float $started;

    private int $calls = 0;

    private int $httpCalls = 0;

    private float $carriedSeconds = 0;

    public function __construct()
    {
        $this->started = hrtime(true) / 1e9;
    }

    public function timeout(float $maximum): float
    {
        $remaining = 150 - $this->elapsed();
        if ($remaining <= 0) {
            throw new AiTurnLimitException('ai_turn_time_limit');
        }

        return min($maximum, $remaining);
    }

    public function toolCall(): void
    {
        $this->timeout(150);
        if (++$this->calls > 20) {
            throw new AiTurnLimitException('ai_turn_action_limit');
        }
    }

    public function httpCall(): bool
    {
        $this->timeout(10);

        return ++$this->httpCalls <= 5;
    }

    public function httpCalls(): int
    {
        return $this->httpCalls;
    }

    public function toolCalls(): int
    {
        return $this->calls;
    }

    public function elapsed(): float
    {
        return $this->carriedSeconds + (hrtime(true) / 1e9 - $this->started);
    }

    public function restore(int $calls, float $elapsed, int $httpCalls = 0): void
    {
        $this->calls = $calls;
        $this->httpCalls = $httpCalls;
        $this->carriedSeconds = $elapsed;
    }
}
