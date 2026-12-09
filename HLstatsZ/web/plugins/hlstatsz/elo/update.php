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
        "CREATE TABLE IF NOT EXISTS hlstats_Elo_Servers (
            serverId int unsigned NOT NULL,
            PRIMARY KEY (serverId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Elo_Seasons (
            season int unsigned NOT NULL,
            startTime int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (season)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "INSERT IGNORE INTO hlstats_Elo_Seasons (season, startTime) VALUES (1, UNIX_TIMESTAMP())",

        "CREATE TABLE IF NOT EXISTS hlstats_Elo_Players (
            playerId int unsigned NOT NULL,
            game varchar(32) NOT NULL,
            season int unsigned NOT NULL,
            elo int NOT NULL DEFAULT 1000,
            matches int unsigned NOT NULL DEFAULT 0,
            wins int unsigned NOT NULL DEFAULT 0,
            draws int unsigned NOT NULL DEFAULT 0,
            losses int unsigned NOT NULL DEFAULT 0,
            streak int NOT NULL DEFAULT 0,
            bestStreak int unsigned NOT NULL DEFAULT 0,
            peak int NOT NULL DEFAULT 1000,
            form varchar(8) NOT NULL DEFAULT '',
            lastMatch int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (playerId, game, season),
            KEY ladder (game, season, elo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // mode: 0 two teams, 1 every player on his own (a map without teams). bots: the team that is one of bots
        // (1 or 2) in a match of two teams, how many bots played it in one without teams (where the bots count).
        "CREATE TABLE IF NOT EXISTS hlstats_Elo_Matches (
            id int unsigned NOT NULL AUTO_INCREMENT,
            game varchar(32) NOT NULL,
            serverId int unsigned NOT NULL DEFAULT 0,
            season int unsigned NOT NULL DEFAULT 1,
            map varchar(64) NOT NULL DEFAULT '',
            startTime int unsigned NOT NULL DEFAULT 0,
            endTime int unsigned NOT NULL DEFAULT 0,
            score1 int unsigned NOT NULL DEFAULT 0,
            score2 int unsigned NOT NULL DEFAULT 0,
            winner tinyint unsigned NOT NULL DEFAULT 0,
            elo1 int NOT NULL DEFAULT 0,
            elo2 int NOT NULL DEFAULT 0,
            change1 int NOT NULL DEFAULT 0,
            change2 int NOT NULL DEFAULT 0,
            players int unsigned NOT NULL DEFAULT 0,
            mode tinyint unsigned NOT NULL DEFAULT 0,
            bots tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY season (game, season, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // place: where the player finished a match without teams.
        "CREATE TABLE IF NOT EXISTS hlstats_Elo_Results (
            matchId int unsigned NOT NULL,
            playerId int unsigned NOT NULL,
            team tinyint unsigned NOT NULL DEFAULT 1,
            result tinyint NOT NULL DEFAULT 0,
            eloBefore int NOT NULL DEFAULT 0,
            eloAfter int NOT NULL DEFAULT 0,
            placement int unsigned NOT NULL DEFAULT 0,
            kills int unsigned NOT NULL DEFAULT 0,
            deaths int unsigned NOT NULL DEFAULT 0,
            seconds int unsigned NOT NULL DEFAULT 0,
            place smallint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (matchId, playerId),
            KEY player (playerId, matchId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
    ),

    // reward: the points of the ranking a player got for his place in a season when it ended (Elo.plib gives them
    // once). Unless it is there already: added by hand.
    2 => function ($db) {
        $there = $db->query("SHOW COLUMNS FROM hlstats_Elo_Players LIKE 'reward'");
        if (!$db->num_rows($there)) {
            $db->query("ALTER TABLE hlstats_Elo_Players ADD reward int unsigned NOT NULL DEFAULT 0 AFTER lastMatch");
        }
    },

);
