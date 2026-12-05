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
 * The search field of the header on the bans pages: it finds a player's bans and comm blocks (sourcebans_search.php),
 * all of them or the ones "type" asks when SourceBans has comm blocks; bans only without them.
 */

require_once __DIR__ . '/sourcebans_functions.php';

$panel = '';
if (sbComms()) {
	$panel .= '<div class="hlstats-search-row">'
		. '<label for="sbSearchType">' . t('hlzbans.search.show') . '</label>'
		. getSelect('type', array('all' => t('hlzbans.search.all'), 'bans' => t('hlzbans.search.bans'), 'comms' => t('hlzbans.search.comms')),
			in_array($_GET['type'] ?? '', array('bans', 'comms'), true) ? $_GET['type'] : 'all', 'sbSearchType')
		. '</div>';
}
$panel .= '<p class="sb-search-hint">' . t('hlzbans.search.hint') . '</p>';

return array(
	'params'      => array('task' => 'sourcebans_search'),
	'placeholder' => t('hlzbans.search.find'),
	'value'       => ($_GET['task'] ?? '') === 'sourcebans_search' && is_string($_GET['q'] ?? null) ? $_GET['q'] : '',
	'panel'       => $panel,
);
