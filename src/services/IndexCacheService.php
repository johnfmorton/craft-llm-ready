<?php

declare(strict_types=1);

namespace johnfmorton\llmready\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\Queue;
use craft\helpers\StringHelper;
use craft\models\Section;
use craft\models\Site;
use johnfmorton\llmready\jobs\RegenerateIndexes;
use johnfmorton\llmready\LlmReady;
use yii\base\Component;

/**
 * Caches the index files — `/llms.txt` and section listing pages (`/blog.md`)
 * — so a request never has to build one when a copy exists (#46).
 *
 * An index lists many entries and, with SEOmatic installed, runs a full
 * meta-container preview for each, so on a large site building one can take
 * longer than a gateway will wait. An index is identified by its site and,
 * for a listing page, its section; `/llms.txt` has no section.
 *
 * - The last built copy is kept with the time it was built, and served as
 *   long as it exists. It is stale once it is older than the cache TTL or
 *   than the last change to content it lists ({@see markStale()}); serving a
 *   stale copy queues {@see RegenerateIndexes} to replace it.
 * - A copy stops being served once it has been stale for ten minutes
 *   without being replaced — a failed push or a queue that isn't running —
 *   and is rebuilt as if missing.
 * - An entry that stops being live (disabled, expired, deleted) has its
 *   line removed from the stored copies at once, rather than staying
 *   listed until the rebuild ({@see removeEntry()}). An expiry date fires
 *   no event, so each copy also records when its entries expire; from that
 *   moment requests leave those lines out of what they serve and the copy
 *   counts as stale, so the rebuild follows ({@see applyDueExpiries()}).
 * - With no copy at all (first request, or after clearing caches), one
 *   request builds it under a lock. Requests that arrive meanwhile wait a
 *   few seconds for that copy and otherwise get null, which the controller
 *   turns into a 503 with `Retry-After`.
 * - `craft llm-ready/indexes/regenerate` builds every index up front, for a
 *   deploy script.
 *
 * A cache TTL of 0 keeps the old behavior: built on every request, unlocked.
 */
class IndexCacheService extends Component
{
    /**
     * Entries captured before "Delete for site", keyed `{entryId}:{siteId}`.
     *
     * @var array<string, array{0: Site, 1: Section|null, 2: string|null}>
     */
    private array $capturedForSite = [];

    /**
     * Most upcoming expiries a stored copy records. Past that, the copy goes
     * stale when the last recorded one passes, and the rebuild records the
     * next batch.
     */
    private const MAX_EXPIRIES = 500;

    /** Seconds a request waits for another request's cold build. */
    private const COLD_WAIT = 5;

    /** Seconds the queued-job marker lives if the job never clears it. */
    private const QUEUED_TTL = 600;

    /**
     * Seconds a stale copy is served while waiting for its rebuild. Past
     * that, the queue isn't delivering and a request rebuilds it instead.
     */
    private const MAX_STALE_WAIT = 600;

    private const QUEUED_KEY = 'llmready:index:queued';

    /**
     * The content to serve for an index, or null when it has never been
     * built and another request is building it right now.
     */
    public function get(Site $site, ?Section $section = null): ?string
    {
        // With a Host-derived base URL, a stored copy would carry whatever
        // host the request that built it sent; build each one instead.
        if (LlmReady::getInstance()->getSettings()->cacheTtl <= 0
            || !LlmReady::getInstance()->markdownService->hasFixedBaseUrl($site)
        ) {
            return $this->build($site, $section);
        }

        $cached = $this->readServable($site, $section);
        if ($cached !== null) {
            if ($this->isStale($cached, $section)) {
                $this->noteStaleServe($site, $section, $cached);
                $this->queueRegeneration();
            }

            return $this->applyDueExpiries($cached)['content'];
        }

        $mutex = Craft::$app->getMutex();
        $lock = $this->getLockName($site, $section);

        if (!$mutex->acquire($lock, self::COLD_WAIT)) {
            $cached = $this->readServable($site, $section);

            return $cached !== null ? $this->applyDueExpiries($cached)['content'] : null;
        }

        try {
            // Whoever held the lock may have just stored a copy.
            $cached = $this->readServable($site, $section);
            if ($cached !== null) {
                return $this->applyDueExpiries($cached)['content'];
            }

            // A gateway timeout doesn't stop PHP, so the build still
            // completes and the next request is served from it.
            App::maxPowerCaptain();

            return $this->buildAndStore($site, $section);
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * Build an index and store it as the copy to serve. Returns null without
     * building when another process holds the build lock for the whole of
     * `$wait` seconds — that build will be stored instead.
     */
    public function regenerate(Site $site, ?Section $section = null, int $wait = 0): ?string
    {
        $mutex = Craft::$app->getMutex();
        $lock = $this->getLockName($site, $section);

        if (!$mutex->acquire($lock, $wait)) {
            return null;
        }

        try {
            return $this->buildAndStore($site, $section);
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * Rebuild every stored copy that is stale, plus any site's `/llms.txt`
     * that has no copy yet. Listing pages nobody has requested stay unbuilt,
     * so a site with many sections only keeps up the ones in use.
     *
     * @param callable(int $done, int $total): void|null $progress
     */
    public function regenerateStale(?callable $progress = null): void
    {
        $indexes = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            array_push($indexes, ...$this->getIndexes($site));
        }

        foreach ($indexes as $i => [$site, $section]) {
            if ($progress !== null) {
                $progress($i, count($indexes));
            }

            $cached = $this->readCache($site, $section);
            $wanted = $cached === null ? $section === null : $this->isStale($cached, $section);

            // A locked index is already being built by a request or the
            // console command; that build is stored instead.
            if ($wanted) {
                $this->regenerate($site, $section);
            }
        }
    }

    /**
     * Every index a site serves: its `/llms.txt` when that is enabled, then a
     * listing page for each enabled section with a listing URL.
     *
     * @return list<array{0: Site, 1: Section|null}>
     */
    public function getIndexes(Site $site): array
    {
        $plugin = LlmReady::getInstance();
        $indexes = [];

        if ($plugin->getSettings()->enableLlmsTxt) {
            $indexes[] = [$site, null];
        }

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if ($plugin->markdownService->isSectionEnabled($section->id, $site->id)
                && $plugin->markdownService->getListingBaseUri($section, $site) !== null
            ) {
                $indexes[] = [$site, $section];
            }
        }

        return $indexes;
    }

    /**
     * Take an entry that is no longer live — disabled, expired, or deleted —
     * out of the stored copies straight away, on every site where it no
     * longer is. Waiting for the rebuild would keep a pulled entry's title
     * and description public until the queue got to it, or indefinitely if
     * it never did. The rebuild still follows, via {@see markStale()}.
     */
    public function removeEntry(Entry $entry, bool $deleted = false): void
    {
        if ($entry->id === null) {
            return;
        }

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteEntry = (int) $entry->siteId === (int) $site->id
                ? $entry
                : Entry::find()->id($entry->id)->siteId($site->id)->status(null)->trashed(null)->one();

            if (!$siteEntry instanceof Entry) {
                continue;
            }
            if (!$deleted && $siteEntry->getStatus() === Entry::STATUS_LIVE) {
                continue;
            }

            $this->removeLine($site, $siteEntry->getSection(), $siteEntry->getUrl());
        }
    }

    /**
     * An entry being deleted from one site, captured while it still exists
     * there: after "Delete for site", Craft resaves the entry on its other
     * sites, and {@see removeEntry()} can no longer look it up on the site
     * it left. Pair with {@see removeCapturedEntry()} once the delete is
     * done.
     */
    public function captureEntryForSite(Entry $entry): void
    {
        if ($entry->id === null || ElementHelper::isDraftOrRevision($entry)) {
            return;
        }

        $site = $entry->getSite();
        $this->capturedForSite["{$entry->id}:{$site->id}"] = [$site, $entry->getSection(), $entry->getUrl()];
    }

    /**
     * Take the entry captured by {@see captureEntryForSite()} out of the
     * stored copies of the site it was deleted from, and queue a rebuild.
     */
    public function removeCapturedEntry(Entry $entry): void
    {
        $key = "{$entry->id}:{$entry->siteId}";
        if (!isset($this->capturedForSite[$key])) {
            return;
        }

        [$site, $section, $url] = $this->capturedForSite[$key];
        unset($this->capturedForSite[$key]);

        $this->removeLine($site, $section, $url);
        $this->markStale($section?->id);
    }

    /**
     * Strip an entry's line from a site's `/llms.txt` and, given its
     * section, that section's listing page.
     */
    private function removeLine(Site $site, ?Section $section, ?string $url): void
    {
        $url = rtrim($url ?? '', '/');
        if ($url === '') {
            return;
        }

        // Every listed line links the entry as `](<url>.md)`.
        $needle = "]({$url}.md)";
        $this->stripLines($site, null, $needle);
        if ($section !== null) {
            $this->stripLines($site, $section, $needle);
        }
    }

    /**
     * Delete stored copies outright, for changes that remove many entries at
     * once without per-entry events: every site's `/llms.txt`, plus the
     * listing pages of `$section` (which may no longer exist), or of every
     * section when `$allListings` is set. The next request builds a fresh
     * copy, and a rebuild is queued so it is usually ready first.
     *
     * Each copy is deleted under its build lock, so a build that began
     * before the change can't store its copy afterwards. A build longer than
     * the wait stores it anyway; the markStale() that follows makes it stale,
     * so the queued rebuild replaces it.
     */
    public function dropCopies(?Section $section = null, bool $allListings = false): void
    {
        $sections = $allListings ? Craft::$app->getEntries()->getAllSections() : [];
        if ($section !== null) {
            $sections[] = $section;
        }

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $this->dropCopy($site, null);
            foreach ($sections as $listingSection) {
                $this->dropCopy($site, $listingSection);
            }
        }

        // After the drop, so the queued rebuild can't run first and have its
        // fresh copy deleted.
        $this->markStale();
    }

    private function dropCopy(Site $site, ?Section $section): void
    {
        $mutex = Craft::$app->getMutex();
        $lock = $this->getLockName($site, $section);
        $locked = $mutex->acquire($lock, self::COLD_WAIT);

        try {
            $key = $this->getCacheKey($site, $section);
            Craft::$app->getCache()->delete($key);
            Craft::$app->getCache()->delete($key . ':staleSince');
        } finally {
            if ($locked) {
                $mutex->release($lock);
            }
        }
    }

    /**
     * Mark indexes out of date and queue a rebuild: every site's `/llms.txt`,
     * and, given a section, that section's listing pages. The current copies
     * keep being served until the rebuild replaces them, so a burst of saves
     * costs one rebuild rather than a cold build per save.
     */
    public function markStale(?int $sectionId = null): void
    {
        $cache = Craft::$app->getCache();
        $now = microtime(true);

        $cache->set($this->getDirtyKey(null), $now, 0);
        if ($sectionId !== null) {
            $cache->set($this->getDirtyKey($sectionId), $now, 0);
        }

        $this->queueRegeneration();
    }

    /**
     * Push {@see RegenerateIndexes} unless one is already waiting. The job
     * clears the marker as it starts, so a change made while it runs queues
     * exactly one more.
     */
    public function queueRegeneration(): void
    {
        $settings = LlmReady::getInstance()->getSettings();
        if (!$settings->enabled || $settings->cacheTtl <= 0) {
            return;
        }

        $cache = Craft::$app->getCache();
        if (!$cache->add(self::QUEUED_KEY, true, self::QUEUED_TTL)) {
            return;
        }

        try {
            Queue::push(new RegenerateIndexes());
        } catch (\Throwable $e) {
            $cache->delete(self::QUEUED_KEY);
            Craft::warning("LLM Ready: couldn't queue index regeneration: {$e->getMessage()}", __METHOD__);
        }
    }

    /**
     * Reload this plugin's settings and per-section settings from the
     * database.
     *
     * Craft's `queue/listen` runs jobs inside its own long-lived process,
     * where both were loaded once at boot — so without this, a worker started
     * before someone changed Entries per Section or switched a section off
     * would keep building with the old values until it was restarted. Only
     * this plugin's own paths are read; `config/llm-ready.php` overrides are
     * applied on top, as Craft does when it loads the plugin.
     */
    public function refreshPluginConfig(): void
    {
        $plugin = LlmReady::getInstance();

        $settings = $this->readStoredConfig("plugins.{$plugin->handle}.settings");
        $fileConfig = Craft::$app->getConfig()->getConfigFromFile($plugin->handle);
        $plugin->setSettings(array_merge($settings, is_array($fileConfig) ? $fileConfig : []));

        $plugin->markdownService->useSectionSettings($this->readStoredConfig(LlmReady::PROJECT_CONFIG_PATH));
    }

    /**
     * A project config subtree straight from the `projectconfig` table,
     * assembled the way Craft assembles its own copy.
     *
     * @return array<string, mixed>
     */
    private function readStoredConfig(string $path): array
    {
        $rows = (new Query())
            ->select(['path', 'value'])
            ->from(Table::PROJECTCONFIG)
            ->where(['like', 'path', "{$path}.%", false])
            ->orderBy('path')
            ->pairs();

        $data = [];
        $prefixLength = strlen($path) + 1;

        foreach ($rows as $rowPath => $value) {
            ArrayHelper::setValue($data, substr((string) $rowPath, $prefixLength), Json::decode(StringHelper::decdec((string) $value)));
        }

        return ProjectConfigHelper::cleanupConfig($data);
    }

    /**
     * Called by {@see RegenerateIndexes} as it starts.
     */
    public function clearQueuedMarker(): void
    {
        Craft::$app->getCache()->delete(self::QUEUED_KEY);
    }

    private function build(Site $site, ?Section $section): string
    {
        $plugin = LlmReady::getInstance();

        return $section === null
            ? $plugin->llmsTxtService->generate($site)
            : $plugin->markdownService->buildListingPage($section, $site);
    }

    private function buildAndStore(Site $site, ?Section $section): string
    {
        // Stamped before building, so a save that lands mid-build still
        // leaves this copy stale.
        $generatedAt = microtime(true);
        $content = $this->build($site, $section);
        [$expiries, $recheckAt] = $this->findUpcomingExpiries($site, $section, $generatedAt);

        // An entry that expired while the build ran is already due.
        $cached = $this->applyDueExpiries([
            'content' => $content,
            'generatedAt' => $generatedAt,
            'expiries' => $expiries,
            'recheckAt' => $recheckAt,
        ]);

        $this->writeCache($site, $section, $cached);

        return $cached['content'];
    }

    /**
     * Entries in an index's scope whose expiry date is later than the build's
     * start, as `[timestamp, line needle]` pairs, soonest first, matched the
     * way {@see removeEntry()} matches lines. That includes pending entries,
     * and ones that expired while the build ran, which the build may already
     * have listed. Over-including is harmless: a needle that isn't in the copy
     * strips nothing.
     *
     * @return array{0: list<array{0: float, 1: string}>, 1: float|null} The
     * expiries, and when to treat the copy as stale because more expiries
     * exist than were recorded (null if all were).
     */
    private function findUpcomingExpiries(Site $site, ?Section $section, float $after): array
    {
        $query = Entry::find()
            ->site($site)
            ->status([Entry::STATUS_LIVE, Entry::STATUS_PENDING, Entry::STATUS_EXPIRED])
            // ATOM carries its offset; a bare date string would be read in
            // the site's timezone.
            ->expiryDate('> ' . (new \DateTime())->setTimestamp((int) floor($after))->format(\DateTimeInterface::ATOM))
            ->orderBy(['entries.expiryDate' => SORT_ASC])
            ->limit(self::MAX_EXPIRIES + 1);

        if ($section !== null) {
            $query->sectionId($section->id);
        }

        $expiries = [];
        foreach ($query->all() as $entry) {
            $url = rtrim($entry->getUrl() ?? '', '/');
            if ($url !== '' && $entry->expiryDate !== null) {
                $expiries[] = [(float) $entry->expiryDate->getTimestamp(), "]({$url}.md)"];
            }
        }

        if (count($expiries) > self::MAX_EXPIRIES) {
            array_pop($expiries);

            return [$expiries, $expiries[count($expiries) - 1][0]];
        }

        return [$expiries, null];
    }

    /**
     * Leave out the lines of entries whose expiry date has passed, so they
     * drop out at once instead of at the next rebuild. Only what is served
     * changes, never the stored copy: writing it back here could overwrite a
     * newer copy or an edit's {@see stripLines()}. {@see isStale()} counts a
     * copy with a due expiry as stale, so the rebuild replaces it.
     *
     * @param array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null} $cached
     * @return array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null}
     */
    private function applyDueExpiries(array $cached): array
    {
        if (!$this->hasDueExpiry($cached)) {
            return $cached;
        }

        $now = microtime(true);
        $due = array_filter($cached['expiries'], fn(array $expiry): bool => $expiry[0] <= $now);
        $cached['expiries'] = array_values(array_filter($cached['expiries'], fn(array $expiry): bool => $expiry[0] > $now));
        $cached['content'] = $this->withoutLines($cached['content'], array_column($due, 1));

        return $cached;
    }

    /**
     * @param array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null} $cached
     */
    private function hasDueExpiry(array $cached): bool
    {
        return $cached['expiries'] !== [] && $cached['expiries'][0][0] <= microtime(true);
    }

    /**
     * @param string[] $needles
     */
    private function withoutLines(string $content, array $needles): string
    {
        $lines = array_filter(explode("\n", $content), function(string $line) use ($needles): bool {
            foreach ($needles as $needle) {
                if (str_contains($line, $needle)) {
                    return false;
                }
            }

            return true;
        });

        return implode("\n", $lines);
    }

    /**
     * No expiry: the TTL decides when a copy is stale, not when it
     * disappears, so there is always something to serve.
     *
     * @param array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null} $cached
     */
    private function writeCache(Site $site, ?Section $section, array $cached): void
    {
        Craft::$app->getCache()->set($this->getCacheKey($site, $section), $cached, 0);
    }

    /**
     * A copy stored before expiries were recorded reads as having none; it
     * is rebuilt within the cache TTL like any other.
     *
     * @return array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null}|null
     */
    private function readCache(Site $site, ?Section $section): ?array
    {
        $cached = Craft::$app->getCache()->get($this->getCacheKey($site, $section));

        if (!is_array($cached) || !is_string($cached['content'] ?? null) || !is_numeric($cached['generatedAt'] ?? null)) {
            return null;
        }

        $expiries = [];
        foreach (is_array($cached['expiries'] ?? null) ? $cached['expiries'] : [] as $expiry) {
            if (is_array($expiry) && is_numeric($expiry[0] ?? null) && is_string($expiry[1] ?? null)) {
                $expiries[] = [(float) $expiry[0], $expiry[1]];
            }
        }

        return [
            'content' => $cached['content'],
            'generatedAt' => (float) $cached['generatedAt'],
            'expiries' => $expiries,
            'recheckAt' => is_numeric($cached['recheckAt'] ?? null) ? (float) $cached['recheckAt'] : null,
        ];
    }

    /**
     * The stored copy, unless it has been waiting on a rebuild for longer
     * than {@see MAX_STALE_WAIT}.
     *
     * @return array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null}|null
     */
    private function readServable(Site $site, ?Section $section): ?array
    {
        $cached = $this->readCache($site, $section);
        if ($cached === null) {
            return null;
        }

        $staleSince = Craft::$app->getCache()->get($this->getCacheKey($site, $section) . ':staleSince');

        // Only counts for the copy it was recorded against; a rebuild since
        // then has a different build time.
        if (is_array($staleSince)
            && ($staleSince['for'] ?? null) === $cached['generatedAt']
            && is_numeric($staleSince['at'] ?? null)
            && (float) $staleSince['at'] + self::MAX_STALE_WAIT < microtime(true)
        ) {
            return null;
        }

        return $cached;
    }

    /**
     * Record when this copy was first served stale, for {@see readServable()}.
     *
     * @param array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null} $cached
     */
    private function noteStaleServe(Site $site, ?Section $section, array $cached): void
    {
        $cache = Craft::$app->getCache();
        $key = $this->getCacheKey($site, $section) . ':staleSince';
        $staleSince = $cache->get($key);

        if (!is_array($staleSince) || ($staleSince['for'] ?? null) !== $cached['generatedAt']) {
            $cache->set($key, ['for' => $cached['generatedAt'], 'at' => microtime(true)], 0);
        }
    }

    /**
     * Remove every line containing `$needle` from a stored copy, keeping its
     * build time so it is still rebuilt as usual.
     */
    private function stripLines(Site $site, ?Section $section, string $needle): void
    {
        $cached = $this->readCache($site, $section);
        if ($cached === null || !str_contains($cached['content'], $needle)) {
            return;
        }

        // Under the build lock, so a build storing its copy, or another
        // strip, can't land between the read and the write and have one
        // undo the other. A build longer than the wait finishes first and
        // may store the line again; markStale() has already made that copy
        // stale, so the rebuild after it drops the line.
        $mutex = Craft::$app->getMutex();
        $lock = $this->getLockName($site, $section);
        $locked = $mutex->acquire($lock, self::COLD_WAIT);

        try {
            $cached = $this->readCache($site, $section);
            if ($cached === null || !str_contains($cached['content'], $needle)) {
                return;
            }

            $cached['content'] = $this->withoutLines($cached['content'], [$needle]);
            $this->writeCache($site, $section, $cached);
        } finally {
            if ($locked) {
                $mutex->release($lock);
            }
        }
    }

    /**
     * `/llms.txt` lists every section, so any marked change makes it stale;
     * a listing page only goes stale for changes to its own section.
     *
     * @param array{content: string, generatedAt: float, expiries: list<array{0: float, 1: string}>, recheckAt: float|null} $cached
     */
    private function isStale(array $cached, ?Section $section): bool
    {
        $ttl = LlmReady::getInstance()->getSettings()->cacheTtl;
        if ($cached['generatedAt'] + $ttl < microtime(true)) {
            return true;
        }

        // An entry it lists has expired: served without that line until the
        // rebuild replaces the copy.
        if ($this->hasDueExpiry($cached)) {
            return true;
        }

        // More entries expire than the copy recorded; past the last one it
        // knows of, only a rebuild can say what drops out next.
        if ($cached['recheckAt'] !== null && $cached['recheckAt'] <= microtime(true)) {
            return true;
        }

        $dirtyAt = Craft::$app->getCache()->get($this->getDirtyKey($section?->id));

        return is_numeric($dirtyAt) && $cached['generatedAt'] < (float) $dirtyAt;
    }

    private function getCacheKey(Site $site, ?Section $section): string
    {
        return $section === null
            ? "llmready:index:llmstxt:{$site->id}"
            : "llmready:index:listing:{$site->id}:{$section->id}";
    }

    private function getLockName(Site $site, ?Section $section): string
    {
        return 'llmready:build:' . ($section === null ? "llmstxt:{$site->id}" : "listing:{$site->id}:{$section->id}");
    }

    private function getDirtyKey(?int $sectionId): string
    {
        return $sectionId === null ? 'llmready:index:dirty' : "llmready:index:dirty:{$sectionId}";
    }
}
