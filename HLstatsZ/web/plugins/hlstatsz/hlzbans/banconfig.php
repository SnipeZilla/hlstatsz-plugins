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
 * The settings of the plugin (Plugins > HLZBans) the pages read:
 * - where the ban databases are, on the MySQL server of HLstatsZ (sb_db and sb_prefix, amx_db and amx_prefix);
 * - where players report a player and appeal a ban (report_url, appeal_url): a forum thread, a Discord channel...
 */

// Their settings, and the prefix of their tables when none is given
const BANS_WHERE = array(
    'sb'  => array('db' => 'sb_db', 'prefix' => 'sb_prefix', 'default' => 'sb'),
    'amx' => array('db' => 'amx_db', 'prefix' => 'amx_prefix', 'default' => 'amx'),
);

/**
 * Whether a name can be the one of a ban database (letters, digits, _ and -), or of the prefix of its tables (letters,
 * digits and _), as the settings take them.
 */
function banDbNameOk($name, $prefix = false)
{
    return preg_match($prefix ? '/^[A-Za-z0-9_]{1,32}$/' : '/^[A-Za-z0-9_-]{1,64}$/', (string) $name) === 1;
}

/**
 * Where a ban database is, 'sb' (SourceBans) or 'amx' (AMXBans): array('name' => its database, '' when it is not set,
 * 'prefix' => the one of its tables). Read on each call: the settings page changes them.
 */
function banDb($kind)
{
    $where = BANS_WHERE[$kind];
    // (the plugin is the folder this file is in)
    $plugin = pluginLoad(basename(__DIR__));
    $name   = $plugin ? (string) pluginSetting($plugin, $where['db']) : '';
    $prefix = $plugin ? (string) pluginSetting($plugin, $where['prefix']) : '';
    return array(
        'name'   => banDbNameOk($name) ? $name : '',
        'prefix' => banDbNameOk($prefix, true) ? $prefix : $where['default'],
    );
}

/** The SourceBans database ('' when it is not set). */
function sbDbName()
{
    return banDb('sb')['name'];
}

/** The prefix of the SourceBans tables: sb for sb_bans... */
function sbPrefix()
{
    return banDb('sb')['prefix'];
}

/**
 * Where players report a player ('report') or appeal a ban ('appeal'): an address, '' for none. Not escaped.
 */
function banLink($which)
{
    $plugin = pluginLoad(basename(__DIR__));
    return $plugin ? trim((string) pluginSetting($plugin, $which . '_url')) : '';
}

/** The AMXBans database ('' when it is not set). */
function amxDbName()
{
    return banDb('amx')['name'];
}

/** The prefix of the AMXBans tables: amx for amx_bans... */
function amxPrefix()
{
    return banDb('amx')['prefix'];
}

// Read once now, from HLstatsZ's database: the pages of the plugin make the SourceBans database theirs meanwhile
// (page.php, subnav.php, standing.php), where there is no hlstats_Plugin_Settings to read them from
if (pluginLoad(basename(__DIR__))) {
    pluginSettings(pluginLoad(basename(__DIR__)));
}
