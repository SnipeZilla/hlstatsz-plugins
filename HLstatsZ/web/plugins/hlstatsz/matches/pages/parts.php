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

function matchReason($reason)
{
    $reason = trim((string) $reason);
    if (in_array($reason, TOURNAMENT_REASONS, true)) {
        return mt("reason.$reason");
    }
    return matchText($reason);
}

/**
 * The name of a player: a link to the player's page when HLstatsZ knows the player, and to the Steam profile.
 */
function matchPlayerHtml($playerId, $name, $steamId)
{
    global $g_options;
    $html = $playerId
        ? '<a href="' . matchH($g_options['scripturl'] . '?mode=playerinfo&player=' . (int) $playerId) . '">' . matchH($name) . '</a>'
        : matchH($name);
    $id64 = matchSteam64($steamId);
    if ($id64 !== '') {
        $html .= ' <a class="match-steamlink" href="https://steamcommunity.com/profiles/' . $id64 . '" target="_blank" rel="noopener" data-tooltip="'
               . matchH(matchSteam2($steamId)) . '">Steam</a>';
    }
    return $html;
}

/**
 * A server: its name, and its address as a link that opens the game on it.
 */
function matchServerHtml(array $row)
{
    if (($row['serverName'] ?? null) === null) {
        return '<span class="match-muted">' . mt('server.deleted') . '</span>';
    }
    $address = matchServerAddress($row);
    return matchServerFlag($row['serverId'] ?? 0) . matchH(matchText($row['serverName'])) . ' <a class="match-connect" href="steam://connect/' . matchH($address) . '" data-tooltip="' . matchH(mt('server.connect')) . '">' . matchH(matchServerAddressText($row)) . '</a>';
}

/**
 * A form that is one button: an action of actions.php on a tournament, a team, a player or a match.
 * $confirm: a question asked before it is sent.
 */
function matchButton($do, $label, array $fields = array(), $class = 'hlstats-btn is-small', $confirm = '')
{
    $html = '<form method="post" action="' . matchH(matchUrl()) . '" class="match-inline"' . ($confirm !== '' ? ' data-confirm="' . matchH($confirm) . '"' : '') . '>'
          . '<input type="hidden" name="match_do" value="' . matchH($do) . '">'
          . '<input type="hidden" name="match_token" value="' . matchToken() . '">';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . matchH($name) . '" value="' . matchH($value) . '">';
    }
    return $html . '<button type="submit" class="' . $class . '">' . $label . '</button></form>';
}

/**
 * The rules of a tournament in a line: 1v1 · Sniper only · Best of 3 · 20 min.
 */
function matchRulesLine(array $t)
{
    $cfg     = $t['cfg'];
    $classes = matchClasses($t['game']);
    $maps    = (int) ($t['teams'] ?? 0) === 2 ? $cfg['finalMaps'] : $cfg['maps'];    // (two teams: one match, the final)
    $parts   = array(
        MATCH_FORMATS[$cfg['format']],
        $classes[$cfg['classRule']] ?? mt('class.only', array('{class}' => ucfirst($cfg['classRule']))),
        $maps > 1 ? ($cfg['winRule'] === 'points' ? mt('line.maps', array('{n}' => $maps)) : mt('line.bestof', array('{n}' => $maps))) : mt('line.onemap'),
        mt('line.minutes', array('{n}' => $cfg['minutesPerMap'])),
    );
    return implode(' &middot; ', array_map('matchH', $parts));
}

/**
 * The card of a tournament in a list. $row: its row with gameName, teamsFilled and players (how many teams have a
 * player, how many players), and mine (the visitor is registered in it).
 */
function matchTournamentCard(array $row)
{
    $row['cfg'] = tournamentSettings($row['settings']);
    $id   = (int) $row['tournamentId'];
    $html = '<a class="match-tcard is-' . matchH($row['state']) . '" href="' . matchH(matchUrl(array('t' => $id))) . '">'
          . '<div class="match-tcard-top">' . tournamentBadge($row['state'])
          . '<span class="match-tcard-game">' . matchGameHtml($row['game']) . '</span>'
          . (!empty($row['mine']) ? '<span class="match-tag is-ok">' . mt('card.mine') . '</span>' : '') . '</div>'
          . '<div class="match-tcard-title">' . matchH(matchText($row['title'])) . '</div>'
          . '<div class="match-tcard-rules">' . matchRulesLine($row) . '</div>'
          . '<div class="match-tcard-foot">';

    if ($row['state'] === 'finished' && trim((string) ($row['winnerName'] ?? '')) !== '') {
        $html .= '<span class="match-tcard-winner">&#127942; ' . matchH(matchText($row['winnerName'])) . '</span>';
    } else {
        $html .= '<span>' . mt('card.teams', array('{n}' => (int) $row['teamsFilled'], '{max}' => (int) $row['teams'])) . '</span>';
    }
    if ($row['state'] === 'registration' && (int) $row['plannedStart'] > 0) {
        $html .= '<span>' . matchTime($row['plannedStart']) . '</span>';
    } elseif ($row['state'] === 'finished' && (int) $row['finishedAt'] > 0) {
        $html .= '<span>' . matchTime($row['finishedAt']) . '</span>';
    }
    if (trim((string) $row['prizeText']) !== '') {
        $html .= '<span class="match-tcard-prize">' . matchH(matchText($row['prizeText'])) . '</span>';
    }
    return $html . '</div></a>';
}

/**
 * Tournaments for a list of cards: their rows as matchTournamentCard() takes them.
 */
function matchTournamentRows($where, $order, $limit, $offset = 0)
{
    global $db;
    $user = matchUser();
    $mine = $user['signed']
        ? "(SELECT COUNT(*) FROM hlstats_Tournament_Players AS me WHERE me.tournamentId = t.tournamentId AND me.steamId = '" . $db->escape($user['steamId']) . "')"
        : '0';
    $db->query("
        SELECT t.*, g.name AS gameName, w.name AS winnerName, $mine AS mine,
               (SELECT COUNT(DISTINCT tp.team) FROM hlstats_Tournament_Players AS tp WHERE tp.tournamentId = t.tournamentId AND tp.approved = 1) AS teamsFilled
        FROM hlstats_Tournaments AS t
        LEFT JOIN hlstats_Games AS g ON g.code = t.game
        LEFT JOIN hlstats_Tournament_Teams AS w ON w.tournamentId = t.tournamentId AND w.team = t.winnerTeam
        WHERE $where
        ORDER BY $order
        LIMIT " . (int) $offset . ", " . (int) $limit);
    return $db->fetch_row_set() ?: array();
}

/**
 * A line of a list of matches (coming, live or played): when, who, the score, where.
 */
function matchRowHtml(array $m)
{
    $maps  = matchSettings($m['settings'])['maps'];
    $score = matchScore($m, $maps);
    $names = array(1 => matchText($m['team1Name']), 2 => matchText($m['team2Name']));
    $win   = (int) $m['winner'];
    $over  = !(MATCH_STATES[$m['state']][1] ?? false);
    $when  = $over ? (int) $m['updatedAt'] : (int) $m['startTime'];

    return '<a class="match-row" href="' . matchH(matchUrl(array('m' => (int) $m['matchId']))) . '" data-match="' . (int) $m['matchId'] . '">'
         . '<span class="match-row-when">' . ($m['state'] === 'live' || $m['state'] === 'warmup' || $m['state'] === 'paused' ? matchBadge($m['state']) : matchTime($when, !$over)) . '</span>'
         . '<span class="match-row-teams">'
         . '<b class="' . ($win === 1 ? 'is-winner' : '') . '">' . matchH($names[1] !== '' ? $names[1] : mt('team.tbd')) . '</b>'
         . '<span class="match-row-score">' . ($score[0] !== '' ? $score[0] . ' &ndash; ' . $score[1] : ($over ? mt('row.unplayed') : 'vs')) . '</span>'
         . '<b class="' . ($win === 2 ? 'is-winner' : '') . '">' . matchH($names[2] !== '' ? $names[2] : mt('team.tbd')) . '</b>'
         . '</span>'
         . '<span class="match-row-title">' . matchGameHtml($m['game'], matchText($m['title'])) . '</span>'
         . '<span class="match-row-server">' . (($m['serverName'] ?? null) !== null ? matchServerFlag($m['serverId']) . matchH(matchText($m['serverName'])) : '') . '</span>'
         . '</a>';
}

/**
 * Matches for a list: their rows with the name of their server.
 */
function matchRows($where, $order, $limit, $offset = 0)
{
    global $db;
    $db->query("
        SELECT m.*, s.name AS serverName, s.address, s.port, s.publicaddress, " . MATCH_LIVE_SCORE . "
        FROM hlstats_Matches AS m
        LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
        WHERE $where
        ORDER BY $order
        LIMIT " . (int) $offset . ", " . (int) $limit);
    return $db->fetch_row_set() ?: array();
}

/**
 * The bracket of a tournament: a column a round, a box a match. A box opens its match (its players and their
 * numbers); it says when the match is played and on which server.
 */
function matchBracketHtml(array $t, array $rounds, array $teams, array $user)
{
    $last = count($rounds);
    $mine = $user['signed'] ? tournamentTeamOf($teams, $user['steamId']) : 0;
    $html = '<div class="match-bracket-scroll hlstats-scrollbar"><div class="match-bracket">';

    // The server of each match: the one it has, or the one it is planned on. Before the start, who manages the
    // tournament changes it right in the bracket; after, in the match.
    $servers = tournamentServers($t['game'], $t['cfg']);
    $plan    = tournamentServerPlan($t, $rounds);
    $manage  = $t['state'] === 'registration' && tournamentCanManage($t, $user) && count($servers) > 1;
    $serverLine = function ($serverId, $name, $planned) {
        return '<span class="match-box-server' . ($planned ? ' is-planned' : '') . '">' . matchServerFlag($serverId) . matchH(matchText($name)) . '</span>';
    };

    foreach ($rounds as $round => $matches) {
        // When the round is played: its date, or for the first one of a tournament to come, its start time
        $planned = tournamentRoundTime($t['cfg'], $round, $last);
        $shown   = $planned ?: ($round === 1 && $t['state'] === 'registration' ? (int) $t['plannedStart'] : 0);
        $html .= '<div class="match-round' . ($round === $last ? ' is-last-round' : '') . '"><div class="match-round-name">' . matchH(tournamentRoundName($round, $last))
               . ($shown ? '<small>' . matchTime($shown) . '</small>' : '') . '</div><div class="match-round-body">';
        foreach ($matches as $m) {
            $bye   = $m['stateReason'] === 'bye';
            $slots = array(1 => (int) $m['team1Slot'], 2 => (int) $m['team2Slot']);
            $score = $m['state'] === 'preview' ? array('', '') : matchScore($m, $m['maps']);
            $win   = (int) $m['winner'];
            $live  = in_array($m['state'], array('warmup', 'live', 'paused'), true);
            $draft = $m['state'] === 'preview';   // registration is open: the bracket as it will be drawn

            // The line under the two teams
            if ($draft && !$bye) {
                $foot = $round === 1 && !$slots[1] && !$slots[2]
                    ? mt('box.drawn')
                    : ($m['maps'] > 1 ? mt($t['cfg']['winRule'] === 'points' ? 'line.maps' : 'line.bestof', array('{n}' => $m['maps'])) : mt('line.onemap'));
            } elseif ($bye) {
                $foot = mt('reason.bye');
            } elseif ($m['state'] === 'pending') {
                // Its two teams are known: the daemon gives it a server, unless its last try failed
                $foot = $slots[1] && $slots[2]
                    ? (trim((string) $m['stateReason']) === '' ? mt('box.booking') : '<span class="match-box-cta">' . mt('box.organiser') . '</span>')
                    : ($planned ? mt('box.planned') . ' ' . matchTime($planned) : mt('box.waiting'));
            } elseif ($m['state'] === 'scheduled' || $m['state'] === 'checkin') {
                $foot = matchTime($m['startTime']);
            } elseif ($live) {
                $foot = matchBadge($m['state']) . ' ' . mt('box.map', array('{n}' => max(1, (int) $m['currentMap']), '{max}' => $m['maps']));
            } elseif ($m['state'] === 'finished' && !$win) {
                $foot = mt('box.draw');
            } else {
                $foot = trim((string) $m['stateReason']) !== '' ? matchH(matchReason($m['stateReason'])) : mt('state.' . $m['state']);
            }

            $box = '';
            foreach ($slots as $side => $slot) {
                $team = $teams[$slot] ?? null;
                $free = $draft && $team && !$team['players'];   // a team slot nobody has taken yet
                $seed = $team ? ($draft ? $slot : $team['seed']) : 0;
                $box .= '<div class="match-box-team' . ($win === $side && !$draft ? ' is-winner' : ($win && !$draft ? ' is-loser' : '')) . (!$team ? ' is-empty' : '')
                      . ($free ? ' is-free' : '') . ($slot && $slot === $mine ? ' is-mine' : '') . '">'
                      . '<span class="match-box-seed">' . ($seed ?: '') . '</span>'
                      . '<span class="match-box-name">' . ($team ? matchH($team['name']) : ($bye ? '&mdash;' : ($draft && $round === 1 ? '?' : mt('team.tbd')))) . '</span>'
                      . '<span class="match-box-score">' . ($free ? '<small>' . mt('box.free') . '</small>' : ($score[$side - 1] !== '' ? $score[$side - 1] : '')) . '</span>'
                      . '</div>';
            }
            // Where it is played: its server once it has one, else the one it is planned on
            $pos      = (int) $m['bracketPos'];
            $onServer = (int) ($plan[$round][$pos] ?? 0);
            $selector = '';
            if (!$draft && (int) ($m['serverId'] ?? 0) && ($m['serverName'] ?? null) !== null
                && in_array($m['state'], array('scheduled', 'checkin', 'warmup', 'live', 'paused'), true)) {
                $foot .= $serverLine($m['serverId'], $m['serverName'], false);
            } elseif (!$bye && $onServer && isset($servers[$onServer]) && ($draft || $m['state'] === 'pending')) {
                if ($manage && $draft) {
                    $selector = '<form method="post" action="' . matchH(matchUrl()) . '" class="match-box-plan">'
                              . '<input type="hidden" name="match_do" value="plan_server"><input type="hidden" name="match_token" value="' . matchToken() . '">'
                              . '<input type="hidden" name="t" value="' . (int) $t['tournamentId'] . '"><input type="hidden" name="round" value="' . (int) $round . '">'
                              . '<input type="hidden" name="pos" value="' . $pos . '">'
                              . matchServerFlag($onServer) . '<select name="server" data-autosubmit aria-label="' . matchH(mt('box.server')) . '">';
                    foreach ($servers as $id => $server) {
                        $selector .= '<option value="' . (int) $id . '"' . ((int) $id === $onServer ? ' selected' : '') . '>' . matchH(matchText($server['name'])) . '</option>';
                    }
                    $selector .= '</select><noscript><button type="submit" class="hlstats-btn is-small">' . mt('save') . '</button></noscript></form>';
                } else {
                    $foot .= $serverLine($onServer, $servers[$onServer]['name'], true);
                }
            }
            $box .= '<div class="match-box-foot">' . $foot . '</div>' . $selector;

            $class = 'match-box' . ($live ? ' is-live' : '') . ($bye ? ' is-bye' : '') . ($draft ? ' is-preview' : '');
            $html .= '<div class="match-node">'
                   . ($bye || $draft
                        ? '<div class="' . $class . '">' . $box . '</div>'
                        : '<a class="' . $class . '" href="' . matchH(matchUrl(array('m' => (int) $m['matchId']))) . '" data-match="' . (int) $m['matchId'] . '">' . $box . '</a>')
                   . '</div>';
        }
        $html .= '</div></div>';
    }

    // The winner, after the final
    $winner = $teams[(int) $t['winnerTeam']] ?? null;
    if ($winner) {
        $html .= '<div class="match-round is-champion"><div class="match-round-name">' . mt('bracket.winner') . '</div><div class="match-round-body">'
               . '<div class="match-node"><div class="match-champion">&#127942;<b>' . matchH($winner['name']) . '</b></div></div></div></div>';
    }
    return $html . '</div></div>';
}

/**
 * The ranking of a tournament, under its bracket: its teams (how far they went) or its players (their points), in
 * a table like Player Rankings. $view: 'teams' or 'players'; $sort and $order: the column it is sorted by.
 */
function matchRankingHtml(array $t, array $rounds, array $teams, $view, $sort, $order)
{
    global $g_options;
    $tid     = (int) $t['tournamentId'];
    $players = tournamentPlayerStats($t);
    $view    = $view === 'players' ? 'players' : 'teams';
    $columns = $view === 'players'
        ? array('rank' => 'asc', 'name' => 'asc', 'team' => 'asc', 'matches' => 'desc', 'points' => 'desc', 'kills' => 'desc', 'deaths' => 'asc',
                'kpd' => 'desc', 'headshots' => 'desc', 'hpk' => 'desc')
        : array('rank' => 'asc', 'name' => 'asc', 'players' => 'desc', 'played' => 'desc', 'won' => 'desc', 'lost' => 'asc', 'maps' => 'desc',
                'points' => 'desc', 'kills' => 'desc', 'deaths' => 'asc', 'kpd' => 'desc');
    $sort    = isset($columns[$sort]) ? $sort : 'rank';
    $order   = $order === 'asc' || $order === 'desc' ? $order : $columns[$sort];

    if ($view === 'players') {
        $rows = $players;
        foreach ($rows as &$row) {
            $row['team'] = $teams[$row['slot']]['name'] ?? '';
        }
        unset($row);
    } else {
        $rows = tournamentTeamStats($t, $rounds, $teams, $players);
    }
    foreach ($rows as &$row) {
        $row['kpd'] = $row['deaths'] > 0 ? round($row['kills'] / $row['deaths'], 2) : (float) $row['kills'];
        $row['hpk'] = isset($row['headshots']) && $row['kills'] > 0 ? round($row['headshots'] / $row['kills'], 2) : 0;
    }
    unset($row);
    // The rank breaks the ties of any other column; sorted by rank, the rows are in the order they were ranked in
    if ($sort !== 'rank') {
        $sign = $order === 'asc' ? 1 : -1;
        uasort($rows, function ($a, $b) use ($sort, $sign) {
            $cmp = is_string($a[$sort]) ? strnatcasecmp($a[$sort], $b[$sort]) : $a[$sort] <=> $b[$sort];
            return $cmp ? $sign * $cmp : $a['rank'] <=> $b['rank'];
        });
    } elseif ($order === 'desc') {
        $rows = array_reverse($rows, true);
    }

    $link = function ($params) use ($tid, $view) {
        $url = matchUrl(array('t' => $tid, 'rank' => $view) + $params) . '#match-ranking';
        return matchH($url);
    };
    $head = function ($col, $label, $class = '') use ($sort, $order, $columns, $link) {
        $next = $col === $sort ? ($order === 'asc' ? 'desc' : 'asc') : $columns[$col];
        $state = $col === $sort ? ' active ' . $order : ' ' . $columns[$col];
        return '<th class="' . trim($class . $state) . '"><a href="' . $link(array('sort' => $col, 'order' => $next)) . '" data-match-rank>' . $label . '</a></th>';
    };

    $html = '<div class="match-rank-tabs" role="tablist">';
    foreach (array('teams' => mt('rank.teams'), 'players' => mt('rank.players')) as $tab => $label) {
        $html .= '<a class="hlstats-btn is-small' . ($tab === $view ? ' is-active' : '') . '" role="tab" aria-selected="' . ($tab === $view ? 'true' : 'false') . '" href="'
               . matchH(matchUrl(array('t' => $tid, 'rank' => $tab)) . '#match-ranking') . '" data-match-rank>' . $label . '</a>';
    }
    $html .= '</div>';
    if (!$rows) {
        return $html . '<p class="match-empty">' . mt('rank.none') . '</p>';
    }

    $html .= '<div class="responsive-table"><table class="players-table match-rank-table"><tr>'
           . $head('rank', t('th.rank'), 'hlstats-ranking nowrap')
           . $head('name', $view === 'players' ? t('player') : t('th.team'), 'hlstats-main-column left');
    if ($view === 'players') {
        $html .= $head('team', t('th.team'), 'left hide-2') . $head('matches', mt('rank.th.matches'), 'hide-1') . $head('points', t('th.points'))
               . $head('kills', t('th.kills')) . $head('deaths', t('th.deaths'), 'hide') . $head('kpd', t('th.kd'), 'hide-1')
               . $head('headshots', t('th.headshots'), 'hide-2') . $head('hpk', t('th.hsk'), 'hide-2');
    } else {
        $html .= $head('players', mt('rank.th.players'), 'hide-2') . $head('played', mt('rank.th.played'), 'hide-1') . $head('won', mt('rank.th.won'))
               . $head('lost', mt('rank.th.lost')) . $head('maps', mt('rank.th.maps'), 'hide-1') . $head('points', t('th.points'))
               . $head('kills', t('th.kills'), 'hide') . $head('deaths', t('th.deaths'), 'hide-2') . $head('kpd', t('th.kd'), 'hide-2');
    }
    $html .= '</tr>';

    foreach ($rows as $key => $row) {
        $html .= '<tr' . (!empty($row['champion']) ? ' class="is-winner"' : '') . '><td class="nowrap right">' . (int) $row['rank'] . '</td>';
        if ($view === 'players') {
            $flag = !empty($g_options['countrydata']) && (string) $row['flag'] !== ''
                ? '<span class="hlstats-flag"><img src="' . matchH(getFlag($row['flag'])) . '" alt="' . matchH($row['flag']) . '" data-tooltip="' . matchH(matchText($row['country'])) . '"></span>'
                : '';
            $name = $row['playerId']
                ? '<a href="' . matchH($g_options['scripturl'] . '?mode=playerinfo&player=' . (int) $row['playerId']) . '"><span class="hlstats-name">' . matchH($row['name']) . '</span></a>'
                : '<span class="hlstats-name">' . matchH($row['name']) . '</span>';
            $html .= '<td class="left">' . $flag . $name . '</td>'
                   . '<td class="left hide-2">' . matchH($row['team']) . '</td>'
                   . '<td class="nowrap hide-1">' . $row['matches'] . '</td>'
                   . '<td class="nowrap"><b>' . $row['points'] . '</b></td>'
                   . '<td class="nowrap">' . $row['kills'] . '</td>'
                   . '<td class="nowrap hide">' . $row['deaths'] . '</td>'
                   . '<td class="nowrap hide-1">' . number_format($row['kpd'], 2) . '</td>'
                   . '<td class="nowrap hide-2">' . $row['headshots'] . '</td>'
                   . '<td class="nowrap hide-2">' . number_format($row['hpk'], 2) . '</td>';
        } else {
            $html .= '<td class="left">' . (!empty($row['champion']) ? '&#127942; ' : '') . '<span class="hlstats-name">' . matchH($row['name']) . '</span>'
                   . (!$row['out'] && $t['state'] === 'running' ? ' <span class="match-tag is-ok">' . mt('rank.in') . '</span>' : '') . '</td>'
                   . '<td class="nowrap hide-2">' . $row['players'] . '</td>'
                   . '<td class="nowrap hide-1">' . $row['played'] . '</td>'
                   . '<td class="nowrap"><b>' . $row['won'] . '</b></td>'
                   . '<td class="nowrap">' . $row['lost'] . '</td>'
                   . '<td class="nowrap hide-1">' . $row['maps'] . '</td>'
                   . '<td class="nowrap">' . $row['points'] . '</td>'
                   . '<td class="nowrap hide">' . $row['kills'] . '</td>'
                   . '<td class="nowrap hide-2">' . $row['deaths'] . '</td>'
                   . '<td class="nowrap hide-2">' . number_format($row['kpd'], 2) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</table></div>';
}

/**
 * The messages left by a form (matchFlash()).
 */
function matchFlashHtml()
{
    $html = '';
    foreach (matchFlashes() as list($type, $text)) {
        // {time:1791400000} in a message: that time, in the visitor's own time zone
        $text  = preg_replace_callback('/\{time:(\d{1,12})\}/', fn($m) => matchTime($m[1]), matchH($text));
        $html .= '<div class="match-flash is-' . $type . '" role="status">' . $text . '</div>';
    }
    return $html;
}
