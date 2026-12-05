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

/*
 * The tables of KAST, written by its side on the daemon (Kast.plib) round after round, read by its pages:
 *   hlstats_Kast_Players   a player in a game, since the start: his rounds, his KAST rounds (and those with a kill, an
 *                          assist, survived, traded), kills, deaths, assists, damage (and the rounds whose hits were
 *                          logged: dmgRounds, for the ADR), the kills that avenged a team mate, his KAST rounds in a row
 *   hlstats_Kast_Daily     the same for each day: the ladder of the last days, and the form of a player
 *   hlstats_Kast_Sides     his rounds and KAST rounds on each side (CT, TERRORIST...)
 *   hlstats_Kast_Maps      ... and on each map
 *   hlstats_Kast_Mvps      the MVP of each map
 */
return array(

    1 => array(
        "CREATE TABLE IF NOT EXISTS hlstats_Kast_Players (
            playerId int unsigned NOT NULL,
            game varchar(32) NOT NULL,
            rounds int unsigned NOT NULL DEFAULT 0,
            kast int unsigned NOT NULL DEFAULT 0,
            kRounds int unsigned NOT NULL DEFAULT 0,
            aRounds int unsigned NOT NULL DEFAULT 0,
            sRounds int unsigned NOT NULL DEFAULT 0,
            tRounds int unsigned NOT NULL DEFAULT 0,
            kills int unsigned NOT NULL DEFAULT 0,
            deaths int unsigned NOT NULL DEFAULT 0,
            assists int unsigned NOT NULL DEFAULT 0,
            flashAssists int unsigned NOT NULL DEFAULT 0,
            damage int unsigned NOT NULL DEFAULT 0,
            dmgRounds int unsigned NOT NULL DEFAULT 0,
            tradeKills int unsigned NOT NULL DEFAULT 0,
            streak int unsigned NOT NULL DEFAULT 0,
            bestStreak int unsigned NOT NULL DEFAULT 0,
            mvps int unsigned NOT NULL DEFAULT 0,
            lastRound int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (playerId, game),
            KEY ladder (game, rounds)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Kast_Daily (
            day date NOT NULL,
            playerId int unsigned NOT NULL,
            game varchar(32) NOT NULL,
            rounds int unsigned NOT NULL DEFAULT 0,
            kast int unsigned NOT NULL DEFAULT 0,
            kRounds int unsigned NOT NULL DEFAULT 0,
            aRounds int unsigned NOT NULL DEFAULT 0,
            sRounds int unsigned NOT NULL DEFAULT 0,
            tRounds int unsigned NOT NULL DEFAULT 0,
            kills int unsigned NOT NULL DEFAULT 0,
            deaths int unsigned NOT NULL DEFAULT 0,
            assists int unsigned NOT NULL DEFAULT 0,
            flashAssists int unsigned NOT NULL DEFAULT 0,
            damage int unsigned NOT NULL DEFAULT 0,
            dmgRounds int unsigned NOT NULL DEFAULT 0,
            tradeKills int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (game, day, playerId),
            KEY player (playerId, game, day),
            KEY day (day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Kast_Sides (
            playerId int unsigned NOT NULL,
            game varchar(32) NOT NULL,
            side varchar(32) NOT NULL,
            rounds int unsigned NOT NULL DEFAULT 0,
            kast int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (playerId, game, side)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Kast_Maps (
            playerId int unsigned NOT NULL,
            game varchar(32) NOT NULL,
            map varchar(64) NOT NULL,
            rounds int unsigned NOT NULL DEFAULT 0,
            kast int unsigned NOT NULL DEFAULT 0,
            damage int unsigned NOT NULL DEFAULT 0,
            dmgRounds int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (playerId, game, map)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        "CREATE TABLE IF NOT EXISTS hlstats_Kast_Mvps (
            id int unsigned NOT NULL AUTO_INCREMENT,
            game varchar(32) NOT NULL,
            serverId int unsigned NOT NULL DEFAULT 0,
            map varchar(64) NOT NULL DEFAULT '',
            playerId int unsigned NOT NULL,
            endTime int unsigned NOT NULL DEFAULT 0,
            rounds int unsigned NOT NULL DEFAULT 0,
            kast int unsigned NOT NULL DEFAULT 0,
            damage int unsigned NOT NULL DEFAULT 0,
            dmgRounds int unsigned NOT NULL DEFAULT 0,
            kills int unsigned NOT NULL DEFAULT 0,
            assists int unsigned NOT NULL DEFAULT 0,
            points int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY game (game, id),
            KEY player (playerId, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
    ),

);
