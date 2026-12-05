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

$h         = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$playerId  = (int) ($player['playerId'] ?? 0);
$g         = $db->escape($game);
// (the same in page.php and Elo.plib: the ELO each level starts at)
$levels    = array(100, 501, 751, 901, 1051, 1201, 1351, 1531, 1751, 2001);
$placement = (int) pluginSetting($plugin, 'placement', 0);

if ($playerId <= 0 || (int) ($player['hideranking'] ?? 0)) {
    return null;
}

// The season that runs, and his line in it
$db->query("SELECT MAX(season) FROM hlstats_Elo_Seasons WHERE startTime <= UNIX_TIMESTAMP()");
$season = max(1, (int) ($db->fetch_row()[0] ?? 1));
$db->query("SELECT elo, matches, wins, draws, losses, streak, bestStreak, peak, form FROM hlstats_Elo_Players WHERE playerId = $playerId AND game = '$g' AND season = $season");
$mine = $db->fetch_array();
if ($mine && (int) $mine['matches'] <= 0) {
    $mine = null;
}

// His seasons before it, the last first: his ELO history. (A season has no line of his until his first match in it.)
$past = array();
$db->query("SELECT season, elo, matches, wins FROM hlstats_Elo_Players WHERE playerId = $playerId AND game = '$g' AND season < $season AND matches > 0 ORDER BY season DESC");
while ($row = $db->fetch_array()) {
    $past[] = $row;
}
if (!$mine && !$past) {
    // No rated match yet: where ELO is played in his game (a rated server, a ladder), his part says so, so that the
    // page of every player of the game has it in the same place. Nothing in a game without ELO.
    $db->query("SELECT 1 FROM hlstats_Elo_Servers AS r JOIN hlstats_Servers AS s ON s.serverId = r.serverId WHERE s.game = '$g' LIMIT 1");
    $played = $db->num_rows() > 0;
    if (!$played) {
        $db->query("SELECT 1 FROM hlstats_Elo_Players WHERE game = '$g' LIMIT 1");
        $played = $db->num_rows() > 0;
    }
    if (!$played) {
        return null;
    }
    $note  = $placement ? t('elo.placement.note', array('{of}' => $placement)) : '';
    $none  = '<span class="elo-muted">' . $h(t('elo.player.none')) . '</span>';
    if ($place === 'summary') {
        return array('lines' => array(array(t('elo.th.elo'), $none, $note)));
    }
    $lines = array(array(t('elo.th.elo'), $none));
    if ($placement) {
        $lines[] = array(t('elo.placement.hidden'), $h(t('elo.placement.of', array('{n}' => 0, '{of}' => $placement))), $note);
    }
    return array(
        'title' => t('elo.title'),
        'note'  => t('elo.season', array('{n}' => $season)),
        'link'  => array(t('elo.profile.more'), pluginLink($plugin, array('game' => $game, 'player' => $playerId))),
        'lines' => $lines,
    );
}

$levelOf = function ($elo) use ($levels) {
    $is = 1;
    foreach ($levels as $i => $from) {
        $is = $elo >= $from ? $i + 1 : $is;
    }
    return $is;
};
$badgeOf    = fn($elo) => '<span class="elo-level elo-l' . $levelOf($elo) . ' is-small">' . $levelOf($elo) . '</span>';
$seasonLink = fn($n) => pluginLink($plugin, array('game' => $game) + ($n !== $season ? array('season' => $n) : array()) + array('player' => $playerId));
// His medal in a season that ended: gold, silver or bronze when he finished in the first three of its ladder (as many
// players as had more ELO, and one), nothing else
$medal   = require __DIR__ . '/medal.php';
$medalIn = function ($n, $elo) use ($db, $g, $placement, $medal) {
    $db->query("
        SELECT COUNT(*)
        FROM hlstats_Elo_Players AS e JOIN hlstats_Players AS p ON p.playerId = e.playerId
        WHERE e.game = '$g' AND e.season = " . (int) $n . " AND e.matches >= $placement AND p.hideranking = 0 AND e.elo > " . (int) $elo . "
    ");
    $rank = (int) $db->fetch_row()[0] + 1;
    return $medal($rank, t('elo.medal', array('{rank}' => $rank, '{n}' => (int) $n)), true);
};
// A season of his history (one that ended): his medal, its level and ELO, or how far his placement went (his ELO was not
// shown then), to him on the ladder of that season
$history = function ($row) use ($h, $badgeOf, $seasonLink, $placement, $medalIn) {
    $n    = (int) $row['season'];
    $done = (int) $row['matches'] >= $placement;
    $won  = $done ? $medalIn($n, (int) $row['elo']) : '';
    return array(
        t('elo.season', array('{n}' => $n)),
        ($won !== '' ? $won . ' ' : '') . '<a href="' . $h($seasonLink($n)) . '">' . ($done ? $badgeOf((int) $row['elo']) . ' ' . nf($row['elo'])
            : $h(t('elo.placement.hidden')) . ' &middot; ' . $h(t('elo.placement.of', array('{n}' => (int) $row['matches'], '{of}' => $placement)))) . '</a>',
        t('elo.profile.tip', array('{season}' => $n, '{matches}' => (int) $row['matches'], '{winrate}' => round(100 * $row['wins'] / $row['matches']))),
    );
};

// No match in this season yet: what he did before it, in a line (his last season with an ELO shown, else his last
// season) or in a card (his last three seasons)
if (!$mine) {
    if ($place === 'summary') {
        $last = $past[0];
        foreach ($past as $row) {
            if ((int) $row['matches'] >= $placement) {
                $last = $row;
                break;
            }
        }
        list(, $value, $tip) = $history($last);
        return array('lines' => array(
            array(t('elo.th.elo'), $value . ' &middot; ' . $h(t('elo.season', array('{n}' => (int) $last['season']))), $tip),
        ));
    }
    return array(
        'title' => t('elo.title'),
        'note'  => t('elo.profile.none', array('{n}' => $season)),
        'link'  => array(t('elo.profile.more'), $seasonLink($season)),
        'lines' => array_map($history, array_slice($past, 0, 3)),
    );
}

$elo     = (int) $mine['elo'];
$matches = (int) $mine['matches'];
$shown   = $matches >= $placement;
$link    = $seasonLink($season);
$winrate = round(100 * $mine['wins'] / $matches);

// His level, and his rank among the players of the ladder (as many as have more ELO, and one)
$level = $levelOf($elo);
$badge = $badgeOf($elo);
$rank  = $of = 0;
if ($shown) {
    $db->query("
        SELECT SUM(e.elo > $elo), COUNT(*)
        FROM hlstats_Elo_Players AS e JOIN hlstats_Players AS p ON p.playerId = e.playerId
        WHERE e.game = '$g' AND e.season = $season AND e.matches >= $placement AND p.hideranking = 0
    ");
    list($above, $of) = array_map('intval', $db->fetch_row());
    $rank = $above + 1;
}
$rankOf = '#' . nf($rank) . ' ' . $h(t('elo.rank.of', array('{of}' => nf($of))));
$inPlacement = $h(t('elo.placement.of', array('{n}' => $matches, '{of}' => $placement)));

// In Statistics Summary: a line
if ($place === 'summary') {
    $value = $shown
        ? '<a href="' . $h($link) . '">' . $badge . ' ' . nf($elo) . '</a> &middot; ' . $rankOf
        : '<a href="' . $h($link) . '">' . $h(t('elo.placement')) . '</a> &middot; ' . $inPlacement;
    return array('lines' => array(
        array(t('elo.th.elo'), $value, t('elo.profile.tip', array('{season}' => $season, '{matches}' => $matches, '{winrate}' => $winrate))),
    ));
}

// A card
$lines = array();
if ($shown) {
    $next    = $levels[$level] ?? null;
    $lines[] = array(t('elo.th.level'), $badge, $next ? t('elo.next.level', array('{points}' => $next - $elo, '{level}' => $level + 1)) : t('elo.top.level'));
    $lines[] = array(t('elo.th.elo'), nf($elo));
    $lines[] = array(t('elo.th.rank'), $rankOf);
    $lines[] = array(t('elo.th.peak'), nf($mine['peak']));
} else {
    $lines[] = array(t('elo.placement'), $inPlacement, t('elo.placement.note', array('{of}' => $placement)));
}
$form = '';
foreach (str_split(substr((string) $mine['form'], -5)) as $letter) {
    $form .= in_array($letter, array('W', 'L', 'D'), true) ? '<i class="elo-' . strtolower($letter) . '">' . $h(t('elo.' . strtolower($letter))) . '</i>' : '';
}
$streak  = (int) $mine['streak'];
$lines[] = array(t('elo.th.matches'), nf($matches), (int) $mine['wins'] . ' ' . t('elo.w') . ' · ' . (int) $mine['draws'] . ' ' . t('elo.d') . ' · ' . (int) $mine['losses'] . ' ' . t('elo.l'));
$lines[] = array(t('elo.th.winrate'), $winrate . '%');
if ($form !== '') {
    $lines[] = array(t('elo.th.form'), '<span class="elo-form">' . $form . '</span>');
}
$lines[] = array(t('elo.streak'), $streak ? abs($streak) . ' ' . $h(t($streak > 0 ? 'elo.w' : 'elo.l')) : '0', t('elo.streak.best', array('{n}' => (int) $mine['bestStreak'])));
// and his last seasons before this one
foreach (array_slice($past, 0, 3) as $row) {
    $lines[] = $history($row);
}

return array(
    'title' => t('elo.title'),
    'note'  => t('elo.season', array('{n}' => $season)),
    'link'  => array(t('elo.profile.more'), $link),
    'lines' => $lines,
);
