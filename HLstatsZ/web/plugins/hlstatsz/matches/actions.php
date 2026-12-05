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

require_once __DIR__ . '/includes/match_tournament.php';
require_once __DIR__ . '/includes/match_announce.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($_POST['match_do'] ?? null)) {
    return;
}

/**
 * Ends the request: back to a Matches page.
 */
function matchBack(array $params = array())
{
    header('Location: ' . matchUrl($params), true, 303);
    exit;
}

/**
 * The dates of the rounds a form holds (round_ts[0] the final, [1] the semi-finals, …): four times, 0 for none.
 */
function matchRoundTimes($in)
{
    $times = array(0, 0, 0, 0);
    foreach (is_array($in) ? $in : array() as $left => $ts) {
        if (isset($times[$left]) && is_numeric($ts) && $ts > 0 && $ts < time() + 2 * 366 * 86400) {
            $times[$left] = (int) $ts;
        }
    }
    return $times;
}

/**
 * What the form of a new tournament holds, cleaned: array(values, errors). The values are kept as the draft the
 * form is filled with again, and the review shows.
 */
function matchDraftRead(array $in, $game = null, array $keep = array(), $tid = 0)
{
    // A tournament that is changed keeps its game, and can keep the maps it has
    $games  = $game !== null ? array($game => $game) : matchGames();
    $in     = $game !== null ? array('game' => $game) + $in : $in;
    $errors = array();
    $int    = fn($key, $min, $max, $default) => max($min, min($max, is_numeric($in[$key] ?? null) ? (int) $in[$key] : $default));

    $d = array(
        'game'        => is_string($in['game'] ?? null) && isset($games[$in['game']]) ? $in['game'] : '',
        'title'       => matchClean($in['title'] ?? '', 100),
        'description' => mb_substr(trim(preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($in['description'] ?? null) ? $in['description'] : '')) ?? ''), 0, 2000),
        'prize'       => matchClean($in['prize'] ?? '', 255),
        'link'        => matchClean($in['link'] ?? '', 255),
        // For the forum thread and the Discord message of the tournament (match_announce.php): a note of its
        // organiser, and whether to post it at all (when Admin > Plugins > Matches lets the organiser choose)
        'note'        => mb_substr(trim(preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($in['note'] ?? null) ? $in['note'] : '')) ?? ''), 0, 500),
        'announce'    => empty($in['announce']) ? 0 : 1,
        'planned'     => $int('planned_ts', 0, PHP_INT_MAX, 0),
        'teams'       => tournamentTeamSlots($int('teams', TOURNAMENT_MIN_TEAMS, TOURNAMENT_MAX_TEAMS, 4)),
        'format'      => $int('format', 1, 6, 1),
        'substitutes' => $int('substitutes', 0, TOURNAMENT_MAX_SUBS, 0),
        'classRule'   => is_string($in['classRule'] ?? null) ? $in['classRule'] : 'all',
        'maps'        => $int('maps', 1, 9, 1),
        'finalMaps'   => $int('finalMaps', 1, 9, 1),
        'minutes'     => $int('minutes', 1, 60, 20),
        'grace'       => $int('grace', 1, max(MATCH_WAIT), 10),
        'early'       => $int('early', 0, 60, 0),
        'walkIn'      => empty($in['walkIn']) ? 0 : 1,
        'winRule'     => ($in['winRule'] ?? '') === 'points' ? 'points' : 'bestof',
        'ranked'      => empty($in['ranked']) ? 0 : 1,
        'joinRule'    => ($in['joinRule'] ?? '') === 'approval' ? 'approval' : 'open',
        'seeding'     => ($in['seeding'] ?? '') === 'random' ? 'random' : 'order',
        'roundTimes'  => matchRoundTimes($in['round_ts'] ?? ($in['roundTimes'] ?? null)),
        'servers'     => array(),
        'mapList'     => array(),
    );
    // A bracket that small has no such round; its first round is played at the start time
    for ($left = max(0, tournamentRounds($d['teams']) - 1); $left < 4; $left++) {
        $d['roundTimes'][$left] = 0;
    }
    // Two teams: their one match is the final, played on the maps of a match (the form shows those only)
    if ($d['teams'] <= 2) {
        $d['finalMaps'] = $d['maps'];
    }

    if ($d['game'] === '') {
        $errors[] = mt('err.game');
        return array($d, $errors);
    }
    if (mb_strlen($d['title']) < 3) {
        $errors[] = mt('err.title');
    }
    if ($d['link'] !== '' && (!filter_var($d['link'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $d['link']))) {
        $errors[] = mt('err.link');
    }
    if (!isset(matchClasses($d['game'])[$d['classRule']])) {
        $d['classRule'] = 'all';
    }

    $pool = array_merge(matchPool($d['game']), $keep);
    foreach (is_array($in['map'] ?? null) ? $in['map'] : array() as $map) {
        if (is_string($map) && $map !== '' && in_array($map, $pool, true) && count($d['mapList']) < 9) {
            $d['mapList'][] = $map;
        }
    }
    $need = max($d['maps'], $d['finalMaps']);
    if (!$pool) {
        $errors[] = mt('err.pool');
    } elseif (count($d['mapList']) < $need) {
        $errors[] = mt('err.maps', array('{n}' => $need));
    }

    // Its servers and its start time: free for its first round
    $servers = matchServers($d['game']);
    foreach (is_array($in['servers'] ?? null) ? $in['servers'] : array() as $serverId) {
        if (is_numeric($serverId) && isset($servers[(int) $serverId]) && !in_array((int) $serverId, $d['servers'], true)) {
            $d['servers'][] = (int) $serverId;
        }
    }
    $plan = array('servers' => $d['servers'], 'roundTimes' => $d['roundTimes'], 'maps' => $d['maps'], 'finalMaps' => $d['finalMaps'],
                  'minutesPerMap' => $d['minutes'], 'graceMinutes' => $d['grace']) + MATCH_DEFAULTS;
    // Who can book the servers outside their hours (Admin > Plugins > Matches) is not held to them: a tournament they set up
    // outside them says so (anyHours), and the daemon does not hold its matches to the hours either
    $anyHours = matchUser()['anyHours'];
    $errors   = array_merge($errors, tournamentCheckPlan($d['game'], $plan, $d['teams'], $d['planned'], $servers, $tid, $anyHours));
    $d['anyHours'] = $anyHours && !$errors && tournamentCheckHours($plan, $d['teams'], $d['planned'], $d['servers'], $servers) ? 1 : 0;
    return array($d, $errors);
}

$do   = $_POST['match_do'];
$user = matchUser();
$tid  = (int) ($_POST['t'] ?? 0);
$mid  = (int) ($_POST['m'] ?? 0);
$back = $tid ? array('t' => $tid) : array();

if (!matchInstalled() || !matchEnabled()) {
    // Paused: the pages are open, read only (Admin > Plugins > Matches)
    if (matchInstalled() && matchPaused()) {
        matchFlash('error', mt('err.paused'));
        matchBack($back);
    }
    matchBack();
}
if (!matchTokenOk()) {
    matchFlash('error', mt('err.token'));
    matchBack($back);
}

/* ---------------------------------------------------------------------------------------------------------------
 * A new tournament: the form, then its review, then the tournament
 * ------------------------------------------------------------------------------------------------------------- */
if ($do === 'create' || $do === 'create_confirm') {
    $why = '';
    if (!matchCanCreate($user, $why)) {
        matchFlash('error', $why);
        matchBack();
    }

    if ($do === 'create') {
        list($draft, $errors) = matchDraftRead($_POST);
        $_SESSION['match_draft'] = $draft;
        if ($errors) {
            foreach ($errors as $error) {
                matchFlash('error', $error);
            }
            matchBack(array('view' => 'new'));
        }
        matchBack(array('view' => 'new', 'step' => 'review'));
    }

    // Read again: the lists of the admins may have changed since the review
    list($d, $errors) = matchDraftRead(is_array($_SESSION['match_draft'] ?? null)
        ? array('map' => $_SESSION['match_draft']['mapList'] ?? array(), 'planned_ts' => $_SESSION['match_draft']['planned'] ?? 0,
                'ranked' => $_SESSION['match_draft']['ranked'] ?? 0) + $_SESSION['match_draft']
        : array());
    if ($errors) {
        foreach ($errors as $error) {
            matchFlash('error', $error);
        }
        matchBack(array('view' => 'new'));
    }

    $settings = array(
        'classRule'      => $d['classRule'],
        'format'         => $d['format'],
        'maps'           => $d['maps'],
        'minutesPerMap'  => $d['minutes'],
        'winRule'        => $d['winRule'],
        'ranked'         => $d['ranked'],
        'joinRule'       => $d['joinRule'],
        'checkinMinutes' => MATCH_DEFAULTS['checkinMinutes'],
        'graceMinutes'   => $d['grace'],
        'earlyMinutes'   => $d['early'],
        'walkIn'         => $d['walkIn'],
        'finalMaps'      => $d['finalMaps'],
        'substitutes'    => $d['substitutes'],
        'seeding'        => $d['seeding'],
        'roundTimes'     => $d['roundTimes'],
        'anyHours'       => $d['anyHours'],
        'servers'        => $d['servers'],
        'mapList'        => $d['mapList'],
    );
    $name = $user['adminName'];
    if ($user['signed']) {
        list(, $name) = matchPlayerName($user['steamId'], $d['game']);
    }
    $now = time();

    $db->query('START TRANSACTION');
    $db->query("
        INSERT INTO hlstats_Tournaments
            (game, title, description, organiser, organiserName, state, teams, settings, prizeText, link, plannedStart, createdAt, updatedAt)
        VALUES
            ('" . $db->escape($d['game']) . "', '" . $db->escape($d['title']) . "', '" . $db->escape($d['description']) . "',
             '" . $db->escape($user['steamId']) . "', '" . $db->escape(mb_substr($name, 0, 64)) . "', 'registration', " . $d['teams'] . ",
             '" . $db->escape(json_encode($settings)) . "', '" . $db->escape($d['prize']) . "', '" . $db->escape($d['link']) . "',
             " . $d['planned'] . ", $now, $now)
    ");
    $tid = (int) $db->insert_id();
    for ($team = 1; $team <= $d['teams']; $team++) {
        $db->query("INSERT INTO hlstats_Tournament_Teams (tournamentId, team, name) VALUES ($tid, $team, '" . $db->escape(mt('team.default', array('{n}' => $team))) . "')");
    }
    $db->query('COMMIT');

    unset($_SESSION['match_draft']);
    matchFlash('ok', mt('ok.created'));

    // Posted on the forum and on Discord, as Admin > Plugins > Matches says
    $mode = announceMode();
    if (announceInstalled() && $d['note'] !== '') {
        $db->query("UPDATE hlstats_Tournaments SET announceNote = '" . $db->escape($d['note']) . "' WHERE tournamentId = $tid");
    }
    if ($mode === 1 || ($mode === 2 && $d['announce'])) {
        $errors = tournamentAnnounce($tid);
        if (!$errors) {
            matchFlash('ok', mt('ann.ok', array('{places}' => announcePlaces())));
        } elseif ($user['matchAdmin']) {
            matchFlash('error', mt('ann.err', array('{error}' => implode(' · ', $errors))));
        }
    }
    matchBack(array('t' => $tid));
}

/* ---------------------------------------------------------------------------------------------------------------
 * A match without a tournament (set up before tournaments were): nobody manages it, an admin cancels it. One that
 * is being played is let go of by the daemon within 15 seconds, and its server is free.
 * ------------------------------------------------------------------------------------------------------------- */
if ($do === 'match_cancel') {
    if (!$user['matchAdmin']) {
        matchFlash('error', mt('err.rights'));
        matchBack(array('m' => $mid));
    }
    $db->query("
        UPDATE hlstats_Matches SET state = 'cancelled', stateReason = 'organiser', updatedAt = " . time() . "
        WHERE matchId = $mid AND (tournamentId IS NULL OR tournamentId = 0)
          AND state IN ('pending', 'scheduled', 'checkin', 'warmup', 'live', 'paused')
    ");
    $done = mysqli_affected_rows($db->link) > 0;
    matchFlash($done ? 'ok' : 'error', mt($done ? 'ok.mcancelled' : 'err.over'));
    matchBack();
}

/* ---------------------------------------------------------------------------------------------------------------
 * Everything else is about a tournament, or about a match of its bracket
 * ------------------------------------------------------------------------------------------------------------- */
$match = null;
if ($mid) {
    $db->query("SELECT * FROM hlstats_Matches WHERE matchId = $mid AND tournamentId IS NOT NULL AND round > 0");
    $match = $db->fetch_array();
    $tid   = $match ? (int) $match['tournamentId'] : 0;
}
$t = $tid ? tournamentLoad($tid) : null;
if (!$t) {
    matchFlash('error', mt('err.gone'));
    matchBack();
}
$back    = array('t' => $tid);
$manager = tournamentCanManage($t, $user);
$teams   = tournamentTeams($t);
$cfg     = $t['cfg'];
$now     = time();
$slot    = (int) ($_POST['team'] ?? 0);
$steam   = is_string($_POST['steam'] ?? null) ? $_POST['steam'] : '';
$size    = $cfg['format'] + $cfg['substitutes'];
$open    = $t['state'] === 'registration' || $t['state'] === 'running';

/**
 * Whether a team slot has room for one more player, its row locked until the end of the transaction.
 */
$hasRoom = function ($slot) use ($db, $tid, $size) {
    $db->query("SELECT team FROM hlstats_Tournament_Teams WHERE tournamentId = $tid AND team = $slot FOR UPDATE");
    if ($db->num_rows() < 1) {
        return false;
    }
    $db->query("SELECT COUNT(*) FROM hlstats_Tournament_Players WHERE tournamentId = $tid AND team = $slot");
    list($count) = $db->fetch_row();
    return (int) $count < $size;
};

switch ($do) {

    // Who manages the tournament changes it: everything but its game while its registration is open; once it
    // runs, what describes it only
    case 'update':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        // A tournament cancelled before it was played opens again with its new start time
        $reopen = $t['state'] === 'cancelled' && tournamentReschedulable($t);
        if (!$open && !$reopen) {
            matchFlash('error', mt('err.over'));
            break;
        }
        $back = array('t' => $tid, 'view' => 'edit');
        if ($t['state'] === 'running') {
            $title = matchClean($_POST['title'] ?? '', 100);
            $link  = matchClean($_POST['link'] ?? '', 255);
            $text  = mb_substr(trim(preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($_POST['description'] ?? null) ? $_POST['description'] : '')) ?? ''), 0, 2000);
            if (mb_strlen($title) < 3) {
                matchFlash('error', mt('err.title'));
                break;
            }
            if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $link))) {
                matchFlash('error', mt('err.link'));
                break;
            }
            // The dates of its rounds can still move; its rules cannot
            $settings = json_decode((string) $t['settings'], true);
            $settings = is_array($settings) ? $settings : array();
            $settings['roundTimes'] = matchRoundTimes($_POST['round_ts'] ?? null);
            // And the servers its next matches are given
            $allowed = matchServers($t['game']);
            $picked  = array();
            foreach (is_array($_POST['servers'] ?? null) ? $_POST['servers'] : array() as $serverId) {
                if (is_numeric($serverId) && isset($allowed[(int) $serverId])) {
                    $picked[] = (int) $serverId;
                }
            }
            if ($picked) {
                $settings['servers'] = array_values(array_unique($picked));
            }
            // The rounds given another date are played within the hours of their servers (Admin > Plugins > Matches)
            // (counted on the bracket as it was drawn)
            $rounds = max(1, count(tournamentMatches($tid)));
            $moved  = array();
            foreach ($settings['roundTimes'] as $left => $ts) {
                if ($ts > 0 && $ts !== (int) ($cfg['roundTimes'][$left] ?? 0) && $rounds - $left > 1) {
                    $moved[] = $rounds - $left;
                }
            }
            $check = tournamentSettings(json_encode($settings));
            $hours = $moved ? tournamentCheckHours($check, 1 << $rounds, (int) $t['startedAt'], array_keys(tournamentServers($t['game'], $check)), $allowed, $moved) : array();
            // Who can book outside the hours is not held to them (the daemon is told)
            if ($hours && $user['anyHours']) {
                $settings['anyHours'] = 1;
                $hours = array();
            }
            if ($hours) {
                foreach ($hours as $error) {
                    matchFlash('error', $error);
                }
                break;
            }
            $db->query("
                UPDATE hlstats_Tournaments
                SET title = '" . $db->escape($title) . "', description = '" . $db->escape($text) . "',
                    prizeText = '" . $db->escape(matchClean($_POST['prize'] ?? '', 255)) . "', link = '" . $db->escape($link) . "',
                    settings = '" . $db->escape(json_encode($settings)) . "', updatedAt = $now
                WHERE tournamentId = $tid
            ");
            // Its matches that are not played yet are named after it (the daemon announces them by their name)
            $old = mb_substr(matchText($t['title']), 0, 90) . ': ';
            $db->query("
                UPDATE hlstats_Matches
                SET title = CONCAT('" . $db->escape(mb_substr($title, 0, 90) . ': ') . "', SUBSTRING(title, " . (mb_strlen($old) + 1) . "))
                WHERE tournamentId = $tid AND state IN ('pending', 'scheduled', 'checkin') AND LEFT(title, " . mb_strlen($old) . ") = '" . $db->escape($old) . "'
            ");
            matchFlash('ok', mt('ok.saved'));
            $back = array('t' => $tid);
            break;
        }

        list($d, $errors) = matchDraftRead($_POST, $t['game'], $cfg['mapList'], $tid);
        // Fewer team slots, or smaller teams: only when nobody is left out
        $most = 0;
        foreach ($teams as $number => $team) {
            $most = max($most, count($team['players']));
            if ($number > $d['teams'] && $team['players']) {
                $errors[] = mt('err.edit.teams', array('{team}' => $team['name']));
            }
        }
        if ($most > $d['format'] + $d['substitutes']) {
            $errors[] = mt('err.edit.size', array('{n}' => $most));
        }
        if ($errors) {
            foreach (array_unique($errors) as $error) {
                matchFlash('error', $error);
            }
            $_SESSION['match_edit'][$tid] = $d;
            break;
        }

        $settings = array(
            'classRule' => $d['classRule'], 'format' => $d['format'], 'maps' => $d['maps'], 'minutesPerMap' => $d['minutes'], 'winRule' => $d['winRule'],
            'ranked' => $d['ranked'], 'joinRule' => $d['joinRule'], 'checkinMinutes' => $cfg['checkinMinutes'], 'graceMinutes' => $d['grace'], 'earlyMinutes' => $d['early'],
            'walkIn' => $d['walkIn'], 'finalMaps' => $d['finalMaps'], 'substitutes' => $d['substitutes'], 'seeding' => $d['seeding'], 'mapList' => $d['mapList'],
            'roundTimes' => $d['roundTimes'], 'servers' => $d['servers'], 'anyHours' => $d['anyHours'],
        );
        $db->query('START TRANSACTION');
        $db->query("
            UPDATE hlstats_Tournaments
            SET title = '" . $db->escape($d['title']) . "', description = '" . $db->escape($d['description']) . "', prizeText = '" . $db->escape($d['prize']) . "',
                link = '" . $db->escape($d['link']) . "', plannedStart = " . $d['planned'] . ", teams = " . $d['teams'] . ",
                settings = '" . $db->escape(json_encode($settings)) . "', state = 'registration', stateReason = '', startedAt = 0, updatedAt = $now
            WHERE tournamentId = $tid AND state IN ('registration', 'cancelled')
        ");
        $db->query("DELETE FROM hlstats_Tournament_Teams WHERE tournamentId = $tid AND team > " . $d['teams']);
        for ($number = 1; $number <= $d['teams']; $number++) {
            if (!isset($teams[$number])) {
                $db->query("INSERT IGNORE INTO hlstats_Tournament_Teams (tournamentId, team, name) VALUES ($tid, $number, '" . $db->escape(mt('team.default', array('{n}' => $number))) . "')");
            }
        }
        // Registration that is open from now on: the players who waited to be accepted are in
        if ($d['joinRule'] === 'open' && $cfg['joinRule'] === 'approval') {
            $db->query("UPDATE hlstats_Tournament_Players SET approved = 1 WHERE tournamentId = $tid");
        }
        $db->query('COMMIT');
        matchFlash('ok', mt($reopen ? 'ok.rescheduled' : 'ok.saved'));
        $back = array('t' => $tid);
        break;

    // A player registers into a team slot, or moves to another one
    case 'join':
        $why = '';
        if ($t['state'] !== 'registration') {
            matchFlash('error', mt('err.closed'));
        } elseif (!matchCanRegister($user, $t['game'], $why)) {
            matchFlash('error', $why);
        } elseif (!isset($teams[$slot])) {
            matchFlash('error', mt('err.team'));
        } else {
            $approved = false;
            $current  = tournamentTeamOf($teams, $user['steamId'], $approved);
            if ($current === $slot) {
                break;
            }
            $db->query('START TRANSACTION');
            if (!$hasRoom($slot)) {
                $db->query('ROLLBACK');
                matchFlash('error', mt('err.full'));
                break;
            }
            if ($current) {
                $db->query("UPDATE hlstats_Tournament_Players SET team = $slot WHERE tournamentId = $tid AND steamId = '" . $db->escape($user['steamId']) . "'");
            } else {
                list($playerId, $name) = matchPlayerName($user['steamId'], $t['game']);
                $approved = $cfg['joinRule'] !== 'approval' || $manager;
                $db->query("
                    INSERT INTO hlstats_Tournament_Players (tournamentId, steamId, playerId, name, team, approved, joinedAt)
                    VALUES ($tid, '" . $db->escape($user['steamId']) . "', " . ($playerId ?: 'NULL') . ", '" . $db->escape(mb_substr($name, 0, 64)) . "',
                            $slot, " . ($approved ? 1 : 0) . ", $now)
                ");
            }
            $db->query('COMMIT');
            matchFlash('ok', $approved ? mt('ok.joined', array('{team}' => $teams[$slot]['name'])) : mt('ok.joined.wait'));
        }
        break;

    case 'leave':
        if ($t['state'] !== 'registration') {
            matchFlash('error', mt('err.leave'));
        } elseif ($user['signed']) {
            $db->query("DELETE FROM hlstats_Tournament_Players WHERE tournamentId = $tid AND steamId = '" . $db->escape($user['steamId']) . "'");
            matchFlash('ok', mt('ok.left'));
        }
        break;

    // A player of a team, or who manages the tournament, names the team
    case 'team_name':
        $name   = matchClean($_POST['name'] ?? '', 40);
        $accepted = false;
        $member   = $user['signed'] && tournamentTeamOf($teams, $user['steamId'], $accepted) === $slot && $accepted;
        if (!$open || !isset($teams[$slot]) || $name === '') {
            matchFlash('error', mt('err.team'));
        } elseif (!$manager && !$member) {
            matchFlash('error', mt('err.rights'));
        } else {
            $sqlName = $db->escape($name);
            $db->query("UPDATE hlstats_Tournament_Teams SET name = '$sqlName' WHERE tournamentId = $tid AND team = $slot");
            $db->query("UPDATE hlstats_Matches SET team1Name = '$sqlName' WHERE tournamentId = $tid AND team1Slot = $slot AND state IN ('pending', 'scheduled', 'checkin')");
            $db->query("UPDATE hlstats_Matches SET team2Name = '$sqlName' WHERE tournamentId = $tid AND team2Slot = $slot AND state IN ('pending', 'scheduled', 'checkin')");
            matchFlash('ok', mt('ok.saved'));
        }
        break;

    // Who manages the tournament accepts, removes, moves and adds players
    case 'approve':
    case 'remove':
    case 'move':
    case 'add':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        if (!$open) {
            matchFlash('error', mt('err.over'));
            break;
        }
        $steamId = $do === 'add' ? matchSteamId($steam) : (preg_match('/^[01]:\d{1,10}$/', $steam) ? $steam : null);
        $added   = null;
        if ($do === 'add') {
            if ($steamId === null) {
                // Not a Steam ID: a name, looked up among the players of every game. One exact name, or one name
                // that holds it, is the player; several are listed with their Steam IDs for the organiser to pick
                $typed = matchClean($steam, 64);
                if (mb_strlen($typed) < 3) {
                    matchFlash('error', mt('err.find.short'));
                    break;
                }
                $found = matchPlayersByName($typed, $t['game'], 6);
                $exact = array_values(array_filter($found, fn($p) => $p[2]));
                if (count($exact) === 1) {
                    $found = $exact;
                }
                if (!$found) {
                    matchFlash('error', mt('err.find.none', array('{name}' => $typed)));
                    break;
                }
                if (count($found) > 1) {
                    $list = array_map(fn($p) => $p[1] . ' (' . matchSteam2($p[0]) . ')', array_slice($found, 0, 5));
                    matchFlash('error', mt('err.find.many', array('{name}' => $typed, '{list}' => implode(', ', $list) . (count($found) > 5 ? ', …' : ''))));
                    break;
                }
                $steamId = $found[0][0];
            }
            // A Steam ID is taken when it is a player: one HLstatsZ has seen, else an account Steam confirms
            $added = matchPlayerLookup($steamId, $t['game']);
            if ($added[1] === '') {
                $added[1] = matchSteamName($steamId);
                if ($added[1] === '') {
                    matchFlash('error', mt('err.find.unknown', array('{steam}' => matchSteam2($steamId))));
                    break;
                }
            }
        }
        if ($steamId === null) {
            matchFlash('error', mt('err.steamid'));
            break;
        }
        $sqlSteam = $db->escape($steamId);
        $current  = tournamentTeamOf($teams, $steamId);

        if ($do === 'add') {
            if ($current) {
                matchFlash('error', mt('err.already', array('{team}' => $teams[$current]['name'])));
                break;
            }
            if (!isset($teams[$slot])) {
                matchFlash('error', mt('err.team'));
                break;
            }
            list($playerId, $name) = $added;
            $db->query('START TRANSACTION');
            if (!$hasRoom($slot)) {
                $db->query('ROLLBACK');
                matchFlash('error', mt('err.full'));
                break;
            }
            $db->query("
                INSERT INTO hlstats_Tournament_Players (tournamentId, steamId, playerId, name, team, approved, joinedAt)
                VALUES ($tid, '$sqlSteam', " . ($playerId ?: 'NULL') . ", '" . $db->escape(mb_substr($name, 0, 64)) . "', $slot, 1, $now)
            ");
            $db->query('COMMIT');
            tournamentRosterSync($t, $slot);
            matchFlash('ok', mt('ok.added', array('{player}' => $name, '{team}' => $teams[$slot]['name'])));
            break;
        }

        if (!$current) {
            matchFlash('error', mt('err.player'));
            break;
        }
        if ($do === 'approve') {
            $db->query("UPDATE hlstats_Tournament_Players SET approved = 1 WHERE tournamentId = $tid AND steamId = '$sqlSteam'");
        } elseif ($do === 'remove') {
            $db->query("DELETE FROM hlstats_Tournament_Players WHERE tournamentId = $tid AND steamId = '$sqlSteam'");
        } else {
            if (!isset($teams[$slot]) || $slot === $current) {
                matchFlash('error', mt('err.team'));
                break;
            }
            $db->query('START TRANSACTION');
            if (!$hasRoom($slot)) {
                $db->query('ROLLBACK');
                matchFlash('error', mt('err.full'));
                break;
            }
            $db->query("UPDATE hlstats_Tournament_Players SET team = $slot WHERE tournamentId = $tid AND steamId = '$sqlSteam'");
            $db->query('COMMIT');
            tournamentRosterSync($t, $slot);
        }
        tournamentRosterSync($t, $current);
        matchFlash('ok', mt('ok.saved'));
        break;

    // Now, not at its start time: the daemon draws the bracket within 15 seconds
    case 'start':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        if ($t['state'] !== 'registration') {
            matchFlash('error', mt('err.started'));
            break;
        }
        $error = tournamentReady($t, $teams);
        if ($error === '') {
            $db->query("UPDATE hlstats_Tournaments SET plannedStart = $now, updatedAt = $now WHERE tournamentId = $tid AND state = 'registration'");
        }
        matchFlash($error === '' ? 'ok' : 'error', $error === '' ? mt('ok.starting') : $error);
        break;

    // Cancelled: its matches that have not started are, too; one that is being played goes to its end
    case 'cancel':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        $db->query("UPDATE hlstats_Tournaments SET state = 'cancelled', updatedAt = $now WHERE tournamentId = $tid AND state IN ('registration', 'running')");
        if (mysqli_affected_rows($db->link) > 0) {
            $db->query("
                UPDATE hlstats_Matches SET state = 'cancelled', stateReason = 'tournament', updatedAt = $now
                WHERE tournamentId = $tid AND state IN ('pending', 'scheduled', 'checkin')
            ");
            matchFlash('ok', mt('ok.cancelled'));
        } else {
            matchFlash('error', mt('err.over'));
        }
        break;

    // Who manages the tournament posts it on the forum and Discord: where it was not posted yet (it was not, or it
    // failed). A place where it was posted is not posted to again.
    case 'announce':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        if (!announceMode() || !in_array($t['state'], array('registration', 'running'), true)) {
            matchFlash('error', mt('err.over'));
            break;
        }
        if (announceInstalled() && isset($_POST['note'])) {
            $note = mb_substr(trim(preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($_POST['note']) ? $_POST['note'] : '')) ?? ''), 0, 500);
            $db->query("UPDATE hlstats_Tournaments SET announceNote = '" . $db->escape($note) . "' WHERE tournamentId = $tid");
        }
        $errors = tournamentAnnounce($tid);
        matchFlash($errors ? 'error' : 'ok', $errors ? mt('ann.err', array('{error}' => implode(' · ', $errors))) : mt('ann.ok', array('{places}' => announcePlaces())));
        break;

    // Who manages the tournament gives a match of the bracket another server or another time
    case 'reserve':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        $error = $match ? tournamentReserve($t, $match, (int) ($_POST['server'] ?? 0), (int) ($_POST['start_ts'] ?? 0), $user) : mt('err.reserve.state');
        matchFlash($error === '' ? 'ok' : 'error', $error === '' ? mt('ok.reserved') : $error);
        break;

    // Who manages the tournament gives a match of the bracket its server before it has one: from the bracket while
    // registration is open, from the match after. The daemon books the match on it, taken or not.
    case 'plan_server':
        $round    = (int) ($_POST['round'] ?? 0);
        $pos      = (int) ($_POST['pos'] ?? 0);
        $serverId = (int) ($_POST['server'] ?? 0);
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        if ($match) {
            $round = (int) $match['round'];
            $pos   = (int) $match['bracketPos'];
        }
        $servers = tournamentServers($t['game'], $cfg);
        $booked  = $match && $match['state'] !== 'pending';
        if (!$open || $round < 1 || $round > 4 || $pos < 1 || $pos > 8 || !isset($servers[$serverId]) || $booked) {
            matchFlash('error', mt($booked ? 'err.plan.booked' : 'err.reserve.server'));
            break;
        }
        $settings = json_decode((string) $t['settings'], true);
        $settings = is_array($settings) ? $settings : array();
        $settings['serverPlan'] = is_array($settings['serverPlan'] ?? null) ? $settings['serverPlan'] : array();
        $settings['serverPlan']["$round:$pos"] = $serverId;
        $db->query("UPDATE hlstats_Tournaments SET settings = '" . $db->escape(json_encode($settings)) . "', updatedAt = $now WHERE tournamentId = $tid");
        matchFlash('ok', mt('ok.plan', array('{server}' => matchText($servers[$serverId]['name']))));
        if ($match) {
            $back = array('m' => $mid);
        }
        break;

    // Who manages the tournament decides a match that is not played (a team did not come, a draw)
    case 'winner':
        $side = (int) ($_POST['side'] ?? 0);
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        if (!$match || $t['state'] !== 'running' || ($side !== 1 && $side !== 2) || !(int) $match['team1Slot'] || !(int) $match['team2Slot']) {
            matchFlash('error', mt('err.winner'));
            break;
        }
        // A match that was not played gives its server back; a draw keeps what was played
        $db->query("
            UPDATE hlstats_Matches
            SET state = 'finished', winner = $side, stateReason = 'organiser', serverId = 0, startTime = 0, reservedUntil = 0, updatedAt = $now
            WHERE matchId = $mid AND state IN ('pending', 'scheduled', 'checkin')
        ");
        $decided = mysqli_affected_rows($db->link) > 0;
        if ($decided) {
            $db->query("DELETE FROM hlstats_Match_Players WHERE matchId = $mid");
            $db->query("DELETE FROM hlstats_Match_Maps WHERE matchId = $mid");
        } else {
            $db->query("UPDATE hlstats_Matches SET winner = $side, stateReason = 'organiser', updatedAt = $now WHERE matchId = $mid AND state = 'finished' AND winner = 0");
            $decided = mysqli_affected_rows($db->link) > 0;
        }
        if ($decided) {
            tournamentSync($t);
            matchFlash('ok', mt('ok.saved'));
        } else {
            matchFlash('error', mt('err.winner'));
        }
        break;

    // Who manages the tournament stops a match that is in warm-up or being played: the daemon lets go of it within
    // 15 seconds (Match.plib looks at the matches that often), its server is free, and the match waits for
    // a new time
    case 'stop':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        if ($match) {
            $db->query("
                UPDATE hlstats_Matches SET state = 'cancelled', stateReason = 'stopped', updatedAt = $now
                WHERE matchId = $mid AND state IN ('warmup', 'live', 'paused')
            ");
        }
        if ($match && mysqli_affected_rows($db->link) > 0) {
            tournamentSync($t);
            matchFlash('ok', mt('ok.stopped'));
        } else {
            matchFlash('error', mt('err.stop'));
        }
        break;

    // A match that is over is played again, at the time its organiser gives it: only while the match after it has
    // no server yet
    case 'reset':
        if (!$manager) {
            matchFlash('error', mt('err.rights'));
            break;
        }
        $rounds = tournamentMatches($tid);
        $round  = $match ? (int) $match['round'] : 0;
        $pos    = $match ? (int) $match['bracketPos'] : 0;
        $next   = $rounds[$round + 1][(int) ceil($pos / 2)] ?? null;
        if (!$match || !in_array($match['state'], array('finished', 'forfeit'), true) || $match['stateReason'] === 'bye'
            || ($next ? $next['state'] !== 'pending' || $t['state'] !== 'running' : !in_array($t['state'], array('running', 'finished'), true))) {
            matchFlash('error', mt('err.reset'));
            break;
        }
        $db->query('START TRANSACTION');
        $db->query("
            UPDATE hlstats_Matches
            SET state = 'pending', stateReason = 'replay', serverId = 0, startTime = 0, reservedUntil = 0, currentMap = 0, score1 = 0, score2 = 0,
                mapsWon1 = 0, mapsWon2 = 0, winner = 0, reservedBy = '', updatedAt = $now
            WHERE matchId = $mid
        ");
        $db->query("DELETE FROM hlstats_Match_Players WHERE matchId = $mid");
        $db->query("DELETE FROM hlstats_Match_Maps WHERE matchId = $mid");
        if ($next) {
            $side = $pos % 2 ? 1 : 2;
            $db->query("UPDATE hlstats_Matches SET team{$side}Slot = 0, team{$side}Name = '', updatedAt = $now WHERE matchId = " . (int) $next['matchId'] . " AND state = 'pending'");
        } else {
            $db->query("UPDATE hlstats_Tournaments SET state = 'running', winnerTeam = 0, finishedAt = 0, updatedAt = $now WHERE tournamentId = $tid AND state = 'finished'");
        }
        $db->query('COMMIT');
        matchFlash('ok', mt('ok.reset'));
        break;
}

matchBack($back);
