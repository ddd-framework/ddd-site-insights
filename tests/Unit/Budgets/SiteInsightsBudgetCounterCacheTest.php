<?php

declare(strict_types=1);

namespace DDD\Tests\SiteInsights\Unit\Budgets;

use DDD\Domain\SiteInsights\Services\SiteInsightsConfigService;
use DDD\Domain\SiteInsights\Services\SiteInsightsProviderBudgetsService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\SiteInsights\Support\InMemoryCache;
use DDD\Tests\SiteInsights\Support\RefusingCounterCache;
use DDD\Tests\SiteInsights\Support\SiteInsightsTestCase;
use DDD\Tests\SiteInsights\Support\TestConfig;

/**
 * Which cache counts the budgets (budgets.counterCacheGroup, then redisSentinel, then redis, then APCu) and what
 * happens where no cache can count: calls are allowed uncounted, with one warning per process.
 */
class SiteInsightsBudgetCounterCacheTest extends SiteInsightsTestCase
{
    public function testTheSettingIsReadFromTheBudgetsFileAndDefaultsToTheAutomaticChoice(): void
    {
        /** @var SiteInsightsConfigService $siteInsightsConfigService */
        $siteInsightsConfigService = DDDService::instance()->getService(SiteInsightsConfigService::class);
        self::assertNull($siteInsightsConfigService->getCounterCacheGroupSetting());
        if (method_exists(Config::class, 'getSetting')) {
            // Core 3.60+ reads the application's config files per key; the injected test tree is not one of them
            return;
        }

        TestConfig::apply(['budgets' => ['counterCacheGroup' => ' counters ']]);
        self::assertSame('counters', $siteInsightsConfigService->getCounterCacheGroupSetting());

        TestConfig::apply(['budgets' => ['counterCacheGroup' => '']]);
        self::assertNull($siteInsightsConfigService->getCounterCacheGroupSetting());
    }

    public function testAConfiguredGroupNamedByTheSettingCountsTheCalls(): void
    {
        $countersCache = new InMemoryCache(['defaultTTL' => 60]);
        InMemoryCache::installForCacheGroup('counters', $countersCache);
        $this->budgetsService->counterCacheGroupSetting = 'counters';
        $this->budgetsService->configuredCacheGroups = [Cache::CACHE_GROUP_REDIS_SENTINEL, 'counters'];

        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_SEARCH_ANALYTICS, 3);

        self::assertSame([3], array_values($countersCache->countersByKey));
        self::assertSame([], $this->getRedisCache()->countersByKey);
        self::assertSame([], $this->budgetsService->loggedWarnings);
    }

    public function testASettingThatNamesAGroupWithoutConfigurationIsLoggedAndSkipped(): void
    {
        $this->budgetsService->counterCacheGroupSetting = 'counters';

        self::assertSame(Cache::CACHE_GROUP_REDIS_SENTINEL, $this->budgetsService->findCounterCacheGroupForTest());
        self::assertCount(1, $this->budgetsService->loggedWarnings);
        self::assertStringContainsString('"counters", which is not configured', $this->budgetsService->loggedWarnings[0]);
    }

    public function testTheAutomaticChoiceTakesRedisSentinelThenRedisThenApcu(): void
    {
        $this->budgetsService->configuredCacheGroups = [Cache::CACHE_GROUP_REDIS, Cache::CACHE_GROUP_REDIS_SENTINEL];
        self::assertSame(Cache::CACHE_GROUP_REDIS_SENTINEL, $this->budgetsService->findCounterCacheGroupForTest());

        $this->budgetsService->configuredCacheGroups = [Cache::CACHE_GROUP_REDIS];
        self::assertSame(Cache::CACHE_GROUP_REDIS, $this->budgetsService->findCounterCacheGroupForTest());

        $this->budgetsService->configuredCacheGroups = [];
        self::assertSame(Cache::CACHE_GROUP_APC, $this->budgetsService->findCounterCacheGroupForTest());
        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_SEARCH_ANALYTICS, 2);
        self::assertSame([2], array_values($this->getApcCache()->countersByKey));
        self::assertSame(SiteInsightsProviderBudgetsService::COUNTER_SCOPE_PER_POD, $this->budgetsService->getCounterScope());
        self::assertSame([], $this->budgetsService->loggedWarnings);
    }

    public function testWithoutASharedGroupAndWithApcuOffOnTheConsoleCallsAreAllowedAndOneWarningIsLogged(): void
    {
        $this->budgetsService->configuredCacheGroups = [];
        $this->budgetsService->apcuUsable = false;

        // far above the minute's share: allowed, because nothing can count in this process
        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_SEARCH_ANALYTICS, 5000);
        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_INSPECTION, 5000);
        $this->budgetsService->release($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_INSPECTION, 10);

        self::assertSame(SiteInsightsProviderBudgetsService::COUNTER_SCOPE_NOT_COUNTED, $this->budgetsService->getCounterScope());
        self::assertSame([], $this->getApcCache()->countersByKey);
        self::assertSame([], $this->getRedisCache()->countersByKey);
        self::assertCount(1, $this->budgetsService->loggedWarnings);
        self::assertStringContainsString('APCu is off in this process', $this->budgetsService->loggedWarnings[0]);
    }

    public function testACacheThatRefusesCountersAllowsTheCallsAndLogsEachWarningOnce(): void
    {
        // APCu looks usable, but its counters refuse (apc.enable_cli=0 behind an apcu_enabled() that says yes)
        $refusingCounterCache = new RefusingCounterCache(['defaultTTL' => 60]);
        InMemoryCache::installForCacheGroup(Cache::CACHE_GROUP_APC, $refusingCounterCache);
        $this->budgetsService->configuredCacheGroups = [];

        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_SEARCH_ANALYTICS, 5000);
        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_SEARCH_ANALYTICS, 5000);
        $this->budgetsService->release($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_SEARCH_ANALYTICS, 5000);

        self::assertSame(3, $refusingCounterCache->refusedCounterCalls);
        self::assertSame([], $refusingCounterCache->countersByKey);
        self::assertSame(SiteInsightsProviderBudgetsService::COUNTER_SCOPE_NOT_COUNTED, $this->budgetsService->getCounterScope());
        // one warning for counting, one for giving back; the second reserve logs nothing new
        self::assertCount(2, $this->budgetsService->loggedWarnings);
        self::assertStringContainsString('failed in the cache group "apc"', $this->budgetsService->loggedWarnings[0]);
        self::assertStringContainsString('could not give back calls', $this->budgetsService->loggedWarnings[1]);
    }

    public function testACounterThatRefusesHalfWayGivesBackTheCountersAlreadyIncremented(): void
    {
        $refusingCounterCache = new RefusingCounterCache(['defaultTTL' => 60]);
        $refusingCounterCache->incrementsBeforeRefusal = 1;
        InMemoryCache::installForCacheGroup(Cache::CACHE_GROUP_APC, $refusingCounterCache);
        $this->budgetsService->configuredCacheGroups = [];

        // inspections count per day, then per minute: the day counter is incremented, the minute counter refuses
        $this->budgetsService->reserve($this->getSite(), SiteInsightsProviderBudgetsService::QUOTA_INSPECTION, 4);

        $dayCounterKey = 'siteInsights.budget.inspection.' . sha1(TestConfig::PROPERTY) . '.20261116';
        self::assertSame([$dayCounterKey => 0], $refusingCounterCache->countersByKey);
        self::assertCount(1, $this->budgetsService->loggedWarnings);
    }
}
