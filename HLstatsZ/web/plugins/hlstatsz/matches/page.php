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
require_once __DIR__ . '/pages/parts.php';

$user = matchUser();
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : '';
$tid  = (int) ($_GET['t'] ?? 0);
$mid  = (int) ($_GET['m'] ?? 0);

// Paused (Admin > Plugins > Matches): the pages are open to look at what was played, and nothing can be changed
$matchMode = matchMode();
if ($matchMode === 'off') {
    printSectionTitle(mt('title'));
    echo '<p class="match-empty">' . mt('off') . '</p>';
    return;
}
$paused = $matchMode === 'paused';
// The openings of the servers, for the daemon (when it is a few hours old)
if (!is_ajax()) {
    matchHoursPublish();
}
if ($paused && in_array($view, array('new', 'edit'), true)) {
    $view = '';
}

if (is_ajax()) {
    if ($mid) {
        include __DIR__ . '/pages/match.php';
    } elseif ($tid && ($_GET['part'] ?? '') === 'bracket') {
        $t = tournamentLoad($tid);
        if ($t) {
            tournamentSync($t) && $t = tournamentLoad($tid);
            echo matchBracketHtml($t, tournamentMatches($tid), tournamentTeams($t), $user);
        }
    } elseif ($tid && ($_GET['part'] ?? '') === 'players') {
        // Add a player: the players, of any game, whose name holds what is typed (q), as JSON, for who manages the
        // tournament only. team: the team a player is in already ('' for none)
        $t     = tournamentLoad($tid);
        $q     = matchClean($_GET['q'] ?? '', 64);
        $found = array();
        if ($t && !$paused && tournamentCanManage($t, $user) && mb_strlen($q) >= 2) {
            $teams = tournamentTeams($t);
            foreach (matchPlayersByName($q, $t['game'], 8) as $p) {
                $slot    = tournamentTeamOf($teams, $p[0]);
                $found[] = array('steam' => matchSteam2($p[0]), 'name' => $p[1], 'team' => $slot ? $teams[$slot]['name'] : '');
            }
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($found, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } elseif ($tid && ($_GET['part'] ?? '') === 'ranking') {
        $t = tournamentLoad($tid);
        if ($t && $t['state'] !== 'registration') {
            echo matchRankingHtml($t, tournamentMatches($tid), tournamentTeams($t), (string) ($_GET['rank'] ?? ''), (string) ($_GET['sort'] ?? ''), (string) ($_GET['order'] ?? ''));
        }
    }
    return;
}

echo '<div class="match' . ($paused ? ' is-paused' : '') . '">';
echo matchFlashHtml();
if ($paused) {
    echo '<div class="match-note is-paused" role="status">' . mt('paused') . '</div>';
}

if ($mid) {
    include __DIR__ . '/pages/match.php';
} elseif ($tid && $view === 'edit') {
    include __DIR__ . '/pages/new.php';
} elseif ($tid) {
    include __DIR__ . '/pages/tournament.php';
} elseif ($view === 'new') {
    include __DIR__ . '/pages/new.php';
} elseif ($view === 'past') {
    include __DIR__ . '/pages/past.php';
} else {
    include __DIR__ . '/pages/home.php';
}

echo '</div>';
