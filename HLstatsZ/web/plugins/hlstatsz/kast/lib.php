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
 * What the files of KAST share: its settings, the games it is counted for, and where a KAST stands among the players
 * of a game. page.php, player.php and admin.php: require_once __DIR__ . '/lib.php';
 */

/**
 * A setting that is a number. What each is when nothing was saved, and what it can be, is said once, in Kast.plib
 * (HLZ::plugin(settings => ...)): pluginSetting() gives it between the two. 0 before the daemon side ever ran.
 */
function kastSetting($plugin, $key)
{
    return (int) pluginSetting($plugin, $key, 0);
}

/**
 * The codes of the games KAST is counted for: the admin's choice, or those of the round games (Counter-Strike) until
 * he chose. The same in Kast.plib.
 */
function kastGames($plugin)
{
    global $db;
    $chosen = pluginSetting($plugin, 'games', null);
    if ($chosen !== null) {
        return array_values(array_filter(explode(',', (string) $chosen), fn($code) => preg_match('/^[A-Za-z0-9_]{1,32}$/', $code)));
    }
    $games = array();
    $db->query("SELECT code, realgame FROM hlstats_Games");
    while ($row = $db->fetch_row()) {
        if (in_array(strtolower((string) $row[1]), array('cstrike', 'czero', 'css', 'csgo', 'cs2', 'csp'), true)
            || in_array(strtolower((string) $row[0]), array('cstrike', 'czero', 'css', 'csgo', 'cs2', 'csp'), true)) {
            $games[] = $row[0];
        }
    }
    return $games;
}

/**
 * The ids of the servers KAST is not strict on (the setting loose, as Kast.plib reads it): where the players come back,
 * each life is a round there.
 */
function kastLoose($plugin)
{
    return array_values(array_map('intval', array_filter(explode(',', (string) pluginSetting($plugin, 'loose', '')), 'is_numeric')));
}

/**
 * Whether a game has a server KAST is not strict on.
 */
function kastLooseGame($plugin, $game)
{
    global $db;
    $ids = kastLoose($plugin);
    if (!$ids) {
        return false;
    }
    $db->query("SELECT COUNT(*) FROM hlstats_Servers WHERE game = '" . $db->escape($game) . "' AND serverId IN (" . implode(',', $ids) . ")");
    return (int) $db->fetch_row()[0] > 0;
}

/**
 * Whether the tables of KAST are in the database (switched on in Manage Plugins).
 */
function kastReady()
{
    global $db;
    $db->query("SHOW TABLES LIKE 'hlstats_Kast_Players'");
    return $db->num_rows() > 0;
}

/**
 * The percent of a part (a share of rounds).
 */
function kastPct($part, $all)
{
    return $all > 0 ? 100 * $part / $all : 0.0;
}

/**
 * The KAST of the players on the ladder of a game, from the lowest: where one of them stands (kastBetter(), kastTier()).
 * The whole time, or the last $days days (with $min rounds in them).
 */
function kastScale($game, $min, $days = 0)
{
    global $db;
    $g    = $db->escape($game);
    $min  = (int) $min;
    // (the rounds, not their division: MySQL would round it, and a player would be "better" than himself)
    $sql  = $days > 0
        ? "SELECT SUM(d.kast), SUM(d.rounds) FROM hlstats_Kast_Daily AS d JOIN hlstats_Players AS p ON p.playerId = d.playerId
           WHERE d.game = '$g' AND d.day >= CURDATE() - INTERVAL " . ((int) $days - 1) . " DAY AND p.hideranking = 0
           GROUP BY d.playerId HAVING SUM(d.rounds) >= $min"
        : "SELECT k.kast, k.rounds FROM hlstats_Kast_Players AS k JOIN hlstats_Players AS p ON p.playerId = k.playerId
           WHERE k.game = '$g' AND k.rounds >= $min AND p.hideranking = 0";
    $scale = array();
    $db->query($sql);
    while ($row = $db->fetch_row()) {
        $scale[] = kastPct($row[0], $row[1]);
    }
    sort($scale);
    return $scale;
}

/**
 * The share of the players of a scale whose KAST is lower (0 to 100), null for an empty scale.
 */
function kastBetter(array $scale, $pct)
{
    $n = count($scale);
    if (!$n) {
        return null;
    }
    // (the first one that is not lower: as many as are lower)
    list($low, $high) = array(0, $n);
    while ($low < $high) {
        $mid = intdiv($low + $high, 2);
        if ($scale[$mid] < $pct - 1e-9) {
            $low = $mid + 1;
        } else {
            $high = $mid;
        }
    }
    return 100 * $low / $n;
}

/**
 * A KAST of the scale at a share of its players: kastAt($scale, 50) is the median.
 */
function kastAt(array $scale, $share)
{
    $n = count($scale);
    if (!$n) {
        return null;
    }
    $i = (int) floor(($n - 1) * $share / 100);
    return $scale[max(0, min($n - 1, $i))];
}

/**
 * Where a KAST is among the players of the scale: top (the best tenth), good (above the median), low, bottom (the
 * lowest tenth). '' with fewer than 5 players: too few to tell.
 */
function kastTier(array $scale, $pct)
{
    if (count($scale) < 5) {
        return '';
    }
    $better = kastBetter($scale, $pct);
    return $better >= 90 ? 'top' : ($better >= 50 ? 'good' : ($better >= 10 ? 'low' : 'bottom'));
}

/**
 * A KAST as it is shown: 72.4% in the colour of its tier, with what it means as a tooltip.
 */
function kastValue($pct, array $scale = array(), $decimals = 1)
{
    $tier   = kastTier($scale, $pct);
    $better = kastBetter($scale, $pct);
    $tip    = $better !== null && count($scale) >= 5 ? ' data-tooltip="' . htmlspecialchars(t('kast.better', array('{pct}' => (int) floor($better))), ENT_QUOTES) . '"' : '';
    return '<span class="kast-pct' . ($tier !== '' ? " kast-$tier" : '') . '"' . $tip . '>' . nf($pct, $decimals) . '%</span>';
}

/**
 * An average damage a round, '—' without the hits.
 */
function kastAdr($damage, $rounds)
{
    return $rounds > 0 ? nf($damage / $rounds) : '&mdash;';
}

/**
 * The rank of a KAST on the ladder of a game: as many players as are better, and one. Better: a higher KAST, or the
 * same in more rounds. The same in Kast.plib (!kast).
 */
function kastRank($game, $min, $kast, $rounds)
{
    global $db;
    $g = $db->escape($game);
    list($min, $kast, $rounds) = array((int) $min, (int) $kast, (int) $rounds);
    $db->query("
        SELECT COUNT(*) FROM hlstats_Kast_Players AS k JOIN hlstats_Players AS p ON p.playerId = k.playerId
        WHERE k.game = '$g' AND k.rounds >= $min AND p.hideranking = 0
          AND (k.kast * $rounds > $kast * k.rounds OR (k.kast * $rounds = $kast * k.rounds AND k.rounds > $rounds))
    ");
    return (int) $db->fetch_row()[0] + 1;
}
