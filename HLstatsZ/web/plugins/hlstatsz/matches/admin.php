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

require_once __DIR__ . '/includes/match_tournament.php';
require_once __DIR__ . '/includes/match_announce.php';
require_once INCLUDE_PATH . '/class_rcon.php';

$h       = 'matchH';
$self    = pluginAdminLink($plugin);
$token   = pluginToken();
$posted  = is_string($_POST['match_do'] ?? null) ? $_POST['match_do'] : '';
$now     = time();

echo '<div class="panel match">';

$db->query("SHOW TABLES LIKE 'hlstats_Matches'");
if ($db->num_rows() < 1 || !matchInstalled()) {
    message('warning', 'The tables of Matches are not in the database. They are made when the plugin is switched on (<a href="?mode=admin&amp;task=plugins">Plugins &rsaquo; Manage Plugins</a>).');
    echo '</div>';
    return;
}

// The tables of the announcements, for a database that ran update 93 before they were in it
foreach (announceInstall() as $line) {
    message('success', 'Announcements: ' . $h($line) . '.');
}
// The hours of the servers and the pause, for a database that ran update 93 before they were in it
foreach (matchHoursInstall() as $line) {
    message('success', 'Matches: ' . $h($line) . '.');
}

if ($posted !== '' && !pluginTokenOk()) {
    message('warning', 'This form has expired. Open the page again.');
    $posted = '';
}

/**
 * Writes a setting of the matches: match_create is the setting create (the pages read them, and the daemon reads
 * enabled).
 */
$setOption = fn($key, $value) => pluginSettingSave($plugin, preg_replace('/^match_/', '', $key), (string) $value);

// Maps offered to be added to the list of a game: game => names, and where they come from: game => 'played' (the
// maps HLstatsZ has seen played) or 'rcon' (the maps the servers of the game have, asked over RCON)
$offer     = array();
$offerFrom = array();

/**
 * The maps a server has, asked over RCON ("maps *"): names without .bsp, or a string (why there are none).
 * Counter-Strike 2 lists no maps this way: its maps come from the workshop.
 */
$rconMaps = function (array $server) use ($db) {
    $db->query("
        SELECT COALESCE(g.realgame, s.game) AS realgame, COALESCE(sc.value, gd.value, '') AS engine
        FROM hlstats_Servers AS s
        LEFT JOIN hlstats_Games AS g ON g.code = s.game
        LEFT JOIN hlstats_Servers_Config AS sc ON sc.serverId = s.serverId AND sc.parameter = 'GameEngine'
        LEFT JOIN hlstats_Games_Defaults AS gd ON gd.code = COALESCE(g.realgame, s.game) AND gd.parameter = 'GameEngine'
        WHERE s.serverId = " . (int) $server['serverId']);
    $row = $db->fetch_array() ?: array('realgame' => '', 'engine' => '');
    // The classic HL1 mods are GoldSrc whatever GameEngine says (as Tools > RCON console)
    $goldsrc = $row['engine'] === '1' || in_array($row['realgame'], array('cstrike', 'tfc', 'dod', 'ns', 'valve'), true);
    $rcon    = new Rcon($server['address'], $server['port'], $server['rcon_password'], $goldsrc);
    $output  = $rcon->execute('maps *');
    if ($output === false) {
        return $rcon->error !== '' ? $rcon->error : 'no answer';
    }
    // A map a line: "PENDING:   (fs) cp_badlands" (TF2 and the other Source games, with or without .bsp),
    // "de_dust2.bsp" (GoldSrc). Lines of other words ("-------------", "Dir: maps/…") are not maps.
    preg_match_all('#^[ \t]*(?:PENDING:[ \t]*)?(?:\([a-z]+\)[ \t]*)?(?:maps/)?([A-Za-z0-9_\-\.]{1,64}?)(?:\.bsp)?[ \t]*$#mi', $output, $m);
    $maps = array();
    foreach ($m[1] as $map) {
        if (preg_match('/[A-Za-z]/', $map) && preg_match(MATCH_MAP_PATTERN, $map)) {
            $maps[strtolower($map)] = $map;
        }
    }
    return array_values($maps);
};

switch ($posted) {

    // The switch: the daemon reads the setting enabled once a minute. Paused, it is off for the daemon and the pages
    // stay open, read only (the setting paused)
    case 'enable':
    case 'pause':
    case 'disable':
        $setOption('match_enabled', $posted === 'enable' ? '1' : '0');
        $setOption('match_paused', $posted === 'pause' ? '1' : '0');
        message('success', array(
            'enable'  => 'Matches are on: the daemon picks it up within a minute.',
            'pause'   => 'Matches are paused: the pages stay open to look at the tournaments and matches played, nothing can be set up, joined or changed, and no new match starts. A match that is being played goes to its end.',
            'disable' => 'Matches are off: the pages are closed and no new match starts. A match that is being played goes to its end.',
        )[$posted]);
        break;

    // The hours a server can be reserved: from[day][] and to[day][], times of the day (HH:MM)
    case 'hours':
    case 'hours_clear':
        $serverId = (int) ($_POST['server'] ?? 0);
        $db->query("SELECT name FROM hlstats_Servers WHERE serverId = $serverId");
        list($serverName) = $db->fetch_row() ?: array(null);
        if ($serverName === null) {
            message('warning', 'This server is gone.');
            break;
        }
        $minute = function ($value) {
            if (!is_string($value) || !preg_match('/^([01]?\d|2[0-4]):([0-5]\d)$/', trim($value), $m) || ($m[1] === '24' && $m[2] !== '00')) {
                return null;
            }
            return ((int) $m[1] * 60 + (int) $m[2]) % 1440;
        };
        $ranges = array();
        $bad    = 0;
        if ($posted === 'hours') {
            $from = is_array($_POST['from'] ?? null) ? $_POST['from'] : array();
            $to   = is_array($_POST['to'] ?? null) ? $_POST['to'] : array();
            foreach (MATCH_DAYS as $day => $dayName) {
                $starts = is_array($from[$day] ?? null) ? array_values($from[$day]) : array();
                $ends   = is_array($to[$day] ?? null) ? array_values($to[$day]) : array();
                foreach ($starts as $i => $start) {
                    $end = $ends[$i] ?? '';
                    if (trim((string) $start) === '' && trim((string) $end) === '') {
                        continue;   // an empty row: nothing, or a range taken out
                    }
                    $a = $minute($start);
                    $b = $minute($end);
                    if ($a === null || $b === null) {
                        $bad++;
                        continue;
                    }
                    $ranges["$day:$a"] = array($day, $a, $b);
                }
            }
        }
        $db->query("DELETE FROM hlstats_Match_ServerHours WHERE serverId = $serverId");
        foreach ($ranges as list($day, $a, $b)) {
            $db->query("INSERT INTO hlstats_Match_ServerHours (serverId, day, fromMinute, toMinute) VALUES ($serverId, $day, $a, $b)");
        }
        matchHoursPublish(true);
        if ($bad) {
            message('warning', $bad . ' range' . ($bad > 1 ? 's were' : ' was') . ' left out: give both its start and its end (HH:MM).');
        }
        message('success', $h(matchText($serverName)) . ($ranges
            ? ': matches can be played there ' . $h(matchHoursText(array_values($ranges))) . ' only.'
            : ': matches can be played there at any time.'));
        $openHours = $serverId;
        break;

    case 'perms':
        $int = fn($key, $min, $max) => max($min, min($max, (int) ($_POST[$key] ?? 0)));
        $setOption('match_create', $int('match_create', 0, 2));
        $setOption('match_min_playtime', $int('match_min_playtime', 0, 100000));
        $setOption('match_max_upcoming', $int('match_max_upcoming', 0, 50));
        $setOption('match_register', $int('match_register', 1, 2));
        $setOption('match_register_playtime', $int('match_register_playtime', 0, 100000));
        $setOption('match_book_ahead', $int('match_book_ahead', 1, 365));
        $setOption('match_purge_hours', $int('match_purge_hours', 0, 24 * 90));
        message('success', 'Permissions saved.');
        break;

    // Announcements: where a new tournament is posted, and how
    case 'announce_save':
    case 'announce_check':
        $text = fn($key, $max) => mb_substr(trim(str_replace("\r", '', is_string($_POST[$key] ?? null) ? $_POST[$key] : '')), 0, $max);
        $line = fn($key, $max) => matchClean($_POST[$key] ?? '', $max);
        $url  = function ($key) use ($line) {
            $value = $line($key, 255);
            return $value === '' || preg_match('#^https?://[^\s]+$#i', $value) ? $value : null;
        };
        $bad = array();
        $values = array(
            'mode'       => (string) max(0, min(2, (int) ($_POST['mode'] ?? 0))),
            'site_url'   => $url('site_url'),
            'xf_url'     => $url('xf_url'),
            'xf_user'    => ($n = (int) ($_POST['xf_user'] ?? 0)) > 0 ? (string) $n : '',
            'xf_node'    => ($n = (int) ($_POST['xf_node'] ?? 0)) > 0 ? (string) $n : '',
            'xf_prefix'  => (string) max(0, (int) ($_POST['xf_prefix'] ?? 0)),
            'xf_tags'    => $line('xf_tags', 255),
            'xf_title'   => $line('xf_title', 255),
            'xf_body'    => $text('xf_body', 10000),
            'dc_forum'   => empty($_POST['dc_forum']) ? '0' : '1',
            'dc_name'    => $line('dc_name', 80),
            'dc_mention' => $line('dc_mention', 200),
            'dc_color'   => preg_match('/^#?[0-9a-f]{6}$/i', $line('dc_color', 7)) ? '#' . ltrim($line('dc_color', 7), '#') : ANNOUNCE_DEFAULTS['dc_color'],
            'dc_body'    => $text('dc_body', 4000),
        );
        foreach (array('site_url' => 'The address of the site', 'xf_url' => 'The address of the forum') as $key => $label) {
            if ($values[$key] === null) {
                $bad[] = $label . ' is not an address (https://…).';
                unset($values[$key]);
            }
        }
        // The key and the webhook are not shown again: an empty field keeps them, the box forgets them
        $key = $line('xf_key', 128);
        if (!empty($_POST['xf_key_forget'])) {
            $values['xf_key'] = '';
        } elseif ($key !== '') {
            $values['xf_key'] = $key;
        }
        $hook = $line('dc_webhook', 255);
        if (!empty($_POST['dc_webhook_forget'])) {
            $values['dc_webhook'] = '';
        } elseif ($hook !== '') {
            if (announceWebhookOk($hook)) {
                $values['dc_webhook'] = $hook;
            } else {
                $bad[] = 'The Discord webhook is not one: copy it from the channel, Edit Channel › Integrations › Webhooks › Copy Webhook URL.';
            }
        }
        // A template left empty goes back to the one HLstatsZ comes with
        foreach (array('xf_title', 'xf_body', 'dc_body') as $template) {
            if (isset($values[$template]) && $values[$template] === '') {
                $values[$template] = ANNOUNCE_DEFAULTS[$template];
            }
        }
        foreach ($values as $name => $value) {
            announceSave($name, $value);
        }
        announceSettings(true);
        foreach ($bad as $error) {
            message('warning', $h($error));
        }
        if ($posted === 'announce_save') {
            message('success', 'Announcements saved.');
            break;
        }
        foreach (announceCheck(announceSettings()) as list($ok, $html)) {
            message($ok ? 'success' : 'warning', $html);
        }
        break;

    case 'admin_add':
        $steamId = matchSteamId($_POST['steam'] ?? '');
        $days    = max(0, min(365, (int) ($_POST['days'] ?? 0)));
        if ($steamId === null) {
            message('warning', 'This is not a Steam ID. Give it as STEAM_0:1:185674, as [U:1:371349], as 7656119… or as the address of a Steam profile (…/profiles/7656…).');
            break;
        }
        list(, $name) = matchPlayerName($steamId, '');
        $expires = $days ? $now + $days * 86400 : 0;
        $bypass  = empty($_POST['bypass']) ? 0 : 1;
        $db->query("
            INSERT INTO hlstats_Match_Admins (steamId, name, addedAt, expiresAt, bypassHours)
            VALUES ('" . $db->escape($steamId) . "', '" . $db->escape(mb_substr($name, 0, 64)) . "', $now, $expires, $bypass)
            ON DUPLICATE KEY UPDATE name = VALUES(name), expiresAt = VALUES(expiresAt), bypassHours = VALUES(bypassHours)
        ");
        message('success', $h($name) . ' is a match admin ' . ($days ? "for $days day" . ($days > 1 ? 's' : '') : 'for good') . '.');
        break;

    // A match admin who can book the servers outside their hours, or not
    case 'admin_hours':
        $steamId = is_string($_POST['steam'] ?? null) ? $_POST['steam'] : '';
        $bypass  = empty($_POST['bypass']) ? 0 : 1;
        $db->query("UPDATE hlstats_Match_Admins SET bypassHours = $bypass WHERE steamId = '" . $db->escape($steamId) . "'");
        message('success', $bypass ? 'This match admin can book the servers outside their hours.' : 'This match admin books the servers within their hours.');
        break;

    case 'admin_remove':
        $steamId = is_string($_POST['steam'] ?? null) ? $_POST['steam'] : '';
        $db->query("DELETE FROM hlstats_Match_Admins WHERE steamId = '" . $db->escape($steamId) . "'");
        message('success', 'Match admin removed.');
        break;

    case 'games':
        $db->query("DELETE FROM hlstats_Match_Games");
        foreach (is_array($_POST['game'] ?? null) ? $_POST['game'] : array() as $code) {
            if (is_string($code) && preg_match('/^[A-Za-z0-9_\-]{1,32}$/', $code)) {
                $db->query("INSERT IGNORE INTO hlstats_Match_Games (game) SELECT code FROM hlstats_Games WHERE code = '" . $db->escape($code) . "'");
            }
        }
        message('success', 'Games saved.');
        break;

    case 'servers':
        $db->query("DELETE FROM hlstats_Match_Servers");
        foreach (is_array($_POST['server'] ?? null) ? $_POST['server'] : array() as $id) {
            $db->query("INSERT IGNORE INTO hlstats_Match_Servers (serverId) SELECT serverId FROM hlstats_Servers WHERE serverId = " . (int) $id);
        }
        message('success', 'Servers saved.');
        break;

    // Maps typed in, or ticked in the list of the maps played
    case 'map_add':
        $code  = is_string($_POST['game'] ?? null) ? $_POST['game'] : '';
        $names = is_array($_POST['map'] ?? null) ? $_POST['map'] : preg_split('/[\s,;]+/', is_string($_POST['maps'] ?? null) ? $_POST['maps'] : '');
        $added = 0;
        $bad   = array();
        foreach ($names as $map) {
            $map = is_string($map) ? preg_replace('/\.bsp$/i', '', trim($map)) : '';
            if ($map === '') {
                continue;
            }
            if (!preg_match(MATCH_MAP_PATTERN, $map)) {
                $bad[] = $map;
                continue;
            }
            $db->query("
                INSERT INTO hlstats_Match_MapPool (game, map, enabled)
                SELECT code, '" . $db->escape($map) . "', 1 FROM hlstats_Games WHERE code = '" . $db->escape($code) . "'
                ON DUPLICATE KEY UPDATE enabled = 1
            ");
            $added += mysqli_affected_rows($db->link) > 0 ? 1 : 0;
        }
        if ($bad) {
            message('warning', 'Not map names (letters, digits, _ - . / only): ' . $h(implode(', ', $bad)));
        }
        if ($added || !$bad) {
            message('success', $added . ' map' . ($added === 1 ? '' : 's') . ' added.');
        }
        break;

    case 'map_remove':
        $db->query("
            DELETE FROM hlstats_Match_MapPool
            WHERE game = '" . $db->escape(is_string($_POST['game'] ?? null) ? $_POST['game'] : '') . "'
              AND map = '" . $db->escape(is_string($_POST['map'] ?? null) ? $_POST['map'] : '') . "'
        ");
        message('success', 'Map removed from the list. Tournaments already set up keep it.');
        break;

    case 'map_played':
        $code = is_string($_POST['game'] ?? null) ? $_POST['game'] : '';
        $db->query("SELECT map FROM hlstats_Maps_Counts WHERE game = '" . $db->escape($code) . "' AND map <> '' ORDER BY kills DESC LIMIT 300");
        $offer[$code] = array();
        while (list($map) = $db->fetch_row()) {
            if (preg_match(MATCH_MAP_PATTERN, $map)) {
                $offer[$code][] = $map;
            }
        }
        $offerFrom[$code] = 'played';
        if (!$offer[$code]) {
            message('warning', 'HLstatsZ has not seen a map played for this game yet.');
        }
        break;

    // The maps the servers of a game have, asked over RCON: the ones every server that takes part has
    case 'map_rcon':
        $code = is_string($_POST['game'] ?? null) ? $_POST['game'] : '';
        $db->query("
            SELECT s.serverId, s.name, s.address, s.port, s.rcon_password
            FROM hlstats_Match_Servers AS ms
            JOIN hlstats_Servers AS s ON s.serverId = ms.serverId
            WHERE s.game = '" . $db->escape($code) . "' AND s.rcon_password <> ''
            ORDER BY s.name, s.serverId
            LIMIT 8
        ");
        $asked = $db->fetch_row_set() ?: array();
        if (!$asked) {
            message('warning', 'No server of this game that takes part has an RCON password (Game Settings &rsaquo; Edit Servers).');
            break;
        }
        @set_time_limit(120);
        $lists  = array();
        $failed = array();
        foreach ($asked as $server) {
            $maps = $rconMaps($server);
            if (is_string($maps)) {
                $failed[] = $h(matchText($server['name'])) . ': ' . $h($maps);
            } elseif ($maps) {
                $lists[] = $maps;
            } else {
                $failed[] = $h(matchText($server['name'])) . ': no map in its answer';
            }
        }
        if ($failed) {
            $db->query("SELECT realgame FROM hlstats_Games WHERE code = '" . $db->escape($code) . "'");
            list($realgame) = $db->fetch_row() ?: array('');
            message('warning', 'Some servers gave no map list:<br>' . implode('<br>', $failed)
                . ($realgame === 'cs2' ? '<br><small>Counter-Strike 2 does not list its maps over RCON (they come from the workshop): pick from the maps played, or type them.</small>' : ''));
        }
        if (!$lists) {
            break;
        }
        // The maps of a match have to be on every server: the ones they all have, and how many the others are
        $all  = array_shift($lists);
        $some = $all;
        foreach ($lists as $list) {
            $all  = array_values(array_uintersect($all, $list, 'strcasecmp'));
            $some = array_values(array_unique(array_merge($some, $list)));
        }
        natcasesort($all);
        $offer[$code]     = array_values($all);
        $offerFrom[$code] = 'rcon';
        $only = count($some) - count($all);
        message('success', count($all) . ' map' . (count($all) === 1 ? '' : 's') . ' on ' . (count($lists) + 1 > 1 ? 'every one of the ' . (count($lists) + 1) . ' servers' : 'the server')
            . ($only > 0 ? ", $only more on some of them only (left out: a match can be played on any server of the tournament)" : '') . '.');
        break;
}

$matchState = matchMode();
matchHoursPublish();
$enabled    = $matchState === 'on';
$openHours  = $openHours ?? 0;

// Games, servers, maps, match admins
$db->query("SELECT g.code, g.name, mg.game IS NOT NULL AS picked FROM hlstats_Games AS g LEFT JOIN hlstats_Match_Games AS mg ON mg.game = g.code WHERE g.hidden = '0' ORDER BY g.name");
$games = $db->fetch_row_set() ?: array();
$picked = array();
foreach ($games as $game) {
    if ((int) $game['picked']) {
        $picked[$game['code']] = matchText($game['name']);
    }
}

$db->query("
    SELECT s.serverId, s.name, s.address, s.port, s.game, s.rcon_password <> '' AS rcon, ms.serverId IS NOT NULL AS picked, g.name AS gameName
    FROM hlstats_Servers AS s
    LEFT JOIN hlstats_Match_Servers AS ms ON ms.serverId = s.serverId
    LEFT JOIN hlstats_Games AS g ON g.code = s.game
    ORDER BY g.name, s.name, s.serverId
");
$servers = $db->fetch_row_set() ?: array();

$pools = array();
$db->query("SELECT game, map FROM hlstats_Match_MapPool WHERE enabled = 1 ORDER BY game, map");
foreach ($db->fetch_row_set() ?: array() as $row) {
    $pools[$row['game']][] = $row['map'];
}

$db->query("SELECT steamId, name, addedAt, expiresAt, bypassHours FROM hlstats_Match_Admins ORDER BY name, steamId");
$admins = $db->fetch_row_set() ?: array();

$db->query("SELECT state, COUNT(*) AS n FROM hlstats_Tournaments GROUP BY state");
$counts = array('registration' => 0, 'running' => 0, 'finished' => 0, 'cancelled' => 0);
foreach ($db->fetch_row_set() ?: array() as $row) {
    $counts[$row['state']] = (int) $row['n'];
}

// What is missing before players can set up and play a tournament
$serversOf = array();
$noRcon    = 0;
foreach ($servers as $server) {
    if ((int) $server['picked'] && isset($picked[$server['game']])) {
        $serversOf[$server['game']] = ($serversOf[$server['game']] ?? 0) + 1;
        $noRcon += (int) $server['rcon'] ? 0 : 1;
    }
}
// The games that have a server taking part with an RCON password: their maps can be asked for
$rconOf = array();
foreach ($servers as $server) {
    if ((int) $server['picked'] && (int) $server['rcon']) {
        $rconOf[$server['game']] = true;
    }
}
$todo = array();
if (!$picked) {
    $todo[] = 'Pick the games tournaments can be set up for.';
}
foreach ($picked as $code => $name) {
    if (empty($serversOf[$code])) {
        $todo[] = $h($name) . ': pick a server that can be reserved.';
    }
    if (empty($pools[$code])) {
        $todo[] = $h($name) . ': add maps to its list.';
    }
}
if ($noRcon) {
    $todo[] = $noRcon . ' server' . ($noRcon > 1 ? 's that take part have' : ' that takes part has') . ' no RCON password: the daemon cannot change the map, nor announce the match there (Game Settings &rsaquo; Edit Servers).';
}

$form = function ($do, array $fields = array(), $class = 'match-admin-form') use ($h, $self, $token) {
    $html = '<form method="post" action="' . $h($self) . '" class="' . $class . '">'
          . '<input type="hidden" name="match_do" value="' . $do . '"><input type="hidden" name="plugin_token" value="' . $token . '">';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . $h($name) . '" value="' . $h($value) . '">';
    }
    return $html;
};
$option = fn($value, $label, $current) => '<option value="' . $value . '"' . ((int) $current === $value ? ' selected' : '') . '>' . $label . '</option>';
?>
<div class="match-card match-switch is-<?= $matchState ?>">
    <div>
        <b>Matches are <?= $matchState ?></b>
        <p class="match-muted"><?= array(
            'on'     => 'Players set up tournaments and register on the Matches pages; the daemon starts the matches at their time, counts their points and writes their results.',
            'paused' => 'The Matches pages stay open, read only: everybody can look at the tournaments and matches played, but nobody can set one up, register or change anything, and the daemon starts no match. Nothing is deleted while paused.',
            'off'    => 'The public pages are closed and the daemon starts no match. Set things up below, then switch them on; the daemon picks it up within a minute. To keep the pages of the matches played open, pause instead.',
        )[$matchState] ?></p>
        <p class="match-muted">
            <?= $counts['registration'] ?> open for registration &middot; <?= $counts['running'] ?> running &middot; <?= $counts['finished'] ?> finished
            <?php if ($matchState !== 'off'): ?>&middot; <a href="<?= $h($g_options['scripturl'] . '?mode=matches') ?>" target="_blank">Open the Matches pages</a><?php endif; ?>
        </p>
    </div>
    <div class="match-switch-buttons">
        <?php if ($matchState !== 'on'): ?>
        <?= $form('enable', array(), '') ?><button type="submit" class="hlstats-btn is-primary">Switch on</button></form>
        <?php endif; ?>
        <?php if ($matchState !== 'paused'): ?>
        <?= $form('pause', array(), '') ?><button type="submit" class="hlstats-btn" title="Keep the pages open, read only">Pause</button></form>
        <?php endif; ?>
        <?php if ($matchState !== 'off'): ?>
        <?= $form('disable', array(), '') ?><button type="submit" class="hlstats-btn">Switch off</button></form>
        <?php endif; ?>
    </div>
</div>

<?php if ($todo): ?>
<div class="hlstats-admin-note"><b>Still to do:</b><ul style="margin:6px 0 0;padding-left:20px"><li><?= implode('</li><li>', $todo) ?></li></ul></div>
<?php endif; ?>

<div class="match-card">
    <b>Permissions</b>
    <p class="match-muted">Players sign in with Steam on the site. You, and the match admins below, can always set up a tournament and manage every one of them.</p>
    <?= $form('perms', array(), 'match-admin-form match-perms') ?>
        <fieldset>
            <legend>Setting up a tournament</legend>
            <label>Who else can set one up
                <select name="match_create">
                    <?= $option(0, 'Nobody else', matchOption('match_create')) ?>
                    <?= $option(1, 'Signed-in players with enough hours played', matchOption('match_create')) ?>
                    <?= $option(2, 'Any signed-in player', matchOption('match_create')) ?>
                </select>
            </label>
            <label>Hours played, on all games
                <input type="number" name="match_min_playtime" value="<?= matchOption('match_min_playtime') ?>" min="0" max="100000">
            </label>
            <label>Tournaments not over, per player (0: no limit)
                <input type="number" name="match_max_upcoming" value="<?= matchOption('match_max_upcoming', 1) ?>" min="0" max="50">
            </label>
            <small>The hours and the limit are for these players only: you and the match admins set up as many as you like.</small>
        </fieldset>
        <fieldset>
            <legend>Registering into a team</legend>
            <label>Who can register
                <select name="match_register">
                    <?= $option(2, 'Any signed-in player', matchOption('match_register', 2)) ?>
                    <?= $option(1, 'Players HLstatsZ has seen on your servers', matchOption('match_register', 2)) ?>
                </select>
            </label>
            <label>Hours played, on all games
                <input type="number" name="match_register_playtime" value="<?= matchOption('match_register_playtime') ?>" min="0" max="100000">
            </label>
        </fieldset>
        <fieldset>
            <legend>Servers and clean-up</legend>
            <label>A tournament starts at most (days ahead)
                <input type="number" name="match_book_ahead" value="<?= matchOption('match_book_ahead', 30) ?>" min="1" max="365">
            </label>
            <label>Delete the tournaments not played, or not finished, after
                <select name="match_purge_hours">
                    <?php foreach (array(0 => 'Never', 6 => '6 hours', 12 => '12 hours', 24 => '1 day', 48 => '2 days', 72 => '3 days', 168 => '7 days', 336 => '14 days', 720 => '30 days') as $hours => $label): ?>
                    <?= $option($hours, $label, matchOption('match_purge_hours', 0)) ?>
                    <?php endforeach; ?>
                </select>
            </label>
            <small>Deleted: cancelled tournaments, ones whose start time has passed, and running ones where nothing was played for that long. Finished tournaments are kept.</small>
        </fieldset>
        <button type="submit" class="hlstats-btn is-primary">Save</button>
    </form>
</div>

<?php /* ---- Announcements ---- */ ?>
<?php
// Announcements: the settings
$ann      = announceSettings();
$annForum = announceForumReady($ann);
$annDc    = announceDiscordReady($ann);
?>
<div class="match-card" id="announce">
    <b>Announcements: forum and Discord</b>
    <p class="match-muted">A new tournament is posted as a thread of your XenForo forum and as a message on Discord. Its page shows both as its
        discussion, so everybody finds the thread and the message of that tournament from it. Its organiser can write a note on the form that goes
        into the post. When a post fails, the tournament says so to who manages it, with a button to post it again.</p>
    <?= $form('announce_save', array(), 'match-admin-form match-perms match-announce') ?>
        <fieldset>
            <legend>When</legend>
            <label>Post new tournaments
                <select name="mode">
                    <?php foreach (ANNOUNCE_MODES as $value => $label): ?>
                    <?= $option($value, $label, (int) $ann['mode']) ?>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Address of the site (optional)
                <input type="text" name="site_url" value="<?= $h($ann['site_url']) ?>" maxlength="255" placeholder="https://snipezilla.com/hlstatsz/hlstats.php">
            </label>
            <small>The posts link to the page of the tournament. Leave the address empty and it is the one this page is opened with
                (<?= $h(announceAbsolute($g_options['scripturl'])) ?>).</small>
        </fieldset>
        <fieldset>
            <legend>XenForo forum <?= $annForum ? '<span class="match-tag is-ok">ready</span>' : '<span class="match-tag">not set up</span>' ?></legend>
            <label>Address of the forum
                <input type="text" name="xf_url" value="<?= $h($ann['xf_url']) ?>" maxlength="255" placeholder="https://snipezilla.com/community">
            </label>
            <label>API key
                <input type="password" name="xf_key" value="" maxlength="128" autocomplete="new-password" placeholder="<?= $ann['xf_key'] !== '' ? 'saved: leave empty to keep it' : 'Setup › API keys › Add API key' ?>">
            </label>
            <?php if ($ann['xf_key'] !== ''): ?><label class="match-check"><span><input type="checkbox" name="xf_key_forget" value="1"> forget the key</span></label><?php endif; ?>
            <label>Post as user ID
                <input type="number" name="xf_user" value="<?= $h($ann['xf_user']) ?>" min="0" placeholder="1">
            </label>
            <label>Forum ID
                <input type="number" name="xf_node" value="<?= $h($ann['xf_node']) ?>" min="0" placeholder="12">
            </label>
            <label>Thread prefix ID
                <input type="number" name="xf_prefix" value="<?= (int) $ann['xf_prefix'] ?>" min="0">
            </label>
            <label>Tags
                <input type="text" name="xf_tags" value="<?= $h($ann['xf_tags']) ?>" maxlength="255" placeholder="tournament, {game}">
            </label>
            <small>In XenForo, Setup › API keys › Add API key: a <b>super user key</b>, with the scopes <code>thread:write</code> and
                <code>thread:read</code>, and <code>node:read</code> and <code>user:read</code> for the check below. The user ID is the account
                the threads are posted by (a bot account, or yours). The forum ID is the number in the address of Events &amp; Tournaments
                (…/forums/events-tournaments.<b>12</b>/). Prefix and tags are optional.</small>
            <label class="is-wide">Title of the thread
                <input type="text" name="xf_title" value="<?= $h($ann['xf_title']) ?>" maxlength="255">
            </label>
            <label class="is-wide">Message (BBCode)
                <textarea name="xf_body" rows="12" maxlength="10000"><?= $h($ann['xf_body']) ?></textarea>
            </label>
        </fieldset>
        <fieldset>
            <legend>Discord <?= $annDc ? '<span class="match-tag is-ok">ready</span>' : '<span class="match-tag">not set up</span>' ?></legend>
            <label>Webhook
                <input type="password" name="dc_webhook" value="" maxlength="255" autocomplete="new-password" placeholder="<?= $ann['dc_webhook'] !== '' ? 'saved: leave empty to keep it' : 'https://discord.com/api/webhooks/…' ?>">
            </label>
            <?php if ($ann['dc_webhook'] !== ''): ?><label class="match-check"><span><input type="checkbox" name="dc_webhook_forget" value="1"> forget the webhook</span></label><?php endif; ?>
            <label>Posted by (name)
                <input type="text" name="dc_name" value="<?= $h($ann['dc_name']) ?>" maxlength="80" placeholder="the name of the webhook">
            </label>
            <label>Mention
                <input type="text" name="dc_mention" value="<?= $h($ann['dc_mention']) ?>" maxlength="200" placeholder="@here or <@&amp;role ID>">
            </label>
            <label>Colour
                <input type="color" name="dc_color" value="<?= $h($ann['dc_color']) ?>">
            </label>
            <label class="match-check"><span><input type="checkbox" name="dc_forum" value="1"<?= (int) $ann['dc_forum'] ? ' checked' : '' ?>> the channel is a forum channel: each tournament is a post of its own</span></label>
            <small>In Discord, Edit Channel › Integrations › Webhooks › New Webhook › Copy Webhook URL. The message links to the forum thread when
                there is one ({forum_url}). The mention is the only thing that pings: what players typed never does.</small>
            <label class="is-wide">Message (Discord Markdown)
                <textarea name="dc_body" rows="12" maxlength="4000"><?= $h($ann['dc_body']) ?></textarea>
            </label>
        </fieldset>
        <fieldset>
            <legend>What the templates can hold</legend>
            <div class="match-placeholders">
                <?php foreach (ANNOUNCE_PLACEHOLDERS as $code => $label): ?>
                <span><code><?= $h($code) ?></code> <?= $h($label) ?></span>
                <?php endforeach; ?>
            </div>
            <small>A line with a placeholder that has nothing to show is left out: no "Prize:" line without a prize, no quote without a note.
                Empty a template and save to get the one HLstatsZ comes with back.</small>
        </fieldset>
        <div class="match-bar">
            <button type="submit" class="hlstats-btn is-primary">Save</button>
            <button type="submit" class="hlstats-btn" name="match_do" value="announce_check">Save and check (posts nothing)</button>
        </div>
    </form>
</div>

<div class="match-card">
    <b>Match admins</b>
    <p class="match-muted">Players who set up tournaments and manage everybody's (accept and move players, decide a match, cancel), without being admins of HLstatsZ. For good, or for a number of days: for the weekend of an event, say.
        <b>Any hours</b>: they can also book the servers outside the hours below (to test, say). The admins of HLstatsZ (this panel, and the Steam
        admins of config.php) always can: the form of a tournament warns them, and lets them go on.</p>
    <?php if ($admins): ?>
    <div class="responsive-table">
    <table class="responsive-task match-table">
        <thead><tr><th class="left">Player</th><th class="left">Steam ID</th><th class="left">Until</th><th class="left">Any hours</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($admins as $admin):
            $over = (int) $admin['expiresAt'] > 0 && (int) $admin['expiresAt'] <= $now;
        ?>
        <tr>
            <td class="left"><?= $h($admin['name']) ?></td>
            <td class="left"><code><?= $h(matchSteam2($admin['steamId'])) ?></code></td>
            <td class="left"><?= (int) $admin['expiresAt'] ? ($over ? '<span class="match-tag is-warn">ended</span> ' : '') . date('M j, Y H:i', (int) $admin['expiresAt']) : 'for good' ?></td>
            <td class="left"><?= $form('admin_hours', array('steam' => $admin['steamId']), 'match-inline') ?>
                <label class="match-check"><span><input type="checkbox" name="bypass" value="1" onchange="this.form.submit()"<?= (int) $admin['bypassHours'] ? ' checked' : '' ?>> outside the server hours</span></label>
                <noscript><button type="submit" class="hlstats-btn is-small">Save</button></noscript></form></td>
            <td><?= $form('admin_remove', array('steam' => $admin['steamId']), 'match-inline') ?><button type="submit" class="hlstats-btn is-small is-danger">Remove</button></form></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?= $form('admin_add') ?>
        <label>Steam ID or profile address
            <input type="text" name="steam" placeholder="STEAM_0:1:185674 or https://steamcommunity.com/profiles/7656…" maxlength="120" required>
        </label>
        <label>For
            <select name="days">
                <option value="0">good</option>
                <option value="1">1 day</option>
                <option value="3">3 days</option>
                <option value="7">7 days</option>
                <option value="30">30 days</option>
            </select>
        </label>
        <label class="match-check"><span><input type="checkbox" name="bypass" value="1"> any hours</span></label>
        <button type="submit" class="hlstats-btn">Add</button>
    </form>
</div>

<div class="match-grid">
    <div class="match-card">
        <b>Games</b>
        <p class="match-muted">The games a tournament can be set up for.</p>
        <?= $form('games', array(), '') ?>
            <div class="match-admin-grid">
                <?php foreach ($games as $game): ?>
                <label><input type="checkbox" name="game[]" value="<?= $h($game['code']) ?>"<?= (int) $game['picked'] ? ' checked' : '' ?>> <?= matchGameHtml($game['code']) ?></label>
                <?php endforeach; ?>
            </div>
            <p style="margin:10px 0 0"><button type="submit" class="hlstats-btn">Save games</button></p>
        </form>
    </div>
    <div class="match-card">
        <b>Servers</b>
        <p class="match-muted">The servers teams can reserve for their matches. A server is held from the start of a match to its end; the rest of the time it is a public server as usual.</p>
        <?= $form('servers', array(), '') ?>
            <div class="match-admin-grid">
                <?php foreach ($servers as $server): ?>
                <label>
                    <input type="checkbox" name="server[]" value="<?= (int) $server['serverId'] ?>"<?= (int) $server['picked'] ? ' checked' : '' ?>>
                    <span><?= $h(matchText($server['name'])) ?>
                        <small><?= $h(matchText($server['gameName'] ?? $server['game'])) ?> &middot; <?= $h($server['address'] . ':' . $server['port']) ?><?= (int) $server['rcon'] ? '' : ' &middot; <span class="match-tag is-warn">no RCON password</span>' ?></small>
                    </span>
                </label>
                <?php endforeach; ?>
                <?php if (!$servers): ?><span class="match-muted">No server yet.</span><?php endif; ?>
            </div>
            <p style="margin:10px 0 0"><button type="submit" class="hlstats-btn">Save servers</button></p>
        </form>
    </div>
</div>

<?php
/* ---- The hours of the servers: when each one can be reserved ---- */
$hoursOf = matchServerHours();
$inPlay  = array_filter($servers, fn($server) => (int) $server['picked']);
// The times of a range, every 15 minutes ('' for none; a time saved off the quarter is kept)
$clockOptions = function ($current) {
    $html = '<option value=""></option>';
    $list = range(0, 1425, 15);
    if ($current !== null && !in_array($current, $list, true)) {
        $list[] = $current;
        sort($list);
    }
    foreach ($list as $minute) {
        $html .= '<option value="' . matchClock($minute) . '"' . ($current === $minute ? ' selected' : '') . '>' . matchClock($minute) . '</option>';
    }
    return $html;
};
// A range on the bar of its day, and what runs past midnight on the bar of the next day: day => list of [from, to]
$bars = function (array $ranges) {
    $bars = array_fill_keys(array_keys(MATCH_DAYS), array());
    foreach ($ranges as list($day, $a, $b)) {
        if ($b > $a) {
            $bars[$day][] = array($a, $b);
            continue;
        }
        $bars[$day][] = array($a, 1440);
        if ($b > 0) {
            $bars[$day % 7 + 1][] = array(0, $b);
        }
    }
    return $bars;
};
?>
<div class="match-card" id="hours">
    <b>When the servers can be reserved</b>
    <p class="match-muted">The servers are shared with everybody: give each one the hours in the week matches can be played there. A tournament is set up,
        and a match is given a time, only when its whole slot fits in them. A server without hours can be reserved at any time.
        Hours are in the time of the web server: <b><?= $h(date_default_timezone_get()) ?></b> (now <?= date('D H:i T') ?>); players see them in their own.</p>
    <?php if (!$inPlay): ?>
    <p class="match-muted">Pick the servers that take part first.</p>
    <?php endif; ?>
    <?php foreach ($inPlay as $server):
        $id     = (int) $server['serverId'];
        $ranges = $hoursOf[$id] ?? array();
        $byDay  = array_fill_keys(array_keys(MATCH_DAYS), array());
        foreach ($ranges as $range) {
            $byDay[$range[0]][] = $range;
        }
        $week   = $bars($ranges);
    ?>
    <details class="match-hours-server"<?= $id === $openHours ? ' open' : '' ?>>
        <summary>
            <span class="match-hours-title"><?= $h(matchText($server['name'])) ?> <small class="match-muted"><?= $h(matchText($server['gameName'] ?? $server['game'])) ?></small></span>
            <span class="match-hours-week" aria-hidden="true">
                <?php foreach ($week as $day => $segments): ?>
                <i title="<?= $h(MATCH_DAYS[$day]) ?>"><?php foreach ($segments as list($a, $b)): ?><s style="left:<?= round($a / 14.4, 2) ?>%;width:<?= round(($b - $a) / 14.4, 2) ?>%"></s><?php endforeach; ?></i>
                <?php endforeach; ?>
            </span>
            <?= $ranges ? '<span class="match-tag is-ok">' . $h(matchHoursText($ranges)) . '</span>' : '<span class="match-tag">any time</span>' ?>
        </summary>
        <?= $form('hours', array('server' => $id), 'match-hours-form') ?>
            <div class="match-hours-grid">
                <div class="match-hours-scale"><span></span><span><i>00</i><i>06</i><i>12</i><i>18</i><i>24</i></span><span></span></div>
                <?php foreach (MATCH_DAYS as $day => $dayName): ?>
                <div class="match-hours-day">
                    <b><?= $dayName ?></b>
                    <span class="match-hours-bar"><?php foreach ($week[$day] as list($a, $b)): ?><s style="left:<?= round($a / 14.4, 2) ?>%;width:<?= round(($b - $a) / 14.4, 2) ?>%" title="<?= matchClock($a) ?>–<?= matchClock($b) ?>"></s><?php endforeach; ?></span>
                    <span class="match-hours-ranges">
                        <?php foreach (array_merge($byDay[$day], array(array($day, null, null))) as list(, $a, $b)): ?>
                        <span class="match-hours-range">
                            <select name="from[<?= $day ?>][]" aria-label="<?= $dayName ?>, from"><?= $clockOptions($a) ?></select>
                            <span>to</span>
                            <select name="to[<?= $day ?>][]" aria-label="<?= $dayName ?>, until"><?= $clockOptions($b) ?></select>
                        </span>
                        <?php endforeach; ?>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
            <small class="match-muted">An end that is not after its start goes on to the next day: 20:00 to 00:00 is until midnight, 22:00 to 02:00 runs past it,
                00:00 to 00:00 is the whole day. Empty a range to take it out; save to get another empty row.</small>
            <div class="match-bar" style="margin:10px 0 0">
                <button type="submit" class="hlstats-btn is-primary">Save hours</button>
                <?php if ($ranges): ?>
                <button type="submit" class="hlstats-btn" name="match_do" value="hours_clear">Any time (clear)</button>
                <?php endif; ?>
            </div>
        </form>
    </details>
    <?php endforeach; ?>
</div>

<?php foreach ($picked as $code => $name):
    $pool = $pools[$code] ?? array();
?>
<div class="match-card">
    <b>Maps: <?= matchGameHtml($code) ?> <span class="match-muted">(<?= count($pool) ?>)</span></b>
    <p class="match-muted">The maps an organiser picks from. They have to be on every server of this game that takes part.</p>
    <?php if ($pool): ?>
    <ul class="match-maps-pool">
        <?php foreach ($pool as $map): ?>
        <li><?= $h($map) ?><?= $form('map_remove', array('game' => $code, 'map' => $map), 'match-inline') ?><button type="submit" title="Remove from the list">&times;</button></form></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if (!empty($offer[$code])):
        $new = array_values(array_udiff($offer[$code], $pool, 'strcasecmp'));   // the list takes a name once, whatever its case
    ?>
    <div class="hlstats-admin-note">
        <b><?= ($offerFrom[$code] ?? 'played') === 'rcon' ? 'From the maps on your servers (RCON):' : 'From the maps played on your servers, the most played first:' ?></b>
        <?= count($new) ?> not in the list yet. Tick the ones matches can be played on.
        <?php if ($new): ?>
        <?= $form('map_add', array('game' => $code), '') ?>
            <div class="match-checklist" style="margin-top:8px">
                <?php foreach ($new as $map): ?>
                <label><input type="checkbox" name="map[]" value="<?= $h($map) ?>"> <?= $h($map) ?></label>
                <?php endforeach; ?>
            </div>
            <button type="submit" class="hlstats-btn is-primary is-small">Add the ticked maps</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?= $form('map_add', array('game' => $code)) ?>
        <label>Add maps (names, separated by spaces)
            <input type="text" name="maps" placeholder="cp_badlands koth_viaduct" maxlength="2000" required>
        </label>
        <button type="submit" class="hlstats-btn">Add</button>
    </form>
    <div class="match-bar" style="margin:10px 0 0;align-items:flex-end">
        <?= $form('map_played', array('game' => $code)) ?>
            <button type="submit" class="hlstats-btn">Pick from the maps played</button>
        </form>
        <?php if (!empty($rconOf[$code])): ?>
        <?= $form('map_rcon', array('game' => $code)) ?>
            <button type="submit" class="hlstats-btn" title="Asks the servers of this game that take part for their maps (&quot;maps *&quot;). Counter-Strike 2 does not list them.">Pick from the maps on the servers (RCON)</button>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>

<?php
echo '</div>';
