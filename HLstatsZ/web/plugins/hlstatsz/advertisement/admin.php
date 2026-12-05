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

$h    = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$save = ($_POST['adv_do'] ?? '') === 'save';
$now  = time();

// When a message to everybody is shown, and when one to a player is (some with a number: …). The seconds of a message
// are how long after; with a minus, how long before: for a round that ends, and for a map that ends (always before).
$serverConds = array('timer' => 'Timer', 'map' => 'Map starts', 'map_end' => 'Map ends', 'round_start' => 'Round starts', 'round_end' => 'Round ends');
$playerConds = array(
    'join'             => 'Joins',
    'join_new'         => 'Joins: first visit',
    'join_low'         => 'Joins: activity below … %',
    'join_high'        => 'Joins: activity … % or more',
    'join_anniversary' => 'Joins: anniversary',
    'join_up'          => 'Joins: gained points',
    'join_down'        => 'Joins: lost points',
    'join_top'         => 'Joins: top …',
    'death'            => 'Dies',
);
$numbered = array('join_low' => 30, 'join_high' => 80, 'join_top' => 10);    // (the number of a condition, when none is given)
// What else a message can ask to be true (If, next to its text), the way the daemon side reads it (Advertisement.plib,
// conditions_of): name => array(kind, what it is, an example, about the player). Kinds: a number, a date, a list
// (= or != one of several), a flag (new, not new). The ones about the player are for a message to one player: a
// message to everybody has no player, and would never be shown.
$condFields = array(
    'players'     => array('number', 'Players on the server, bots not counted', 'players >= 4', false),
    'map'         => array('list', 'The map: * for the rest of a name (de_* is every de_ map)', 'map = de_*,cs_office', false),
    'date'        => array('date', 'The date, year-month-day, or month-day for that day every year (date = 12-25)', 'date >= 2026-12-01 and date <= 2026-12-24', false),
    'weekday'     => array('list', 'The day of the week: mon tue wed thu fri sat sun', 'weekday = sat,sun', false),
    'hour'        => array('number', 'The hour, 0 to 23', 'hour >= 20', false),
    'new'         => array('flag', 'His first visit', 'not new', true),
    'anniversary' => array('flag', 'A year or more since his first visit, to the day', 'anniversary', true),
    'activity'    => array('number', 'His activity, 0 to 100', 'activity >= 50', true),
    'rank'        => array('number', 'His rank', 'rank <= 10', true),
    'points'      => array('number', 'His points', 'points >= 2000', true),
    'kills'       => array('number', 'His kills', 'kills >= 1000', true),
    'hours'       => array('number', 'Hours he played here', 'hours >= 100', true),
    'days'        => array('number', 'Days since his last visit', 'days >= 30', true),
    'years'       => array('number', 'Years since his first visit', 'years >= 2', true),
    'change'      => array('number', 'Points he won or lost last time', 'change < 0', true),
    'country'     => array('list', 'His country, its two letters', 'country = FR,BE', true),
);
$weekdays = array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun');
$displays = array('chat' => 'Chat', 'center' => 'Center', 'hint' => 'Hint', 'menu' => 'Menu');
// What is asked of a player, and what is done
$kinds   = array('hours' => 'Minimum hours', 'group' => 'Steam group member', 'hidden' => 'Public Steam profile', 'ping' => 'Maximum ping');
$results = array(2 => 'Tell, then kick', 1 => 'Tell', 0 => 'Nothing');
$kick    = '<br>You will be disconnected in {seconds} seconds.';
$told    = array(
    'hours'  => '{name}: this server needs {limit} hours of {game}. Steam counts {hours} for you.',
    'hidden' => 'This server needs to see your Steam profile: set My profile and Game details to Public in your Steam privacy.',
    'ping'   => '{name}: your ping ({ping}) is above the {limit} this server allows.',
    'group'  => 'This server is for the members of our Steam group: {community}',
);
// The words a message can have, each with what it is; and the colours, as this page shows them
$serverWords = array(
    'hostname' => 'Server name', 'map' => 'Current map', 'nextmap' => 'Next map', 'players' => 'Players online', 'address' => 'Server address',
    'url' => 'Stats website', 'community' => 'Steam group link', 'date' => 'Date', 'time' => 'Time',
);
$playerWords = array(
    'name' => 'His name', 'rank' => 'His rank', 'points' => 'His points', 'kills' => 'His kills', 'country' => 'His country', 'ping' => 'His ping',
    'activity' => 'His activity, %', 'days' => 'Days since his last visit', 'years' => 'Years since his first visit', 'since' => 'Date of his first visit',
    'change' => 'Points won or lost last time', 'hours' => 'Hours played here', 'steamid' => 'His Steam ID',
    'killer' => 'Dies: who killed him', 'weapon' => 'Dies: the weapon', 'headshot' => 'Dies: headshot, yes or no',
);
$checkWords = array(
    'name' => 'His name', 'hours' => 'His hours on Steam', 'ping' => 'His ping', 'limit' => 'The value of this line', 'seconds' => 'Seconds before the kick',
    'game' => 'The game', 'community' => 'Steam group link', 'hostname' => 'Server name', 'url' => 'Stats website',
);
$colours = array(
    'white' => 'FFFFFF', 'grey' => 'CCCCCC', 'silver' => 'C0C0C0', 'bluegrey' => 'B0C3D9', 'red' => 'FF4040', 'darkred' => '8B0000', 'lightred' => 'FF8080',
    'orange' => 'FFA500', 'gold' => 'FFD700', 'yellow' => 'FFFF00', 'lightyellow' => 'FFFFE0', 'green' => '3EFF3E', 'lime' => '00FF00', 'olive' => '9EC34F',
    'blue' => '99CCFF', 'lightblue' => 'ADD8E6', 'darkblue' => '00008B', 'purple' => '800080', 'lightpurple' => 'CC99FF', 'magenta' => 'FF00FF',
);

echo '<div class="panel hlzm-page">';
echo '<input type="hidden" name="adv_do" value="save">';

$db->query("SHOW TABLES LIKE 'hlstats_Ads_Checks'");
$current = $db->num_rows() > 0;
if ($current) {
    $db->query("SHOW COLUMNS FROM hlstats_Ads_Messages WHERE Field = 'seconds' AND Type NOT LIKE '%unsigned%'");
    $current = $db->num_rows() > 0;
}
if (!$current) {
    message('warning', 'The tables of Advertisement are not in the database, or are the ones of an older release. Open '
        . '<a href="?mode=admin&amp;task=plugins">Plugins &rsaquo; Manage Plugins</a>: it makes them, and updates them.');
    echo '</div>';
    return;
}

/**
 * A Steam ID as Steam's pages know it (17 digits), from what an admin typed: those digits, the address of a
 * profile that has them, STEAM_0:1:234 or [U:1:469]. '' for anything else.
 */
$steam64 = function ($text) {
    $text = trim((string) $text);
    if (preg_match('/(?<!\d)(7656119\d{10})(?!\d)/', $text, $m)) {
        return $m[1];
    }
    if (preg_match('/^STEAM_[0-9]:([01]):(\d{1,10})$/i', $text, $m)) {
        return (string) (76561197960265728 + 2 * (int) $m[2] + (int) $m[1]);
    }
    if (preg_match('/^\[U:1:(\d{1,10})\]$/i', $text, $m)) {
        return (string) (76561197960265728 + (int) $m[1]);
    }
    return '';
};
$steamKey = fn() => (string) pluginSetting($plugin, 'steam_key', '');

// The games that are shown on the site or have a server, each with its servers
$games   = array();
$servers = array();
$db->query("
    SELECT g.code, g.name, g.hidden, COUNT(s.serverId) AS servers
    FROM hlstats_Games AS g
    LEFT JOIN hlstats_Servers AS s ON s.game = g.code
    GROUP BY g.code, g.name, g.hidden
    HAVING g.hidden = '0' OR COUNT(s.serverId) > 0
    ORDER BY g.name
");
while ($row = $db->fetch_array()) {
    $games[$row['code']] = $row + array('list' => array());
}
$db->query("SELECT serverId, name, game FROM hlstats_Servers ORDER BY game, sortorder, name");
while ($row = $db->fetch_array()) {
    if (isset($games[$row['game']])) {
        $games[$row['game']]['list'][(int) $row['serverId']] = $row;
        $servers[(int) $row['serverId']] = $row;
    }
}
$scopes = array('*' => 'Every server');
foreach ($games as $code => $game) {
    $scopes["g:$code"] = $game['name'];
    foreach ($game['list'] as $serverId => $server) {
        $scopes["s:$serverId"] = '— ' . $server['name'];
    }
}
// Where a line applies, from its choice: array(game, serverId)
$where = function ($scope) use ($games, $servers) {
    if (str_starts_with($scope, 's:') && isset($servers[(int) substr($scope, 2)])) {
        return array($servers[(int) substr($scope, 2)]['game'], (int) substr($scope, 2));
    }
    return array(str_starts_with($scope, 'g:') && isset($games[substr($scope, 2)]) ? substr($scope, 2) : '', 0);
};

/**
 * The choice of a message, from what the daemon side reads (its event, and its condition as "activity < 30 and
 * date = 2026-12-25"): array(choice, number, what else). The condition of a choice comes first; the rest is what
 * else (If). A message of an event this page does not know stays as it is ("keep").
 */
$choiceOf = function ($event, $conditions) use ($serverConds) {
    $conditions = trim((string) $conditions);
    if (isset($serverConds[$event]) || $event === 'death') {
        return array($event, 0, $conditions);
    }
    if ($event === 'join') {
        foreach (array('join_new' => 'new', 'join_low' => 'activity < (?<n>\d+)', 'join_high' => 'activity >= (?<n>\d+) and not new', 'join_anniversary' => 'anniversary',
                       'join_up' => 'change > 0', 'join_down' => 'change < 0', 'join_top' => 'rank <= (?<n>\d+)') as $choice => $pattern) {
            if (preg_match('/^' . $pattern . '(?:\s+and\s+(?<rest>.+))?$/', $conditions, $m)) {
                return array($choice, (int) ($m['n'] ?? 0), (string) ($m['rest'] ?? ''));
            }
        }
        return array('join', 0, $conditions);
    }
    return array('keep', 0, $conditions);
};

/**
 * What else a message asks, as the admin typed it ("Date >= 2026-12-1 AND weekday = sat, sun"), read the way the
 * daemon side reads it: array(as it is kept, '' or why it cannot be read). $player: a message to one player, which
 * can ask about him. Kept with single spaces and lower case, a date with its zeros, a country in capitals; ==, <>,
 * => and =< are taken for =, !=, >= and <=.
 */
$readCondition = function ($text, $player) use ($condFields, $weekdays) {
    $kept = array();
    foreach (preg_split('/\s+and\s+/i', trim((string) $text)) as $one) {
        $one = trim(preg_replace('/\s*,\s*/', ',', $one));
        if ($one === '') {
            continue;
        }
        if (!preg_match('/^(not\s+)?([a-z]+)\s*(?:(>=|<=|!=|==|=>|=<|<>|=|>|<)\s*(\S+))?$/i', $one, $m)) {
            return array('', "“{$one}” is not a condition");
        }
        $not   = ($m[1] ?? '') !== '';
        $field = strtolower($m[2]);
        $op    = strtr($m[3] ?? '', array('==' => '=', '<>' => '!=', '=>' => '>=', '=<' => '<='));
        $value = $m[4] ?? '';
        if (!isset($condFields[$field])) {
            return array('', "there is no condition “{$m[2]}”");
        }
        list($kind, , $example, $personal) = $condFields[$field];
        if ($personal && !$player) {
            return array('', "“{$field}” is about the player, and this message is to everybody");
        }
        if ($kind === 'flag') {
            if ($op !== '') {
                return array('', "“{$field}” takes no value (write {$field}, or not {$field})");
            }
            $kept[] = ($not ? 'not ' : '') . $field;
            continue;
        }
        if ($not) {
            return array('', "“not” goes before new or anniversary only");
        }
        if ($op === '') {
            return array('', "“{$field}” needs a value, like {$example}");
        }
        if ($kind === 'number') {
            if (!preg_match('/^-?\d{1,9}$/', $value)) {
                return array('', "“{$field}” is a number, like {$example}");
            }
            $value = (string) (int) $value;
        } elseif ($kind === 'date') {
            // (year-month-day, or month-day: that day every year)
            if (preg_match('/^(\d{1,2})-(\d{1,2})$/', $value, $d) && checkdate((int) $d[1], (int) $d[2], 2000)) {
                $value = sprintf('%02d-%02d', $d[1], $d[2]);
            } elseif (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
                return array('', "“{$value}” is not a date (year-month-day like 2026-12-24, or month-day like 12-25 for every year)");
            } else {
                $value = sprintf('%04d-%02d-%02d', $d[1], $d[2], $d[3]);
            }
        } else {
            if ($op !== '=' && $op !== '!=') {
                return array('', "“{$field}” takes = or != and a list, like {$example}");
            }
            $list = explode(',', $value);
            foreach ($list as $i => $item) {
                if ($field === 'weekday') {
                    $list[$i] = strtolower($item);
                    if (!in_array($list[$i], $weekdays, true)) {
                        return array('', "“{$item}” is no day (mon tue wed thu fri sat sun)");
                    }
                } elseif ($field === 'country') {
                    if (!preg_match('/^[a-z]{2}$/i', $item)) {
                        return array('', "“{$item}” is no country (its two letters, like FR)");
                    }
                    $list[$i] = strtoupper($item);
                } elseif (!preg_match('/^[\w.*-]+$/', $item)) {
                    return array('', "“{$item}” is no map (letters, digits, _ . - and * for the rest of a name)");
                }
            }
            $value = implode(',', $list);
        }
        $kept[] = "$field $op $value";
    }
    return array(implode(' and ', $kept), '');
};
$conditionOf = fn($choice, $number) => array(
    'join_new' => 'new', 'join_low' => "activity < $number", 'join_high' => "activity >= $number and not new", 'join_anniversary' => 'anniversary',
    'join_up' => 'change > 0', 'join_down' => 'change < 0', 'join_top' => "rank <= $number",
)[$choice] ?? '';

$clean = fn($text) => trim((string) preg_replace('/[\x00-\x20\x7f]+/', ' ', (string) $text));

if ($save) {
    $notSaved = array();
    $deleted  = 0;

    // --- The messages: the ones that are there, and the new ones whose text was written
    foreach (is_array($_POST['m'] ?? null) ? $_POST['m'] : array() as $id => $row) {
        $isNew = !ctype_digit((string) $id);
        if (!is_array($row) || ($isNew && !preg_match('/^new\d{1,4}$/', (string) $id))) {
            continue;
        }
        $field = fn($name) => is_scalar($row[$name] ?? null) ? trim((string) $row[$name]) : '';
        if (!$isNew && $field('delete') !== '') {
            $db->query("DELETE FROM hlstats_Ads_Messages WHERE id = " . (int) $id);
            $deleted++;
            continue;
        }
        $text = $clean($field('text'));
        if ($text === '' || mb_strlen($text) > 255) {
            if (!$isNew || $text !== '') {
                $notSaved[] = $text === '' ? 'a message without a text (tick Delete to take one off)' : 'a message of more than 255 characters';
            }
            continue;
        }
        list($game, $serverId) = $where($field('scope'));
        $choice = $field('cond');
        if (isset($serverConds[$choice]) || isset($playerConds[$choice])) {
            $event  = isset($serverConds[$choice]) ? $choice : ($choice === 'death' ? 'death' : 'join');
            $number = isset($numbered[$choice]) ? max(1, min(100000, (int) $field('value') ?: $numbered[$choice])) : 0;
            $number = $choice === 'join_low' || $choice === 'join_high' ? min(100, $number) : $number;
            $first  = $conditionOf($choice, $number);
        } elseif ($isNew) {
            continue;
        } else {
            // (an event this page does not know: it stays)
            $db->query("SELECT event FROM hlstats_Ads_Messages WHERE id = " . (int) $id);
            $event = (string) ($db->fetch_row()[0] ?? 'timer');
            $first = '';
        }
        // What else must be true (If), read as the daemon side reads it. A message whose conditions it cannot
        // read is never shown, nor one to everybody that asks about the player: it is not saved, and the admin is
        // told why.
        $typed = $clean($field('if'));
        list($else, $why) = $readCondition($typed, !isset($serverConds[$event]));
        $conditions = implode(' and ', array_filter(array($first, $else), 'strlen'));
        if ($why !== '' || strlen($conditions) > 255) {
            $about      = '“' . (mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . '…' : $text) . '”';
            $notSaved[] = $h("the message $about: " . ($why !== '' ? "in its If “{$typed}”, $why" : 'its conditions are too long (255 characters at most)'));
            continue;
        }
        $set = "game = '" . $db->escape($game) . "', serverId = $serverId, message = '" . $db->escape($text) . "', enabled = " . ($field('on') !== '' ? 1 : 0)
             . ", display = '" . (isset($displays[$field('display')]) ? $field('display') : 'chat') . "'"
             . ", event = '" . $db->escape($event) . "', conditions = '" . $db->escape($conditions) . "'";
        $seconds = (int) $field('seconds');
        $set    .= ", seconds = " . match ($event) {
            'timer'     => max(10, min(86400, $seconds > 0 ? $seconds : 300)),
            'map_end'   => -max(1, min(3600, abs($seconds) ?: 60)),
            'round_end' => max(-600, min(600, $seconds)),
            default     => max(0, min(600, $seconds)),
        };
        $db->query($isNew ? "INSERT INTO hlstats_Ads_Messages SET $set" : "UPDATE hlstats_Ads_Messages SET $set WHERE id = " . (int) $id);
    }

    // --- What is asked of the players
    foreach (is_array($_POST['r'] ?? null) ? $_POST['r'] : array() as $id => $row) {
        $isNew = !ctype_digit((string) $id);
        if (!is_array($row) || ($isNew && !preg_match('/^new\d{1,4}$/', (string) $id))) {
            continue;
        }
        $field = fn($name) => is_scalar($row[$name] ?? null) ? trim((string) $row[$name]) : '';
        if (!$isNew && $field('delete') !== '') {
            $db->query("DELETE FROM hlstats_Ads_Checks WHERE id = " . (int) $id);
            $deleted++;
            continue;
        }
        $kind = $field('kind');
        if (!isset($kinds[$kind])) {
            continue;
        }
        list($game, $serverId) = $where($field('scope'));
        $action = in_array($field('action'), array('0', '1'), true) ? (int) $field('action') : 2;
        $value  = $kind === 'hours' ? max(0, min(100000, (int) $field('value'))) : ($kind === 'ping' ? max(0, min(5000, (int) $field('value'))) : 0);
        $text   = $clean($field('text'));
        $text   = $text !== '' ? $text : $told[$kind] . ($action === 2 ? $kick : '');
        if (mb_strlen($text) > 255) {
            $notSaved[] = 'a message of more than 255 characters';
            continue;
        }
        $set = "game = '" . $db->escape($game) . "', serverId = $serverId, kind = '$kind', value = $value, action = $action, seconds = "
             . max(5, min(600, (int) $field('seconds') ?: 30)) . ", message = '" . $db->escape($text) . "'";
        $db->query($isNew ? "INSERT INTO hlstats_Ads_Checks SET $set" : "UPDATE hlstats_Ads_Checks SET $set WHERE id = " . (int) $id);
    }

    // --- Steam: the key and the group
    $key = preg_replace('/\s+/', '', (string) ($_POST['steam_key'] ?? ''));
    if (!empty($_POST['steam_key_remove'])) {
        pluginSettingSave($plugin, 'steam_key', null);
    } elseif ($key !== '') {
        if (preg_match('/^[0-9A-Fa-f]{32}$/', $key)) {
            pluginSettingSave($plugin, 'steam_key', strtoupper($key));
        } else {
            $notSaved[] = 'the Steam Web API key (a key is 32 letters and digits)';
        }
    }
    $group = $clean($_POST['steam_group'] ?? '');
    if ($group !== '' && !preg_match('~^(?:https?://steamcommunity\.com/(?:groups/[A-Za-z0-9_-]{2,64}|gid/\d{1,20})/?|\d{1,20}|[A-Za-z0-9_-]{2,64})$~i', $group)) {
        $notSaved[] = 'the Steam group (its address, https://steamcommunity.com/groups/…, or its group ID)';
    } else {
        pluginSettingSave($plugin, 'steam_group', $group);
    }

    // --- The players nothing is asked of: the ones that are taken off, and a new one when he was typed
    foreach (is_array($_POST['exempt_remove'] ?? null) ? $_POST['exempt_remove'] : array() as $id64) {
        if (is_string($id64) && preg_match('/^7656119\d{10}$/', $id64)) {
            $db->query("DELETE FROM hlstats_Ads_Exempt WHERE steamId = $id64");
        }
    }
    $exempt = trim((string) ($_POST['exempt_id'] ?? ''));
    if ($exempt !== '') {
        $id64 = $steam64($exempt);
        if ($id64 === '') {
            $notSaved[] = 'the player (his SteamID64, the address of his Steam profile with its 17 digits, or STEAM_0:1:234)';
        } else {
            $note = $db->escape(mb_substr(trim((string) ($_POST['exempt_note'] ?? '')), 0, 64));
            $db->query("
                INSERT INTO hlstats_Ads_Exempt (steamId, note, addedAt) VALUES ($id64, '$note', $now)
                ON DUPLICATE KEY UPDATE note = VALUES(note)
            ");
        }
    }

    if ($notSaved) {
        message('warning', 'Saved, but not ' . implode(', nor ', array_unique($notSaved)) . '.');
    } else {
        message('success', 'Saved' . ($deleted ? ', ' . $deleted . ' deleted' : '') . '. HLstatsZ picks it up within a minute.');
    }
}

// What is in the database now
$key      = $steamKey();
$group    = (string) pluginSetting($plugin, 'steam_group', '');
$messages = array('servers' => array(), 'player' => array());
$db->query("SELECT id, game, serverId, event, seconds, display, message, conditions, enabled FROM hlstats_Ads_Messages ORDER BY id");
while ($row = $db->fetch_array()) {
    $messages[$row['event'] === 'join' || $row['event'] === 'death' ? 'player' : 'servers'][] = $row;
}
$checks = array();
$db->query("SELECT id, game, serverId, kind, value, action, seconds, message FROM hlstats_Ads_Checks ORDER BY id");
while ($row = $db->fetch_array()) {
    $checks[] = $row;
}
$needsKey = (bool) array_filter($checks, fn($c) => ($c['kind'] === 'hours' && (int) $c['value'] > 0 || $c['kind'] === 'group') && (int) $c['action'] > 0);
$needsGroup = (bool) array_filter($checks, fn($c) => $c['kind'] === 'group' && (int) $c['action'] > 0);

// (how the daemon side is doing is said above this page by the admin panel: plugin.json names its file, "daemon")
if ($needsKey && $key === '') {
    message('warning', 'Hours and the Steam group need the Web API key: there is none, so nobody is refused for them.');
}
if ($needsGroup && $group === '') {
    message('warning', 'A requirement asks for the Steam group, and none is given under Steam: nobody is refused for it.');
}

$select = function ($name, $current, array $options, $class = '') use ($h) {
    $html = '<select name="' . $h($name) . '"' . ($class !== '' ? ' class="' . $class . '"' : '') . '>';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . $h($value) . '"' . ((string) $current === (string) $value ? ' selected' : '') . '>' . $h($label) . '</option>';
    }
    return $html . '</select>';
};
$scopeOf = fn($row) => (int) $row['serverId'] > 0 ? 's:' . (int) $row['serverId'] : ($row['game'] !== '' ? 'g:' . $row['game'] : '*');

// The words and the colours under a message: a click puts one in its text, where the cursor is (pressing the mouse on
// one does not take the cursor out of the text)
$chips = function (array $words) use ($h, $colours) {
    $html = '<div class="hlzm-chips" onmousedown="event.preventDefault()" onclick="var c=event.target.closest(\'[data-w]\');if(c){var i=this.parentNode.querySelector(\'.hlzm-text\'),'
          . 'f=document.activeElement===i,s=f?i.selectionStart:i.value.length,e=f?i.selectionEnd:s,w=c.dataset.w;'
          . 'i.value=i.value.slice(0,s)+w+i.value.slice(e);i.focus();i.setSelectionRange(s+w.length,s+w.length)}">';
    foreach ($words as $word => $tip) {
        $html .= '<span data-w="{' . $word . '}" data-tooltip="' . $h($tip) . '">{' . $word . '}</span>';
    }
    $html .= '<span data-w="&lt;br&gt;" data-tooltip="New line">&lt;br&gt;</span>'
           . '<span class="hlzm-sw" data-w="{default}" data-tooltip="{default}: the normal colour">A</span>'
           . '<span class="hlzm-sw" data-w="{team}" data-tooltip="{team}: the colour of his team">T</span>';
    foreach ($colours as $name => $hex) {
        $html .= '<span class="hlzm-sw" data-w="{' . $name . '}" data-tooltip="{' . $name . '}" style="background:#' . $hex . '"></span>';
    }
    return $html . '</div>';
};

// A message: its line of choices, its text and what else must be true for it to be shown (If), its words
$andIf = 'What else must be true for it to be shown, like date >= 2026-12-01 and date <= 2026-12-24. Conditions, under the lists, has them all.';
$messageRow = function (array $m, $part) use ($h, $select, $scopes, $scopeOf, $serverConds, $playerConds, $displays, $choiceOf, $chips, $serverWords, $playerWords, $andIf) {
    $id    = $m['id'];
    $isNew = !ctype_digit((string) $id);
    list($choice, $number, $else) = $choiceOf($m['event'], $m['conditions']);
    $conds = $part === 'servers' ? $serverConds : $playerConds;
    if ($choice === 'keep') {
        $conds = array('keep' => $m['event']) + $conds;
    }
    $name = fn($field) => "m[$id][$field]";
    ob_start();
?>
<div class="hlzm-item<?= !$isNew && !(int) $m['enabled'] ? ' is-off' : '' ?>">
    <div class="hlzm-row hlzm-cols-<?= $part ?>">
        <label class="hlzm-tick"><input type="checkbox" name="<?= $name('on') ?>" value="1"<?= (int) $m['enabled'] ? ' checked' : '' ?>> On</label>
        <?= $select($name('scope'), $scopeOf($m), $scopes) ?>
        <?= $select($name('cond'), $choice, $conds, 'hlzm-cond') ?>
<?php if ($part === 'player') { ?>
        <input type="number" class="hlzm-value" name="<?= $name('value') ?>" value="<?= $number ?: '' ?>" min="1" max="100000" placeholder="…" aria-label="Value">
<?php } ?>
        <input type="number" name="<?= $name('seconds') ?>" value="<?= (int) $m['seconds'] ?>" min="<?= $part === 'servers' ? -3600 : 0 ?>" max="86400" aria-label="Seconds">
        <?= $select($name('display'), $m['display'], $displays) ?>
        <?php if (!$isNew) { ?><label class="hlzm-tick hlzm-remove"><input type="checkbox" name="<?= $name('delete') ?>" value="1"> Delete</label><?php } else { ?><span></span><?php } ?>
    </div>
    <div class="hlzm-line">
        <input type="text" class="hlzm-text" name="<?= $name('text') ?>" value="<?= $h($m['message']) ?>" maxlength="255" placeholder="Message" aria-label="Message">
        <label class="hlzm-if"><span data-tooltip="<?= $h($andIf) ?>">If</span>
            <input type="text" name="<?= $name('if') ?>" value="<?= $h($else) ?>" maxlength="255" spellcheck="false" placeholder="always" aria-label="If"></label>
    </div>
    <?= $chips($part === 'servers' ? $serverWords : $playerWords + $serverWords) ?>
</div>
<?php
    return ob_get_clean();
};

// What is asked of a player: its line of choices, what he is told, its words
$checkRow = function (array $c) use ($h, $select, $scopes, $scopeOf, $kinds, $results, $told, $kick, $chips, $checkWords) {
    $id    = $c['id'];
    $isNew = !ctype_digit((string) $id);
    $name  = fn($field) => "r[$id][$field]";
    ob_start();
?>
<div class="hlzm-item<?= !$isNew && !(int) $c['action'] ? ' is-off' : '' ?>" onchange="var t=event.target;if(t.matches('.hlzm-kind,.hlzm-action')){var d=JSON.parse(this.closest('.hlzm-list').dataset.told),i=this.querySelector('.hlzm-text'),v=d[this.querySelector('.hlzm-kind').value]+(this.querySelector('.hlzm-action').value=='2'?d.kick:'');if(!i.value||i.value==i.dataset.auto){i.value=v}i.dataset.auto=v}">
    <div class="hlzm-row hlzm-cols-check">
        <?= $select($name('scope'), $scopeOf($c), $scopes) ?>
        <?= $select($name('kind'), $c['kind'], $kinds, 'hlzm-kind') ?>
        <input type="number" class="hlzm-value" name="<?= $name('value') ?>" value="<?= in_array($c['kind'], array('hours', 'ping'), true) ? (int) $c['value'] : '' ?>" min="0" max="100000" placeholder="…" aria-label="Value">
        <?= $select($name('action'), $c['action'], $results, 'hlzm-action') ?>
        <input type="number" class="hlzm-after" name="<?= $name('seconds') ?>" value="<?= (int) $c['seconds'] ?>" min="5" max="600" aria-label="Seconds before the kick">
        <?php if (!$isNew) { ?><label class="hlzm-tick hlzm-remove"><input type="checkbox" name="<?= $name('delete') ?>" value="1"> Delete</label><?php } else { ?><span></span><?php } ?>
    </div>
    <input type="text" class="hlzm-text" name="<?= $name('text') ?>" value="<?= $h($c['message']) ?>" maxlength="255" placeholder="Message" aria-label="Message"
           data-auto="<?= $h(($told[$c['kind']] ?? '') . ((int) $c['action'] === 2 ? $kick : '')) ?>">
    <?= $chips($checkWords) ?>
</div>
<?php
    return ob_get_clean();
};

// What a new line has in it, and what puts one on the page from its <template>, under a name of its own (new1, new2…)
$blank = array(
    'servers' => array('id' => '__NEW__', 'game' => '', 'serverId' => 0, 'event' => 'timer', 'seconds' => 300, 'display' => 'chat', 'message' => '', 'conditions' => '', 'enabled' => 1),
    'player'  => array('id' => '__NEW__', 'game' => '', 'serverId' => 0, 'event' => 'join', 'seconds' => 5, 'display' => 'chat', 'message' => '', 'conditions' => '', 'enabled' => 1),
    'check'   => array('id' => '__NEW__', 'game' => '', 'serverId' => 0, 'kind' => 'hours', 'value' => 100, 'action' => 2, 'seconds' => 30, 'message' => $told['hours'] . $kick),
);
$bar = function ($kind) {
    $add = "var a=this.closest('.hlzm-bar'),p=a.closest('.hlzm-page'),t=p.querySelector('template[data-kind=$kind]');p.dataset.n=(+p.dataset.n||0)+1;"
         . "var d=document.createElement('div');d.innerHTML=t.innerHTML.split('__NEW__').join('new'+p.dataset.n);var c=d.firstElementChild;a.before(c);c.querySelector('.hlzm-text').focus()";
    return '<div class="hlzm-bar"><button type="submit" class="hlstats-btn is-primary">Save</button>'
         . '<button type="button" class="hlstats-btn" onclick="' . $add . '">Add</button></div>';
};
// The names of the columns of a list, some with a word of explanation
$head = function (array $columns, $class) use ($h) {
    $html = '';
    foreach ($columns as $column) {
        $html .= '<span' . (isset($column[1]) ? ' data-tooltip="' . $h($column[1]) . '"' : '') . '>' . $h($column[0]) . '</span>';
    }
    return '<div class="hlzm-row hlzm-head ' . $class . '">' . $html . '</div>';
};
$shown = 'Chat, where the game cannot show it there';
?>
<div class="hlstats-admin-propgroup">
<b>Steam</b>
<div class="hlzm-steam">
    <label><a href="https://steamcommunity.com/dev/apikey" target="_blank" rel="noopener" data-tooltip="Get yours here">Web API Key</a>
        <input type="text" name="steam_key" value="" maxlength="40" size="34" autocomplete="off" spellcheck="false" placeholder="<?= $key !== '' ? 'Saved, ends in ' . $h(substr($key, -4)) : '' ?>"></label>
<?php if ($key !== '') { ?>
    <label class="hlzm-tick hlzm-remove"><input type="checkbox" name="steam_key_remove" value="1"> Remove</label>
<?php } ?>
    <label><span data-tooltip="Its address or its group ID">Group</span>
        <input type="text" name="steam_group" value="<?= $h($group) ?>" maxlength="128" size="42" spellcheck="false" placeholder="https://steamcommunity.com/groups/…"></label>
</div>
</div>

<div class="hlstats-admin-propgroup hlzm-list">
<b>Servers <span class="hlzm-muted">to everybody</span></b>
<?= $head(array(array(''), array('Servers'), array('Condition'), array('Seconds', 'Timer: every. Others: later. With a minus, before: Map ends, and Round ends in Counter-Strike.'), array('Show in', $shown), array('')), 'hlzm-cols-servers') ?>
<?php foreach ($messages['servers'] as $m) { echo $messageRow($m, 'servers'); } ?>
<?= $bar('servers') ?>
</div>

<div class="hlstats-admin-propgroup hlzm-list">
<b>Player <span class="hlzm-muted">to him alone</span></b>
<?= $head(array(array(''), array('Servers'), array('Condition', 'One of several: a “Joins: …” goes before “Joins”'), array('Value'), array('Seconds', 'Later'), array('Show in', $shown), array('')), 'hlzm-cols-player') ?>
<?php foreach ($messages['player'] as $m) { echo $messageRow($m, 'player'); } ?>
<?= $bar('player') ?>
</div>

<details class="hlzm-section hlzm-conds">
<summary>Conditions <span class="hlzm-muted">what the If of a message can ask</span></summary>
<p>One or more, with <code>and</code> between them: the message is shown only when all of them are true. A number or a date takes
<code>&gt;=</code> <code>&lt;=</code> <code>&gt;</code> <code>&lt;</code> <code>=</code> or <code>!=</code>; a list takes <code>=</code> or <code>!=</code> and one or more
values, with commas between them; new and anniversary stand alone, or after <code>not</code>. The date, the day and the hour are those of the computer HLstatsZ runs on.
When several messages to a player fit, one that asks about him is chosen before the others.</p>
<div class="responsive-table">
<table class="responsive-task hlzm-table">
<thead><tr><th class="left">Condition</th><th class="left">What it is</th><th class="left">For example</th></tr></thead>
<?php foreach (array('Of the server, for every message' => false, 'Of the player, for a message to him alone' => true) as $partName => $ofPlayer) { ?>
<tbody>
<tr><th class="left" colspan="3"><?= $h($partName) ?></th></tr>
<?php foreach (array_filter($condFields, fn($cond) => $cond[3] === $ofPlayer) as $condName => $cond) { ?>
<tr><td class="left"><code><?= $condName ?></code></td><td class="left"><?= $h($cond[1]) ?></td><td class="left"><?= implode(' and ', array_map(fn($one) => '<code>' . $h($one) . '</code>', explode(' and ', $cond[2]))) ?></td></tr>
<?php } ?>
</tbody>
<?php } ?>
</table>
</div>
</details>

<div class="hlstats-admin-propgroup hlzm-list" data-told="<?= $h(json_encode($told + array('kick' => $kick))) ?>">
<b>Requirements <span class="hlzm-muted">hours and group need the Web API key</span></b>
<?= $head(array(array('Servers', 'A server goes before its game, a game before every server'), array('Condition'), array('Value'), array('Result', 'For who does not have it'), array('Kick after', 'Seconds'), array('')), 'hlzm-cols-check') ?>
<?php foreach ($checks as $c) { echo $checkRow($c); } ?>
<?= $bar('check') ?>

<div class="hlzm-exempt">
    <span data-tooltip="Server admins never are">Never checked</span>
<?php
$db->query("SELECT steamId, note FROM hlstats_Ads_Exempt ORDER BY addedAt DESC, steamId");
while ($row = $db->fetch_array()) { ?>
    <label class="hlzm-player"><a href="https://steamcommunity.com/profiles/<?= $h($row['steamId']) ?>" target="_blank" rel="noopener"><?= $h($row['note'] !== '' ? $row['note'] : $row['steamId']) ?></a>
        <span class="hlzm-remove"><input type="checkbox" name="exempt_remove[]" value="<?= $h($row['steamId']) ?>"> Remove</span></label>
<?php } ?>
    <input type="text" name="exempt_id" value="" size="30" maxlength="120" placeholder="SteamID64 or profile address" aria-label="A player who is never checked">
    <input type="text" name="exempt_note" value="" size="16" maxlength="64" placeholder="Name" aria-label="His name">
</div>
</div>

<template data-kind="servers"><?= $messageRow($blank['servers'], 'servers') ?></template>
<template data-kind="player"><?= $messageRow($blank['player'], 'player') ?></template>
<template data-kind="check"><?= $checkRow($blank['check']) ?></template>

<details class="hlzm-section">
<summary>Last 50 checks</summary>
<div class="responsive-table">
<table class="responsive-task hlzm-table">
<thead><tr><th class="left">When</th><th class="left">Server</th><th class="left">Player</th><th class="left">What</th></tr></thead>
<tbody>
<?php
$db->query("
    SELECT l.eventTime, l.playerId, l.steamId, l.name, l.action, l.reason, l.value, l.wanted, s.name AS server
    FROM hlstats_Ads_Log AS l
    LEFT JOIN hlstats_Servers AS s ON s.serverId = l.serverId
    ORDER BY l.id DESC
    LIMIT 50
");
$lines = 0;
while ($row = $db->fetch_array()) {
    $lines++;
    $name = $h($row['name'] !== '' ? $row['name'] : $row['steamId']);
    if ((int) $row['playerId'] > 0) {
        $name = '<a href="' . $h($g_options['scripturl'] . '?mode=playerinfo&player=' . (int) $row['playerId']) . '">' . $name . '</a>';
    }
    $why = array(
        'hours'   => (int) $row['value'] . ' hours, ' . (int) $row['wanted'] . ' needed',
        'private' => 'hours hidden, ' . (int) $row['wanted'] . ' needed',
        'hidden'  => 'Steam profile not public',
        'ping'    => 'ping ' . (int) $row['value'] . ', ' . (int) $row['wanted'] . ' at most',
        'group'   => 'not in the Steam group',
        'steam'   => 'Steam could not be asked',
    )[$row['reason']] ?? $row['reason'];
?>
<tr>
    <td class="left"><?= $h(date('Y-m-d H:i', (int) $row['eventTime'])) ?></td>
    <td class="left"><?= $h($row['server'] ?? '') ?></td>
    <td class="left"><?= $name ?><?php if ((int) $row['steamId'] > 0) { ?> <a class="hlzm-muted" href="https://steamcommunity.com/profiles/<?= $h($row['steamId']) ?>" target="_blank" rel="noopener">Steam</a><?php } ?></td>
    <td class="left"><?= $h($row['action'] . ': ' . $why) ?></td>
</tr>
<?php }
if (!$lines) { ?>
<tr><td class="left hlzm-muted" colspan="4">Nothing yet.</td></tr>
<?php } ?>
</tbody>
</table>
</div>
</details>
</div>
