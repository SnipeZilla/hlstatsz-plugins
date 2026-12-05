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
if ( !defined('IN_HLSTATS') ) { die('Do not access this file directly'); }

require_once __DIR__ . '/match.php';

const TOURNAMENT_STATES     = array('registration' => 'is-wait', 'running' => 'is-on', 'finished' => 'is-done', 'cancelled' => 'is-off');
const TOURNAMENT_MIN_TEAMS  = 2;
const TOURNAMENT_MAX_TEAMS  = 16;
// The team slots a tournament can have: a full bracket, where every team of the first round has an opponent
const TOURNAMENT_TEAM_SIZES = array(2, 4, 8, 16);
const TOURNAMENT_MAX_SUBS   = 6;
// A match is given a time at least this many minutes ahead: the daemon looks at the matches every 15 seconds, and
// the players have to hear about it
const TOURNAMENT_LEAD_MINUTES = 5;
// Why a match of a bracket waits for its organiser, or a tournament was cancelled: keywords the pages and the
// daemon write (anything else is a sentence of the daemon, shown as it is)
const TOURNAMENT_REASONS = array('bye', 'organiser', 'tournament', 'stopped', 'replay', 'noserver', 'maps', 'teams', 'settings', 'cancelled');

/**
 * The settings of a tournament (its JSON): the rules of its matches (matchSettings()) and its own.
 */
function tournamentSettings($json)
{
    $raw = json_decode((string) $json, true);
    $raw = is_array($raw) ? $raw : array();
    $cfg = matchSettings($json);

    $final = $raw['finalMaps'] ?? $cfg['maps'];
    $subs  = $raw['substitutes'] ?? 0;
    $cfg['finalMaps']   = max(1, min(9, (int) (is_scalar($final) ? $final : $cfg['maps'])));
    $cfg['substitutes'] = max(0, min(TOURNAMENT_MAX_SUBS, (int) (is_scalar($subs) ? $subs : 0)));
    $cfg['seeding']     = ($raw['seeding'] ?? '') === 'random' ? 'random' : 'order';
    // When each round is planned, counted from the end: 0 the final, 1 the semi-finals, 2 the quarter-finals, 3 the
    // round before. 0: no date. A bracket smaller than expected keeps the dates of its last rounds.
    $cfg['roundTimes']  = array(0, 0, 0, 0);
    foreach (is_array($raw['roundTimes'] ?? null) ? $raw['roundTimes'] : array() as $left => $ts) {
        if (isset($cfg['roundTimes'][$left]) && is_numeric($ts) && $ts > 0) {
            $cfg['roundTimes'][$left] = (int) $ts;
        }
    }
    // The servers its matches are played on (hlstats_Servers.serverId), as its organiser picked them
    $cfg['servers']     = array();
    foreach (is_array($raw['servers'] ?? null) ? $raw['servers'] : array() as $serverId) {
        if (is_numeric($serverId) && (int) $serverId > 0 && count($cfg['servers']) < 32) {
            $cfg['servers'][] = (int) $serverId;
        }
    }
    $cfg['servers']     = array_values(array_unique($cfg['servers']));
    // The server its organiser gave a match of the bracket: "round:position" => serverId. A match without one is
    // played on the servers in turn (tournamentPlannedServer())
    $cfg['serverPlan']  = array();
    foreach (is_array($raw['serverPlan'] ?? null) ? $raw['serverPlan'] : array() as $key => $serverId) {
        if (preg_match('/^\d{1,2}:\d{1,2}$/', (string) $key) && is_numeric($serverId) && (int) $serverId > 0 && count($cfg['serverPlan']) < 64) {
            $cfg['serverPlan'][(string) $key] = (int) $serverId;
        }
    }
    // Set up by someone who can book the servers outside their hours (Admin > Plugins > Matches), at a time outside them:
    // the daemon does not hold its matches to the hours either
    $cfg['anyHours']    = empty($raw['anyHours']) ? 0 : 1;
    $cfg['mapList']     = array();
    foreach (is_array($raw['mapList'] ?? null) ? $raw['mapList'] : array() as $map) {
        if (is_string($map) && preg_match(MATCH_MAP_PATTERN, $map) && count($cfg['mapList']) < 9) {
            $cfg['mapList'][] = $map;
        }
    }
    return $cfg;
}

/**
 * A tournament: its row, with cfg (its settings) and gameName. Null when there is none.
 */
function tournamentLoad($id)
{
    global $db;
    $db->query("
        SELECT t.*, g.name AS gameName
        FROM hlstats_Tournaments AS t
        LEFT JOIN hlstats_Games AS g ON g.code = t.game
        WHERE t.tournamentId = " . (int) $id);
    $t = $db->fetch_array();
    if (!$t) {
        return null;
    }
    $t['cfg']      = tournamentSettings($t['settings']);
    $t['gameName'] = matchText($t['gameName'] ?? $t['game']);
    return $t;
}

/**
 * The team slots of a tournament: team => array(name, seed, players). A player is its row of
 * hlstats_Tournament_Players with shown (the name to show) and playerId as HLstatsZ knows it now.
 */
function tournamentTeams(array $t)
{
    global $db;
    $id    = (int) $t['tournamentId'];
    $teams = array();
    $db->query("SELECT team, name, seed FROM hlstats_Tournament_Teams WHERE tournamentId = $id ORDER BY team");
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $teams[(int) $row['team']] = array('name' => matchText($row['name']), 'seed' => (int) $row['seed'], 'players' => array());
    }
    $db->query("
        SELECT tp.steamId, tp.name, tp.team, tp.approved, tp.joinedAt, IFNULL(u.playerId, tp.playerId) AS playerId, p.lastName
        FROM hlstats_Tournament_Players AS tp
        LEFT JOIN hlstats_PlayerUniqueIds AS u ON u.uniqueId = tp.steamId AND u.game = '" . $db->escape($t['game']) . "'
        LEFT JOIN hlstats_Players AS p ON p.playerId = IFNULL(u.playerId, tp.playerId)
        WHERE tp.tournamentId = $id
        ORDER BY tp.joinedAt, tp.steamId
    ");
    foreach ($db->fetch_row_set() ?: array() as $row) {
        if (isset($teams[(int) $row['team']])) {
            $row['shown'] = $row['lastName'] !== null && $row['lastName'] !== '' ? matchText($row['lastName']) : ($row['name'] !== '' ? $row['name'] : matchSteam2($row['steamId']));
            $teams[(int) $row['team']]['players'][] = $row;
        }
    }
    return $teams;
}

/**
 * The slot of the team a player is registered in (0: none), and whether the player is accepted.
 */
function tournamentTeamOf(array $teams, $steamId, &$approved = false)
{
    foreach ($teams as $slot => $team) {
        foreach ($team['players'] as $p) {
            if ($p['steamId'] === $steamId) {
                $approved = (bool) (int) $p['approved'];
                return $slot;
            }
        }
    }
    return 0;
}

/**
 * The captain of a team: its accepted player who registered first ('' for a team without one). The captain names
 * the team.
 */
function tournamentCaptain(array $team)
{
    foreach ($team['players'] as $p) {
        if ((int) $p['approved']) {
            return $p['steamId'];
        }
    }
    return '';
}

/**
 * Whether the visitor manages a tournament: its organiser, the match admins and the admins.
 */
function tournamentCanManage(array $t, array $user)
{
    return $user['matchAdmin'] || ($user['signed'] && $user['steamId'] === $t['organiser']);
}

/**
 * The matches of the bracket of a tournament: round => bracketPos => row, with maps (how many it is played over).
 */
function tournamentMatches($id)
{
    global $db;
    $db->query("
        SELECT m.*, s.name AS serverName, s.address, s.port, s.publicaddress, " . MATCH_LIVE_SCORE . "
        FROM hlstats_Matches AS m
        LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
        WHERE m.tournamentId = " . (int) $id . " AND m.round > 0
        ORDER BY m.round, m.bracketPos
    ");
    $rounds = array();
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $row['maps'] = matchSettings($row['settings'])['maps'];
        $rounds[(int) $row['round']][(int) $row['bracketPos']] = $row;
    }
    return $rounds;
}

/**
 * The bracket of a tournament whose registration is open, as it is drawn if every team slot is taken: rows like
 * tournamentMatches() gives, in the state 'preview' (they are no matches yet). The slots are seeded in their order;
 * with a random draw, who meets whom is not known before the start, and the rows name no team.
 */
function tournamentPreview(array $t)
{
    $slots = max(TOURNAMENT_MIN_TEAMS, (int) $t['teams']);
    $cfg   = $t['cfg'];
    $size  = 2;
    while ($size < $slots) {
        $size *= 2;
    }
    $last   = (int) round(log($size, 2));
    $order  = tournamentSeedOrder($size);
    $random = $cfg['seeding'] === 'random';
    $rounds = array();
    for ($round = 1; $round <= $last; $round++) {
        for ($pos = 1; $pos <= $size >> $round; $pos++) {
            $slot1 = $slot2 = 0;
            if ($round === 1) {
                $slot1 = $order[2 * $pos - 2] <= $slots ? $order[2 * $pos - 2] : 0;
                $slot2 = $order[2 * $pos - 1] <= $slots ? $order[2 * $pos - 1] : 0;
            } else {
                // A team that has a bye in the first round is known in the second
                foreach (array(1 => 2 * $pos - 1, 2 => 2 * $pos) as $side => $from) {
                    $before = $rounds[$round - 1][$from];
                    if ($before['stateReason'] === 'bye') {
                        ${"slot$side"} = (int) $before['team1Slot'] ?: (int) $before['team2Slot'];
                    }
                }
            }
            $bye = $round === 1 && (!$slot1 || !$slot2);
            $rounds[$round][$pos] = array(
                'matchId' => 0, 'state' => 'preview', 'stateReason' => $bye ? 'bye' : '', 'round' => $round, 'bracketPos' => $pos,
                'team1Slot' => $slot1, 'team2Slot' => $slot2, 'winner' => $bye ? ($slot1 ? 1 : 2) : 0,
                'maps' => $round === $last ? $cfg['finalMaps'] : $cfg['maps'], 'score1' => 0, 'score2' => 0, 'mapsWon1' => 0, 'mapsWon2' => 0,
                'currentMap' => 0, 'startTime' => 0,
            );
        }
    }
    if ($random) {
        // Nobody is placed before the draw: not the byes either
        foreach ($rounds as $round => $matches) {
            foreach ($matches as $pos => $m) {
                $rounds[$round][$pos]['team1Slot'] = $rounds[$round][$pos]['team2Slot'] = 0;
                $rounds[$round][$pos]['winner']    = 0;
                $rounds[$round][$pos]['stateReason'] = '';
            }
        }
    }
    return $rounds;
}

/**
 * The name of a round of a bracket of $rounds rounds.
 */
function tournamentRoundName($round, $rounds)
{
    $left = $rounds - $round;
    if ($left <= 0) {
        return mt('round.final');
    }
    if ($left === 1) {
        return mt('round.semi');
    }
    if ($left === 2) {
        return mt('round.quarter');
    }
    return mt('round.n', array('{n}' => $round));
}

/**
 * The date its organiser gave a round of a bracket of $rounds rounds: a time, or 0 for a round that is played
 * right after the one before. The first round is played at the start time of the tournament and has no date.
 */
function tournamentRoundTime(array $cfg, $round, $rounds)
{
    return $round > 1 ? (int) ($cfg['roundTimes'][$rounds - $round] ?? 0) : 0;
}

/**
 * The team slots of a bracket for that many teams: the size of TOURNAMENT_TEAM_SIZES it fits in.
 */
function tournamentTeamSlots($teams)
{
    foreach (TOURNAMENT_TEAM_SIZES as $size) {
        if ((int) $teams <= $size) {
            return $size;
        }
    }
    return TOURNAMENT_MAX_TEAMS;
}

/**
 * How many rounds the bracket of that many teams has.
 */
function tournamentRounds($teams)
{
    $rounds = 1;
    while ((1 << $rounds) < (int) $teams) {
        $rounds++;
    }
    return $rounds;
}

/**
 * The seeds of a bracket of $size teams (a power of 2), top to bottom: 1 meets the last one, 2 the one before, and
 * 1 and 2 can only meet in the final.
 */
function tournamentSeedOrder($size)
{
    $order = array(1);
    while (count($order) < $size) {
        $n    = count($order) * 2;
        $next = array();
        foreach ($order as $seed) {
            $next[] = $seed;
            $next[] = $n + 1 - $seed;
        }
        $order = $next;
    }
    return $order;
}

/**
 * The maps of a match of a round, from the list of the tournament: each round moves on in the list (and starts
 * over at its end), the final is played on its first maps.
 */
function tournamentMaps(array $cfg, $round, $rounds)
{
    $list = $cfg['mapList'];
    if (!$list) {
        return array();
    }
    $final = $round >= $rounds;
    $count = $final ? $cfg['finalMaps'] : $cfg['maps'];
    $from  = $final ? 0 : ($round - 1) * $cfg['maps'];
    $maps  = array();
    for ($i = 0; $i < $count; $i++) {
        $maps[] = $list[($from + $i) % count($list)];
    }
    return $maps;
}

/**
 * The rules of a match of a tournament, as the daemon reads them (hlstats_Matches.settings).
 */
function tournamentMatchSettings(array $cfg, $maps)
{
    $rules = array();
    foreach (array_keys(MATCH_DEFAULTS) as $key) {
        $rules[$key] = $cfg[$key];
    }
    $rules['maps'] = (int) $maps;
    return json_encode($rules);
}

/**
 * The servers the matches of a tournament are played on: the ones its organiser picked that the admins still allow
 * matches on, or all the ones of its game when none is left. serverId => row, as matchServers() gives them.
 */
function tournamentServers($game, array $cfg)
{
    $all  = matchServers($game);
    $mine = array_intersect_key($all, array_flip($cfg['servers']));
    return $mine ?: $all;
}

/**
 * The server a match of the bracket is played on: the one its organiser gave it, else the servers of the
 * tournament in turn, in their order (tournamentServers()): the k-th match of a round that is played (not a bye)
 * on the k-th server. The daemon picks it the same way (_tournament_book() in Match.plib). 0: none.
 */
function tournamentPlannedServer(array $cfg, array $serverIds, $round, $pos, $k)
{
    $serverIds = array_values($serverIds);
    $given     = (int) ($cfg['serverPlan']["$round:$pos"] ?? 0);
    if ($given && in_array($given, $serverIds, true)) {
        return $given;
    }
    return $serverIds ? $serverIds[(int) $k % count($serverIds)] : 0;
}

/**
 * The server each match of a bracket is planned on: round => position => serverId, from rows like
 * tournamentMatches() or tournamentPreview() give.
 */
function tournamentServerPlan(array $t, array $rounds)
{
    $ids  = array_map('intval', array_keys(tournamentServers($t['game'], $t['cfg'])));
    $plan = array();
    foreach ($rounds as $round => $matches) {
        $k = 0;
        foreach ($matches as $pos => $m) {
            if ($m['stateReason'] === 'bye') {
                continue;
            }
            $plan[$round][$pos] = tournamentPlannedServer($t['cfg'], $ids, $round, $pos, $k++);
        }
    }
    return $plan;
}

/**
 * How many minutes a tournament holds each of its servers from its start on: the matches of its first round, one
 * after the other on the servers it has. The later rounds are given a server as they come.
 */
function tournamentFirstMinutes(array $cfg, $teams, $servers)
{
    $size = 2;
    while ($size < $teams) {
        $size *= 2;
    }
    $matches = max(1, (int) $teams - $size / 2);
    $maps    = $size > 2 ? $cfg['maps'] : $cfg['finalMaps'];
    $slot    = (int) ceil(matchReservedUntil(0, $cfg, $maps) / 60);
    return (int) ceil($matches / max(1, (int) $servers)) * $slot;
}

/**
 * When servers are taken: by the matches that have a time, and by the first round of the other tournaments whose
 * registration is open. Rows of array(serverId, from, until), for the form of a tournament and what checks it.
 */
function tournamentTaken(array $serverIds, $exceptTournament = 0)
{
    global $db;
    $taken = array();
    $ids   = array_values(array_filter(array_map('intval', $serverIds)));
    if (!$ids) {
        return $taken;
    }
    $now = time();
    $db->query("
        SELECT serverId, startTime, reservedUntil FROM hlstats_Matches
        WHERE serverId IN (" . implode(',', $ids) . ") AND state IN ('scheduled', 'checkin', 'warmup', 'live', 'paused')
          AND reservedUntil > $now
        ORDER BY startTime LIMIT 200
    ");
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $taken[] = array((int) $row['serverId'], (int) $row['startTime'], (int) $row['reservedUntil']);
    }
    $db->query("
        SELECT tournamentId, game, teams, settings, plannedStart FROM hlstats_Tournaments
        WHERE state = 'registration' AND plannedStart > 0 AND tournamentId <> " . (int) $exceptTournament . "
        ORDER BY plannedStart LIMIT 100
    ");
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $cfg     = tournamentSettings($row['settings']);
        $servers = array_keys(tournamentServers($row['game'], $cfg));
        $until   = (int) $row['plannedStart'] + tournamentFirstMinutes($cfg, (int) $row['teams'], count($servers)) * 60;
        if ($until <= $now) {
            continue;
        }
        foreach (array_intersect($servers, $ids) as $serverId) {
            $taken[] = array((int) $serverId, (int) $row['plannedStart'], $until);
        }
    }
    return $taken;
}

/**
 * Whether a tournament can be given that start time, those servers and those dates for its rounds: the errors to
 * show (none when it can). $servers: the servers of its game that can be picked (matchServers()). $anyHours: for
 * who can book the servers outside their hours.
 */
function tournamentCheckPlan($game, array $cfg, $teams, $start, array $servers, $exceptTournament = 0, $anyHours = false)
{
    $errors = array();
    $now    = time();
    $start  = (int) $start;
    $ahead  = max(1, matchOption('match_book_ahead', 30));

    if (!$servers) {
        return array(mt('new.check.noserver'));
    }
    $picked = array_values(array_intersect($cfg['servers'], array_keys($servers)));
    if (!$picked) {
        $errors[] = mt('err.servers');
    }
    if ($start <= 0) {
        $errors[] = mt('err.start.required');
    } elseif ($start < $now) {
        $errors[] = mt('err.start.past');
    } elseif ($start > $now + $ahead * 86400) {
        $errors[] = mt('err.start.far', array('{n}' => $ahead));
    }
    if ($errors) {
        return $errors;
    }

    // The servers are free for the first round (the later rounds take the server that is free first)
    $until = $start + tournamentFirstMinutes($cfg, $teams, count($picked)) * 60;
    $said  = array();
    foreach (tournamentTaken($picked, $exceptTournament) as list($serverId, $from, $to)) {
        if ($from < $until && $to > $start && !isset($said[$serverId])) {
            $said[$serverId] = true;
            // {time:…} is shown in the visitor's own time (matchFlashHtml())
            $errors[] = mt('err.start.taken', array(
                '{server}' => matchText($servers[$serverId]['name']), '{from}' => '{time:' . $from . '}', '{until}' => '{time:' . $to . '}',
            ));
        }
    }

    // The dates of the rounds: after the start, and in the order of the rounds
    $rounds = tournamentRounds($teams);
    $before = $start;
    for ($round = 2; $round <= $rounds; $round++) {
        $when = tournamentRoundTime($cfg, $round, $rounds);
        if ($when && $when <= $before) {
            $errors[] = mt('err.dates');
            break;
        }
        $before = $when ?: $before;
    }
    if ($errors) {
        return $errors;
    }

    // And every round within the hours its servers can be reserved (not for who can book outside them)
    return $anyHours ? array() : tournamentCheckHours($cfg, $teams, $start, $picked, $servers);
}

/**
 * When each round of a tournament is played, as the web server counts it: round => array(from, until, dated). The
 * first round at its start, a round with a date at that date, the others a few minutes after the round before; the
 * matches of a round one after the other on the servers it has.
 */
function tournamentRoundBlocks(array $cfg, $teams, $start, $servers)
{
    $size = 2;
    while ($size < $teams) {
        $size *= 2;
    }
    $rounds  = tournamentRounds($teams);
    $servers = max(1, (int) $servers);
    $blocks  = array();
    $at      = (int) $start;
    for ($round = 1; $round <= $rounds; $round++) {
        $date    = tournamentRoundTime($cfg, $round, $rounds);
        $from    = $round === 1 ? (int) $start : ($date ?: $at);
        $matches = $round === 1 ? max(1, (int) $teams - $size / 2) : $size >> $round;
        $slot    = (int) ceil(matchReservedUntil(0, $cfg, $round === $rounds ? $cfg['finalMaps'] : $cfg['maps']) / 60);
        $until   = $from + (int) ceil($matches / $servers) * $slot * 60;
        $blocks[$round] = array($from, $until, $round === 1 || $date > 0);
        $at      = $until + TOURNAMENT_LEAD_MINUTES * 60;
    }
    return $blocks;
}

/**
 * Whether the rounds of a tournament fall within the hours its servers can be reserved (Admin > Plugins > Matches): the errors
 * to show. $only: the rounds to look at (null: all of them).
 */
function tournamentCheckHours(array $cfg, $teams, $start, array $serverIds, array $servers, ?array $only = null)
{
    $errors = array();
    $hours  = matchServerHours();
    $ids    = array_values(array_filter(array_map('intval', $serverIds), fn($id) => isset($hours[$id])));
    if (!$ids) {
        return $errors;
    }
    $rounds = tournamentRounds($teams);
    $limit  = time() + (max(1, matchOption('match_book_ahead', 30)) + 1) * 86400;
    $blocks = tournamentRoundBlocks($cfg, $teams, $start, count($serverIds));
    // The rounds played one after the other from the start, without a date of their own: they move with it
    $chain  = $blocks[1][1];
    for ($round = 2; isset($blocks[$round]) && !$blocks[$round][2]; $round++) {
        $chain = $blocks[$round][1];
    }
    $late   = false;
    foreach ($blocks as $round => list($from, $until, $dated)) {
        if (($only !== null && !in_array($round, $only, true)) || ($late && !$dated)) {
            continue;
        }
        foreach ($ids as $serverId) {
            if (matchServerOpen($serverId, $from, $until)) {
                continue;
            }
            $vars = array('{server}' => matchText($servers[$serverId]['name'] ?? "#$serverId"), '{from}' => '{time:' . $from . '}', '{until}' => '{time:' . $until . '}');
            if ($round === 1 || $dated) {
                // The opening nearest to the time asked for (from half a day before it), long enough for the round, and
                // for the first round the ones that follow it without a date: a start time that fits them all
                $need = (int) ceil((($round === 1 ? $chain : $until) - $from) / 60);
                $next = matchServerNextOpen($serverId, max(time() + TOURNAMENT_LEAD_MINUTES * 60, $from - 12 * 3600), $need, $limit);
                $late = $late || $round === 1;
                $errors[] = mt('err.hours.server', $vars) . ' ' . ($next ? mt('hours.next', array('{time}' => '{time:' . $next . '}')) : mt('hours.none'));
            } else {
                $errors[] = mt('err.hours.round', $vars + array('{round}' => tournamentRoundName($round, $rounds)));
            }
            break;
        }
        if (count($errors) >= 3) {
            break;
        }
    }
    return $errors;
}

/**
 * A tournament whose start time has come, that cannot start (fewer than 2 teams with a player, no map), is
 * cancelled at once, as the daemon does at its start time: the pages do not wait for it. Its organiser can give it
 * another start time (tournamentReschedulable()). True when it was cancelled now.
 */
function tournamentExpire(array $t)
{
    global $db;
    if ($t['state'] !== 'registration' || (int) $t['plannedStart'] <= 0 || (int) $t['plannedStart'] > time()) {
        return false;
    }
    // Paused: the pages change nothing (Admin > Plugins > Matches)
    if (matchPaused()) {
        return false;
    }
    $why = tournamentReady($t, tournamentTeams($t));
    if ($why === '') {
        return false;   // the daemon draws its bracket
    }
    $reason = $why === mt('err.start.maps') ? 'maps' : 'teams';
    $db->query("
        UPDATE hlstats_Tournaments SET state = 'cancelled', stateReason = '$reason', updatedAt = " . time() . "
        WHERE tournamentId = " . (int) $t['tournamentId'] . " AND state = 'registration'
    ");
    return mysqli_affected_rows($db->link) > 0;
}

/**
 * Whether a cancelled tournament can be given another start time: it was never played (it has no bracket).
 */
function tournamentReschedulable(array $t)
{
    global $db;
    if ($t['state'] !== 'cancelled') {
        return false;
    }
    $db->query("SELECT COUNT(*) FROM hlstats_Matches WHERE tournamentId = " . (int) $t['tournamentId'] . " AND round > 0");
    list($count) = $db->fetch_row();
    return (int) $count === 0;
}

/**
 * Deletes the tournaments that were not played, or not finished, for match_purge_hours (Admin > Plugins > Matches; 0: never):
 * cancelled ones, ones whose start time is that far gone, and running ones with nothing played nor planned for that
 * long. Finished tournaments stay. Their teams, players and matches go with them. Looked at once in 10 minutes.
 */
function tournamentPurge()
{
    global $db;
    $hours = matchOption('match_purge_hours', 0);
    // Paused: what is there stays to be looked at (Admin > Plugins > Matches)
    if ($hours <= 0 || matchOption('match_purge_last', 0) > time() - 600 || matchPaused()) {
        return 0;
    }
    $now    = time();
    $before = $now - $hours * 3600;
    matchSettingSave('purge_last', $now);

    $db->query("
        SELECT t.tournamentId, t.state, t.settings, GREATEST(t.updatedAt, IFNULL(MAX(m.updatedAt), 0), IFNULL(MAX(m.reservedUntil), 0)) AS lastActivity
        FROM hlstats_Tournaments AS t
        LEFT JOIN hlstats_Matches AS m ON m.tournamentId = t.tournamentId AND m.round > 0
        WHERE (t.state = 'cancelled' AND t.updatedAt < $before)
           OR (t.state = 'registration' AND t.plannedStart > 0 AND t.plannedStart < $before)
           OR (t.state = 'running' AND t.updatedAt < $before)
        GROUP BY t.tournamentId
        LIMIT 50
    ");
    $gone = array();
    foreach ($db->fetch_row_set() ?: array() as $row) {
        if ($row['state'] === 'running') {
            // Still going: something played lately, or a round to come
            $dates = tournamentSettings($row['settings'])['roundTimes'];
            if ((int) $row['lastActivity'] >= $before || max($dates) > $now) {
                continue;
            }
        }
        $gone[] = (int) $row['tournamentId'];
    }
    if (!$gone) {
        return 0;
    }
    $ids = implode(',', $gone);
    // A match the daemon may be running is left to it: only matches that are not being played go
    $idle = "m.tournamentId IN ($ids) AND m.state NOT IN ('warmup', 'live', 'paused')";
    $db->query("DELETE mp FROM hlstats_Match_Players AS mp JOIN hlstats_Matches AS m ON m.matchId = mp.matchId WHERE $idle");
    $db->query("DELETE mm FROM hlstats_Match_Maps AS mm JOIN hlstats_Matches AS m ON m.matchId = mm.matchId WHERE $idle");
    $db->query("DELETE m FROM hlstats_Matches AS m WHERE $idle");
    $db->query("DELETE FROM hlstats_Tournament_Players WHERE tournamentId IN ($ids)");
    $db->query("DELETE FROM hlstats_Tournament_Teams WHERE tournamentId IN ($ids)");
    $db->query("DELETE FROM hlstats_Tournaments WHERE tournamentId IN ($ids)");
    return count($gone);
}

/**
 * The matches of a bracket that are left behind: not started, while their tournament was cancelled or is gone (a
 * tournament deleted by hand, a cancel that happened while the daemon was drawing the bracket). They are cancelled
 * as the cancel of their tournament does it, so that they leave the lists and the daemon never starts them. Looked
 * at when the Matches pages are opened. How many were cancelled.
 */
function tournamentOrphans()
{
    global $db;
    $db->query("
        UPDATE hlstats_Matches AS m
        LEFT JOIN hlstats_Tournaments AS t ON t.tournamentId = m.tournamentId
        SET m.state = 'cancelled', m.stateReason = 'tournament', m.updatedAt = " . time() . "
        WHERE m.tournamentId > 0 AND m.state IN ('pending', 'scheduled', 'checkin')
          AND (t.tournamentId IS NULL OR t.state = 'cancelled')
    ");
    return max(0, (int) mysqli_affected_rows($db->link));
}

/**
 * Whether a tournament can start: 2 teams with an accepted player, and a map. '' or the reason it cannot.
 */
function tournamentReady(array $t, array $teams)
{
    $inPlay = 0;
    foreach ($teams as $team) {
        $inPlay += tournamentCaptain($team) !== '' ? 1 : 0;
    }
    if ($inPlay < 2) {
        return mt('err.start.teams');
    }
    return $t['cfg']['mapList'] ? '' : mt('err.start.maps');
}

/**
 * Brings the bracket of a running tournament up to date at once, as the daemon does every 15 seconds: a match that
 * was given up or stopped waits for its organiser; the winner of a match moves on to the next round; the winner of
 * the final wins the tournament. Called when the tournament is shown and after its organiser decided a match, so
 * the page shows it without waiting. The daemon gives the matches their server. True when something changed.
 */
function tournamentSync(array $t)
{
    global $db;
    if ($t['state'] !== 'running') {
        return false;
    }
    $id      = (int) $t['tournamentId'];
    $now     = time();
    $changed = false;
    $rounds  = tournamentMatches($id);
    $last    = count($rounds);
    $names   = null;

    for ($round = 1; $round <= $last; $round++) {
        foreach ($rounds[$round] ?? array() as $pos => $m) {
            $matchId = (int) $m['matchId'];

            if ($m['state'] === 'cancelled') {
                $db->query("
                    UPDATE hlstats_Matches
                    SET state = 'pending', stateReason = IF(stateReason = '', 'cancelled', stateReason), serverId = 0, startTime = 0,
                        reservedUntil = 0, currentMap = 0, score1 = 0, score2 = 0, mapsWon1 = 0, mapsWon2 = 0, winner = 0, reservedBy = '',
                        updatedAt = $now
                    WHERE matchId = $matchId AND state = 'cancelled' AND stateReason <> 'tournament'
                ");
                if (mysqli_affected_rows($db->link) > 0) {
                    $db->query("DELETE FROM hlstats_Match_Players WHERE matchId = $matchId");
                    $db->query("DELETE FROM hlstats_Match_Maps WHERE matchId = $matchId");
                    $changed = true;
                }
                continue;
            }

            $winner = (int) $m['winner'];
            if (($m['state'] !== 'finished' && $m['state'] !== 'forfeit') || ($winner !== 1 && $winner !== 2)) {
                continue;
            }
            $slot = (int) $m["team{$winner}Slot"];
            if (!$slot) {
                continue;
            }

            if ($round === $last) {
                $db->query("
                    UPDATE hlstats_Tournaments
                    SET state = 'finished', winnerTeam = $slot, finishedAt = $now, updatedAt = $now
                    WHERE tournamentId = $id AND state = 'running'
                ");
                $changed = $changed || mysqli_affected_rows($db->link) > 0;
                continue;
            }

            $side = $pos % 2 ? 1 : 2;
            $next = $rounds[$round + 1][(int) ceil($pos / 2)] ?? null;
            if ($next && (int) $next["team{$side}Slot"] !== $slot && $next['state'] === 'pending') {
                if ($names === null) {
                    $names = array();
                    $db->query("SELECT team, name FROM hlstats_Tournament_Teams WHERE tournamentId = $id");
                    foreach ($db->fetch_row_set() ?: array() as $row) {
                        $names[(int) $row['team']] = $row['name'];
                    }
                }
                $db->query("
                    UPDATE hlstats_Matches
                    SET team{$side}Slot = $slot, team{$side}Name = '" . $db->escape($names[$slot] ?? '') . "', updatedAt = $now
                    WHERE matchId = " . (int) $next['matchId'] . " AND state = 'pending'
                ");
                $rounds[$round + 1][(int) ceil($pos / 2)]["team{$side}Slot"] = $slot;
                $changed = true;
            }
        }
    }
    return $changed;
}

/**
 * Writes the players of a bracket match from the teams that play it: the first `format` accepted players of a team
 * (in the order they registered) play, the others are its substitutes. Only for a match that has not started.
 */
function tournamentRoster(array $t, array $m)
{
    global $db;
    $matchId = (int) $m['matchId'];
    $teams   = tournamentTeams($t);
    $now     = time();

    $db->query("DELETE FROM hlstats_Match_Players WHERE matchId = $matchId");
    foreach (array(1 => (int) $m['team1Slot'], 2 => (int) $m['team2Slot']) as $side => $slot) {
        $n = 0;
        foreach ($teams[$slot]['players'] ?? array() as $p) {
            if (!(int) $p['approved']) {
                continue;
            }
            $role = $n++ < $t['cfg']['format'] ? 'player' : 'substitute';
            $db->query("
                INSERT INTO hlstats_Match_Players (matchId, steamId, playerId, team, role, joinedAt)
                VALUES ($matchId, '" . $db->escape($p['steamId']) . "', " . ($p['playerId'] ? (int) $p['playerId'] : 'NULL') . ", $side, '$role', $now)
            ");
        }
    }
}

/**
 * After a change in a team: the players of its matches that are reserved and have not started are written again.
 */
function tournamentRosterSync(array $t, $slot)
{
    global $db;
    $slot = (int) $slot;
    $db->query("
        SELECT matchId, team1Slot, team2Slot FROM hlstats_Matches
        WHERE tournamentId = " . (int) $t['tournamentId'] . " AND state IN ('scheduled', 'checkin') AND (team1Slot = $slot OR team2Slot = $slot)
    ");
    foreach ($db->fetch_row_set() ?: array() as $m) {
        tournamentRoster($t, $m);
    }
}

/**
 * Its organiser gives a bracket match another server or another time: a match that waits for the organiser (its
 * last try failed, it is to be played again), or one that has a time and has not started. The match is 'scheduled'
 * with its maps and its players, and the daemon takes it from there. Returns '' or the reason it could not.
 */
function tournamentReserve(array $t, array $m, $serverId, $start, array $user)
{
    global $db;
    $matchId  = (int) $m['matchId'];
    $serverId = (int) $serverId;
    $start    = (int) $start;
    $now      = time();
    $cfg      = $t['cfg'];

    if ($t['state'] !== 'running' || !in_array($m['state'], array('pending', 'scheduled', 'checkin'), true) || !(int) $m['team1Slot'] || !(int) $m['team2Slot']) {
        return mt('err.reserve.state');
    }
    $servers = matchServers($t['game']);
    if (!isset($servers[$serverId])) {
        return mt('err.reserve.server');
    }
    // Another time is a few minutes ahead at least; a match that keeps its time can change its server until it starts
    // (the form gives the minute: the same minute is the same time)
    $keeps = abs($start - (int) $m['startTime']) < 60 && in_array($m['state'], array('scheduled', 'checkin'), true);
    $start = $keeps ? (int) $m['startTime'] : $start;
    if ($start < $now + TOURNAMENT_LEAD_MINUTES * 60 && !$keeps) {
        return mt('err.reserve.soon', array('{n}' => TOURNAMENT_LEAD_MINUTES));
    }
    $ahead = max(1, matchOption('match_book_ahead', 30));
    if ($start > $now + $ahead * 86400) {
        return mt('err.reserve.far', array('{n}' => $ahead));
    }

    $rounds = tournamentMatches((int) $t['tournamentId']);
    $maps   = tournamentMaps($cfg, (int) $m['round'], count($rounds));
    if (!$maps) {
        return mt('err.start.maps');
    }
    $until = matchReservedUntil($start, $cfg, count($maps));

    // The hours the admins give the server (a match that keeps its time and its server is left as it is)
    if (empty($user['anyHours']) && !($keeps && $serverId === (int) $m['serverId']) && !matchServerOpen($serverId, $start, $until)) {
        $next = matchServerNextOpen($serverId, max($now + TOURNAMENT_LEAD_MINUTES * 60, $start - 12 * 3600), (int) ceil(($until - $start) / 60), $now + ($ahead + 1) * 86400);
        return mt('err.hours.server', array('{server}' => matchText($servers[$serverId]['name']), '{from}' => '{time:' . $start . '}', '{until}' => '{time:' . $until . '}'))
             . ' ' . ($next ? mt('hours.next', array('{time}' => '{time:' . $next . '}')) : mt('hours.none'));
    }

    // Who manages the tournament decides: a server that is taken then is not checked (the daemon plays the matches of
    // a server one after the other)
    $db->query('START TRANSACTION');
    // reservedBy: who set the time. The daemon moves the matches it placed itself ('auto'), not this one.
    $db->query("
        UPDATE hlstats_Matches
        SET state = 'scheduled', stateReason = '', serverId = $serverId, startTime = $start, reservedUntil = $until, currentMap = 0,
            settings = '" . $db->escape(tournamentMatchSettings($cfg, count($maps))) . "',
            reservedBy = '" . $db->escape($user['steamId'] !== '' ? $user['steamId'] : 'organiser') . "', updatedAt = $now
        WHERE matchId = $matchId AND state IN ('pending', 'scheduled', 'checkin')
    ");
    if (mysqli_affected_rows($db->link) < 1) {
        $db->query('ROLLBACK');
        return mt('err.reserve.state');
    }
    $db->query("DELETE FROM hlstats_Match_Maps WHERE matchId = $matchId");
    foreach ($maps as $i => $map) {
        $db->query("INSERT INTO hlstats_Match_Maps (matchId, mapOrder, map) VALUES ($matchId, " . ($i + 1) . ", '" . $db->escape($map) . "')");
    }
    tournamentRoster($t, $m);
    $db->query('COMMIT');
    return '';
}

/**
 * The numbers of the players of a tournament, over the matches of its bracket that were played (live, or over
 * after being played): steamId => row of playerId, name, flag, country, slot (the team they played for), matches,
 * kills, deaths, headshots, points (match points), rank (by points, then kills).
 */
function tournamentPlayerStats(array $t)
{
    global $db;
    $id = (int) $t['tournamentId'];
    $db->query("
        SELECT mp.steamId, MAX(IFNULL(mp.playerId, u.playerId)) AS playerId, MAX(p.lastName) AS lastName, MAX(p.flag) AS flag,
               MAX(p.country) AS country, MAX(tp.name) AS registeredName,
               MAX(IF(mp.team = 1, m.team1Slot, m.team2Slot)) AS slot, COUNT(DISTINCT mp.matchId) AS matches,
               SUM(mp.kills) AS kills, SUM(mp.deaths) AS deaths, SUM(mp.headshots) AS headshots, SUM(" . MATCH_SCORE_SQL . ") AS points
        FROM hlstats_Match_Players AS mp
        JOIN hlstats_Matches AS m ON m.matchId = mp.matchId
        LEFT JOIN hlstats_PlayerUniqueIds AS u ON u.uniqueId = mp.steamId AND u.game = '" . $db->escape($t['game']) . "'
        LEFT JOIN hlstats_Players AS p ON p.playerId = IFNULL(mp.playerId, u.playerId)
        LEFT JOIN hlstats_Tournament_Players AS tp ON tp.tournamentId = $id AND tp.steamId = mp.steamId
        WHERE m.tournamentId = $id AND m.round > 0 AND m.state IN ('live', 'paused', 'finished') AND mp.role = 'player'
        GROUP BY mp.steamId
    ");
    $players = array();
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $row['name'] = $row['lastName'] !== null && $row['lastName'] !== '' ? matchText($row['lastName'])
                     : ((string) $row['registeredName'] !== '' ? $row['registeredName'] : matchSteam2($row['steamId']));
        foreach (array('slot', 'matches', 'kills', 'deaths', 'headshots', 'points') as $key) {
            $row[$key] = (int) $row[$key];
        }
        $players[$row['steamId']] = $row;
    }
    // Ranked by points, then kills; the same numbers, the same rank
    uasort($players, fn($a, $b) => array($b['points'], $b['kills']) <=> array($a['points'], $a['kills']));
    $rank = 0;
    $n    = 0;
    $last = null;
    foreach ($players as &$row) {
        $n++;
        $key  = $row['points'] . ':' . $row['kills'];
        $rank = $key === $last ? $rank : $n;
        $last = $key;
        $row['rank'] = $rank;
    }
    unset($row);
    return $players;
}

/**
 * The teams of a tournament that has a bracket, ranked by how far they went: its winner, then the round each team
 * reached (the teams still in before the ones that are out), then its wins and points. slot => row of name, rank
 * (shared by the teams out in the same round), players, played, won, lost, maps (won), points, kills, deaths.
 */
function tournamentTeamStats(array $t, array $rounds, array $teams, array $players)
{
    $stats = array();
    foreach ($rounds as $round => $matches) {
        foreach ($matches as $m) {
            foreach (array(1, 2) as $side) {
                $slot = (int) $m["team{$side}Slot"];
                if (!$slot || !isset($teams[$slot])) {
                    continue;
                }
                $row = $stats[$slot] ?? array('name' => $teams[$slot]['name'], 'reached' => 0, 'out' => 0, 'played' => 0, 'won' => 0, 'lost' => 0,
                                              'maps' => 0, 'points' => 0, 'kills' => 0, 'deaths' => 0, 'players' => 0);
                $row['reached'] = max($row['reached'], (int) $round);
                $decided = in_array($m['state'], array('finished', 'forfeit'), true) && (int) $m['winner'] && $m['stateReason'] !== 'bye';
                if ($decided) {
                    $row['played']++;
                    $won = (int) $m['winner'] === $side;
                    $row[$won ? 'won' : 'lost']++;
                    $row['out'] = $won ? $row['out'] : 1;
                }
                $row['maps']   += (int) $m["mapsWon$side"];
                $row['points'] += in_array($m['state'], array('live', 'paused', 'finished'), true) ? (int) $m["score$side"] : 0;
                $stats[$slot] = $row;
            }
        }
    }
    foreach ($players as $p) {
        if (isset($stats[$p['slot']])) {
            $stats[$p['slot']]['kills']  += $p['kills'];
            $stats[$p['slot']]['deaths'] += $p['deaths'];
        }
    }
    foreach ($stats as $slot => &$row) {
        $row['players'] = count(array_filter($teams[$slot]['players'], fn($p) => (int) $p['approved']));
        $row['champion'] = (int) $t['winnerTeam'] === $slot ? 1 : 0;
    }
    unset($row);

    uasort($stats, fn($a, $b) => array($b['champion'], $b['reached'], $a['out'], $b['won'], $b['points'])
                             <=> array($a['champion'], $a['reached'], $b['out'], $a['won'], $a['points']));
    $rank = 0;
    $n    = 0;
    $last = null;
    foreach ($stats as &$row) {
        $n++;
        $key  = $row['champion'] . ':' . $row['reached'] . ':' . $row['out'];
        $rank = $key === $last ? $rank : $n;
        $last = $key;
        $row['rank'] = $rank;
    }
    unset($row);
    return $stats;
}

/**
 * The badge of the state of a tournament.
 */
function tournamentBadge($state)
{
    $class = TOURNAMENT_STATES[$state] ?? 'is-off';
    return '<span class="match-badge ' . $class . '">' . matchH(isset(TOURNAMENT_STATES[$state]) ? mt("tstate.$state") : $state) . '</span>';
}
