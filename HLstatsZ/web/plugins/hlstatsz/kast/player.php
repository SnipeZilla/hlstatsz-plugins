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

// KAST on the page of a player: a line or two in Statistics Summary, or a card. For one without a counted round: the
// same part, that says so, so that the page of every player has it in the same place.
require_once __DIR__ . '/lib.php';

$h        = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$playerId = (int) ($player['playerId'] ?? 0);
// (nothing before its side on the daemon ever ran: Kast.plib says what the settings are)
if ($playerId <= 0 || (int) ($player['hideranking'] ?? 0) || !kastReady() || !pluginSettingsDeclared($plugin)) {
    return null;
}
$g = $db->escape($game);
$db->query("SELECT * FROM hlstats_Kast_Players WHERE playerId = $playerId AND game = '$g'");
$mine = $db->fetch_array();
if (!$mine || !(int) $mine['rounds']) {
    $none = '<span class="kast-muted">' . $h(t('kast.player.none')) . '</span>';
    if ($place === 'summary') {
        return array('lines' => array(array(t('kast.th.kast'), $none, t('kast.th.kast.tip'))));
    }
    return array(
        'title' => t('kast.title'),
        'note'  => t('kast.rounds.n', array('{n}' => 0)),
        'link'  => array(t('kast.card.more'), pluginLink($plugin, array('game' => $game, 'player' => $playerId))),
        'lines' => array(
            array(t('kast.th.kast'), $none, t('kast.th.kast.tip')),
            array(t('kast.th.rank'), $h(t('kast.rank.from', array('{n}' => nf(kastSetting($plugin, 'min_rounds'))))), ''),
        ),
    );
}

$min    = kastSetting($plugin, 'min_rounds');
$days   = kastSetting($plugin, 'days');
$rounds = (int) $mine['rounds'];
$pct    = kastPct($mine['kast'], $rounds);
$scale  = kastScale($game, $min);
$ranked = $rounds >= $min;
$link   = pluginLink($plugin, array('game' => $game, 'player' => $playerId));
$rank   = $ranked ? '#' . nf(kastRank($game, $min, $mine['kast'], $rounds)) . ' ' . $h(t('kast.rank.of', array('{of}' => nf(count($scale))))) : '';
$tip    = t('kast.card.tip', array('{kast}' => nf($mine['kast']), '{rounds}' => nf($rounds)));

// In Statistics Summary: KAST, and the ADR where the hits were logged
if ($place === 'summary') {
    $lines = array(array(t('kast.th.kast'), '<a href="' . $h($link) . '">' . kastValue($pct, $scale) . '</a>' . ($rank !== '' ? ' &middot; ' . $rank : ''), $tip));
    if ((int) $mine['dmgRounds']) {
        $lines[] = array(t('kast.th.adr'), kastAdr($mine['damage'], $mine['dmgRounds']), t('kast.th.adr.tip'));
    }
    return array('lines' => $lines);
}

// A card
$letters = '';
foreach (array('k' => 'kRounds', 'a' => 'aRounds', 's' => 'sRounds', 't' => 'tRounds') as $letter => $col) {
    $letters .= '<span class="kast-chip kast-chip-' . $letter . '" data-tooltip="' . $h(t("kast.letter.$letter")) . '">' . strtoupper($letter) . ' ' . nf(kastPct($mine[$col], $rounds)) . '%</span>';
}
$lines   = array();
$better  = kastBetter($scale, $pct);
$lines[] = array(t('kast.th.kast'), kastValue($pct, $scale), $tip);
$lines[] = $ranked
    ? array(t('kast.th.rank'), $rank, $better !== null && count($scale) >= 5 ? t('kast.better', array('{pct}' => (int) floor($better))) : '')
    : array(t('kast.th.rank'), $h(t('kast.rank.from', array('{n}' => $min - $rounds))), '');
$lines[] = array(t('kast.th.split'), '<span class="kast-chips">' . $letters . '</span>', t('kast.player.split.note'));
$lines[] = array(t('kast.th.rounds'), nf($rounds));
if ((int) $mine['dmgRounds']) {
    $lines[] = array(t('kast.th.adr'), kastAdr($mine['damage'], $mine['dmgRounds']), t('kast.th.adr.tip'));
}
$lines[] = array(t('kast.th.assists'), nf($mine['assists']) . ((int) $mine['flashAssists'] ? ' <small class="kast-muted">' . $h(t('kast.flash', array('{n}' => nf($mine['flashAssists'])))) . '</small>' : ''));
$lines[] = array(t('kast.th.trades'), nf($mine['tradeKills']), t('kast.th.trades.tip'));
$lines[] = array(t('kast.th.streak'), nf($mine['bestStreak']), t('kast.streak.now', array('{n}' => nf($mine['streak']))));

// The last days, and his sides
$db->query("SELECT SUM(rounds), SUM(kast) FROM hlstats_Kast_Daily WHERE playerId = $playerId AND game = '$g' AND day >= CURDATE() - INTERVAL " . ($days - 1) . " DAY");
list($lately, $latelyKast) = array_map('intval', $db->fetch_row() ?: array(0, 0));
if ($lately) {
    $then  = kastPct($latelyKast, $lately);
    $trend = $then - $pct;
    $lines[] = array(t('kast.card.days', array('{n}' => $days)), nf($then, 1) . '% <small class="' . ($trend >= 0 ? 'kast-up' : 'kast-down') . '">'
        . ($trend >= 0 ? '+' : '&minus;') . nf(abs($trend), 1) . '</small>', t('kast.rounds.n', array('{n}' => nf($lately))));
}
$db->query("
    SELECT s.side, s.rounds, s.kast, t.name FROM hlstats_Kast_Sides AS s LEFT JOIN hlstats_Teams AS t ON t.game = s.game AND t.code = s.side
    WHERE s.playerId = $playerId AND s.game = '$g' AND s.rounds > 0 ORDER BY s.rounds DESC LIMIT 2
");
$sides = array();
while ($row = $db->fetch_array()) {
    $sides[] = $h($row['name'] ?? $row['side']) . ' ' . nf(kastPct($row['kast'], $row['rounds'])) . '%';
}
if (count($sides) > 1) {
    $lines[] = array(t('kast.player.sides'), implode(' &middot; ', $sides));
}
if ((int) $mine['mvps']) {
    $lines[] = array(t('kast.th.mvps'), nf($mine['mvps']), t('kast.th.mvps.tip'));
}

return array(
    'title' => t('kast.title'),
    'note'  => t('kast.rounds.n', array('{n}' => nf($rounds))),
    'link'  => array(t('kast.card.more'), $link),
    'lines' => $lines,
);
