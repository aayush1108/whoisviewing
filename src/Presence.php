<?php

/**
 * Who's Viewing plugin for GLPI - presence storage.
 *
 * Every open Ticket/Problem/Change page sends a heartbeat (10 s when the tab
 * is visible, 30 s when it is hidden). A heartbeat stays valid for TTL
 * seconds, so a crashed browser disappears on its own without any cron task.
 *
 * Only "user X has item Y open since T" is stored. Nothing about the
 * ticket's content is read or stored.
 *
 * @license GPLv3+
 */

namespace GlpiPlugin\Whoisviewing;

use DBConnection;
use Migration;
use User;

class Presence
{
    public const TABLE = 'glpi_plugin_whoisviewing_presences';

    /** Seconds a heartbeat stays valid */
    public const TTL = 45;

    /** Heartbeat intervals sent to the browser (ms) */
    public const INTERVAL_ACTIVE = 10000;
    public const INTERVAL_HIDDEN = 30000;

    /** Max items a single user can be "viewing" at once (tabs) */
    public const MAX_ITEMS_PER_USER = 20;

    /** Rows older than this (seconds) are purged */
    public const PURGE_AFTER = 300;

    /** Avatar colour classes on the client (0..N-1) */
    public const COLOR_COUNT = 8;

    public const ITEMTYPES = ['Ticket', 'Problem', 'Change'];

    // ------------------------------------------------------------------
    // Install / uninstall
    // ------------------------------------------------------------------

    public static function install(Migration $migration): void
    {
        global $DB;

        if ($DB->tableExists(self::TABLE)) {
            return;
        }

        $migration->displayMessage('Creating ' . self::TABLE);

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();

        $query = "CREATE TABLE `" . self::TABLE . "` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `itemtype` varchar(100) NOT NULL,
            `items_id` int {$sign} NOT NULL DEFAULT '0',
            `users_id` int {$sign} NOT NULL DEFAULT '0',
            `is_idle` tinyint NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`itemtype`,`items_id`,`users_id`),
            KEY `users_id` (`users_id`),
            KEY `date_mod` (`date_mod`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

        if (method_exists($DB, 'doQuery')) {
            $DB->doQuery($query);
        } else {
            $DB->queryOrDie($query, "Who's viewing: unable to create table");
        }
    }

    public static function uninstall(Migration $migration): void
    {
        global $DB;

        if ($DB->tableExists(self::TABLE)) {
            $migration->dropTable(self::TABLE);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    public static function isAllowedItemtype(string $itemtype): bool
    {
        return in_array($itemtype, self::ITEMTYPES, true);
    }

    /**
     * Raw text (never HTML). GLPI 10 stores strings HTML-encoded, GLPI 11+
     * stores them raw. Output is always escaped (PHP) or set with
     * textContent (JS), so raw text is the safe and correct form.
     */
    public static function plainText(string $value): string
    {
        if (version_compare(GLPI_VERSION, '11.0.0-dev', '<')) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
    }

    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $letters .= mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8');
        }
        return $letters !== '' ? $letters : '?';
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    /**
     * Records that the user has the item open. Returns false when the user
     * already has too many items open (protection against abuse).
     */
    public static function heartbeat(string $itemtype, int $items_id, int $users_id, bool $is_idle): bool
    {
        global $DB;

        $now   = date('Y-m-d H:i:s');
        $where = ['itemtype' => $itemtype, 'items_id' => $items_id, 'users_id' => $users_id];

        // Forget this user's stale rows, then enforce the per-user cap.
        $DB->delete(self::TABLE, [
            'users_id' => $users_id,
            'date_mod' => ['<', date('Y-m-d H:i:s', time() - self::TTL)],
        ]);
        $already_here = countElementsInTable(self::TABLE, $where) > 0;
        if (!$already_here && countElementsInTable(self::TABLE, ['users_id' => $users_id]) >= self::MAX_ITEMS_PER_USER) {
            return false;
        }

        $DB->updateOrInsert(self::TABLE, ['is_idle' => $is_idle ? 1 : 0, 'date_mod' => $now], $where);
        // Keep the first time the user opened the item.
        $DB->update(self::TABLE, ['date_creation' => $now], $where + ['date_creation' => null]);

        // Light housekeeping (about 1 call in 20)
        if (random_int(1, 20) === 1) {
            $DB->delete(self::TABLE, [
                'date_mod' => ['<', date('Y-m-d H:i:s', time() - self::PURGE_AFTER)],
            ]);
        }
        return true;
    }

    public static function leave(string $itemtype, int $items_id, int $users_id): void
    {
        global $DB;

        $DB->delete(self::TABLE, [
            'itemtype' => $itemtype,
            'items_id' => $items_id,
            'users_id' => $users_id,
        ]);
    }

    /**
     * Other users currently viewing the item (alphabetical, stable order).
     *
     * @return array<int, array{name:string, initials:string, color:int, idle:bool, since:int}>
     */
    public static function getViewers(string $itemtype, int $items_id, int $viewer_id): array
    {
        global $DB;

        $iterator = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => [
                'itemtype' => $itemtype,
                'items_id' => $items_id,
                'NOT'      => ['users_id' => $viewer_id],
                'date_mod' => ['>=', date('Y-m-d H:i:s', time() - self::TTL)],
            ],
        ]);

        $viewers = [];
        foreach ($iterator as $row) {
            $user = new User();
            if (
                !$user->getFromDB((int) $row['users_id'])
                || (int) ($user->fields['is_active'] ?? 1) !== 1
                || (int) ($user->fields['is_deleted'] ?? 0) !== 0
            ) {
                continue;
            }
            $name  = self::plainText((string) $user->getFriendlyName());
            $since = $row['date_creation'] ? max(0, time() - (int) strtotime((string) $row['date_creation'])) : 0;

            $viewers[] = [
                'id'       => (int) $row['users_id'], // internal only, stripped before output
                'name'     => $name,
                'initials' => self::initials($name),
                'color'    => (int) $row['users_id'] % self::COLOR_COUNT,
                'idle'     => (int) $row['is_idle'] === 1,
                'since'    => $since,
            ];
        }

        usort($viewers, static function (array $a, array $b): int {
            return strnatcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']);
        });

        return $viewers;
    }
}
