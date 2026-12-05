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
 * The bans pages: the bans, comm blocks and servers of SourceBans (Source and CS2 servers) and of AMXBans (GoldSrc
 * servers), read from their databases (Ban databases, in the settings of the plugin: banconfig.php), with their
 * admin pages for the SourceBans admins signed in with Steam. hlstats.php?mode=hlzbans&task=<page>; without a page,
 * the dashboard.
 * The links above them are subnav.php's, the search field of the header search.php's.
 */

global $db;

// GeoIP2 (vendor/ of the site), for the flags of the bans by their IP (sbFlagByIP())
if (file_exists(dirname(__DIR__, 3) . '/vendor/autoload.php')) {
	require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
}

require_once __DIR__ . '/sourcebans_functions.php';
require_once __DIR__ . '/sourcebans_admin.php';
require_once __DIR__ . '/sourcebans_amx.php';   // AMXBans (GoldSrc), when its database is set

// The lists come from SourceBans and AMXBans (GoldSrc servers); SourceBans' tables are named without their database:
// it is the page's database meanwhile, and HLstatsZ's again after the page, whatever happens there
if (sbOn()) {
	$db->select_db(sbDbName());
}
try {
	if (!sbOn() && !sbAmx()) {
		printSectionTitle('SourceBans');
		echo '<p class="sb-empty">' . t('hlzbans.unavailable') . '</p>';
		return;
	}

	$task = is_string($_GET['task'] ?? null) ? $_GET['task'] : '';

	if (!is_ajax()) {
		sbDetailsScript();

		// The tools of the SourceBans admins signed in with Steam (their menu is subnav.php's), and kick, ban and unban
		// on AMXBans servers for their admins (sbAmxRights)
		$adminPages = sbAdminPages();
		$amxRights  = sbAmxRights();
		if ($adminPages || $amxRights['servers']) {
			sbAdminScript();
		}
		if ($adminPages) {
			sbBanDialogs();
		}
		if ($amxRights['servers']) {
			sbAmxDialogs();
		}
	}

	$sbTasks = array(
		'sourcebans_servers',
		'sourcebans_bans',
		'sourcebans_comms',
		'sourcebans_blocked',
		'sourcebans_details',
		'sourcebans_status',
		'sourcebans_search',
		'admin_api',
	);
	// Comm blocks and the log of blocked joins are SourceBans' alone: without them (AMXBans alone, comm blocks turned
	// off in SourceBans) those pages show the dashboard instead
	if (!sbComms()) {
		$sbTasks = array_diff($sbTasks, array('sourcebans_comms'));
	}
	if (!sbOn()) {
		$sbTasks = array_diff($sbTasks, array('sourcebans_blocked'));
	}

	if (isset(SB_ADMIN_PAGES[$task])) {
		if (!sbAdmin()) {
			printSectionTitle('SourceBans Admin');
			echo '<p class="sb-empty">Sign in with Steam as a SourceBans admin to use this page.</p>';
		} elseif (!isset(sbAdminPages()[$task])) {
			printSectionTitle('SourceBans Admin');
			echo '<p class="sb-empty">Your admin rights do not include this page.</p>';
		} else {
			include __DIR__ . "/$task.php";
		}
	} elseif ($task && in_array($task, $sbTasks, true)) {
		include __DIR__ . "/$task.php";
	} else {
		include __DIR__ . '/sourcebans_home.php';
	}
} finally {
	$db->select_db(DB_NAME);
}
