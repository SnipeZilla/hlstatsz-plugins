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

// The games of the servers ELO rates (its settings): its link is in the Hub menu of those games only. Every game while
// its tables are not made yet (its page says so).
$result = $db->query("SELECT DISTINCT s.game FROM hlstats_Elo_Servers AS e JOIN hlstats_Servers AS s ON s.serverId = e.serverId", false);
if (!$result) {
    return null;
}
$games = array();
while ($row = $db->fetch_row($result)) {
    $games[] = $row[0];
}
return $games;
