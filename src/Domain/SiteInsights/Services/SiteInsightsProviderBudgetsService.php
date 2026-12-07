<?php

declare(strict_types=1);

namespace DDD\Domain\SiteInsights\Services;

use DateTimeImmutable;
use DateTimeZone;
use DDD\Domain\SiteInsights\Entities\Budgets\SiteInsightsBudgetCounter;
use DDD\Domain\SiteInsights\Entities\Budgets\SiteInsightsBudgetCounters;
use DDD\Domain\SiteInsights\Entities\Sites\InsightsSite;
use DDD\Domain\SiteInsights\Exceptions\SiteInsightsBudgetExceededException;
use DDD\Infrastructure\Cache\Apc;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;

/**
 * Call counters per site and quota, and refusals before the provider refuses. Counters are atomic increments in the
 * cache group `budgets.counterCacheGroup` names, else the first configured of the groups `redisSentinel` and `redis`
 * (shared by every pod), else APCu (per pod). Where no cache can count in the process (APCu off on the console, a
 * backend that refuses counters), calls are allowed uncounted and a warning is logged once per process: the budgets
 * are the module's own share of Google's quota, Google still enforces the quota itself (`quotaExceeded`), and the
 * per-operation limits (`callsPerOperation`) apply without a cache. Retries count; answers from the cache do not.
 */
class SiteInsightsProviderBudgetsService extends Service
{
    public const string QUOTA_SEARCH_ANALYTICS = 'searchAnalytics';
    public const string QUOTA_INSPECTION = 'inspection';
    public const string QUOTA_OTHER = 'other';

    public const string COUNTER_SCOPE_SHARED = 'shared';
    public const string COUNTER_SCOPE_PER_POD = 'perPod';
    public const string COUNTER_SCOPE_NOT_COUNTED = 'notCounted';

    public const string COUNTER_KEY_PREFIX = 'siteInsights.budget.';
    public const int MINUTE_BUCKET_TTL_SECONDS = 120;
    public const int DAY_BUCKET_TTL_SECONDS = 172800;

    /** @var string[] Groups tried in this order when `budgets.counterCacheGroup` names none (or one not configured) */
    public const array AUTOMATIC_COUNTER_CACHE_GROUPS = [Cache::CACHE_GROUP_REDIS_SENTINEL, Cache::CACHE_GROUP_REDIS];

    /** @var bool[] Warnings already logged in this process, by text */
    protected static array $loggedCounterWarnings = [];

    /**
     * Counts `$calls` against the quota of the site; above a limit nothing is counted and the calls are refused.
     *
     * @param InsightsSite $insightsSite
     * @param string $quotaKind searchAnalytics, inspection or other
     * @param int $calls
     * @return void
     * @throws SiteInsightsBudgetExceededException naming the quota and when its bucket ends
     * @throws BadRequestException for an unknown quota kind
     */
    public function reserve(InsightsSite $insightsSite, string $quotaKind, int $calls): void
    {
        if ($calls <= 0) {
            return;
        }
        $siteInsightsBudgetCounters = $this->buildCounters($insightsSite, $quotaKind);
        $counterCache = $this->getCounterCache();
        if ($counterCache === null) {
            return;
        }
        $incrementedCounterKeys = [];
        foreach ($siteInsightsBudgetCounters->getElements() as $siteInsightsBudgetCounter) {
            try {
                $counterValue = $counterCache->increment($siteInsightsBudgetCounter->key, $calls, $siteInsightsBudgetCounter->ttlSeconds);
            } catch (Throwable $counterFailure) {
                // the backend refuses counters in this process (APCu off on the console, Redis unreachable)
                $this->decrementCountersQuietly($counterCache, $incrementedCounterKeys, $calls);
                $this->logCounterWarning(
                    'Site insights budget counters failed in the cache group "' . $this->findCounterCacheGroup()
                    . '"; provider calls are allowed without counting: ' . $counterFailure->getMessage()
                );
                return;
            }
            $incrementedCounterKeys[] = $siteInsightsBudgetCounter->key;
            if ($counterValue > $siteInsightsBudgetCounter->limit) {
                $this->decrementCountersQuietly($counterCache, $incrementedCounterKeys, $calls);
                throw new SiteInsightsBudgetExceededException(sprintf(
                    'Budget of %s calls for site "%s" used up: %d of %d calls in the %s; %d more refused',
                    $quotaKind,
                    $insightsSite->key,
                    $counterValue - $calls,
                    $siteInsightsBudgetCounter->limit,
                    $siteInsightsBudgetCounter->bucketDescription,
                    $calls
                ));
            }
        }
    }

    /**
     * Gives back calls that were reserved but not made.
     *
     * @param InsightsSite $insightsSite
     * @param string $quotaKind
     * @param int $calls
     * @return void
     * @throws BadRequestException for an unknown quota kind
     */
    public function release(InsightsSite $insightsSite, string $quotaKind, int $calls): void
    {
        if ($calls <= 0) {
            return;
        }
        $siteInsightsBudgetCounters = $this->buildCounters($insightsSite, $quotaKind);
        $counterCache = $this->getCounterCache();
        if ($counterCache === null) {
            return;
        }
        $counterKeys = [];
        foreach ($siteInsightsBudgetCounters->getElements() as $siteInsightsBudgetCounter) {
            $counterKeys[] = $siteInsightsBudgetCounter->key;
        }
        $this->decrementCountersQuietly($counterCache, $counterKeys, $calls);
    }

    /**
     * Gives back calls on counters; a backend that refuses is logged once per process, never thrown.
     *
     * @param Cache $counterCache
     * @param string[] $counterKeys
     * @param int $calls
     * @return void
     */
    protected function decrementCountersQuietly(Cache $counterCache, array $counterKeys, int $calls): void
    {
        foreach ($counterKeys as $counterKey) {
            try {
                $counterCache->decrement($counterKey, $calls);
            } catch (Throwable $counterFailure) {
                $this->logCounterWarning('Site insights budget counters could not give back calls: ' . $counterFailure->getMessage());
                return;
            }
        }
    }

    /**
     * @param string $operation a key of budgets.callsPerOperation
     * @param int $plannedCalls
     * @return void
     * @throws SiteInsightsBudgetExceededException when the operation plans more calls than it may
     * @throws BadRequestException for an unknown operation
     */
    public function assertOperationBudget(string $operation, int $plannedCalls): void
    {
        $allowedCalls = $this->getSiteInsightsConfigService()->getBudgetsConfig()->getCallsAllowedForOperation($operation);
        if ($allowedCalls === null) {
            throw new BadRequestException('Unknown site insights operation "' . mb_substr($operation, 0, 40) . '"');
        }
        if ($plannedCalls > $allowedCalls) {
            throw new SiteInsightsBudgetExceededException(sprintf(
                'The operation %s would need %d provider calls; it may make %d',
                $operation,
                $plannedCalls,
                $allowedCalls
            ));
        }
    }

    /** @return string shared (Redis), perPod (APCu) or notCounted (no cache can count in this process) */
    public function getCounterScope(): string
    {
        $counterCache = $this->getCounterCache();
        if ($counterCache === null) {
            return self::COUNTER_SCOPE_NOT_COUNTED;
        }
        try {
            $counterCache->getCounter(self::COUNTER_KEY_PREFIX . 'scopeProbe');
        } catch (Throwable) {
            // a backend without counters (BadMethodCallException) or one that cannot be reached
            return self::COUNTER_SCOPE_NOT_COUNTED;
        }
        return $counterCache instanceof Apc ? self::COUNTER_SCOPE_PER_POD : self::COUNTER_SCOPE_SHARED;
    }

    /**
     * @param InsightsSite $insightsSite
     * @param string $quotaKind
     * @return SiteInsightsBudgetCounters the counters of the quota (inspection: per day and per minute)
     * @throws BadRequestException
     */
    protected function buildCounters(InsightsSite $insightsSite, string $quotaKind): SiteInsightsBudgetCounters
    {
        $budgetsConfig = $this->getSiteInsightsConfigService()->getBudgetsConfig();
        $nowTimestamp = $this->getNowTimestamp();
        $utcMoment = (new DateTimeImmutable('@' . $nowTimestamp))->setTimezone(new DateTimeZone('UTC'));
        $minuteBucket = $utcMoment->format('YmdHi');
        $minuteBucketDescription = 'minute ending ' . $utcMoment->modify('+1 minute')->format('H:i') . ' UTC';
        $propertyHash = sha1($insightsSite->property);
        $siteInsightsBudgetCounters = new SiteInsightsBudgetCounters();
        switch ($quotaKind) {
            case self::QUOTA_SEARCH_ANALYTICS:
            case self::QUOTA_OTHER:
                $perMinuteLimit = $quotaKind === self::QUOTA_SEARCH_ANALYTICS
                    ? $budgetsConfig->searchAnalyticsPerMinutePerSite * $budgetsConfig->searchAnalyticsShare
                    : $budgetsConfig->otherPerMinute * $budgetsConfig->otherShare;
                $minuteCounter = SiteInsightsBudgetCounter::create(
                    $this->buildCounterKey($quotaKind, $propertyHash, $minuteBucket),
                    self::MINUTE_BUCKET_TTL_SECONDS,
                    (int)floor($perMinuteLimit),
                    $minuteBucketDescription
                );
                $siteInsightsBudgetCounters->add($minuteCounter);
                break;
            case self::QUOTA_INSPECTION:
                $providerDayBucket = $this->getProviderDayBucket($nowTimestamp);
                $dayCounter = SiteInsightsBudgetCounter::create(
                    $this->buildCounterKey($quotaKind, $propertyHash, $providerDayBucket),
                    self::DAY_BUCKET_TTL_SECONDS,
                    (int)floor($budgetsConfig->inspectionsPerDayPerSite * $budgetsConfig->inspectionShare),
                    'day ' . $providerDayBucket . ' (Pacific Time)'
                );
                $minuteCounter = SiteInsightsBudgetCounter::create(
                    $this->buildCounterKey($quotaKind . 'PerMinute', $propertyHash, $minuteBucket),
                    self::MINUTE_BUCKET_TTL_SECONDS,
                    (int)floor($budgetsConfig->inspectionsPerMinutePerSite * $budgetsConfig->inspectionShare),
                    $minuteBucketDescription
                );
                $siteInsightsBudgetCounters->add($dayCounter, $minuteCounter);
                break;
            default:
                throw new BadRequestException('Unknown quota kind "' . mb_substr($quotaKind, 0, 40) . '"');
        }
        return $siteInsightsBudgetCounters;
    }

    /**
     * @param string $quotaKind
     * @param string $propertyHash
     * @param string $bucket
     * @return string
     */
    protected function buildCounterKey(string $quotaKind, string $propertyHash, string $bucket): string
    {
        return self::COUNTER_KEY_PREFIX . $quotaKind . '.' . $propertyHash . '.' . $bucket;
    }

    /**
     * @param int $nowTimestamp
     * @return string the provider's day (Pacific Time) as `Ymd`
     */
    protected function getProviderDayBucket(int $nowTimestamp): string
    {
        return (new DateTimeImmutable('@' . $nowTimestamp))
            ->setTimezone(new DateTimeZone(GoogleSearchConsoleSourceService::DAY_TIME_ZONE))
            ->format('Ymd');
    }

    /**
     * @return Cache|null the cache of {@see findCounterCacheGroup()}; null (calls are not counted, a warning is logged
     *         once per process) when that group runs on APCu and APCu does not work in this SAPI
     */
    protected function getCounterCache(): ?Cache
    {
        $counterCache = Cache::instance($this->findCounterCacheGroup());
        if ($counterCache instanceof Apc && !$this->isApcuUsable()) {
            $this->logCounterWarning(
                'Site insights budget counters: no shared cache group is configured (budgets.counterCacheGroup, '
                . implode(', ', self::AUTOMATIC_COUNTER_CACHE_GROUPS) . ') and APCu is off in this process '
                . '(apc.enable_cli=0 on the console); provider calls are allowed without counting'
            );
            return null;
        }
        return $counterCache;
    }

    /**
     * The cache group of the counters: `budgets.counterCacheGroup` when it names a configured group (or the APC group),
     * else the first configured of {@see AUTOMATIC_COUNTER_CACHE_GROUPS}, else the APC group (per pod). A setting that
     * names a group that is not configured is logged once per process and skipped.
     *
     * @return string
     */
    protected function findCounterCacheGroup(): string
    {
        $configuredCounterCacheGroup = $this->readCounterCacheGroupSetting();
        if ($configuredCounterCacheGroup !== null) {
            if ($configuredCounterCacheGroup === Cache::CACHE_GROUP_APC || $this->isCacheGroupConfigured($configuredCounterCacheGroup)) {
                return $configuredCounterCacheGroup;
            }
            $this->logCounterWarning(
                'Site insights budget counters: ' . SiteInsightsConfigService::SETTING_COUNTER_CACHE_GROUP
                . ' names the cache group "' . $configuredCounterCacheGroup . '", which is not configured; the automatic'
                . ' choice applies'
            );
        }
        foreach (self::AUTOMATIC_COUNTER_CACHE_GROUPS as $automaticCounterCacheGroup) {
            if ($this->isCacheGroupConfigured($automaticCounterCacheGroup)) {
                return $automaticCounterCacheGroup;
            }
        }
        return Cache::CACHE_GROUP_APC;
    }

    /** Seam for tests: `budgets.counterCacheGroup` ({@see SiteInsightsConfigService::getCounterCacheGroupSetting()}) */
    protected function readCounterCacheGroupSetting(): ?string
    {
        return $this->getSiteInsightsConfigService()->getCounterCacheGroupSetting();
    }

    /**
     * Seam for tests: whether the application configured the cache group. Core gives a group without configuration
     * the APC configuration, so `Cache::instance()` alone cannot tell.
     *
     * @param string $cacheGroup
     * @return bool
     */
    protected function isCacheGroupConfigured(string $cacheGroup): bool
    {
        return Cache::getCacheConfig($cacheGroup) !== [];
    }

    /**
     * Seam for tests: logs a counter warning once per process (issues log, level warning).
     *
     * @param string $warningText
     * @return void
     */
    protected function logCounterWarning(string $warningText): void
    {
        if (isset(static::$loggedCounterWarnings[$warningText])) {
            return;
        }
        static::$loggedCounterWarnings[$warningText] = true;
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(new RuntimeException($warningText), LogLevel::WARNING);
        } catch (Throwable) {
            error_log($warningText);
        }
    }

    /** Seam for tests: whether APCu counters work in this SAPI */
    protected function isApcuUsable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    /** Seam for tests: the current time */
    protected function getNowTimestamp(): int
    {
        return time();
    }

    protected function getSiteInsightsConfigService(): SiteInsightsConfigService
    {
        return DDDService::instance()->getService(SiteInsightsConfigService::class);
    }
}
