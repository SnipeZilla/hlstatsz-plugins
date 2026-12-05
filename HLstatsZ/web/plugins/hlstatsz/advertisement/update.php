<?php
/*
HLstatsZ - Real-time player and clan rankings and statistics
Originally HLstatsX Community Edition by Nicholas Hastings (2008–20XX)
Based on ELstatsNEO by Malte Bayer, HLstatsX by Tobias Oetzel, and HLstats by Simon Garner

HLstats > HLstatsX > HLstatsX:CE > HLStatsZ
HLstatsZ continues a long lineage of open-source server stats tools for Half-Life and Source games.
This version is released under the GNU General Public License v2 or later.

For current support and updates:
   https://snipezilla.com
   https://github.com/SnipeZilla
   https://forums.alliedmods.net/forumdisplay.php?f=156
*/
if (!defined('IN_HLSTATS')) { die('Do not access this file directly'); }

return array(

    1 => array(
        "CREATE TABLE IF NOT EXISTS hlstats_Ads_Messages (
            id int unsigned NOT NULL AUTO_INCREMENT,
            game varchar(32) NOT NULL DEFAULT '',
            serverId int unsigned NOT NULL DEFAULT 0,
            event varchar(16) NOT NULL DEFAULT 'timer',
            seconds int unsigned NOT NULL DEFAULT 0,
            who varchar(16) NOT NULL DEFAULT 'all',
            whoValue int unsigned NOT NULL DEFAULT 0,
            display varchar(8) NOT NULL DEFAULT 'chat',
            message varchar(255) NOT NULL DEFAULT '',
            enabled tinyint unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Ads_Rules (
            game varchar(32) NOT NULL,
            serverId int unsigned NOT NULL DEFAULT 0,
            minHours int unsigned DEFAULT NULL,
            lowAction tinyint unsigned NOT NULL DEFAULT 2,
            privateAction tinyint unsigned NOT NULL DEFAULT 2,
            appId int unsigned NOT NULL DEFAULT 0,
            maxPing int unsigned DEFAULT NULL,
            pingAction tinyint unsigned NOT NULL DEFAULT 2,
            PRIMARY KEY (game, serverId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Ads_Steam (
            steamId bigint unsigned NOT NULL,
            appId int unsigned NOT NULL,
            hours int unsigned NOT NULL DEFAULT 0,
            state tinyint unsigned NOT NULL DEFAULT 1,
            checkedAt int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (steamId, appId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Ads_Exempt (
            steamId bigint unsigned NOT NULL,
            note varchar(64) NOT NULL DEFAULT '',
            addedAt int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (steamId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Ads_Log (
            id int unsigned NOT NULL AUTO_INCREMENT,
            eventTime int unsigned NOT NULL DEFAULT 0,
            serverId int unsigned NOT NULL DEFAULT 0,
            playerId int unsigned NOT NULL DEFAULT 0,
            steamId bigint unsigned NOT NULL DEFAULT 0,
            name varchar(64) NOT NULL DEFAULT '',
            action varchar(16) NOT NULL DEFAULT '',
            reason varchar(16) NOT NULL DEFAULT '',
            value int unsigned NOT NULL DEFAULT 0,
            wanted int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY eventTime (eventTime)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
    ),

    // For whom a welcome is (who, whoValue) became the conditions of a message, which any message can have
    2 => function ($db) {
        $has = function ($column) use ($db) {
            $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hlstats_Ads_Messages' AND COLUMN_NAME = '$column'");
            return (int) ($db->fetch_row()[0] ?? 0) > 0;
        };
        if (!$has('conditions')) {
            $db->query("ALTER TABLE hlstats_Ads_Messages ADD COLUMN conditions varchar(255) NOT NULL DEFAULT '' AFTER message");
        }
        if ($has('who')) {
            $db->query("
                UPDATE hlstats_Ads_Messages SET conditions = CASE who
                    WHEN 'new'         THEN 'new'
                    WHEN 'away'        THEN CONCAT('days >= ', IF(whoValue > 0, whoValue, 30))
                    WHEN 'anniversary' THEN 'anniversary'
                    WHEN 'up'          THEN CONCAT('change >= ', IF(whoValue > 0, whoValue, 1))
                    WHEN 'down'        THEN CONCAT('change <= -', IF(whoValue > 0, whoValue, 1))
                    WHEN 'top'         THEN CONCAT('rank <= ', IF(whoValue > 0, whoValue, 10))
                    ELSE '' END
                WHERE conditions = '' AND event = 'join'
            ");
            $db->query("ALTER TABLE hlstats_Ads_Messages DROP COLUMN who, DROP COLUMN whoValue");
        }
    },

    // What is asked of the players became a list, each line with its own message and its own seconds before the kick
    3 => function ($db, $plugin) {
        $db->query("CREATE TABLE IF NOT EXISTS hlstats_Ads_Checks (
            id int unsigned NOT NULL AUTO_INCREMENT,
            game varchar(32) NOT NULL DEFAULT '',
            serverId int unsigned NOT NULL DEFAULT 0,
            kind varchar(8) NOT NULL DEFAULT 'hours',
            value int unsigned NOT NULL DEFAULT 0,
            action tinyint unsigned NOT NULL DEFAULT 2,
            seconds int unsigned NOT NULL DEFAULT 30,
            message varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $db->query("SHOW TABLES LIKE 'hlstats_Ads_Rules'");
        if ($db->num_rows() > 0) {
            $option = function ($key, $default) use ($plugin) {
                $value = trim((string) pluginSetting($plugin, $key, ''));
                return $value !== '' ? $value : $default;
            };
            $seconds = max(5, min(600, (int) $option('kick_seconds', 30)));
            $kick    = '<br>' . $option('msg_kick', 'You will be disconnected in {seconds} seconds.');
            $text    = array(
                'hours'  => str_replace('{need}', '{limit}', $option('msg_low', '{name}: this server needs {need} hours of {game}. Steam counts {hours} for you.')),
                'hidden' => str_replace('{need}', '{limit}', $option('msg_private', 'This server needs {need} hours of {game}, and Steam shows none: set Game details to Public in your Steam privacy.')),
                'ping'   => str_replace('{max}', '{limit}', $option('msg_ping', '{name}: your ping ({ping}) is above the {max} this server allows.')),
            );
            $rows = array();
            $db->query("SELECT game, serverId, minHours, lowAction, privateAction, maxPing, pingAction FROM hlstats_Ads_Rules");
            while ($row = $db->fetch_array()) {
                $rows[] = $row;
            }
            foreach ($rows as $row) {
                $where = "'" . $db->escape($row['game']) . "', " . (int) $row['serverId'];
                $add   = function ($kind, $value, $action) use ($db, $where, $seconds, $kick, $text) {
                    $message = $db->escape(mb_substr($text[$kind] . ((int) $action === 2 ? $kick : ''), 0, 255));
                    $db->query("INSERT INTO hlstats_Ads_Checks (game, serverId, kind, value, action, seconds, message) VALUES ($where, '$kind', " . (int) $value . ", " . ((int) $action === 2 ? 2 : 1) . ", $seconds, '$message')");
                };
                // (a server that had its own number: 0 asked nothing there, and still does)
                if ($row['minHours'] !== null && ((int) $row['minHours'] > 0 || (int) $row['serverId'] > 0)) {
                    $add('hours', $row['minHours'], $row['lowAction']);
                    if ((int) $row['minHours'] > 0 && (int) $row['privateAction'] > 0) {
                        $add('hidden', 0, $row['privateAction']);
                    }
                }
                if ($row['maxPing'] !== null && ((int) $row['maxPing'] > 0 || (int) $row['serverId'] > 0)) {
                    $add('ping', $row['maxPing'], $row['pingAction']);
                }
            }
            $db->query("DROP TABLE hlstats_Ads_Rules");
        }
        foreach (array('kick_seconds', 'msg_low', 'msg_private', 'msg_ping', 'msg_kick') as $key) {
            pluginSettingSave($plugin, $key, null);
        }
    },

    // The seconds of a message can be before what it is about, with a minus: 60 seconds before a round or a map ends
    4 => array(
        "ALTER TABLE hlstats_Ads_Messages MODIFY seconds int NOT NULL DEFAULT 0",
    ),

);
