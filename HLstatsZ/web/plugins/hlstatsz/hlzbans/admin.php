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
 * The settings of the HLZBans plugin, in the admin panel (Plugins > HLZBans): its ban databases, and where players
 * report and appeal (bans_settings.php) and, once AMXBans' is set, the admins and servers of the GoldSrc servers
 * (tools_amxadmins.php, &view=amx).
 */

require_once __DIR__ . '/banconfig.php';

$amxSet = amxDbName() !== '';
$view   = $amxSet && ($_GET['view'] ?? '') === 'amx' ? 'amx' : 'bans';

if ($amxSet) {
    echo '<nav class="sb-admin-tabs">';
    foreach (array('bans' => 'Settings', 'amx' => 'AMXBans admins and servers') as $tab => $title) {
        echo '<a href="' . htmlspecialchars(pluginAdminLink($plugin, $tab === 'amx' ? array('view' => 'amx') : array())) . '" class="hlstats-btn'
           . ($tab === $view ? ' is-active' : '') . '">' . $title . '</a>';
    }
    echo '</nav>';
}

include __DIR__ . ($view === 'amx' ? '/tools_amxadmins.php' : '/bans_settings.php');
