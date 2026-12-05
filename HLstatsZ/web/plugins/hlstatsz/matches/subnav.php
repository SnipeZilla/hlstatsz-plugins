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

require_once __DIR__ . '/includes/match.php';

$matchView = !empty($_GET['t']) || !empty($_GET['m']) ? 'one' : (is_string($_GET['view'] ?? null) ? $_GET['view'] : '');
$matchNav  = array(
    array(mt('nav.home'), '?mode=matches', $matchView === ''),
    array(mt('nav.past'), '?mode=matches&view=past', $matchView === 'past'),
);
if (matchInstalled() && matchEnabled() && matchCanCreate(matchUser())) {
    $matchNav[] = array(mt('nav.new'), '?mode=matches&view=new', $matchView === 'new');
}

return $matchNav;
