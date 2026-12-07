<?php

declare(strict_types=1);

namespace DDD\Tests\SiteInsights\Support;

use RuntimeException;

/**
 * An APCu cache whose counters refuse like Core's `Apc` in a console process with `apc.enable_cli=0` ("APCu increment
 * failed"): after `$incrementsBeforeRefusal` increments every counter call throws (a decrement only for a counter it
 * never created).
 */
class RefusingCounterCache extends InMemoryCache
{
    public int $incrementsBeforeRefusal = 0;

    public int $refusedCounterCalls = 0;

    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        if ($this->incrementsBeforeRefusal <= 0) {
            $this->refuseCounterCall('increment', $key);
        }
        $this->incrementsBeforeRefusal--;
        return parent::increment($key, $by, $ttl);
    }

    public function decrement(string $key, int $by = 1): int
    {
        if ($this->incrementsBeforeRefusal <= 0 && !isset($this->countersByKey[$key])) {
            $this->refuseCounterCall('decrement', $key);
        }
        return parent::decrement($key, $by);
    }

    public function getCounter(string $key): int
    {
        if ($this->incrementsBeforeRefusal <= 0) {
            $this->refuseCounterCall('fetch', $key);
        }
        return parent::getCounter($key);
    }

    protected function refuseCounterCall(string $counterOperation, string $key): never
    {
        $this->refusedCounterCalls++;
        throw new RuntimeException("APCu {$counterOperation} failed for counter '{$key}'.");
    }
}
