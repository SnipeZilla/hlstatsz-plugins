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

$h      = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$name   = fn($text) => htmlspecialchars(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES);
// (a setting that is a number: what each can be is said once, in Elo.plib; 0 before the daemon side ever ran)
$number = fn($key) => (int) pluginSetting($plugin, $key, 0);
// (the same in Elo.plib: where everyone starts, the least there is, and the ELO each level starts at)
$start     = 1000;
$floor     = 100;
$levels    = array(100, 501, 751, 901, 1051, 1201, 1351, 1531, 1751, 2001);
$placement = $number('placement');
$level     = function ($elo) use ($levels) {
    $is = 1;
    foreach ($levels as $i => $from) {
        $is = $elo >= $from ? $i + 1 : $is;
    }
    return $is;
};
$badge  = fn($elo) => '<span class="elo-level elo-l' . $level($elo) . '" data-tooltip="' . $h(t('elo.level', array('{level}' => $level($elo)))) . '">' . $level($elo) . '</span>';
$signed = fn($change) => '<span class="' . ($change > 0 ? 'elo-up' : ($change < 0 ? 'elo-down' : 'elo-same')) . '">' . ($change > 0 ? '+' : ($change < 0 ? '&minus;' : '')) . abs($change) . '</span>';
$when   = fn($time) => date('Y-m-d H:i', (int) $time);
// The medal of the first three of a season that ended (medal.php), its tooltip saying where and when
$medal  = require __DIR__ . '/medal.php';
$prize  = fn($rank, $n, $points = 0) => $medal($rank, t('elo.medal', array('{rank}' => $rank, '{n}' => $n)) . ($points ? ' · ' . t('elo.medal.points', array('{points}' => nf($points))) : ''));

// Without a game: the games, each with its ladder
if (empty($game)) {
    echo '<div class="elo">';
    printSectionTitle(t('elo.title'));
    echo '<p>' . t('elo.no.game') . '</p><ul class="elo-games">';
    $db->query("SELECT code, name FROM hlstats_Games WHERE hidden = '0' ORDER BY name");
    while ($row = $db->fetch_array()) {
        echo '<li><a href="' . $h(pluginLink($plugin, array('game' => $row['code']))) . '">' . $h($row['name']) . '</a></li>';
    }
    echo '</ul></div>';
    return;
}
// Before its side on the daemon ever ran (Elo.plib says what the settings are): no match, and no rules to tell yet
if (!pluginSettingsDeclared($plugin)) {
    echo '<div class="elo"><p class="elo-empty">' . t('elo.none') . '</p></div>';
    return;
}
$g = $db->escape($game);

// The seasons there have been, and the one that is looked at
$seasons = array();
$db->query("SELECT season, startTime FROM hlstats_Elo_Seasons WHERE startTime <= UNIX_TIMESTAMP() ORDER BY season");
while ($row = $db->fetch_array()) {
    $seasons[(int) $row['season']] = (int) $row['startTime'];
}
$current = $seasons ? max(array_keys($seasons)) : 1;
$season  = isset($seasons[(int) ($_GET['season'] ?? 0)]) ? (int) $_GET['season'] : $current;
$link    = fn(array $params = array()) => $h(pluginLink($plugin, array('game' => $game) + ($season !== $current ? array('season' => $season) : array()) + $params));

$playerId = max(0, (int) ($_GET['player'] ?? 0));
$matchId  = max(0, (int) ($_GET['match'] ?? 0));
$view     = $matchId ? 'match' : ($playerId ? 'player' : (in_array($_GET['view'] ?? '', array('matches', 'rules'), true) ? $_GET['view'] : 'ladder'));
$pageNo   = max(1, (int) ($_GET['page'] ?? 1));

// The table of a view that has pages is in a box of its own ($box, its id). A link to another page loads that table
// alone into it (Pagination() and Fetch.run() of the site, which send ajax=<the id>): $alone, nothing else is printed.
$box   = array('ladder' => 'elo-ladder', 'matches' => 'elo-matches', 'player' => 'elo-played')[$view] ?? '';
$alone = $box !== '' && is_ajax() && ($_GET['ajax'] ?? '') === $box;

if (!$alone) {
    // The views of the page, and the seasons
    echo '<div class="elo"><div class="elo-bar"><nav class="elo-tabs">';
    foreach (array('ladder' => array(), 'matches' => array('view' => 'matches'), 'rules' => array('view' => 'rules')) as $tab => $params) {
        $here = $view === $tab || ($tab === 'ladder' && $view === 'player') || ($tab === 'matches' && $view === 'match');
        $info = ($tab === 'ladder' && $view === 'player') ? ' info' : '';
        echo '<a class="hlstats-view'.$info.'" href="' . $link($params) . '"' . ($here ? ' aria-current="page"' : '') . '>' . t("elo.tab.$tab") . '</a>';
    }
    echo '</nav>';
    if (count($seasons) > 1) {
        echo '<select class="elo-seasons" aria-label="' . $h(t('elo.th.season')) . '" onchange="location.href=this.value">';
        foreach (array_reverse(array_keys($seasons)) as $n) {
            $url = pluginLink($plugin, array('game' => $game) + ($n !== $current ? array('season' => $n) : array())
                 + ($playerId ? array('player' => $playerId) : ($view === 'matches' || $view === 'rules' ? array('view' => $view) : array())));
            echo '<option value="' . $h($url) . '"' . ($n === $season ? ' selected' : '') . '>' . $h(t($n === $current ? 'elo.season.now' : 'elo.season', array('{n}' => $n))) . '</option>';
        }
        echo '</select>';
    }
    echo '</div>';
}

// A player in a line of a table: his flag and his name, which lead to him on this page
$player = function ($row) use ($h, $name, $link, $g_options) {
    $flag = !empty($g_options['countrydata']) && ($row['flag'] ?? '') !== ''
          ? '<span class="hlstats-flag"><img src="' . $h(getFlag($row['flag'])) . '" data-tooltip="' . $h($row['country'] ?? '') . '" alt="' . $h($row['flag']) . '"></span>' : '';
    return $flag . '<a href="' . $link(array('player' => (int) $row['playerId'])) . '"><span class="hlstats-name">' . $name($row['lastName']) . '</span></a>';
};
$form = function ($letters) use ($h) {
    $html = '';
    foreach (str_split(substr((string) $letters, -5)) as $letter) {
        $html .= in_array($letter, array('W', 'L', 'D'), true) ? '<i class="elo-' . strtolower($letter) . '">' . $h(t('elo.' . strtolower($letter))) . '</i>' : '';
    }
    return '<span class="elo-form">' . $html . '</span>';
};
$ranked = "e.game = '$g' AND e.season = $season AND e.matches >= $placement AND p.hideranking = 0";
$from   = "hlstats_Elo_Players AS e JOIN hlstats_Players AS p ON p.playerId = e.playerId";
// The rank of an ELO among the players of the ladder of a season: as many as have more, and one. A season that ended
// keeps its last ladder (the matches go to the season that runs): its ranks are its final ones, its first three have a
// medal
$rankIn = function ($n, $elo) use ($db, $from, $g, $placement) {
    $db->query("SELECT COUNT(*) FROM $from WHERE e.game = '$g' AND e.season = " . (int) $n . " AND e.matches >= $placement AND p.hideranking = 0 AND e.elo > " . (int) $elo);
    return (int) $db->fetch_row()[0] + 1;
};
$rankOf = fn($elo) => $rankIn($season, $elo);
$ended  = $season < $current;


/// The ladder

if ($view === 'ladder') {
    if (!$alone) {
        printSectionTitle(t('elo.title') . ' &middot; ' . $h(t('elo.season', array('{n}' => $season))));
    }
    $sorts = array(
        'rank'    => 'rank_position',
        'player'  => 'p.lastName',
        'elo'     => 'e.elo',
        'matches' => 'e.matches',
        'won'     => 'e.wins',
        'draw'    => 'e.draws',
        'lost'    => 'e.losses',
        'winrate' => 'e.wins / NULLIF(e.matches, 0)',
        'peak'    => 'e.peak',
    );
    $sort      = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : '';
    $sortorder = is_string($_GET['sortorder'] ?? null) && strtoupper($_GET['sortorder']) === 'ASC' ? 'ASC' : 'DESC';
    if (!isset($sorts[$sort])) {
        list($sort, $sortorder) = array('rank', 'ASC');
    }
    $db->query("SELECT COUNT(*) FROM $from WHERE $ranked");
    $total  = (int) $db->fetch_row()[0];
    $pageNo = min($pageNo, max(1, (int) ceil($total / 30)));
    $rows   = array();
    // the rank of each player whatever the sort
    $db->query("
        SELECT e.playerId, e.elo, e.matches, e.wins, e.draws, e.losses, e.peak, e.form, p.lastName, p.flag, p.country,
               RANK() OVER (ORDER BY e.elo DESC) AS rank_position
        FROM $from
        WHERE $ranked
        ORDER BY {$sorts[$sort]} $sortorder, e.elo DESC, e.wins DESC, e.matches ASC, e.playerId ASC
        LIMIT " . (($pageNo - 1) * 30) . ", 30
    ");
    while ($row = $db->fetch_array()) {
        $rows[] = $row;
    }
    // The players still in placement, under the table (not with the table alone)
    $waiting = array();
    if (!$alone) {
        $db->query("
            SELECT e.playerId, e.matches, e.form, p.lastName, p.flag, p.country
            FROM $from
            WHERE e.game = '$g' AND e.season = $season AND e.matches < $placement AND p.hideranking = 0
            ORDER BY e.matches DESC, p.lastName ASC
            LIMIT 200
        ");
        while ($row = $db->fetch_array()) {
            $waiting[] = $row;
        }
    }

    if (!$rows && !$waiting) {
        echo '<p class="elo-empty">' . t('elo.none') . '</p>';
    }
    if ($rows) {
        $th = fn($key, $label, $class = '') => '<th class="' . trim($class . isSorted($key, $sort, $sortorder)) . '">'
                                             . headerUrl($key, array('sort', 'sortorder'), $box) . $label . '</a></th>';
        echo ($alone ? '' : '<div id="' . $box . '" tabindex="-1">') . '<div class="responsive-table"><table class="elo-table"><tr>'
           . $th('rank', t('elo.th.rank')) . $th('player', t('elo.th.player'), 'left') . '<th>' . t('elo.th.level') . '</th>' . $th('elo', t('elo.th.elo'))
           . $th('matches', t('elo.th.matches')) . $th('won', t('elo.th.won'), 'hide') . $th('draw', t('elo.th.draw'), 'hide') . $th('lost', t('elo.th.lost'), 'hide')
           . $th('winrate', t('elo.th.winrate'), 'hide-1') . '<th class="hide-1">' . t('elo.th.form') . '</th>' . $th('peak', t('elo.th.peak'), 'hide-2') . '</tr>';
        foreach ($rows as $row) {
            echo '<tr><td class="nowrap right">' . (int) $row['rank_position'] . '</td><td class="left">' . $player($row) . '</td><td>' . $badge((int) $row['elo']) . '</td>'
               . '<td class="nowrap elo-elo">' . nf($row['elo']) . '</td><td class="nowrap">' . nf($row['matches']) . '</td>'
               . '<td class="nowrap hide">' . nf($row['wins']) . '</td><td class="nowrap hide">' . nf($row['draws']) . '</td><td class="nowrap hide">' . nf($row['losses']) . '</td>'
               . '<td class="nowrap hide-1">' . ($row['matches'] ? round(100 * $row['wins'] / $row['matches']) : 0) . '%</td>'
               . '<td class="nowrap hide-1">' . $form($row['form']) . '</td><td class="nowrap hide-2">' . nf($row['peak']) . '</td></tr>';
        }
        echo '</table></div>' . Pagination($total, $pageNo, 30, 'page', true, $box) . ($alone ? '' : '</div>');
    }
    if ($alone) {
        return;
    }
    if ($waiting) {
        echo '<h2 class="elo-sub">' . t('elo.placement') . '</h2><p class="elo-note">' . t('elo.placement.note', array('{of}' => $placement)) . '</p><div class="elo-waiting">';
        foreach ($waiting as $row) {
            echo '<span>' . $player($row) . ' <b>' . t('elo.placement.of', array('{n}' => (int) $row['matches'], '{of}' => $placement)) . '</b></span>';
        }
        echo '</div>';
    }
    echo '</div>';
    return;
}


/// The matches of the season

if ($view === 'matches') {
    if (!$alone) {
        printSectionTitle(t('elo.tab.matches') . ' &middot; ' . $h(t('elo.season', array('{n}' => $season))));
    }
    $db->query("SELECT COUNT(*) FROM hlstats_Elo_Matches WHERE game = '$g' AND season = $season");
    $total  = (int) $db->fetch_row()[0];
    $pageNo = min($pageNo, max(1, (int) ceil($total / 30)));
    // (m.*: mode and bots, see update.php)
    $db->query("
        SELECT m.*, s.name AS server
        FROM hlstats_Elo_Matches AS m
        LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
        WHERE m.game = '$g' AND m.season = $season
        ORDER BY m.id DESC
        LIMIT " . (($pageNo - 1) * 30) . ", 30
    ");
    if (!$total) {
        echo '<p class="elo-empty">' . t('elo.none.matches') . '</p>' . ($alone ? '' : '</div>');
        return;
    }
    echo ($alone ? '' : '<div id="' . $box . '" tabindex="-1">')
       . '<div class="responsive-table"><table class="elo-table"><tr><th class="left">' . t('elo.th.date') . '</th><th class="left hide-1">' . t('elo.th.server') . '</th><th class="left">' . t('elo.th.map') . '</th>'
       . '<th>' . t('elo.th.score') . '</th><th class="hide">' . t('elo.th.average') . '</th><th>' . t('elo.th.change') . '</th><th class="hide-2">' . t('elo.th.players') . '</th></tr>';
    while ($row = $db->fetch_array()) {
        $won  = fn($team) => (int) $row['winner'] === $team ? ' class="elo-won"' : '';
        // A match without teams: no score of two teams, one average ELO, the most that was won and lost.
        // A team of bots: "Bots" where it would gain or lose.
        $free = (int) ($row['mode'] ?? 0) === 1;
        $bots = $free ? 0 : (int) ($row['bots'] ?? 0);
        $gain = fn($team) => $bots === $team ? '<span class="elo-muted">' . t('elo.bots') . '</span>' : $signed((int) $row["change$team"]);
        echo '<tr><td class="left date-time"><a href="' . $link(array('match' => (int) $row['id'])) . '">' . $h($when($row['endTime'])) . '</a></td>'
           . '<td class="left hide-1">' . $h($row['server'] ?? '') . '</td><td class="left">' . $h($row['map']) . '</td>'
           . ($free ? '<td class="nowrap"><span class="elo-free">' . t('elo.free') . '</span></td><td class="nowrap hide">' . nf($row['elo1']) . '</td>'
                    : '<td class="nowrap"><span' . $won(1) . '>' . (int) $row['score1'] . '</span> : <span' . $won(2) . '>' . (int) $row['score2'] . '</span></td>'
                      . '<td class="nowrap hide">' . nf($row['elo1']) . ' &middot; ' . nf($row['elo2']) . '</td>')
           . '<td class="nowrap">' . $gain(1) . ' &middot; ' . $gain(2) . '</td><td class="hide-2">' . (int) $row['players'] . '</td></tr>';
    }
    echo '</table></div>' . Pagination($total, $pageNo, 30, 'page', true, $box) . ($alone ? '' : '</div></div>');
    return;
}


/// One match

if ($view === 'match') {
    $db->query("
        SELECT m.*, s.name AS server
        FROM hlstats_Elo_Matches AS m
        LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
        WHERE m.id = $matchId AND m.game = '$g'
    ");
    $match = $db->fetch_array();
    if (!$match) {
        echo '<p class="elo-empty">' . t('elo.no.match') . '</p></div>';
        return;
    }
    // A match without teams (mode 1, see update.php) is one list, by place
    $free  = (int) ($match['mode'] ?? 0) === 1;
    $bots  = (int) ($match['bots'] ?? 0);
    $teams = $free ? array(0 => array()) : array(1 => array(), 2 => array());
    $db->query("
        SELECT r.*, p.lastName, p.flag, p.country, p.hideranking, COALESCE(e.matches, 0) AS played
        FROM hlstats_Elo_Results AS r
        JOIN hlstats_Players AS p ON p.playerId = r.playerId
        LEFT JOIN hlstats_Elo_Players AS e ON e.playerId = r.playerId AND e.game = '$g' AND e.season = " . (int) $match['season'] . "
        WHERE r.matchId = $matchId
        ORDER BY r.team, " . ($free ? 'r.kills DESC, r.deaths, ' : '') . "r.eloBefore DESC, r.playerId
    ");
    while ($row = $db->fetch_array()) {
        $teams[$free ? 0 : ((int) $row['team'] === 2 ? 2 : 1)][] = $row;
    }
    printSectionTitle($h(t('elo.match', array('{id}' => $matchId))) . ' &middot; ' . $h($match['map']));
    echo '<p class="elo-note">' . $h($when($match['endTime'])) . ($match['server'] !== null ? ' &middot; ' . $h($match['server']) : '')
       . ' &middot; ' . $h(t('elo.match.minutes', array('{n}' => max(1, (int) round(($match['endTime'] - $match['startTime']) / 60)))))
       . ' &middot; ' . $h(t('elo.season', array('{n}' => (int) $match['season']))) . '</p>';
    echo '<div class="elo-match' . ($free ? ' is-free' : '') . '">';
    foreach ($teams as $n => $list) {
        if ($free) {
            // Every player on his own: who played it, and the bots with them
            echo '<div class="elo-team"><div class="elo-team-head"><b>' . t('elo.free') . '</b><span>' . $h(t('elo.free.players', array('{n}' => (int) $match['players']))) . '</span>'
               . ($bots ? '<span>' . $h(t('elo.free.bots', array('{n}' => $bots))) . '</span>' : '') . '<span>' . t('elo.th.average') . ' ' . nf($match['elo1']) . '</span></div>';
        } else {
            $result = (int) $match['winner'] === 0 ? 'drawn' : ((int) $match['winner'] === $n ? 'won' : 'lost');
            echo '<div class="elo-team is-' . $result . '"><div class="elo-team-head"><b>' . ($bots === $n ? t('elo.bots') : $h(t('elo.match.team', array('{n}' => $n)))) . '</b><span class="elo-score">' . (int) $match["score$n"] . '</span>'
               . '<span class="elo-result">' . t("elo.$result") . '</span><span>' . t('elo.th.average') . ' ' . nf($match["elo$n"]) . '</span>' . ($bots === $n ? '' : '<span>' . $signed((int) $match["change$n"]) . '</span>') . '</div>';
            if ($bots === $n) {
                // (a team of bots: nothing is written for a bot)
                echo '<p class="elo-empty">' . t('elo.bots.note') . '</p></div>';
                continue;
            }
        }
        echo '<div class="responsive-table"><table class="elo-table"><tr>' . ($free ? '<th>' . t('elo.th.place') . '</th>' : '') . '<th class="left">' . t('elo.th.player') . '</th><th>' . t('elo.th.level') . '</th><th>' . t('elo.th.elo') . '</th>'
           . '<th>' . t('elo.th.change') . '</th><th class="hide">' . t('elo.th.kd') . '</th><th class="hide-1">' . t('elo.th.time') . '</th></tr>';
        foreach ($list as $row) {
            // (still in placement, or not in the ranking of the site: his ELO is not shown)
            $shown = (int) $row['played'] >= $placement && !(int) $row['hideranking'];
            echo '<tr>' . ($free ? '<td class="nowrap">' . (int) ($row['place'] ?? 0) . '</td>' : '') . '<td class="left">' . $player($row) . '</td>'
               . ($shown ? '<td>' . $badge((int) $row['eloAfter']) . '</td><td class="nowrap elo-elo">' . nf($row['eloAfter']) . '</td><td class="nowrap">' . $signed($row['eloAfter'] - $row['eloBefore']) . '</td>'
                         : '<td colspan="3" class="elo-muted">' . t('elo.placement.hidden') . '</td>')
               . '<td class="nowrap hide">' . (int) $row['kills'] . ' / ' . (int) $row['deaths'] . '</td><td class="date-time hide-1">' . TimeStamp($row['seconds']) . '</td></tr>';
        }
        echo '</table></div></div>';
    }
    echo '</div></div>';
    return;
}


/// One player

if ($view === 'player') {
    $db->query("SELECT playerId, lastName, flag, country, hideranking FROM hlstats_Players WHERE playerId = $playerId AND game = '$g'");
    $who = $db->fetch_array();
    if (!$who || (int) $who['hideranking']) {
        echo '<p class="elo-empty">' . t('elo.no.player') . '</p>' . ($alone ? '' : '</div>');
        return;
    }
    $db->query("SELECT * FROM hlstats_Elo_Players WHERE playerId = $playerId AND game = '$g' AND season = $season");
    $mine  = $db->fetch_array();
    $shown = $mine && (int) $mine['matches'] >= $placement;

    // His seasons, the last first, and the medals he won in those that ended (his placement played there)
    $past   = array();
    $medals = array();
    if (!$alone) {
        $db->query("SELECT * FROM hlstats_Elo_Players WHERE playerId = $playerId AND game = '$g' ORDER BY season DESC");
        while ($row = $db->fetch_array()) {
            $past[] = $row;
        }
        foreach ($past as $row) {
            $n = (int) $row['season'];
            if ($n < $current && (int) $row['matches'] >= $placement && ($at = $rankIn($n, (int) $row['elo'])) <= 3) {
                $medals[$n] = $prize($at, $n, (int) ($row['reward'] ?? 0));
            }
        }
    }

    if (!$alone) {
        echo '<div class="elo-player-head">' . ($shown ? $badge((int) $mine['elo']) : '') . '<h1>' . $player($who) . '</h1>'
           . ($medals ? '<span class="elo-medals">' . implode('', $medals) . '</span>' : '')
           . '<a class="hlstats-btn is-small" href="' . $h($g_options['scripturl'] . '?mode=playerinfo&player=' . $playerId) . '">' . t('elo.player.stats') . '</a></div>';
    }
    if (!$mine) {
        echo '<p class="elo-empty">' . t('elo.player.none') . '</p>';
    } else {
        if (!$alone) {
            $tile = fn($label, $value, $more = '') => '<div class="elo-tile"><span>' . $label . '</span><b>' . $value . '</b>' . ($more !== '' ? '<small>' . $more . '</small>' : '') . '</div>';
            echo '<div class="elo-tiles">';
            if ($shown) {
                $is   = $level((int) $mine['elo']);
                $next = $levels[$is] ?? null;
                $db->query("SELECT COUNT(*) FROM $from WHERE $ranked");
                $of   = (int) $db->fetch_row()[0];
                echo $tile(t('elo.th.elo'), nf($mine['elo']), $next ? t('elo.next.level', array('{points}' => $next - $mine['elo'], '{level}' => $is + 1)) : t('elo.top.level'))
                   . $tile(t('elo.th.rank'), '#' . $rankOf((int) $mine['elo']) , t('elo.rank.of', array('{of}' => $of)))
                   . $tile(t('elo.th.peak'), nf($mine['peak']));
            } else {
                echo $tile(t('elo.placement'), t('elo.placement.of', array('{n}' => (int) $mine['matches'], '{of}' => $placement)));
            }
            $streak = (int) $mine['streak'];
            echo $tile(t('elo.th.matches'), nf($mine['matches']), (int) $mine['wins'] . ' ' . t('elo.w') . ' &middot; ' . (int) $mine['draws'] . ' ' . t('elo.d') . ' &middot; ' . (int) $mine['losses'] . ' ' . t('elo.l'))
               . $tile(t('elo.th.winrate'), ($mine['matches'] ? round(100 * $mine['wins'] / $mine['matches']) : 0) . '%', $form($mine['form']))
               . $tile(t('elo.streak'), $streak ? abs($streak) . ' ' . t($streak > 0 ? 'elo.w' : 'elo.l') : '0', t('elo.streak.best', array('{n}' => (int) $mine['bestStreak'])))
               . '</div>';
        }

        // His matches of the season, the first first: his ELO after each
        $played = array();
        // (r.*, m.*: place, mode and bots, see update.php)
        $db->query("
            SELECT r.*, m.*
            FROM hlstats_Elo_Results AS r
            JOIN hlstats_Elo_Matches AS m ON m.id = r.matchId
            WHERE r.playerId = $playerId AND m.game = '$g' AND m.season = $season
            ORDER BY r.matchId
        ");
        while ($row = $db->fetch_array()) {
            $played[] = $row;
        }
        if (!$alone && $shown && count($played) > 1) {
            // As a line: one point a match, from left to right, with the levels it went through behind it
            $points = array_merge(array((int) $played[0]['eloBefore']), array_map(fn($row) => (int) $row['eloAfter'], $played));
            $low    = min($points) - 25;
            $high   = max($points) + 25;
            $x      = fn($i) => round(46 + $i * 744 / (count($points) - 1), 1);
            $y      = fn($elo) => round(190 - ($elo - $low) * 170 / ($high - $low), 1);
            echo '<h2 class="elo-sub">' . t('elo.player.history') . '</h2><svg class="elo-graph" viewBox="0 0 800 210" role="img" aria-label="' . $h(t('elo.player.history')) . '">';
            foreach ($levels as $i => $from_elo) {
                if ($from_elo > $low && $from_elo < $high) {
                    echo '<line class="elo-graph-level" x1="46" x2="790" y1="' . $y($from_elo) . '" y2="' . $y($from_elo) . '"/><text class="elo-graph-text" x="790" y="' . ($y($from_elo) - 4) . '" text-anchor="end">'
                       . $h(t('elo.level', array('{level}' => $i + 1))) . '</text>';
                }
            }
            echo '<text class="elo-graph-text" x="40" y="' . ($y(max($points)) + 4) . '" text-anchor="end">' . max($points) . '</text><text class="elo-graph-text" x="40" y="' . ($y(min($points)) + 4) . '" text-anchor="end">' . min($points) . '</text>'
               . '<polyline class="elo-graph-line" points="' . implode(' ', array_map(fn($i) => $x($i) . ',' . $y($points[$i]), array_keys($points))) . '"/>'
               . '<circle class="elo-graph-dot" cx="' . $x(count($points) - 1) . '" cy="' . $y(end($points)) . '" r="4"/></svg>';
        }
        if ($played) {
            // 25 a page, the last first, with their title in their box; there are no links of pages for one page. A link
            // opened as a whole page (a new tab) leads back down to them: #elo-played
            $pageNo = min($pageNo, (int) ceil(count($played) / 25));
            echo ($alone ? '' : '<div id="' . $box . '" tabindex="-1">')
               . '<h2 class="elo-sub">' . t('elo.player.matches') . '</h2><div class="responsive-table"><table class="elo-table"><tr><th class="left">' . t('elo.th.date') . '</th><th class="left hide">' . t('elo.th.map') . '</th>'
               . '<th>' . t('elo.th.result') . '</th><th>' . t('elo.th.score') . '</th><th>' . t('elo.th.change') . '</th><th>' . t('elo.th.elo') . '</th><th class="hide">' . t('elo.th.kd') . '</th></tr>';
            foreach (array_slice(array_reverse($played), ($pageNo - 1) * 25, 25) as $row) {
                $result = (int) $row['result'] > 0 ? 'won' : ((int) $row['result'] < 0 ? 'lost' : 'drawn');
                $own    = (int) $row['team'] === 2 ? array($row['score2'], $row['score1']) : array($row['score1'], $row['score2']);
                // (a match without teams: his place among those who played it, bots with them)
                $score  = (int) ($row['mode'] ?? 0) === 1 ? $h(t('elo.place.of', array('{place}' => (int) ($row['place'] ?? 0), '{of}' => (int) $row['players'] + (int) ($row['bots'] ?? 0))))
                        : (int) $own[0] . ' : ' . (int) $own[1];
                echo '<tr><td class="left date-time"><a href="' . $link(array('match' => (int) $row['matchId'])) . '">' . $h($when($row['endTime'])) . '</a></td><td class="left hide">' . $h($row['map']) . '</td>'
                   . '<td><span class="elo-result is-' . $result . '">' . t("elo.$result") . '</span></td><td class="nowrap">' . $score . '</td>'
                   . ($shown ? '<td class="nowrap">' . $signed($row['eloAfter'] - $row['eloBefore']) . '</td><td class="nowrap elo-elo">' . nf($row['eloAfter']) . '</td>'
                             : '<td colspan="2" class="elo-muted">' . t('elo.placement.of', array('{n}' => (int) $row['placement'], '{of}' => $placement)) . '</td>')
                   . '<td class="nowrap hide">' . (int) $row['kills'] . ' / ' . (int) $row['deaths'] . '</td></tr>';
            }
            echo '</table></div>' . (count($played) > 25 ? preg_replace('/(page=\d+)"/', '$1#' . $box . '"', Pagination(count($played), $pageNo, 25, 'page', true, $box)) : '')
               . ($alone ? '' : '</div>');
        } elseif ($alone) {
            echo '<p class="elo-empty">' . t('elo.player.none') . '</p>';
        }
    }
    if ($alone) {
        return;
    }

    // His seasons (read above), the last first: where he finished each, and his medal
    if (count($past) > 1 || ($past && (int) $past[0]['season'] !== $season)) {
        echo '<h2 class="elo-sub">' . t('elo.player.seasons') . '</h2><div class="responsive-table"><table class="elo-table"><tr><th class="left">' . t('elo.th.season') . '</th><th>' . t('elo.th.level') . '</th><th>' . t('elo.th.elo') . '</th>'
           . '<th>' . t('elo.th.matches') . '</th><th class="hide">' . t('elo.th.won') . '</th><th class="hide">' . t('elo.th.draw') . '</th><th class="hide">' . t('elo.th.lost') . '</th><th class="hide-1">' . t('elo.th.peak') . '</th></tr>';
        foreach ($past as $row) {
            $done = (int) $row['matches'] >= $placement;
            $url  = pluginLink($plugin, array('game' => $game) + ((int) $row['season'] !== $current ? array('season' => (int) $row['season']) : array()) + array('player' => $playerId));
            echo '<tr><td class="left"><a href="' . $h($url) . '">' . $h(t('elo.season', array('{n}' => (int) $row['season']))) . '</a>' . (isset($medals[(int) $row['season']]) ? ' ' . $medals[(int) $row['season']] : '') . '</td>'
               . ($done ? '<td>' . $badge((int) $row['elo']) . '</td><td class="nowrap elo-elo">' . nf($row['elo']) . '</td>' : '<td colspan="2" class="elo-muted">' . t('elo.placement.hidden') . '</td>')
               . '<td class="nowrap">' . nf($row['matches']) . '</td><td class="nowrap hide">' . nf($row['wins']) . '</td><td class="nowrap hide">' . nf($row['draws']) . '</td><td class="nowrap hide">' . nf($row['losses']) . '</td>'
               . '<td class="nowrap hide-1">' . ($done ? nf($row['peak']) : '') . '</td></tr>';
        }
        echo '</table></div>';
    }
    echo '</div>';
    return;
}


/// How it works, with the numbers of this site

printSectionTitle(t('elo.tab.rules'));
$months = $number('season_months');
// Whether bots, or maps without teams, are rated in this game (Elo.plib bots_count(), finish_free()): such a match
// was, or a rated server of it counts the bots (IgnoreBots 0: any other value is 1) or is a deathmatch (its game type)
$db->query("SELECT COUNT(*) FROM hlstats_Elo_Matches WHERE game = '$g' AND (mode = 1 OR bots > 0)");
$withBots = (int) $db->fetch_row()[0] > 0;
if (!$withBots) {
    $db->query("
        SELECT COUNT(*) FROM hlstats_Elo_Servers AS e
        JOIN hlstats_Servers AS s ON s.serverId = e.serverId
        JOIN hlstats_Servers_Config AS c ON c.serverId = e.serverId
        WHERE s.game = '$g' AND ((c.parameter = 'IgnoreBots' AND TRIM(c.value) = '0') OR (c.parameter = 'GameType' AND c.value = 1))
    ");
    $withBots = (int) $db->fetch_row()[0] > 0;
}
// The rated servers of this game that have rules of their own (the setting per_server, Elo.plib rule()): said after
// those of all
$own     = json_decode((string) pluginSetting($plugin, 'per_server', ''), true);
$servers = array();
if (is_array($own) && $own) {
    $db->query("SELECT s.serverId, s.name FROM hlstats_Elo_Servers AS e JOIN hlstats_Servers AS s ON s.serverId = e.serverId WHERE s.game = '$g' ORDER BY s.sortorder, s.name");
    while ($row = $db->fetch_array()) {
        $servers[] = $row;
    }
}
$exceptions = '';
foreach ($servers as $row) {
    $is      = is_array($own[$row['serverId']] ?? null) ? $own[$row['serverId']] : array();
    $minutes = isset($is['minutes']) ? (int) $is['minutes'] : $number('minutes');
    if ($minutes !== $number('minutes')) {
        $exceptions .= ' ' . t('elo.rules.counts.server', array('{server}' => $name($row['name']), '{minutes}' => $minutes));
    }
}
$rules  = array(
    'match'     => array(),
    'counts'    => array('{share}' => $number('share'), '{minutes}' => $number('minutes')),
    // (where the bots count: a team of bots, and maps without teams)
    'bots'      => array('{bot_elo}' => nf($number('bot_elo')), '{points}' => $number('points')),
    'change'    => array('{points}' => $number('points'), '{start}' => nf($start), '{floor}' => $floor),
    'placement' => array('{placement}' => $placement),
    'season'    => array('{months}' => $months, '{start}' => nf($start), '{keep}' => $number('season_keep')),
);
foreach ($rules as $rule => $numbers) {
    if (($rule === 'placement' && !$placement) || ($rule === 'bots' && !$withBots)) {
        continue;
    }
    // (Who it counts for: the servers with rules of their own, and nothing of a match while the daemon itself counts
    // nothing, Elo.plib daemon_off())
    echo '<h2 class="elo-sub">' . t("elo.rules.$rule.title") . '</h2><p>' . t('elo.rules.' . $rule . ($rule === 'season' && !$months ? '.manual' : ''), $numbers)
       . ($rule === 'counts' ? $exceptions . ' ' . t('elo.rules.daemon') : '') . '</p>';
}
echo '<h2 class="elo-sub">' . t('elo.rules.levels.title') . '</h2><div class="elo-levels">';
foreach ($levels as $i => $from_elo) {
    echo '<div>' . $badge($from_elo) . '<span>' . (isset($levels[$i + 1]) ? t('elo.rules.levels.range', array('{from}' => nf($from_elo), '{to}' => nf($levels[$i + 1] - 1))) : t('elo.rules.levels.from', array('{elo}' => nf($from_elo)))) . '</span></div>';
}
echo '</div><h2 class="elo-sub">' . t('elo.rules.medals.title') . '</h2><p class="elo-rule-medals"><span class="elo-medals">' . $medal(1) . $medal(2) . $medal(3) . '</span>'
   . t('elo.rules.medals') . (array_sum($rewards = array_map($number, array('reward_1', 'reward_2', 'reward_3')))
        ? ' ' . t('elo.rules.medals.points', array('{first}' => nf($rewards[0]), '{second}' => nf($rewards[1]), '{third}' => nf($rewards[2]))) : '') . '</p></div>';
