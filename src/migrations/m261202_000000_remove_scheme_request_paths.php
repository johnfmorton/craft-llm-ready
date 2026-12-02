<?php

declare(strict_types=1);

namespace johnfmorton\llmready\migrations;

use craft\db\Migration;
use craft\db\Query;
use johnfmorton\llmready\records\AnalyticsRecord;

/**
 * Remove analytics rows whose request path starts with a URL scheme
 * (`javascript:`, `https:`). Earlier versions logged the raw request path,
 * and no path the plugin serves looks like that. Analytics now
 * logs the path that was served instead.
 *
 * Matched in PHP rather than SQL, since MySQL and PostgreSQL spell regular
 * expressions differently.
 */
class m261202_000000_remove_scheme_request_paths extends Migration
{
    public function safeUp(): bool
    {
        $table = AnalyticsRecord::tableName();

        if (!$this->db->tableExists($table)) {
            return true;
        }

        $ids = [];
        $rows = (new Query())
            ->select(['id', 'requestPath'])
            ->from($table)
            ->where(['like', 'requestPath', ':'])
            ->each(500, $this->db);

        foreach ($rows as $row) {
            if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', (string) $row['requestPath'])) {
                $ids[] = (int) $row['id'];
            }
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            $this->delete($table, ['id' => $chunk]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        // The removed rows can't be restored, and nothing depends on them.
        return true;
    }
}
