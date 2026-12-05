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

1 => function ($db, $plugin) {

    $tables = array(
        'hlstats_Match_Rulesets' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Rulesets` (
              `rulesetId` int(10) unsigned NOT NULL auto_increment,
              `game` varchar(32) NOT NULL default '',
              `name` varchar(64) NOT NULL default '',
              `settings` text NOT NULL,
              `preset` tinyint(1) unsigned NOT NULL default '0',
              PRIMARY KEY  (`rulesetId`),
              UNIQUE KEY `gamename` (`game`,`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_MapPool' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_MapPool` (
              `game` varchar(32) NOT NULL default '',
              `map` varchar(64) NOT NULL default '',
              `enabled` tinyint(1) unsigned NOT NULL default '1',
              PRIMARY KEY  (`game`,`map`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Matches' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Matches` (
              `matchId` int(10) unsigned NOT NULL auto_increment,
              `game` varchar(32) NOT NULL default '',
              `serverId` int(10) unsigned NOT NULL default '0',
              `title` varchar(128) NOT NULL default '',
              `organiser` varchar(64) NOT NULL default '',
              `startTime` int(10) unsigned NOT NULL default '0',
              `reservedUntil` int(10) unsigned NOT NULL default '0',
              `state` enum('scheduled','checkin','warmup','live','paused','finished','cancelled','forfeit','pending') NOT NULL default 'scheduled',
              `stateReason` varchar(128) NOT NULL default '',
              `currentMap` tinyint(3) unsigned NOT NULL default '0',
              `settings` text NOT NULL,
              `team1Name` varchar(64) NOT NULL default 'Team 1',
              `team2Name` varchar(64) NOT NULL default 'Team 2',
              `score1` int(11) NOT NULL default '0',
              `score2` int(11) NOT NULL default '0',
              `mapsWon1` tinyint(3) unsigned NOT NULL default '0',
              `mapsWon2` tinyint(3) unsigned NOT NULL default '0',
              `winner` tinyint(1) unsigned NOT NULL default '0',
              `prizeText` varchar(255) NOT NULL default '',
              `joinPassword` varchar(32) NOT NULL default '',
              `tournamentId` int(10) unsigned default NULL,
              `round` tinyint(3) unsigned NOT NULL default '0',
              `bracketPos` tinyint(3) unsigned NOT NULL default '0',
              `team1Slot` tinyint(3) unsigned NOT NULL default '0',
              `team2Slot` tinyint(3) unsigned NOT NULL default '0',
              `reservedBy` varchar(64) NOT NULL default '',
              `createdAt` int(10) unsigned NOT NULL default '0',
              `updatedAt` int(10) unsigned NOT NULL default '0',
              PRIMARY KEY  (`matchId`),
              KEY `serverslot` (`serverId`,`startTime`,`reservedUntil`),
              KEY `statestart` (`state`,`startTime`),
              KEY `gamestart` (`game`,`startTime`),
              KEY `tournamentId` (`tournamentId`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_Players' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Players` (
              `matchId` int(10) unsigned NOT NULL default '0',
              `steamId` varchar(64) NOT NULL default '',
              `playerId` int(10) unsigned default NULL,
              `team` tinyint(1) unsigned NOT NULL default '0',
              `role` enum('player','substitute','waitlist') NOT NULL default 'player',
              `joinedAt` int(10) unsigned NOT NULL default '0',
              `checkedIn` tinyint(1) unsigned NOT NULL default '0',
              `ready` tinyint(1) unsigned NOT NULL default '0',
              `kills` int(10) unsigned NOT NULL default '0',
              `deaths` int(10) unsigned NOT NULL default '0',
              `headshots` int(10) unsigned NOT NULL default '0',
              `suicides` int(10) unsigned NOT NULL default '0',
              `teamKills` int(10) unsigned NOT NULL default '0',
              `bestStreak` int(10) unsigned NOT NULL default '0',
              `points` int(11) NOT NULL default '0',
              `secondsPlayed` int(10) unsigned NOT NULL default '0',
              `disconnects` smallint(5) unsigned NOT NULL default '0',
              PRIMARY KEY  (`matchId`,`steamId`),
              KEY `steamId` (`steamId`),
              KEY `playerId` (`playerId`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_Maps' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Maps` (
              `matchId` int(10) unsigned NOT NULL default '0',
              `mapOrder` tinyint(3) unsigned NOT NULL default '0',
              `map` varchar(64) NOT NULL default '',
              `score1` int(11) NOT NULL default '0',
              `score2` int(11) NOT NULL default '0',
              `winner` tinyint(1) unsigned NOT NULL default '0',
              `startedAt` int(10) unsigned NOT NULL default '0',
              `endedAt` int(10) unsigned NOT NULL default '0',
              PRIMARY KEY  (`matchId`,`mapOrder`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Tournaments' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Tournaments` (
              `tournamentId` int(10) unsigned NOT NULL auto_increment,
              `game` varchar(32) NOT NULL default '',
              `title` varchar(100) NOT NULL default '',
              `description` text NOT NULL,
              `organiser` varchar(64) NOT NULL default '',
              `organiserName` varchar(64) NOT NULL default '',
              `state` enum('registration','running','finished','cancelled') NOT NULL default 'registration',
              `stateReason` varchar(128) NOT NULL default '',
              `teams` tinyint(3) unsigned NOT NULL default '2',
              `settings` text NOT NULL,
              `prizeText` varchar(255) NOT NULL default '',
              `link` varchar(255) NOT NULL default '',
              `plannedStart` int(10) unsigned NOT NULL default '0',
              `winnerTeam` tinyint(3) unsigned NOT NULL default '0',
              `createdAt` int(10) unsigned NOT NULL default '0',
              `updatedAt` int(10) unsigned NOT NULL default '0',
              `startedAt` int(10) unsigned NOT NULL default '0',
              `finishedAt` int(10) unsigned NOT NULL default '0',
              PRIMARY KEY  (`tournamentId`),
              KEY `stateupdated` (`state`,`updatedAt`),
              KEY `organiser` (`organiser`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Tournament_Teams' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Tournament_Teams` (
              `tournamentId` int(10) unsigned NOT NULL default '0',
              `team` tinyint(3) unsigned NOT NULL default '0',
              `name` varchar(64) NOT NULL default '',
              `seed` tinyint(3) unsigned NOT NULL default '0',
              PRIMARY KEY  (`tournamentId`,`team`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Tournament_Players' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Tournament_Players` (
              `tournamentId` int(10) unsigned NOT NULL default '0',
              `steamId` varchar(64) NOT NULL default '',
              `playerId` int(10) unsigned default NULL,
              `name` varchar(64) NOT NULL default '',
              `team` tinyint(3) unsigned NOT NULL default '0',
              `approved` tinyint(1) unsigned NOT NULL default '1',
              `joinedAt` int(10) unsigned NOT NULL default '0',
              PRIMARY KEY  (`tournamentId`,`steamId`),
              KEY `steamId` (`steamId`),
              KEY `team` (`tournamentId`,`team`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_Admins' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Admins` (
              `steamId` varchar(64) NOT NULL default '',
              `name` varchar(64) NOT NULL default '',
              `addedAt` int(10) unsigned NOT NULL default '0',
              `expiresAt` int(10) unsigned NOT NULL default '0',
              `bypassHours` tinyint(1) unsigned NOT NULL default '0',
              PRIMARY KEY  (`steamId`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_Games' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Games` (
              `game` varchar(32) NOT NULL default '',
              PRIMARY KEY  (`game`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_Settings' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Settings` (
              `keyname` varchar(64) NOT NULL default '',
              `value` text NOT NULL,
              PRIMARY KEY  (`keyname`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_ServerHours' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_ServerHours` (
              `serverId` int(10) unsigned NOT NULL default '0',
              `day` tinyint(1) unsigned NOT NULL default '1',
              `fromMinute` smallint(4) unsigned NOT NULL default '0',
              `toMinute` smallint(4) unsigned NOT NULL default '0',
              PRIMARY KEY  (`serverId`,`day`,`fromMinute`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",

        'hlstats_Match_Servers' => "
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Servers` (
              `serverId` int(10) unsigned NOT NULL default '0',
              PRIMARY KEY  (`serverId`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ",
    );

    foreach ($tables as $create) {
        $db->query($create);
    }

    $columns = array(
        'round'      => "tinyint(3) unsigned NOT NULL default '0'",
        'bracketPos' => "tinyint(3) unsigned NOT NULL default '0'",
        'team1Slot'  => "tinyint(3) unsigned NOT NULL default '0'",
        'team2Slot'  => "tinyint(3) unsigned NOT NULL default '0'",
        'reservedBy' => "varchar(64) NOT NULL default ''",
    );
    foreach ($columns as $column => $type) {
        $db->query("SHOW COLUMNS FROM hlstats_Matches LIKE '$column'");
        if ($db->num_rows() < 1) {
            $db->query("ALTER TABLE hlstats_Matches ADD COLUMN `$column` $type");
        }
    }
    $db->query("SHOW COLUMNS FROM hlstats_Matches LIKE 'state'");
    $state = $db->fetch_array();
    if ($state && strpos($state['Type'], "'pending'") === false) {
        $db->query("
            ALTER TABLE hlstats_Matches MODIFY COLUMN `state`
            enum('scheduled','checkin','warmup','live','paused','finished','cancelled','forfeit','pending') NOT NULL default 'scheduled'
        ");
    }

    // The match admins who can book the servers outside their hours
    $db->query("SHOW COLUMNS FROM hlstats_Match_Admins LIKE 'bypassHours'");
    if ($db->num_rows() < 1) {
        $db->query("ALTER TABLE hlstats_Match_Admins ADD COLUMN `bypassHours` tinyint(1) unsigned NOT NULL default '0'");
    }

    $columns = array(
        'stateReason'   => "varchar(128) NOT NULL default ''",
        'startedAt'     => "int(10) unsigned NOT NULL default '0'",
        'announceNote'  => "varchar(500) NOT NULL default ''",
        'forumThreadId' => "int(10) unsigned NOT NULL default '0'",
        'forumUrl'      => "varchar(255) NOT NULL default ''",
        'discordUrl'    => "varchar(255) NOT NULL default ''",
        'announcedAt'   => "int(10) unsigned NOT NULL default '0'",
        'announceError' => "varchar(255) NOT NULL default ''",
    );
    foreach ($columns as $column => $type) {
        $db->query("SHOW COLUMNS FROM hlstats_Tournaments LIKE '$column'");
        if ($db->num_rows() < 1) {
            $db->query("ALTER TABLE hlstats_Tournaments ADD COLUMN `$column` $type");
        }
    }

    $settings = array(
        'enabled' => '0', 'paused' => '0', 'create' => '0', 'min_playtime' => '0', 'max_upcoming' => '1', 'register' => '2',
        'register_playtime' => '0', 'book_ahead' => '30',
    );
    foreach ($settings as $key => $value) {
        if (pluginSetting($plugin, $key, null) === null) {
            pluginSettingSave($plugin, $key, $value);
        }
    }

    // Two rule sets to start from, for every game that is Team Fortress 2 (realgame 'tf'): everybody plays Sniper,
    // or every class is allowed. Rule sets of these names already there (edited, maybe) are left as they are.
    $base = array(
        'format'         => 1,
        'maps'           => 3,
        'minutesPerMap'  => 20,
        'winRule'        => 'bestof',
        'ranked'         => 0,
        'joinRule'       => 'open',
        'checkinMinutes' => 15,
        'graceMinutes'   => 10,
        'walkIn'         => 0,
    );
    $presets = array(
        'Sniper only'           => array('classRule' => 'sniper') + $base,
        'Classic (all classes)' => array('classRule' => 'all') + $base,
    );
    $db->query("SELECT code FROM hlstats_Games WHERE realgame = 'tf'");
    $games = array();
    while (list($code) = $db->fetch_row()) {
        $games[] = $code;
    }
    foreach ($games as $code) {
        foreach ($presets as $name => $settings) {
            $db->query("
                INSERT IGNORE INTO hlstats_Match_Rulesets (game, name, settings, preset)
                VALUES ('" . $db->escape($code) . "', '" . $db->escape($name) . "', '" . $db->escape(json_encode($settings)) . "', 1)
            ");
        }
    }
},

);
