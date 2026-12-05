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

/*
 * The chip of the plugin under the name of a player on his page, next to his karma: an active ban of SourceBans or
 * AMXBans on his Steam ID, a permanent one first, else the one that ends last, linked to its details. No chip without
 * one. Whether it may change the karma (In good standing not shown then; Banned by HLstatsZ stays) is the admin's
 * choice in Manage Plugins.
 */

require_once __DIR__ . '/banconfig.php';
if ($steamid64 === '' || (sbDbName() === '' && amxDbName() === '')) {
	return null;
}

require_once __DIR__ . '/sourcebans_functions.php';
require_once __DIR__ . '/sourcebans_admin.php';
require_once __DIR__ . '/sourcebans_amx.php';

// A real account only: bots get the base SteamID64 (account 0)
$ids = sbSteamIds($steamid64);
if (!$ids || (!sbOn() && !sbAmx())) {
	return null;
}

// Active as on the bans pages: not lifted, and permanent or not over yet. SourceBans' part of the list names its tables
// without their database: it is the page's database meanwhile.
$now = time();
if (sbOn()) {
	$db->select_db(sbDbName());
}
try {
	$db->query("
		SELECT src, bid, ends, length, reason
		FROM " . sbAllBans() . "
		WHERE authid IN (" . sbSteamMatch($ids) . ") AND RemoveType IS NULL AND (length = 0 OR ends > $now)
		ORDER BY length = 0 DESC, ends DESC
		LIMIT 1
	", false);
	$ban = $db->fetch_array() ?: null;
} finally {
	$db->select_db(DB_NAME);
}
if (!$ban) {
	return null;
}

$permanent = (int) $ban['length'] === 0;
$reason    = trim((string) $ban['reason']);
return array(
	'class' => $permanent ? 'red' : 'orange',
	'label' => $permanent ? t('hlzbans.standing.permanent') : t('hlzbans.standing.until', array('{date}' => sbDay($ban['ends']))),
	'tip'   => $reason !== '' ? $reason : t('hlzbans.no.reason'),
	'url'   => sbDetailsUrl(sbBanType($ban), $ban['bid']),
);
