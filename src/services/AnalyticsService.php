<?php

declare(strict_types=1);

namespace johnfmorton\llmready\services;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\web\Request;
use johnfmorton\llmready\LlmReady;
use johnfmorton\llmready\records\AnalyticsRecord;
use yii\base\Component;

/**
 * Handles analytics logging and dashboard queries
 */
class AnalyticsService extends Component
{
    /**
     * The User-Agent Amazon CloudFront substitutes for the viewer's when a
     * distribution's origin request policy doesn't forward the header. A
     * request carrying exactly this value says nothing about the client, so
     * it's logged under its own name rather than `direct` and the dashboard
     * can point at the misconfiguration.
     */
    public const BOT_CLOUDFRONT = 'Amazon CloudFront';

    /**
     * Log a request to the analytics table
     */
    public function logRequest(int $siteId, ?int $entryId, string $requestType, string $botName, string $requestPath): void
    {
        $record = new AnalyticsRecord();
        $record->siteId = $siteId;
        $record->entryId = $entryId;
        $record->requestType = $requestType;
        // Clamped to their columns, so an over-long value can't fail the save.
        $record->botName = mb_substr($botName, 0, 100);
        // Normalize path: strip .md suffix so entries accessed via .md URLs
        // and content negotiation are grouped together
        if (str_ends_with($requestPath, '.md') && $requestPath !== 'llms.txt') {
            $requestPath = substr($requestPath, 0, -3);
        }
        $record->requestPath = mb_substr($requestPath, 0, 500);
        $record->dateCreated = Db::prepareDateForDb(new \DateTime());
        $record->save(false);
    }

    /**
     * Identify the bot name from the request's user-agent
     */
    public function identifyBot(Request $request): string
    {
        $userAgent = trim($request->getUserAgent() ?? '');
        if ($userAgent === '') {
            return 'direct';
        }

        // CloudFront replaces the viewer's User-Agent with this literal unless
        // told to forward it. Without a distinct label every such request
        // collapses into `direct` and the dashboard can't say why.
        if (strcasecmp($userAgent, self::BOT_CLOUDFRONT) === 0) {
            return self::BOT_CLOUDFRONT;
        }

        $botAgents = LlmReady::getInstance()->detectionService->getEffectiveBotUserAgents();

        foreach ($botAgents as $bot) {
            if (stripos($userAgent, $bot) !== false) {
                return $bot;
            }
        }

        return 'direct';
    }

    /**
     * Number of requests in a bot breakdown that arrived with CloudFront's
     * substitute User-Agent (see BOT_CLOUDFRONT). Non-zero means the CDN in
     * front of the site isn't forwarding the viewer's header.
     *
     * @param array<int, array{botName: string, count: int|string}> $botBreakdown
     */
    public function getCloudFrontRequestCount(array $botBreakdown): int
    {
        foreach ($botBreakdown as $row) {
            if ($row['botName'] === self::BOT_CLOUDFRONT) {
                return (int) $row['count'];
            }
        }

        return 0;
    }

    /**
     * Apply optional bot/type filter conditions to a query
     */
    private function applyFilters(Query $query, string|array|null $botName, string|array|null $requestType): Query
    {
        if ($botName !== null) {
            $query->andWhere(['botName' => $botName]);
        }
        if ($requestType !== null) {
            $query->andWhere(['requestType' => $requestType]);
        }
        return $query;
    }

    /**
     * Get request counts over time grouped by granularity
     *
     * @return array<int, array{date: string, count: int}>
     */
    public function getRequestsOverTime(int $siteId, string $startDate, string $endDate, string $granularity = 'day', string|array|null $botName = null, string|array|null $requestType = null): array
    {
        $dateExpr = match ($granularity) {
            'week' => 'DATE(DATE_SUB([[dateCreated]], INTERVAL WEEKDAY([[dateCreated]]) DAY))',
            'month' => 'DATE_FORMAT([[dateCreated]], \'%Y-%m-01\')',
            default => 'DATE([[dateCreated]])',
        };

        $query = (new Query())
            ->select(["date" => $dateExpr, 'count' => 'COUNT(*)'])
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        return $query->groupBy([$dateExpr])
            ->orderBy(['date' => SORT_ASC])
            ->all();
    }

    /**
     * Get request counts over time grouped by bot name
     *
     * @return array<string, array<int, array{date: string, count: int}>>
     */
    public function getRequestsOverTimeByBot(int $siteId, string $startDate, string $endDate, string $granularity = 'day', string|array|null $botName = null, string|array|null $requestType = null): array
    {
        $dateExpr = match ($granularity) {
            'week' => 'DATE(DATE_SUB([[dateCreated]], INTERVAL WEEKDAY([[dateCreated]]) DAY))',
            'month' => 'DATE_FORMAT([[dateCreated]], \'%Y-%m-01\')',
            default => 'DATE([[dateCreated]])',
        };

        $query = (new Query())
            ->select(["date" => $dateExpr, 'botName', 'count' => 'COUNT(*)'])
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        $rows = $query->groupBy([$dateExpr, 'botName'])
            ->orderBy(['date' => SORT_ASC])
            ->all();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['botName']][] = [
                'date' => $row['date'],
                'count' => (int) $row['count'],
            ];
        }

        return $result;
    }

    /**
     * Get request counts over time grouped by request type
     *
     * @return array<string, array<int, array{date: string, count: int}>>
     */
    public function getRequestsOverTimeByType(int $siteId, string $startDate, string $endDate, string $granularity = 'day', string|array|null $botName = null, string|array|null $requestType = null): array
    {
        $dateExpr = match ($granularity) {
            'week' => 'DATE(DATE_SUB([[dateCreated]], INTERVAL WEEKDAY([[dateCreated]]) DAY))',
            'month' => 'DATE_FORMAT([[dateCreated]], \'%Y-%m-01\')',
            default => 'DATE([[dateCreated]])',
        };

        $query = (new Query())
            ->select(["date" => $dateExpr, 'requestType', 'count' => 'COUNT(*)'])
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        $rows = $query->groupBy([$dateExpr, 'requestType'])
            ->orderBy(['date' => SORT_ASC])
            ->all();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['requestType']][] = [
                'date' => $row['date'],
                'count' => (int) $row['count'],
            ];
        }

        return $result;
    }

    /**
     * Get bot breakdown with request count and last seen date
     *
     * @return array<int, array{botName: string, count: int, lastSeen: string}>
     */
    public function getBotBreakdown(int $siteId, string $startDate, string $endDate, string|array|null $botName = null, string|array|null $requestType = null): array
    {
        $query = (new Query())
            ->select([
                'botName',
                'count' => 'COUNT(*)',
                'lastSeen' => 'MAX([[dateCreated]])',
            ])
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        $rows = $query->groupBy(['botName'])
            ->orderBy(['count' => SORT_DESC])
            ->all();

        // Convert lastSeen from UTC (database) to the Craft system timezone
        $timezone = new \DateTimeZone(\Craft::$app->getTimeZone());
        foreach ($rows as &$row) {
            if (!empty($row['lastSeen'])) {
                $dt = new \DateTime($row['lastSeen'], new \DateTimeZone('UTC'));
                $dt->setTimezone($timezone);
                $row['lastSeen'] = $dt->format('c');
            }
        }

        return $rows;
    }

    /**
     * Get request type breakdown
     *
     * @return array<int, array{requestType: string, count: int}>
     */
    public function getRequestTypeBreakdown(int $siteId, string $startDate, string $endDate, string|array|null $botName = null, string|array|null $requestType = null): array
    {
        $query = (new Query())
            ->select([
                'requestType',
                'count' => 'COUNT(*)',
            ])
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        return $query->groupBy(['requestType'])
            ->orderBy(['count' => SORT_DESC])
            ->all();
    }

    /**
     * Get most accessed pages grouped by request path
     *
     * @return array<int, array{requestPath: string, requestType: string, count: int, cpEditUrl: string|null}>
     */
    public function getMostAccessedPages(int $siteId, string $startDate, string $endDate, int $limit = 20, string|array|null $botName = null, string|array|null $requestType = null): array
    {
        $query = (new Query())
            ->select([
                'requestPath',
                'requestType',
                'entryId' => 'MAX([[entryId]])',
                'count' => 'COUNT(*)',
            ])
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        $rows = $query->groupBy(['requestPath', 'requestType'])
            ->orderBy(['count' => SORT_DESC])
            ->limit($limit)
            ->all();

        // Resolve CP edit URLs for entry-type rows
        $entryIds = array_filter(array_column($rows, 'entryId'));
        $entries = [];
        if (!empty($entryIds)) {
            $entries = Entry::find()->id($entryIds)->siteId($siteId)->status(null)->indexBy('id')->all();
        }

        $currentUser = Craft::$app->getUser()->getIdentity();

        foreach ($rows as &$row) {
            $entryId = $row['entryId'] ? (int) $row['entryId'] : null;
            $entry = $entryId ? ($entries[$entryId] ?? null) : null;
            $row['cpEditUrl'] = ($entry && $currentUser && $entry->canView($currentUser))
                ? $entry->getCpEditUrl()
                : null;
        }

        return $rows;
    }

    /**
     * Get total request count for a date range
     */
    public function getTotalRequests(int $siteId, string $startDate, string $endDate, string|array|null $botName = null, string|array|null $requestType = null): int
    {
        $query = (new Query())
            ->from(AnalyticsRecord::tableName())
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'dateCreated', $startDate])
            ->andWhere(['<=', 'dateCreated', $endDate]);

        $this->applyFilters($query, $botName, $requestType);

        return (int) $query->count();
    }

    /**
     * The site to report on when none is requested: the current site if the
     * current user can edit it, otherwise their first editable site, or null
     * if they can edit none. Analytics reveal per-site request paths and bot
     * activity, so a site the user can't edit is never chosen.
     */
    public function getDefaultSiteId(): ?int
    {
        $editableSiteIds = Craft::$app->getSites()->getEditableSiteIds();

        if (empty($editableSiteIds)) {
            return null;
        }

        $currentSiteId = Craft::$app->getSites()->getCurrentSite()->id;

        return in_array($currentSiteId, $editableSiteIds, true) ? $currentSiteId : $editableSiteIds[0];
    }

    /**
     * Delete analytics rows older than the retention period
     *
     * @param int[]|null $siteIds Limit the purge to these sites; null purges
     * every site.
     */
    public function purgeOldData(int $retentionDays, ?array $siteIds = null): int
    {
        $cutoff = (new \DateTime())->modify("-{$retentionDays} days")->format('Y-m-d H:i:s');
        $condition = ['<', 'dateCreated', $cutoff];

        if ($siteIds !== null) {
            if ($siteIds === []) {
                return 0;
            }
            $condition = ['and', $condition, ['siteId' => $siteIds]];
        }

        return Craft::$app->getDb()->createCommand()
            ->delete(AnalyticsRecord::tableName(), $condition)
            ->execute();
    }
}
