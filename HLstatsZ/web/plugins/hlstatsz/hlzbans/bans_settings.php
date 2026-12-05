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

if ($auth->userdata['acclevel'] < 100) {
    die ('Access denied!');
}

/*
 * The settings of the HLZBans plugin (admin.php), kept in its settings (banconfig.php):
 * - Ban databases: where the databases of SourceBans and AMXBans are, on the MySQL server of HLstatsZ, a database and
 *   the prefix of its tables each. When a database or its tables do not exist yet, this page creates them
 *   (bansdb.php).
 * - Report and appeal: where players report a player and appeal a ban, a forum thread, a Discord channel... The
 *   Banned Players page of HLstatsZ links to the second one too while the plugin is on.
 * The link of the bans pages in the top menu is put there, and given its position, in Manage Plugins.
 */

require_once __DIR__ . '/bansdb.php';

// (a form of this page carries the token of the plugins too: admin.php drops what is posted without it)
$token   = $_SESSION['bansset_token'] ??= bin2hex(random_bytes(16));
$tokenOk = is_string($_POST['bans_token'] ?? null) && hash_equals($token, $_POST['bans_token']);

echo '<div class="panel">';

$h    = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
$code = fn($s) => '<code>' . $h($s) . '</code>';

// Where a ban database is, as the admin gives it: its name ('' for none: off) and the prefix of its tables
if (($_POST['bans_do'] ?? '') === 'save' && is_string($_POST['bans_kind'] ?? null) && isset(BANS_DBS[$_POST['bans_kind']])) {
    $kind   = $_POST['bans_kind'];
    $title  = BANS_DBS[$kind]['title'];
    $name   = is_string($_POST['bans_db'] ?? null) ? trim($_POST['bans_db']) : '';
    $prefix = is_string($_POST['bans_prefix'] ?? null) ? trim($_POST['bans_prefix']) : '';
    $prefix = $prefix !== '' ? $prefix : BANS_WHERE[$kind]['default'];
    $fail   = '';
    if (!$tokenOk) {
        $fail = 'This form has expired. Open the page again.';
    } elseif ($name !== '' && !banDbNameOk($name)) {
        $fail = "$title: a database name is 1 to 64 letters, digits, _ or -.";
    } elseif (!banDbNameOk($prefix, true)) {
        $fail = "$title: a prefix is 1 to 32 letters, digits or _.";
    }
    if ($fail !== '') {
        message('warning', $h($fail));
    } elseif (!pluginSettingSave($plugin, BANS_WHERE[$kind]['db'], $name) || !pluginSettingSave($plugin, BANS_WHERE[$kind]['prefix'], $prefix)) {
        message('warning', $h("$title: the settings could not be saved."));
    } else {
        $saved = array($kind, $name === '');
    }
}

// Where players report a player and appeal a ban: an address each ('' for none), as HLstats Settings takes them
$linkTitles = array('report' => 'Report a player', 'appeal' => 'Appeal a ban');
if (($_POST['bans_do'] ?? '') === 'links') {
    $fail = $tokenOk ? '' : 'This form has expired. Open the page again.';
    $urls = array();
    foreach ($linkTitles as $which => $title) {
        $urls[$which] = is_string($_POST["bans_{$which}_url"] ?? null) ? trim($_POST["bans_{$which}_url"]) : '';
        if ($fail === '' && $urls[$which] !== '' && !siteUrlOk($urls[$which])) {
            $fail = "$title: a full address (https://…) or one on this site (/forum/), without spaces or quotes, 128 characters at most.";
        }
    }
    if ($fail !== '') {
        message('warning', $h($fail) . ' Nothing was saved.');
    } elseif (!pluginSettingSave($plugin, 'report_url', $urls['report']) || !pluginSettingSave($plugin, 'appeal_url', $urls['appeal'])) {
        message('warning', 'Report a player and Appeal a ban: the settings could not be saved.');
    } else {
        message('success', 'Report a player and Appeal a ban: saved.');
    }
}

// The ban databases, seen over a connection of their own; SourceBans needs a first admin when its admins table is new
$needsOwner = fn($s) => $s['kind'] === 'sb' && ($s['state'] !== 'partial' || in_array('admins', $s['missing'], true));
list($link) = sqlConnect();
$dbs        = array();
foreach (array_keys(BANS_DBS) as $kind) {
    $dbs[$kind] = bansDbInspect($kind, $link);
}
if (isset($saved)) {
    list($kind, $off) = $saved;
    $title = BANS_DBS[$kind]['title'];
    message('success', $h($off ? "$title is off: no database is set for it."
        : (in_array($dbs[$kind]['state'], array('nodb', 'empty', 'partial'), true) ? "$title: saved. It is not installed there yet: its Install button is below."
        : ($dbs[$kind]['state'] === 'ok' ? "$title: saved. It is installed there." : "$title: saved. See below what its database holds."))));
}

// The owner offered: the admin signed in with Steam, else the first Steam admin of config.php
$me = (string) ($_SESSION['ID64'] ?? '');
if ($me === '' && defined('STEAM_ADMIN') && !empty(STEAM_ADMIN)) {
    $me = (string) ((array) STEAM_ADMIN)[0];
}
$ownerIn     = is_string($_POST['bans_owner'] ?? null) ? trim($_POST['bans_owner']) : $me;
$ownerNameIn = is_string($_POST['bans_owner_name'] ?? null) ? trim($_POST['bans_owner_name']) : 'Owner';

if (($_POST['bans_do'] ?? '') === 'create' && is_string($_POST['bans_kind'] ?? null) && isset($dbs[$_POST['bans_kind']])) {
    $state = $dbs[$_POST['bans_kind']];
    $title = BANS_DBS[$state['kind']]['title'];
    $owner = array('authid' => '', 'name' => '');
    $fail  = '';
    if (!$tokenOk) {
        $fail = 'This form has expired. Open the page again.';
    } elseif (!in_array($state['state'], array('nodb', 'empty', 'partial'), true)) {
        $fail = "$title: there is nothing to create any more.";
    } elseif ($needsOwner($state)) {
        $owner = array('authid' => (string) amxSteamId($ownerIn), 'name' => $ownerNameIn);
        if ($owner['authid'] === '') {
            $fail = "$title owner: enter a Steam ID (7656119…, STEAM_0:1:23456 or [U:1:46913]).";
        } elseif ($owner['name'] === '' || mb_strlen($owner['name']) > 64 || strpos($owner['name'], "'") !== false || strcasecmp($owner['name'], 'CONSOLE') === 0) {
            $fail = "$title owner: a name of 1 to 64 characters, without an apostrophe, other than CONSOLE.";
        }
    }
    if ($fail !== '') {
        message('warning', $h($fail));
    } else {
        $done = bansDbCreate($state, $link, $owner, (string) $auth->username);
        if (!$done['ok']) {
            message('warning', $h("$title: " . $done['error']));
        } else {
            $count = count($done['created']);
            $what  = $done['database'] ? 'The database ' . $code($state['name']) . " and its $count tables were created"
                : ($state['state'] === 'partial' ? ($count === 1 ? 'The missing table was' : "The $count missing tables were") . ' created in '
                    . $code($state['name']) . ': ' . $h(implode(', ', $done['created']))
                : "$count tables were created in " . $code($state['name']));
            $who   = $done['owner'] ? ' ' . $h($owner['name']) . ' (' . $h($owner['authid']) . ') is its owner: sign in with Steam to manage it on the bans pages.' : '';
            $next  = $state['kind'] === 'sb'
                ? 'Your servers\' SourceBans plugin must use this database with the prefix ' . $code($state['prefix'])
                    . ': DatabasePrefix in addons/sourcemod/configs/sourcebans/sourcebans.cfg and the "sourcebans" entry of databases.cfg (SourceBans++), or Database and Prefix in the SourceBans settings of HLstatsZ-Classics (CS2). Add the servers on the bans pages: Admin &rsaquo; Servers.'
                : 'Your GoldSrc servers\' AMXBans plugin must use this database: amx_sql_host, amx_sql_user, amx_sql_pass and amx_sql_db in addons/amxmodx/configs/sql.cfg, and amx_sql_prefix ' . $code($state['prefix'])
                    . ' in amxbans.cfg. It adds each server when it starts; admins and RCON passwords are set in Plugins &rsaquo; HLZBans &rsaquo; AMXBans.';
            // One element: the message box lays out its children in a row
            message('success', "<div>$title: $what.$who<br>$next The MySQL user of the plugin must be allowed to connect from the game servers.</div>");
            $dbs[$state['kind']] = bansDbInspect($state['kind'], $link);
        }
    }
}
if ($link) {
    mysqli_close($link);
}

/**
 * The status of a ban database, and its form when something can be created.
 */
$status = function (array $s) use ($h, $code, $needsOwner, $token, $ownerIn, $ownerNameIn, $plugin, $db) {
    $def   = BANS_DBS[$s['kind']];
    $title = $def['title'];
    $n     = count(bansDbTables($s['kind']));
    $named = $code($s['prefix'] . '_bans') . ', ' . $code($s['prefix'] . '_' . ($s['kind'] === 'sb' ? 'admins' : 'amxadmins')) . '&hellip;';
    // A prefix that ends with _ gets one more: sb_ names them sb__bans, not sb_bans
    $twice = substr($s['prefix'], -1) === '_'
        ? ' <div class="hlstats-amx-muted">&#9888;&#65039; Its tables are named ' . $code($s['prefix'] . '_bans') . ': the prefix gets its own _ ('
            . $code(rtrim($s['prefix'], '_')) . ' gives ' . $code(rtrim($s['prefix'], '_') . '_bans') . '). Your game servers must use the same prefix.</div>'
        : '';
    switch ($s['state']) {
        case 'unset':
            return '<span class="hlstats-amx-muted">Off. To install ' . $title . ', enter a database for it, a new one (' . ($s['kind'] === 'sb' ? 'sourcebans' : 'amxbans')
                . ') or ' . $code($db->db_name) . ', HLstatsZ\'s own, and save: its Install button then shows here.</span>';
        case 'invalid':
            return '&#9888;&#65039; ' . $code($s['name']) . ' &middot; prefix ' . $code($s['prefix']) . ': <span class="hlstats-amx-muted">letters, digits and _ only (and - in a database name).</span>';
        case 'connect':
            return '&#9888;&#65039; <span class="hlstats-amx-muted">the database server does not answer.</span>';
        case 'noaccess':
            return '&#9888;&#65039; ' . $code($s['name']) . ' <span class="hlstats-amx-muted">DB_USER of config.php has no rights on this database: give it all rights on it (in your hosting panel).</span>';
        case 'elsewhere':
            return '&#9888;&#65039; ' . $code($s['name']) . " has $title tables with the prefix " . implode(' and ', array_map($code, $s['others'])) . ', not ' . $code($s['prefix'])
                . ': save ' . $code($s['others'][0]) . ' as its prefix.';
        case 'clash':
            return '&#9888;&#65039; ' . $code($s['name']) . ' has tables with the prefix ' . $code($s['prefix']) . " that are not $title's ("
                . implode(', ', array_map(fn($t) => $code($s['prefix'] . '_' . $t), $s['present'])) . '): save another prefix.';
        case 'ok':
            return '&#9989; Installed in ' . $code($s['name']) . ": its $n tables, $named"
                . ($s['kind'] === 'amx' ? ' &middot; <a href="' . $h(pluginAdminLink($plugin, array('view' => 'amx'))) . '">its admins and servers</a>' : '') . $twice;
    }
    // nodb, empty, partial: what is missing, and the form that creates it
    if ($s['state'] === 'nodb') {
        $text     = '&#9888;&#65039; Not installed: the database ' . $code($s['name']) . ' does not exist.';
        $button   = "Install $title: create the database and its $n tables";
        $question = "Install $title: create the database {$s['name']} and its $n tables?";
    } elseif ($s['state'] === 'empty') {
        $text     = '&#9888;&#65039; Not installed: ' . $code($s['name']) . " has no $title tables with the prefix " . $code($s['prefix']) . '.';
        $button   = "Install $title: create its $n tables";
        $question = "Install $title: create its $n tables in {$s['name']}?";
    } else {
        $missing  = count($s['missing']);
        $text     = '&#9888;&#65039; ' . $code($s['name']) . ' &middot; prefix ' . $code($s['prefix']) . ": $missing of $n tables missing ("
            . $h(implode(', ', $s['missing'])) . ').';
        $button   = $missing === 1 ? 'Install the missing table' : "Install the $missing missing tables";
        $question = ($missing === 1 ? "Install the missing $title table" : "Install the $missing missing $title tables") . " in {$s['name']}? The tables there are left as they are.";
    }
    $form = '<form method="post" class="hlstats-bansdb-create" action="' . $h(pluginAdminLink($plugin))
        . '" onsubmit="return confirm(' . $h(json_encode($question)) . ')">'
        . '<input type="hidden" name="bans_do" value="create"><input type="hidden" name="bans_token" value="' . $h($token) . '">'
        . '<input type="hidden" name="plugin_token" value="' . pluginToken() . '">'
        . '<input type="hidden" name="bans_kind" value="' . $h($s['kind']) . '">';
    if ($needsOwner($s)) {
        $form .= '<label>Owner <input type="text" name="bans_owner" value="' . $h($ownerIn) . '" placeholder="Steam ID" size="20" spellcheck="false"></label>'
            . '<label>named <input type="text" name="bans_owner_name" value="' . $h($ownerNameIn) . '" maxlength="64" size="12"></label>';
    }
    $form .= '<button type="submit" class="hlstats-btn is-primary is-small">' . $button . '</button></form>'
        . '<div class="hlstats-amx-muted">From sql/' . $def['file'] . ' of the plugin: tables named ' . $named . ', the prefix and _, as the plugins of the game servers name them.'
        . ($needsOwner($s) ? ' The owner, you with your Steam ID, manages SourceBans on the bans pages.' : '') . '</div>';
    return $text . $form . $twice;
};
/**
 * Where a ban database is: its form (its name and the prefix of its tables).
 */
$settings = function ($kind) use ($h, $code, $token, $plugin) {
    $where = banDb($kind);
    return '<form method="post" class="hlstats-bansdb-set" action="' . $h(pluginAdminLink($plugin)) . '">'
        . '<input type="hidden" name="bans_do" value="save"><input type="hidden" name="bans_token" value="' . $h($token) . '">'
        . '<input type="hidden" name="plugin_token" value="' . pluginToken() . '">'
        . '<input type="hidden" name="bans_kind" value="' . $h($kind) . '">'
        . '<label>Database <input type="text" name="bans_db" value="' . $h($where['name']) . '" maxlength="64" placeholder="none: off" spellcheck="false" autocomplete="off"></label>'
        . '<label>Prefix <input type="text" name="bans_prefix" value="' . $h($where['prefix']) . '" maxlength="32" spellcheck="false" autocomplete="off"></label>'
        . '<button type="submit" class="hlstats-btn is-small">Save</button></form>';
};
$options = $g_options['scripturl'] . '?mode=admin&task=';
?>
<div class="hlstats-admin-note">
    The bans pages show the bans of SourceBans and of AMXBans (GoldSrc servers), read from their databases.
    Their link in the top menu, and its position, are in <a href="<?= $h($options . 'plugins') ?>">Manage Plugins</a>.
</div>
<div class="hlstats-admin-propgroup">
<b>Ban databases</b>
<div class="responsive-table">
<table class="responsive-task hlstats-bansdb">
<tbody>
<tr>
    <td class="left">SourceBans:</td>
    <td class="left"><?= $settings('sb') ?><div class="hlstats-bansdb-state"><?= $status($dbs['sb']) ?></div></td>
</tr>
<tr>
    <td class="left">AMXBans:</td>
    <td class="left"><?= $settings('amx') ?><div class="hlstats-bansdb-state"><?= $status($dbs['amx']) ?></div></td>
</tr>
</tbody>
</table>
</div>
<p class="hlstats-amx-muted">A database on the MySQL server of HLstatsZ (<?= $h($db->db_name) ?>, HLstatsZ's own, will do), and the
    prefix of its tables (sb for sb_bans&hellip;, amx for amx_bans&hellip;). With no database, that ban system is off. To install one,
    enter its database and save: when the database or its tables don't exist yet, its Install button creates them; what exists is
    never changed.</p>
</div>
<div class="hlstats-admin-propgroup">
<b>Report and appeal</b>
<form method="post" class="hlstats-bans-links" action="<?= $h(pluginAdminLink($plugin)) ?>">
<input type="hidden" name="bans_do" value="links"><input type="hidden" name="bans_token" value="<?= $h($token) ?>">
<input type="hidden" name="plugin_token" value="<?= pluginToken() ?>">
<div class="responsive-table">
<table class="responsive-task hlstats-bansdb">
<tbody>
<tr>
    <td class="left">&#128681; Report a player:</td>
    <td class="left"><input type="text" name="bans_report_url" value="<?= $h(is_string($_POST['bans_report_url'] ?? null) ? $_POST['bans_report_url'] : banLink('report')) ?>" maxlength="128"
        placeholder="https://discord.gg/&hellip; or a forum thread" spellcheck="false" autocomplete="off">
        <div class="hlstats-amx-muted">Where players report a player: a forum thread, a Discord channel&hellip; Shown in the <b>Your status</b>
        card of the bans pages.</div></td>
</tr>
<tr>
    <td class="left">&#9878;&#65039; Appeal a ban:</td>
    <td class="left"><input type="text" name="bans_appeal_url" value="<?= $h(is_string($_POST['bans_appeal_url'] ?? null) ? $_POST['bans_appeal_url'] : banLink('appeal')) ?>" maxlength="128"
        placeholder="https://discord.gg/&hellip; or a forum thread" spellcheck="false" autocomplete="off">
        <div class="hlstats-amx-muted">Where players appeal a ban: under an active ban or comm block of the bans pages, on the Banned
        Players page, and in the kick message of a ban given from HLstatsZ when it fits.</div></td>
</tr>
</tbody>
</table>
</div>
<p class="hlstats-amx-muted">Empty: no link.</p>
<div class="hlstats-admin-apply"><button type="submit" class="hlstats-btn is-small">Save</button></div>
</form>
</div>
</div>
