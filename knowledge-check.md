# Knowledge check 0.1.1

Version: 0.1.1
Since: v0.1.0

## Changelog entries

- **Fixed: budget counters choose a shared cache group** — the new setting `budgets.counterCacheGroup` (default null),
  then `redisSentinel`, then `redis` when configured (Core's `Cache::getCacheConfig()` not empty), else APCu; a named
  group without configuration is logged and skipped. — CHANGELOG.md; `config/app/SiteInsights/budgets.php` (key
  documented); SKILL.md ("Configuration" budgets list, "Call counters: shared or per pod", "Token cache and APCu on the
  console", Troubleshooting row); README.md (configuration list).
- **Fixed: no silent miscount where no cache can count** — calls allowed uncounted, one warning per process in the
  issues log, counters of the failed step given back, `check-access` `notCounted` also for a backend that refuses
  counters; the choice "allow, not refuse" with its reasons. — CHANGELOG.md; SKILL.md ("Call counters: shared or per
  pod"); the class docblock of `SiteInsightsProviderBudgetsService`.
- **Hosts: adoption** — configure `redisSentinel` / `redis` or set `counterCacheGroup`; nothing to do otherwise. —
  CHANGELOG.md; SKILL.md Troubleshooting.

## New symbols

- `SiteInsightsConfigService::getCounterCacheGroupSetting()`, `SiteInsightsConfigService::SETTING_COUNTER_CACHE_GROUP`
  — SKILL.md "Call counters: shared or per pod".
- `SiteInsightsProviderBudgetsService::AUTOMATIC_COUNTER_CACHE_GROUPS` — named by its values (`redisSentinel`, `redis`)
  in SKILL.md "Call counters: shared or per pod".
- Protected seams (not public surface): `findCounterCacheGroup()`, `readCounterCacheGroupSetting()`,
  `isCacheGroupConfigured()`, `logCounterWarning()`, `decrementCountersQuietly()`.

## Knowledge pass (a session that did not build the change)

- **Reviewed:** `git diff v0.1.0..HEAD` (code, config default, tests, CHANGELOG, README, SKILL.md). The fallback
  chain (`counterCacheGroup` → `redisSentinel` → `redis` → `apc`), the settings read on a Core with and without
  `getSetting`, allow-when-uncountable, the give-back of counters raised in the same step, and the APCu-off console
  case match what the docs say. No blocking finding.
- **Skill updated:** `ddd-module-site-insights-specialist` — `description` now names the counter cache group and the
  trigger "budgets notCounted in workers" (1,012 characters, under the limit; two minor details shortened, still in
  the body). "Call counters: shared or per pod" gained the backend caveats: a configured group without `cacheType`
  (or `apc`) counts per pod, a `chain` group counts in its first APCu/Redis tier and is reported `shared` even when
  that tier is APCu, an unreachable Redis group is tried again on every call.
- **CHANGELOG:** the `## Unreleased` entry names the read on an older Core (the `budgets.php` that won).
- **README / config default:** current; `budgets.php` documents `counterCacheGroup`; no change needed. `AGENTS.md`
  carries no counter knowledge.
- **Stale knowledge:** the former "Redis Sentinel group, else APCu" wording remains only in the 0.1.0 history of the
  CHANGELOG; README, skill, class docblock and the `check-access` detail text are current.
- **Trigger questions:** "budgets are not counted in our workers" → description (`notCounted in workers`) → Call
  counters and the Troubleshooting row; "which cache do the site insights counters use" → description (counter cache
  group) → Call counters, the ordered list.
- **Tests:** added `testARefusalByTheMinuteCounterGivesBackTheDayCounterRaisedInTheSameStep` (the give-back on a
  refusal was not asserted before). The APCu-off console case is covered through the `isApcuUsable()` seam and a
  refusing counter cache; the `Config::getSetting()` branch is not exercised by this suite (the installed Core is
  3.40.0), only the older-Core branch is.
- **Non-blocking findings left for later:** warnings are deduplicated by text, and Core's APCu counter errors name the
  counter key (minute bucket), so a refusing APCu backend may log once per bucket rather than once per process; the
  `check-access` `notCounted` sentence names "no Redis group configured, APCu off" also when a configured Redis is
  unreachable; the "no shared cache group is configured" warning also appears when `counterCacheGroup` names `apc`
  on the console.
