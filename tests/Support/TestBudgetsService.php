<?php

declare(strict_types=1);

namespace DDD\Tests\SiteInsights\Support;

use DDD\Domain\SiteInsights\Services\SiteInsightsProviderBudgetsService;
use DDD\Infrastructure\Cache\Cache;

/** The budgets with counters in the installed in-memory cache at a fixed moment */
class TestBudgetsService extends SiteInsightsProviderBudgetsService
{
    public int $nowTimestamp = FixedClockGoogleSearchConsoleSourceService::DEFAULT_NOW_TIMESTAMP;

    public bool $apcuUsable = true;

    /** @var string[] The cache groups the application counts as configured */
    public array $configuredCacheGroups = [Cache::CACHE_GROUP_REDIS_SENTINEL];

    /** @var string|null budgets.counterCacheGroup as the test sets it (the config is read when null) */
    public ?string $counterCacheGroupSetting = null;

    /** @var string[] Warnings logged, in order (each once per process) */
    public array $loggedWarnings = [];

    public function __construct()
    {
        static::$loggedCounterWarnings = [];
    }

    public function findCounterCacheGroupForTest(): string
    {
        return $this->findCounterCacheGroup();
    }

    protected function readCounterCacheGroupSetting(): ?string
    {
        return $this->counterCacheGroupSetting ?? parent::readCounterCacheGroupSetting();
    }

    protected function isApcuUsable(): bool
    {
        return $this->apcuUsable;
    }

    protected function isCacheGroupConfigured(string $cacheGroup): bool
    {
        return in_array($cacheGroup, $this->configuredCacheGroups, true);
    }

    protected function logCounterWarning(string $warningText): void
    {
        if (isset(static::$loggedCounterWarnings[$warningText])) {
            return;
        }
        static::$loggedCounterWarnings[$warningText] = true;
        $this->loggedWarnings[] = $warningText;
    }

    protected function getNowTimestamp(): int
    {
        return $this->nowTimestamp;
    }
}
