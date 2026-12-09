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

require_once __DIR__ . '/lib.php';

$h    = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$name = fn($text) => htmlspecialchars(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES);
$when = fn($time) => date('Y-m-d H:i', (int) $time);

// Without a game: the games, each with its ladder
if (empty($game)) {
    echo '<div class="kast">';
    printSectionTitle(t('kast.title'));
    echo '<p>' . t('kast.no.game') . '</p><ul class="kast-games">';
    $counted = kastGames($plugin);
    $db->query("SELECT code, name FROM hlstats_Games WHERE hidden = '0' ORDER BY name");
    while ($row = $db->fetch_array()) {
        if (in_array($row['code'], $counted, true)) {
            echo '<li><a href="' . $h(pluginLink($plugin, array('game' => $row['code']))) . '">' . $h($row['name']) . '</a></li>';
        }
    }
    echo '</ul></div>';
    return;
}
// (its tables are there, and its side on the daemon has said what the settings are: Kast.plib)
if (!kastReady() || !pluginSettingsDeclared($plugin)) {
    echo '<div class="kast"><p class="kast-empty">' . t('kast.none') . '</p></div>';
    return;
}
$g        = $db->escape($game);
$minAll   = kastSetting($plugin, 'min_rounds');
$days     = kastSetting($plugin, 'days');
$minDays  = kastSetting($plugin, 'recent_rounds');
$playerId = max(0, (int) ($_GET['player'] ?? 0));
$view     = $playerId ? 'player' : (in_array($_GET['view'] ?? '', array('mvps', 'rules'), true) ? $_GET['view'] : 'ladder');
$recent   = ($_GET['period'] ?? '') === 'recent';
$pageNo   = max(1, (int) ($_GET['page'] ?? 1));
$link     = fn(array $params = array()) => $h(pluginLink($plugin, array('game' => $game) + $params));

// The table of a view that has pages is in a box of its own: a link to another page loads that table alone into it
// (Pagination() and Fetch.run() of the site, which send ajax=<the id>): $alone, nothing else is printed then
$box   = array('ladder' => 'kast-ladder', 'mvps' => 'kast-mvps')[$view] ?? '';
$alone = $box !== '' && is_ajax() && ($_GET['ajax'] ?? '') === $box;

if (!$alone) {
    echo '<div class="kast"><div class="kast-bar"><nav class="kast-tabs">';
    foreach (array('ladder' => array(), 'mvps' => array('view' => 'mvps'), 'rules' => array('view' => 'rules')) as $tab => $params) {
        $here = $view === $tab || ($tab === 'ladder' && $view === 'player');
        echo '<a href="' . $link($params) . '"' . ($here ? ' class="active"' : '') . '>' . t("kast.tab.$tab") . '</a>';
    }
    echo '</nav>';
    if (!in_array($game, kastGames($plugin), true)) {
        echo '<span class="kast-note">' . t('kast.not.counted') . '</span>';
    }
    echo '</div>';
}

// A player in a line of a table: his flag and his name, which lead to him on this page
$player = function ($row) use ($h, $name, $link, $g_options) {
    $flag = !empty($g_options['countrydata']) && ($row['flag'] ?? '') !== ''
          ? '<span class="hlstats-flag"><img src="' . $h(getFlag($row['flag'])) . '" data-tooltip="' . $h($row['country'] ?? '') . '" alt="' . $h($row['flag']) . '"></span>' : '';
    return $flag . '<a href="' . $link(array('player' => (int) $row['playerId'])) . '"><span class="hlstats-name">' . $name($row['lastName']) . '</span></a>';
};
// K, A, S and T: the share of his rounds with each, as four small bars
$split = function ($row) use ($h) {
    $html = '<span class="kast-split">';
    foreach (array('k' => 'kRounds', 'a' => 'aRounds', 's' => 'sRounds', 't' => 'tRounds') as $letter => $col) {
        $pct   = kastPct($row[$col], $row['rounds']);
        $html .= '<span class="kast-split-' . $letter . '" data-tooltip="' . $h(t("kast.letter.$letter") . ': ' . nf($pct) . '%') . '"><i style="height:' . max(2, round($pct)) . '%"></i></span>';
    }
    return $html . '</span>';
};


/// The ladder: the whole time, or the last days

if ($view === 'ladder') {
    $min   = $recent ? $minDays : $minAll;
    $sorts = array(
        'kast'   => 'kast / rounds DESC, rounds DESC',
        'rounds' => 'rounds DESC, kast / rounds DESC',
        'adr'    => 'damage / NULLIF(dmgRounds, 0) DESC, kast / rounds DESC',
        'k'      => 'kRounds / rounds DESC, kast / rounds DESC',
        'a'      => 'aRounds / rounds DESC, kast / rounds DESC',
        's'      => 'sRounds / rounds DESC, kast / rounds DESC',
        't'      => 'tRounds / rounds DESC, kast / rounds DESC',
        'trades' => 'tradeKills DESC, kast / rounds DESC',
        'mvps'   => 'mvps DESC, kast / rounds DESC',
    );
    $sort  = isset($sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'kast';
    $cols  = 'rounds, kast, kRounds, aRounds, sRounds, tRounds, kills, deaths, assists, flashAssists, damage, dmgRounds, tradeKills';
    if ($recent) {
        $sum  = implode(', ', array_map(fn($col) => "SUM(d.$col) AS $col", explode(', ', $cols)));
        $from = "(SELECT d.playerId, $sum,
                     (SELECT COUNT(*) FROM hlstats_Kast_Mvps AS m WHERE m.playerId = d.playerId AND m.game = '$g'
                        AND m.endTime >= UNIX_TIMESTAMP(CURDATE() - INTERVAL " . ($days - 1) . " DAY)) AS mvps
                  FROM hlstats_Kast_Daily AS d
                  WHERE d.game = '$g' AND d.day >= CURDATE() - INTERVAL " . ($days - 1) . " DAY
                  GROUP BY d.playerId HAVING SUM(d.rounds) >= $min) AS l";
    } else {
        $from = "(SELECT playerId, $cols, mvps, bestStreak FROM hlstats_Kast_Players WHERE game = '$g' AND rounds >= $min) AS l";
    }
    $from .= " JOIN hlstats_Players AS p ON p.playerId = l.playerId AND p.hideranking = 0";
    $db->query("SELECT COUNT(*) FROM $from");
    $total  = (int) $db->fetch_row()[0];
    $pageNo = min($pageNo, max(1, (int) ceil($total / 50)));
    $scale  = kastScale($game, $min, $recent ? $days : 0);
    $rows   = array();
    // (the columns sorted on are those of the ladder l: hlstats_Players has none of their names)
    $db->query("SELECT l.*, p.lastName, p.flag, p.country FROM $from ORDER BY {$sorts[$sort]}, l.playerId ASC LIMIT " . (($pageNo - 1) * 50) . ", 50");
    while ($row = $db->fetch_array()) {
        $rows[] = $row;
    }
    // The players climbing the ladder: rounds in it, fewer than it takes. Under the table (not with the table alone).
    $climbing = '';
    if (!$alone && $min > 1) {
        $played = $recent
            ? "(SELECT playerId, SUM(rounds) AS rounds FROM hlstats_Kast_Daily
                 WHERE game = '$g' AND day >= CURDATE() - INTERVAL " . ($days - 1) . " DAY
                 GROUP BY playerId HAVING SUM(rounds) BETWEEN 1 AND " . ($min - 1) . ") AS l"
            : "(SELECT playerId, rounds FROM hlstats_Kast_Players WHERE game = '$g' AND rounds BETWEEN 1 AND " . ($min - 1) . ") AS l";
        $db->query("
            SELECT l.playerId, l.rounds, p.lastName, p.flag, p.country
            FROM $played JOIN hlstats_Players AS p ON p.playerId = l.playerId AND p.hideranking = 0
            ORDER BY l.rounds DESC, p.lastName ASC
            LIMIT 200
        ");
        while ($row = $db->fetch_array()) {
            $climbing .= '<span>' . $player($row) . ' <b>' . t('kast.climbing.of', array('{n}' => (int) $row['rounds'], '{of}' => $min)) . '</b></span>';
        }
        if ($climbing !== '') {
            // (with the ladder, its note says how many rounds it takes)
            $climbing = '<h2 class="kast-sub">' . t('kast.climbing') . '</h2>' . ($rows ? '' : '<p class="kast-note">' . t('kast.climbing.note', array('{n}' => $min)) . '</p>')
                      . '<div class="kast-waiting">' . $climbing . '</div>';
        }
    }

    if (!$alone) {
        printSectionTitle(t('kast.title') . ' &middot; ' . $h($recent ? t('kast.period.days', array('{n}' => $days)) : t('kast.period.all')));
        echo '<div class="kast-bar"><nav class="kast-periods">'
           . '<a href="' . $link($sort !== 'kast' ? array('sort' => $sort) : array()) . '"' . (!$recent ? ' class="active"' : '') . '>' . t('kast.period.all') . '</a>'
           . '<a href="' . $link(array('period' => 'recent') + ($sort !== 'kast' ? array('sort' => $sort) : array())) . '"' . ($recent ? ' class="active"' : '') . '>' . $h(t('kast.period.days', array('{n}' => $days))) . '</a>'
           . '</nav>';
        if (count($scale) >= 5) {
            echo '<span class="kast-note">' . t('kast.scale', array('{median}' => nf(kastAt($scale, 50), 1), '{top}' => nf(kastAt($scale, 90), 1))) . '</span>';
        }
        echo '</div>';
    }
    if (!$rows) {
        echo ($climbing === '' ? '<p class="kast-empty">' . t('kast.empty', array('{n}' => $min)) . '</p>' : '') . ($alone ? '' : $climbing . '</div>');
        return;
    }

    // A column that sorts the ladder: its link, lit when it is the one
    $th = function ($key, $label, $class = '', $tip = '') use ($link, $sort, $recent, $h) {
        $params = ($recent ? array('period' => 'recent') : array()) + ($key !== 'kast' ? array('sort' => $key) : array());
        return '<th class="' . trim($class . ($sort === $key ? ' kast-sorted' : '')) . '"' . ($tip !== '' ? ' data-tooltip="' . $h($tip) . '"' : '') . '><a href="' . $link($params) . '">' . $label . '</a></th>';
    };
    echo ($alone ? '' : '<div id="' . $box . '" tabindex="-1">') . '<div class="responsive-table"><table class="kast-table"><tr>'
       . '<th class="right">#</th><th class="left">' . t('kast.th.player') . '</th>'
       . $th('kast', t('kast.th.kast'), '', t('kast.th.kast.tip'))
       . $th('rounds', t('kast.th.rounds'))
       . '<th class="hide-1">' . t('kast.th.split') . '</th>'
       . $th('k', 'K', 'hide', t('kast.letter.k.tip')) . $th('a', 'A', 'hide', t('kast.letter.a.tip'))
       . $th('s', 'S', 'hide', t('kast.letter.s.tip')) . $th('t', 'T', 'hide', t('kast.letter.t.tip', array('{n}' => kastSetting($plugin, 'trade'))))
       . $th('adr', t('kast.th.adr'), 'hide-1', t('kast.th.adr.tip'))
       . $th('trades', t('kast.th.trades'), 'hide-2', t('kast.th.trades.tip'))
       . $th('mvps', t('kast.th.mvps'), 'hide-2', t('kast.th.mvps.tip'))
       . '</tr>';
    // (sorted by KAST, players with the same KAST in the same rounds have the same rank)
    $rank = $sort === 'kast' ? kastRank($game, $min, $rows[0]['kast'], $rows[0]['rounds']) : 0;
    foreach ($rows as $i => $row) {
        $pct = kastPct($row['kast'], $row['rounds']);
        if ($sort === 'kast') {
            $same = $i && (int) $row['kast'] * (int) $rows[$i - 1]['rounds'] === (int) $rows[$i - 1]['kast'] * (int) $row['rounds'] && (int) $row['rounds'] === (int) $rows[$i - 1]['rounds'];
            $rank = $i ? ($same ? $rank : ($pageNo - 1) * 50 + $i + 1) : ($recent ? ($pageNo - 1) * 50 + 1 : $rank);
        } else {
            $rank = ($pageNo - 1) * 50 + $i + 1;
        }
        echo '<tr><td class="nowrap right">' . $rank . '</td><td class="left">' . $player($row) . '</td>'
           . '<td class="nowrap kast-main">' . kastValue($pct, $scale) . '</td><td class="nowrap">' . nf($row['rounds']) . '</td>'
           . '<td class="hide-1">' . $split($row) . '</td>';
        foreach (array('kRounds', 'aRounds', 'sRounds', 'tRounds') as $col) {
            echo '<td class="nowrap hide">' . nf(kastPct($row[$col], $row['rounds'])) . '%</td>';
        }
        echo '<td class="nowrap hide-1">' . kastAdr($row['damage'], $row['dmgRounds']) . '</td>'
           . '<td class="nowrap hide-2">' . nf($row['tradeKills']) . '</td><td class="nowrap hide-2">' . nf($row['mvps']) . '</td></tr>';
    }
    echo '</table></div>' . Pagination($total, $pageNo, 50, 'page', true, $box) . ($alone ? '' : '</div>');
    if (!$alone) {
        echo '<p class="kast-note kast-foot">' . t('kast.ladder.note', array('{n}' => $min)) . '</p>' . $climbing . '</div>';
    }
    return;
}


/// The MVPs of the maps

if ($view === 'mvps') {
    if (!$alone) {
        printSectionTitle(t('kast.tab.mvps'));
        // The most MVPs, the last days and the whole time
        $most = function ($since) use ($db, $g, $player, $h) {
            $db->query("
                SELECT m.playerId, COUNT(*) AS n, p.lastName, p.flag, p.country
                FROM hlstats_Kast_Mvps AS m JOIN hlstats_Players AS p ON p.playerId = m.playerId AND p.hideranking = 0
                WHERE m.game = '$g' AND m.endTime >= $since
                GROUP BY m.playerId ORDER BY n DESC, MAX(m.id) DESC LIMIT 5
            ");
            $html = '';
            while ($row = $db->fetch_array()) {
                $html .= '<li>' . $player($row) . ' <b>' . nf($row['n']) . '</b></li>';
            }
            return $html;
        };
        $recentMost = $most(strtotime('today') - ($days - 1) * 86400);
        $allMost    = $most(0);
        if ($allMost !== '') {
            echo '<div class="kast-most"><div><h2 class="kast-sub">' . $h(t('kast.most.days', array('{n}' => $days))) . '</h2>'
               . ($recentMost !== '' ? '<ol>' . $recentMost . '</ol>' : '<p class="kast-muted">' . t('kast.most.none') . '</p>') . '</div>'
               . '<div><h2 class="kast-sub">' . t('kast.most.all') . '</h2><ol>' . $allMost . '</ol></div></div>';
        }
    }
    $db->query("SELECT COUNT(*) FROM hlstats_Kast_Mvps WHERE game = '$g'");
    $total  = (int) $db->fetch_row()[0];
    $pageNo = min($pageNo, max(1, (int) ceil($total / 30)));
    if (!$total) {
        echo '<p class="kast-empty">' . t('kast.mvps.none', array('{rounds}' => kastSetting($plugin, 'mvp_rounds'))) . '</p>' . ($alone ? '' : '</div>');
        return;
    }
    $db->query("
        SELECT m.*, p.lastName, p.flag, p.country, p.hideranking, s.name AS server
        FROM hlstats_Kast_Mvps AS m
        JOIN hlstats_Players AS p ON p.playerId = m.playerId
        LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
        WHERE m.game = '$g'
        ORDER BY m.id DESC
        LIMIT " . (($pageNo - 1) * 30) . ", 30
    ");
    echo ($alone ? '' : '<h2 class="kast-sub">' . t('kast.mvps.last') . '</h2><div id="' . $box . '" tabindex="-1">')
       . '<div class="responsive-table"><table class="kast-table"><tr><th class="left">' . t('kast.th.date') . '</th><th class="left hide-1">' . t('kast.th.server') . '</th>'
       . '<th class="left">' . t('kast.th.map') . '</th><th class="left">' . t('kast.th.mvp') . '</th><th>' . t('kast.th.kast') . '</th><th class="hide">' . t('kast.th.rounds') . '</th>'
       . '<th class="hide-1">' . t('kast.th.adr') . '</th><th class="hide-2">' . t('kast.th.kills') . '</th><th class="hide-2">' . t('kast.th.points') . '</th></tr>';
    while ($row = $db->fetch_array()) {
        echo '<tr><td class="left date-time">' . $h($when($row['endTime'])) . '</td><td class="left hide-1">' . $h($row['server'] ?? '') . '</td>'
           . '<td class="left">' . $h($row['map']) . '</td><td class="left">' . ((int) $row['hideranking'] ? $name($row['lastName']) : $player($row)) . '</td>'
           . '<td class="nowrap kast-main">' . kastValue(kastPct($row['kast'], $row['rounds'])) . '</td><td class="nowrap hide">' . (int) $row['kast'] . ' / ' . (int) $row['rounds'] . '</td>'
           . '<td class="nowrap hide-1">' . kastAdr($row['damage'], $row['dmgRounds']) . '</td><td class="nowrap hide-2">' . (int) $row['kills'] . '</td>'
           . '<td class="nowrap hide-2">' . ((int) $row['points'] ? '+' . (int) $row['points'] : '&mdash;') . '</td></tr>';
    }
    echo '</table></div>' . Pagination($total, $pageNo, 30, 'page', true, $box) . ($alone ? '' : '</div></div>');
    return;
}


/// One player

if ($view === 'player') {
    $db->query("SELECT playerId, lastName, flag, country, hideranking FROM hlstats_Players WHERE playerId = $playerId AND game = '$g'");
    $who = $db->fetch_array();
    if (!$who || (int) $who['hideranking']) {
        echo '<p class="kast-empty">' . t('kast.no.player') . '</p></div>';
        return;
    }
    $db->query("SELECT * FROM hlstats_Kast_Players WHERE playerId = $playerId AND game = '$g'");
    $mine = $db->fetch_array();
    echo '<div class="kast-player-head"><h1>' . $player($who) . '</h1>'
       . '<a class="hlstats-btn is-small" href="' . $h($g_options['scripturl'] . '?mode=playerinfo&player=' . $playerId) . '">' . t('kast.player.stats') . '</a></div>';
    if (!$mine || !(int) $mine['rounds']) {
        echo '<p class="kast-empty">' . t('kast.player.none') . '</p></div>';
        return;
    }
    $rounds = (int) $mine['rounds'];
    $pct    = kastPct($mine['kast'], $rounds);
    $scale  = kastScale($game, $minAll);
    $ranked = $rounds >= $minAll;

    // The last days: his KAST in them, and each day of them
    $daily = array();
    $db->query("
        SELECT day, rounds, kast, damage, dmgRounds FROM hlstats_Kast_Daily
        WHERE playerId = $playerId AND game = '$g' AND day >= CURDATE() - INTERVAL " . ($days - 1) . " DAY ORDER BY day
    ");
    while ($row = $db->fetch_array()) {
        $daily[$row['day']] = $row;
    }
    $lately = array_sum(array_column($daily, 'rounds'));
    $latelyKast = array_sum(array_column($daily, 'kast'));

    $tile = fn($label, $value, $more = '') => '<div class="kast-tile"><span>' . $label . '</span><b>' . $value . '</b>' . ($more !== '' ? '<small>' . $more . '</small>' : '') . '</div>';
    $better = kastBetter($scale, $pct);
    echo '<div class="kast-tiles">'
       . $tile(t('kast.th.kast'), kastValue($pct, $scale), $ranked
            ? '#' . nf(kastRank($game, $minAll, $mine['kast'], $rounds)) . ' ' . $h(t('kast.rank.of', array('{of}' => nf(count($scale)))))
              . ($better !== null && count($scale) >= 5 ? ' &middot; ' . $h(t('kast.better', array('{pct}' => (int) floor($better)))) : '')
            : $h(t('kast.rank.from', array('{n}' => $minAll - $rounds))))
       . $tile(t('kast.th.rounds'), nf($rounds), $lately ? $h(t('kast.lately', array('{n}' => $days, '{pct}' => nf(kastPct($latelyKast, $lately), 1), '{rounds}' => nf($lately)))) : '')
       . $tile(t('kast.th.adr'), kastAdr($mine['damage'], $mine['dmgRounds']), (int) $mine['dmgRounds'] < $rounds && (int) $mine['dmgRounds'] ? $h(t('kast.adr.rounds', array('{n}' => nf($mine['dmgRounds'])))) : '')
       . $tile(t('kast.th.assists'), nf($mine['assists']), (int) $mine['flashAssists'] ? $h(t('kast.flash', array('{n}' => nf($mine['flashAssists'])))) : '')
       . $tile(t('kast.th.trades'), nf($mine['tradeKills']), $h(t('kast.traded', array('{n}' => nf($mine['tRounds'])))))
       . $tile(t('kast.th.streak'), nf($mine['bestStreak']), $h(t('kast.streak.now', array('{n}' => nf($mine['streak'])))))
       . $tile(t('kast.th.mvps'), nf($mine['mvps']))
       . '</div>';

    // What his KAST is made of: K, A, S, T, each a share of his rounds; and his sides
    echo '<div class="kast-columns"><section><h2 class="kast-sub">' . t('kast.player.split') . '</h2><div class="kast-bars">';
    foreach (array('k' => 'kRounds', 'a' => 'aRounds', 's' => 'sRounds', 't' => 'tRounds') as $letter => $col) {
        $share = kastPct($mine[$col], $rounds);
        echo '<div class="kast-row kast-row-' . $letter . '"><span>' . t("kast.letter.$letter") . '</span><span class="kast-meter"><i style="width:' . round($share, 1) . '%"></i></span>'
           . '<b>' . nf($share, 1) . '%</b><small>' . $h(t('kast.rounds.n', array('{n}' => nf($mine[$col])))) . '</small></div>';
    }
    echo '</div><p class="kast-note">' . t('kast.player.split.note') . '</p></section>';
    $sides = array();
    $db->query("
        SELECT s.side, s.rounds, s.kast, t.name FROM hlstats_Kast_Sides AS s
        LEFT JOIN hlstats_Teams AS t ON t.game = s.game AND t.code = s.side
        WHERE s.playerId = $playerId AND s.game = '$g' AND s.rounds > 0 ORDER BY s.rounds DESC
    ");
    while ($row = $db->fetch_array()) {
        $sides[] = $row;
    }
    if ($sides) {
        echo '<section><h2 class="kast-sub">' . t('kast.player.sides') . '</h2><div class="kast-bars">';
        foreach ($sides as $row) {
            $share = kastPct($row['kast'], $row['rounds']);
            echo '<div class="kast-row"><span>' . $h($row['name'] ?? $row['side']) . '</span><span class="kast-meter"><i style="width:' . round($share, 1) . '%"></i></span>'
               . '<b>' . nf($share, 1) . '%</b><small>' . $h(t('kast.rounds.n', array('{n}' => nf($row['rounds'])))) . '</small></div>';
        }
        echo '</div></section>';
    }
    echo '</div>';

    // His form: his KAST each day of the last days, with his own and the median of the ladder across
    if ($daily) {
        $from    = strtotime(date('Y-m-d')) - ($days - 1) * 86400;
        $width   = 800;
        $step    = ($width - 50) / $days;
        $y       = fn($share) => round(185 - $share * 1.6, 1);
        $median  = kastAt($scale, 50);
        echo '<h2 class="kast-sub">' . $h(t('kast.player.form', array('{n}' => $days))) . '</h2>'
           . '<svg class="kast-graph" viewBox="0 0 ' . $width . ' 210" role="img" aria-label="' . $h(t('kast.player.form', array('{n}' => $days))) . '">';
        foreach (array(0, 50, 100) as $level) {
            echo '<line class="kast-graph-grid" x1="40" x2="' . ($width - 6) . '" y1="' . $y($level) . '" y2="' . $y($level) . '"/><text class="kast-graph-text" x="34" y="' . ($y($level) + 4) . '" text-anchor="end">' . $level . '%</text>';
        }
        $most = max(array_column($daily, 'rounds'));
        foreach ($daily as $day => $row) {
            $i     = (int) round((strtotime($day) - $from) / 86400);
            $share = kastPct($row['kast'], $row['rounds']);
            $x     = round(44 + $i * $step, 1);
            $tip   = $day . ': ' . nf($share, 1) . '% (' . t('kast.rounds.n', array('{n}' => nf($row['rounds']))) . ')';
            echo '<rect class="kast-graph-bar' . ($share >= $pct ? ' is-up' : '') . '" x="' . $x . '" y="' . $y($share) . '" width="' . round(max(2, $step - 3), 1) . '" height="' . round(185 - $y($share), 1)
               . '" style="opacity:' . round(0.45 + 0.55 * $row['rounds'] / max(1, $most), 2) . '"><title>' . $h($tip) . '</title></rect>';
        }
        echo '<line class="kast-graph-mine" x1="40" x2="' . ($width - 6) . '" y1="' . $y($pct) . '" y2="' . $y($pct) . '"><title>' . $h(t('kast.graph.mine', array('{pct}' => nf($pct, 1)))) . '</title></line>';
        if ($median !== null && count($scale) >= 5) {
            echo '<line class="kast-graph-median" x1="40" x2="' . ($width - 6) . '" y1="' . $y($median) . '" y2="' . $y($median) . '"><title>' . $h(t('kast.graph.median', array('{pct}' => nf($median, 1)))) . '</title></line>';
        }
        echo '<text class="kast-graph-text" x="44" y="205">' . $h(date('Y-m-d', $from)) . '</text><text class="kast-graph-text" x="' . ($width - 6) . '" y="205" text-anchor="end">' . $h(date('Y-m-d')) . '</text></svg>'
           . '<p class="kast-note kast-legend"><i class="kast-key-mine"></i>' . $h(t('kast.graph.mine', array('{pct}' => nf($pct, 1))))
           . ($median !== null && count($scale) >= 5 ? ' <i class="kast-key-median"></i>' . $h(t('kast.graph.median', array('{pct}' => nf($median, 1)))) : '') . '</p>';
    }

    // His maps, the most played first
    $db->query("SELECT map, rounds, kast, damage, dmgRounds FROM hlstats_Kast_Maps WHERE playerId = $playerId AND game = '$g' ORDER BY rounds DESC, map LIMIT 20");
    $maps = array();
    while ($row = $db->fetch_array()) {
        $maps[] = $row;
    }
    if ($maps) {
        echo '<h2 class="kast-sub">' . t('kast.player.maps') . '</h2><div class="responsive-table"><table class="kast-table"><tr><th class="left">' . t('kast.th.map') . '</th>'
           . '<th>' . t('kast.th.rounds') . '</th><th>' . t('kast.th.kast') . '</th><th class="left hide">' . '</th><th>' . t('kast.th.adr') . '</th></tr>';
        foreach ($maps as $row) {
            $share = kastPct($row['kast'], $row['rounds']);
            echo '<tr><td class="left">' . $h($row['map']) . '</td><td class="nowrap">' . nf($row['rounds']) . '</td><td class="nowrap kast-main">' . kastValue($share, $scale) . '</td>'
               . '<td class="left hide kast-cell-meter"><span class="kast-meter"><i style="width:' . round($share, 1) . '%"></i></span></td><td class="nowrap">' . kastAdr($row['damage'], $row['dmgRounds']) . '</td></tr>';
        }
        echo '</table></div>';
    }

    // His last MVPs
    $db->query("SELECT m.*, s.name AS server FROM hlstats_Kast_Mvps AS m LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId WHERE m.playerId = $playerId AND m.game = '$g' ORDER BY m.id DESC LIMIT 10");
    $mvps = array();
    while ($row = $db->fetch_array()) {
        $mvps[] = $row;
    }
    if ($mvps) {
        echo '<h2 class="kast-sub">' . t('kast.player.mvps') . '</h2><div class="responsive-table"><table class="kast-table"><tr><th class="left">' . t('kast.th.date') . '</th>'
           . '<th class="left hide-1">' . t('kast.th.server') . '</th><th class="left">' . t('kast.th.map') . '</th><th>' . t('kast.th.kast') . '</th><th class="hide">' . t('kast.th.adr') . '</th><th class="hide-1">' . t('kast.th.points') . '</th></tr>';
        foreach ($mvps as $row) {
            echo '<tr><td class="left date-time">' . $h($when($row['endTime'])) . '</td><td class="left hide-1">' . $h($row['server'] ?? '') . '</td><td class="left">' . $h($row['map']) . '</td>'
               . '<td class="nowrap kast-main">' . nf(kastPct($row['kast'], $row['rounds']), 1) . '% <small class="kast-muted">' . (int) $row['kast'] . ' / ' . (int) $row['rounds'] . '</small></td>'
               . '<td class="nowrap hide">' . kastAdr($row['damage'], $row['dmgRounds']) . '</td><td class="nowrap hide-1">' . ((int) $row['points'] ? '+' . (int) $row['points'] : '&mdash;') . '</td></tr>';
        }
        echo '</table></div>';
    }
    echo '</div>';
    return;
}


/// How it works, with the numbers of this site

printSectionTitle(t('kast.tab.rules'));
$scale = kastScale($game, $minAll);
echo '<p class="kast-lead">' . t('kast.rules.what') . '</p><div class="kast-letters">';
foreach (array('k' => array(), 'a' => array('{damage}' => kastSetting($plugin, 'assist')), 's' => array(), 't' => array('{n}' => kastSetting($plugin, 'trade'))) as $letter => $numbers) {
    echo '<div class="kast-letter kast-letter-' . $letter . '"><b>' . strtoupper($letter) . '</b><div><div class="kast-letter-title">' . t("kast.letter.$letter") . '</div><p>' . t("kast.rules.$letter", $numbers)
       . ($letter === 'a' && kastSetting($plugin, 'flash') ? ' ' . t('kast.rules.a.flash') : '') . '</p></div></div>';
}
echo '</div>';
$rules = array(
    'rounds' => array(),
    'bots'   => array(),
    'adr'    => array(),
    'ladder' => array('{n}' => $minAll, '{days}' => $days, '{recent}' => $minDays),
);
if (kastSetting($plugin, 'mvp')) {
    $rules['mvp'] = array('{rounds}' => kastSetting($plugin, 'mvp_rounds'), '{kast}' => kastSetting($plugin, 'mvp_kast'), '{adr}' => kastSetting($plugin, 'mvp_adr'));
}
$rules['ingame'] = array();
// Whether the players come back in the rounds of this game, where each life is a round (Kast.plib loose_on()): any
// game but those of rounds and one life, Counter-Strike
$real  = strtolower((string) ($realgame ?? (getRealGame($game)[0] ?? '')));
$lives = !in_array($real !== '' ? $real : strtolower((string) $game), kastRoundGames(), true);
foreach ($rules as $rule => $numbers) {
    echo '<h2 class="kast-sub">' . t("kast.rules.$rule.title") . '</h2><p>' . t("kast.rules.$rule", $numbers);
    if ($rule === 'rounds' && $lives) {
        // (in Left 4 Dead a kill is one of a special infected: Kast.plib counts none for the common ones)
        echo '</p><p>' . t('kast.rules.lives');
        if ($real === 'l4d') {
            echo ' ' . t('kast.rules.lives.l4d');
        }
    }
    if ($rule === 'mvp' && $lives) {
        // (who played enough of such a map, for its MVP: Kast.plib, finish_map())
        echo ' ' . t('kast.rules.mvp.lives', array('{rounds}' => kastSetting($plugin, 'mvp_rounds')));
    }
    if ($rule === 'mvp' && ($points = kastSetting($plugin, 'points'))) {
        echo ' ' . t('kast.rules.mvp.points', array('{points}' => $points));
    }
    echo '</p>';
}
if (count($scale) >= 5) {
    echo '<h2 class="kast-sub">' . t('kast.rules.here.title') . '</h2><p>' . t('kast.rules.here', array('{n}' => nf(count($scale)), '{median}' => nf(kastAt($scale, 50), 1),
        '{top}' => nf(kastAt($scale, 90), 1), '{bottom}' => nf(kastAt($scale, 10), 1))) . '</p>';
}
echo '</div>';
