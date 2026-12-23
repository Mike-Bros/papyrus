<?php

namespace App\Profiling;

/**
 * Counts the queries of the current request. Reset by the request middleware.
 */
final class QueryTally
{
    public int $count = 0;

    public float $milliseconds = 0.0;

    public function add(float $milliseconds): void
    {
        $this->count++;
        $this->milliseconds += $milliseconds;
    }

    public function reset(): void
    {
        $this->count = 0;
        $this->milliseconds = 0.0;
    }
}
