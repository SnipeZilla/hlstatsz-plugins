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
 * The links under the top menu on the bans pages: the dashboard, the servers, the bans and the comm blocks (SourceBans'
 * alone: none with AMXBans alone, nor when SourceBans has them off), and the Admin menu of a SourceBans admin signed
 * in with Steam: the admin pages his rights open (sbAdminPages()).
 */

require_once __DIR__ . '/sourcebans_functions.php';
require_once __DIR__ . '/sourcebans_admin.php';
require_once __DIR__ . '/sourcebans_amx.php';

$sbTask = is_string($_GET['task'] ?? null) ? $_GET['task'] : '';
$sbNav  = array(
	array(t('hlzbans.nav.dashboard'), pluginLink($plugin), $sbTask === ''),
	array(t('hlzbans.nav.servers'), pluginLink($plugin, array('task' => 'sourcebans_servers')), $sbTask === 'sourcebans_servers'),
	array(t('hlzbans.nav.bans'), pluginLink($plugin, array('task' => 'sourcebans_bans')), $sbTask === 'sourcebans_bans'),
);
if (sbComms()) {
	$sbNav[] = array(t('hlzbans.nav.comms'), pluginLink($plugin, array('task' => 'sourcebans_comms')), $sbTask === 'sourcebans_comms');
}

// SourceBans' admins are read in its database, the page's database meanwhile (sbAdmin())
if (sbOn()) {
	$db->select_db(sbDbName());
	try {
		$sbAdmin = array();
		foreach (sbAdminPages() as $page => $title) {
			$sbAdmin[] = array($title, pluginLink($plugin, array('task' => $page)), $sbTask === $page);
		}
	} finally {
		$db->select_db(DB_NAME);
	}
	if ($sbAdmin) {
		$sbNav[] = array('Admin', $sbAdmin);
	}
}

return $sbNav;
