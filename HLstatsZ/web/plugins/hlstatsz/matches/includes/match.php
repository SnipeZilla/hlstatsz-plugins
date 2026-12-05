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

/**
 * A text of the match pages (lang/*.json, match.<key>).
 */
function mt($key, array $vars = array())
{
    return t('matches.' . $key, $vars);
}

// The states of a match: style of its badge, and whether the match is not over yet. 'pending' is a match of a
// bracket no server is reserved for yet: the daemon does not see it.
const MATCH_STATES = array(
    'pending'   => array('is-off',  true),
    'scheduled' => array('is-wait', true),
    'checkin'   => array('is-wait', true),
    'warmup'    => array('is-on',   true),
    'live'      => array('is-live', true),
    'paused'    => array('is-on',   true),
    'finished'  => array('is-done', false),
    'cancelled' => array('is-off',  false),
    'forfeit'   => array('is-off',  false),
);

// What the rules of a match can be, and their defaults (the daemon reads the same keys)
const MATCH_FORMATS  = array(1 => '1v1', 2 => '2v2', 3 => '3v3', 4 => '4v4', 5 => '5v5', 6 => '6v6');
const MATCH_DEFAULTS = array(
    'classRule'      => 'all',
    'format'         => 1,
    'maps'           => 3,
    'minutesPerMap'  => 20,
    'winRule'        => 'bestof',
    'ranked'         => 0,
    'joinRule'       => 'open',
    'checkinMinutes' => 15,
    'graceMinutes'   => 10,
    'walkIn'         => 0,
    // How long before its time the players of a match can start it, all on the server and ready; the bracket of a
    // tournament is drawn that long before its start time. 0: at its time.
    'earlyMinutes'   => 0,
);
// The early starts offered on the form of a tournament (minutes)
const MATCH_EARLY = array(0, 5, 10, 15, 30);
// The waiting times offered on the form (minutes): how long a match waits for its players, then starts with those
// who are there
const MATCH_WAIT = array(1, 2, 3, 5, 10, 15, 20, 30);
// The daemon opens the warm-up of a match this many minutes before its time at least ($MATCH_WARMUP_EARLY of Match.plib)
const MATCH_WARMUP_OPENS = 5;

// The match points of a player of a match (hlstats_Match_Players AS mp), as the daemon counts them: a kill is one,
// a suicide or a team kill one less. (Its column points holds the points of the public ranking he won or lost in it.)
const MATCH_SCORE_SQL = 'CAST(mp.kills AS SIGNED) - CAST(mp.suicides AS SIGNED) - CAST(mp.teamKills AS SIGNED)';

// A map name as the daemon gives it to the server console
const MATCH_MAP_PATTERN = '/^[A-Za-z0-9_\-\.\/]{1,64}$/';

// Minutes of warm-up counted for each map when a time slot is reserved
const MATCH_WARMUP_MINUTES = 5;

/**
 * What the matches are, as Admin > Plugins > Matches sets them: 'on', 'paused' (the pages stay open, read only, and the
 * daemon starts no match) or 'off' (the pages are closed).
 */
function matchMode()
{
    if (!matchInstalled()) {
        return 'off';
    }
    return matchEnabled() ? 'on' : (matchPaused() ? 'paused' : 'off');
}

/**
 * True when the tables of the matches are there (update 93).
 */
function matchInstalled()
{
    global $db;
    static $installed = null;
    if ($installed === null) {
        $db->query("SHOW TABLES LIKE 'hlstats_Tournaments'");
        $installed = $db->num_rows() > 0;
    }
    return $installed;
}

/**
 * A Steam ID as the daemon keeps them (hlstats_PlayerUniqueIds.uniqueId): STEAM_0:1:185674 is '1:185674'.
 * Takes STEAM_0:1:185674, [U:1:371349], 76561197960637077, a steamcommunity.com/profiles/ address, or 1:185674.
 * Null for anything else.
 */
function matchSteamId($input)
{
    $input = trim((string) $input);
    if (preg_match('#steamcommunity\.com/profiles/(\d{17})#i', $input, $m)) {
        $input = $m[1];
    }
    if (preg_match('/^(?:STEAM_[0-5]:)?([01]):(\d{1,10})$/i', $input, $m)) {
        $account = $m[2] * 2 + $m[1];
    } elseif (preg_match('/^\[?U:1:(\d{1,10})\]?$/i', $input, $m)) {
        $account = (int) $m[1];
    } elseif (preg_match('/^7656119\d{10}$/', $input)) {
        $account = (int) $input - 76561197960265728;
    } else {
        return null;
    }
    return $account > 0 && $account <= 0xFFFFFFFF ? ($account % 2) . ':' . intdiv($account, 2) : null;
}

/**
 * The same id as people know it: '1:185674' is STEAM_0:1:185674.
 */
function matchSteam2($uniqueId)
{
    return preg_match('/^[01]:\d+$/', (string) $uniqueId) ? 'STEAM_0:' . $uniqueId : (string) $uniqueId;
}

/**
 * Its 64-bit form, for a link to the Steam profile. '' when it is not a Steam ID.
 */
function matchSteam64($uniqueId)
{
    if (!preg_match('/^([01]):(\d+)$/', (string) $uniqueId, $m)) {
        return '';
    }
    return (string) (76561197960265728 + $m[2] * 2 + $m[1]);
}

/**
 * The rules of a match or of a ruleset (their JSON), with the defaults for what is missing or out of range.
 */
function matchSettings($json)
{
    $cfg = json_decode((string) $json, true);
    $cfg = (is_array($cfg) ? $cfg : array()) + MATCH_DEFAULTS;

    $int = fn($key, $min, $max) => max($min, min($max, (int) (is_scalar($cfg[$key]) ? $cfg[$key] : MATCH_DEFAULTS[$key])));
    return array(
        'classRule'      => is_string($cfg['classRule']) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $cfg['classRule']) ? $cfg['classRule'] : 'all',
        'format'         => $int('format', 1, 6),
        'maps'           => $int('maps', 1, 9),
        'minutesPerMap'  => $int('minutesPerMap', 1, 60),
        'winRule'        => $cfg['winRule'] === 'points' ? 'points' : 'bestof',
        'ranked'         => empty($cfg['ranked']) ? 0 : 1,
        'joinRule'       => in_array($cfg['joinRule'], array('open', 'invite', 'approval'), true) ? $cfg['joinRule'] : 'open',
        'checkinMinutes' => $int('checkinMinutes', 0, 60),
        'graceMinutes'   => $int('graceMinutes', 1, 60),
        'walkIn'         => empty($cfg['walkIn']) ? 0 : 1,
        'earlyMinutes'   => $int('earlyMinutes', 0, 60),
    );
}

/**
 * The end of the time slot of a match: each map lasts its minutes and a warm-up, and the players have the grace
 * minutes to show up.
 */
function matchReservedUntil($start, array $cfg, $maps)
{
    return (int) $start + ($maps * ($cfg['minutesPerMap'] + MATCH_WARMUP_MINUTES) + $cfg['graceMinutes']) * 60;
}

/**
 * The matches not over yet that hold a server during a time slot: rows of matchId, title, startTime, reservedUntil.
 */
function matchOverlaps($serverId, $start, $until, $lock = false)
{
    global $db;
    $db->query("
        SELECT matchId, title, startTime, reservedUntil
        FROM hlstats_Matches
        WHERE serverId = " . (int) $serverId . "
          AND state NOT IN ('finished', 'cancelled', 'forfeit')
          AND startTime < " . (int) $until . " AND reservedUntil > " . (int) $start . "
        ORDER BY startTime" . ($lock ? ' FOR UPDATE' : ''));
    return $db->fetch_row_set() ?: array();
}

/**
 * Whether the daemon runs matches (the setting enabled).
 */
function matchEnabled()
{
    return (string) matchSetting('enabled', '0') === '1';
}

/**
 * Whether matches are paused (the setting paused): the daemon starts no match (enabled is 0), and the pages stay
 * open to look at what was played, read only.
 */
function matchPaused()
{
    return (string) matchSetting('paused', '0') === '1';
}

/* ---------------------------------------------------------------------------------------------------------------
 * The hours of the servers: when a server can be reserved for a match (Admin > Plugins > Matches). Servers are shared with
 * the public, so the admin gives each one its hours in the week, in the time of the web server: Saturday 20:00 to
 * 00:00, Sunday 18:00 to 22:00. A server without hours can be reserved at any time. A range whose end is not after
 * its start goes on to the next day (22:00 to 02:00); 00:00 to 00:00 is the whole day. Ranges that touch make one:
 * Saturday 20:00-00:00 and Sunday 00:00-02:00 hold a match that runs past midnight.
 * ------------------------------------------------------------------------------------------------------------- */

// The days of the week, as date('N') numbers them
const MATCH_DAYS = array(1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday');

const MATCH_HOURS_TABLE = "
    CREATE TABLE IF NOT EXISTS `hlstats_Match_ServerHours` (
      `serverId` int(10) unsigned NOT NULL default '0',
      `day` tinyint(1) unsigned NOT NULL default '1',
      `fromMinute` smallint(4) unsigned NOT NULL default '0',
      `toMinute` smallint(4) unsigned NOT NULL default '0',
      PRIMARY KEY  (`serverId`,`day`,`fromMinute`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
";

/**
 * Makes the table of the hours and the column of the match admins who can book outside them, where they are missing:
 * what was done, in lines.
 */
function matchHoursInstall()
{
    global $db;
    $done = array();
    $db->query("SHOW TABLES LIKE 'hlstats_Match_ServerHours'");
    if ($db->num_rows() < 1) {
        $db->query(MATCH_HOURS_TABLE);
        $done[] = 'hlstats_Match_ServerHours created';
    }
    $db->query("SHOW COLUMNS FROM hlstats_Match_Admins LIKE 'bypassHours'");
    if ($db->num_rows() < 1) {
        $db->query("ALTER TABLE hlstats_Match_Admins ADD COLUMN `bypassHours` tinyint(1) unsigned NOT NULL default '0'");
        $done[] = 'hlstats_Match_Admins.bypassHours added';
    }
    return $done;
}

/**
 * The hours of the servers that have some: serverId => list of array(day, fromMinute, toMinute).
 */
function matchServerHours($reload = false)
{
    global $db;
    static $hours = null;
    if ($hours === null || $reload) {
        $hours = array();
        $db->query("SHOW TABLES LIKE 'hlstats_Match_ServerHours'");
        if ($db->num_rows() > 0) {
            $db->query("SELECT serverId, day, fromMinute, toMinute FROM hlstats_Match_ServerHours ORDER BY serverId, day, fromMinute");
            foreach ($db->fetch_row_set() ?: array() as $row) {
                $hours[(int) $row['serverId']][] = array((int) $row['day'], (int) $row['fromMinute'], (int) $row['toMinute']);
            }
        }
    }
    return $hours;
}

/**
 * The times a server can be reserved between two times: a list of array(from, until), in order, the ranges that
 * touch made one. Null for a server without hours (any time).
 */
function matchServerWindows($serverId, $from, $until)
{
    $hours = matchServerHours()[(int) $serverId] ?? null;
    if (!$hours) {
        return null;
    }
    $zone = new DateTimeZone(date_default_timezone_get());
    // From the day before: a range of that day may run past midnight
    $day  = (new DateTimeImmutable('@' . ((int) $from - 86400)))->setTimezone($zone)->setTime(0, 0);
    $all  = array();
    while ($day->getTimestamp() <= (int) $until) {
        $n = (int) $day->format('N');
        foreach ($hours as list($d, $a, $b)) {
            if ($d !== $n) {
                continue;
            }
            $start = $day->setTime(intdiv($a, 60), $a % 60);
            $end   = ($b > $a ? $day : $day->modify('+1 day'))->setTime(intdiv($b, 60), $b % 60);
            $all[] = array($start->getTimestamp(), $end->getTimestamp());
        }
        $day = $day->modify('+1 day')->setTime(0, 0);
    }
    sort($all);
    $merged = array();
    foreach ($all as $w) {
        $last = count($merged) - 1;
        if ($last >= 0 && $w[0] <= $merged[$last][1]) {
            $merged[$last][1] = max($merged[$last][1], $w[1]);
        } else {
            $merged[] = $w;
        }
    }
    return array_values(array_filter($merged, fn($w) => $w[1] > (int) $from && $w[0] < (int) $until));
}

/**
 * Whether a server can be reserved for the whole of a time slot.
 */
function matchServerOpen($serverId, $start, $until)
{
    $windows = matchServerWindows($serverId, $start, $until);
    if ($windows === null) {
        return true;
    }
    foreach ($windows as $w) {
        if ($w[0] <= (int) $start && $w[1] >= (int) $until) {
            return true;
        }
    }
    return false;
}

/**
 * The first time from $after on when a server is open long enough for a slot of $minutes: 0 when there is none
 * before $limit.
 */
function matchServerNextOpen($serverId, $after, $minutes, $limit)
{
    $windows = matchServerWindows($serverId, $after, $limit);
    if ($windows === null) {
        return (int) $after;
    }
    foreach ($windows as $w) {
        $start = max($w[0], (int) $after);
        if ($w[1] - $start >= $minutes * 60) {
            return $start;
        }
    }
    return 0;
}

/**
 * When servers can be reserved, for the script of the pages: serverId => list of array(from, until) from now on, for
 * the servers that have hours (the others: any time).
 */
function matchServerOpenings(array $serverIds)
{
    $now   = time();
    $until = $now + (max(1, matchOption('match_book_ahead', 30)) + 8) * 86400;
    $open  = array();
    foreach ($serverIds as $serverId) {
        $windows = matchServerWindows($serverId, $now, $until);
        if ($windows !== null) {
            $open[(int) $serverId] = $windows;
        }
    }
    return $open;
}

/**
 * Writes for the daemon when the servers can be reserved (Match.plib reads it when it gives a match of a
 * bracket its time): the openings of each server that has hours, as times, from yesterday to a few weeks ahead,
 * in hlstats_Match_Settings (hours_open). The pages count the hours in their own time zone, so the daemon needs
 * no time zone of its own. Written again when the hours are saved, and at most every few hours when the pages are
 * opened (option match_hours_made).
 */
function matchHoursPublish($force = false)
{
    global $db;
    $now = time();
    if (!$force && matchOption('match_hours_made', 0) > $now - 6 * 3600) {
        return;
    }
    $until   = $now + (max(1, matchOption('match_book_ahead', 30)) + 14) * 86400;
    $servers = array();
    foreach (array_keys(matchServerHours($force)) as $serverId) {
        $servers[(string) $serverId] = matchServerWindows($serverId, $now - 86400, $until);
    }
    $json = json_encode(array('made' => $now, 'until' => $until, 'servers' => (object) $servers));
    if (!$db->query("REPLACE INTO hlstats_Match_Settings (keyname, value) VALUES ('hours_open', '" . $db->escape($json) . "')", false)) {
        return;   // no table yet: Admin > Plugins > Matches makes it
    }
    matchSettingSave('hours_made', $now);
}

/**
 * Minutes of the day as a time: 1200 is 20:00.
 */
function matchClock($minutes)
{
    return sprintf('%02d:%02d', intdiv((int) $minutes % 1440, 60), (int) $minutes % 60);
}

/**
 * The hours of a server in words, in the time of the web server: "Sat 20:00–00:00, Sun 18:00–22:00". '' for none.
 */
function matchHoursText(array $hours)
{
    $parts = array();
    foreach ($hours as list($d, $a, $b)) {
        $parts[] = substr(MATCH_DAYS[$d] ?? '', 0, 3) . ' ' . matchClock($a) . '–' . matchClock($b);
    }
    return implode(', ', $parts);
}

/**
 * The classes a match of a game can be limited to: code => name, 'all' first. A game without roles has 'all' only.
 */
function matchClasses($game)
{
    global $db;
    $classes = array('all' => mt('class.all'));
    $db->query("SELECT code, name FROM hlstats_Roles WHERE game = '" . $db->escape($game) . "' AND hidden = '0' ORDER BY name");
    foreach ($db->fetch_row_set() ?: array() as $row) {
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $row['code'])) {
            $classes[$row['code']] = mt('class.only', array('{class}' => matchText($row['name'])));
        }
    }
    return $classes;
}

/**
 * A name read from the database (the daemon and the old pages keep some with HTML entities), as plain text.
 */
function matchText($text)
{
    return html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * A text for HTML.
 */
function matchH($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}

/**
 * A time for HTML: the time of the web server, which the page turns into the visitor's own (matchScript()).
 */
function matchTime($ts, $relative = false)
{
    $ts = (int) $ts;
    if ($ts <= 0) {
        return '&ndash;';
    }
    return '<time class="match-time" data-ts="' . $ts . '"' . ($relative ? ' data-relative="1"' : '') . ' datetime="' . gmdate('c', $ts) . '">'
        . date('M j, Y H:i', $ts) . ' ' . date('T', $ts) . '</time>';
}

/**
 * The badge of a state.
 */
function matchBadge($state)
{
    $class = MATCH_STATES[$state][0] ?? 'is-off';
    return '<span class="match-badge ' . $class . '">' . matchH(isset(MATCH_STATES[$state]) ? mt("state.$state") : $state) . '</span>';
}

/**
 * The rules of a match in words: label => value.
 */
function matchRulesText(array $cfg, array $classes, $maps)
{
    return array(
        mt('rule.format')  => MATCH_FORMATS[$cfg['format']],
        mt('rule.class')   => $classes[$cfg['classRule']] ?? mt('class.only', array('{class}' => ucfirst($cfg['classRule']))),
        mt('rule.maps')    => mt($maps > 1 ? 'rule.maps.many' : 'rule.maps.one', array('{n}' => $maps, '{min}' => $cfg['minutesPerMap'])),
        mt('rule.winner')  => $cfg['winRule'] === 'points' ? mt('rule.winner.points') : ($maps > 1 ? mt('rule.winner.bestof', array('{n}' => $maps)) : mt('rule.winner.single')),
        mt('rule.score')   => mt('rule.score.text'),
        mt('rule.ranking') => mt($cfg['ranked'] ? 'rule.ranking.yes' : 'rule.ranking.no'),
        mt('rule.noshow')  => mt($cfg['walkIn'] ? 'rule.noshow.walkin' : 'rule.noshow.text', array('{min}' => $cfg['graceMinutes'])),
        mt('rule.early')   => $cfg['earlyMinutes'] ? mt('rule.early.yes', array('{min}' => $cfg['earlyMinutes'])) : mt('rule.early.no'),
    );
}

/**
 * The score of a match as its pages show it: maps won when it has several maps, else the points of its one map.
 * '' before it starts and when it never did.
 */
function matchScore(array $m, $maps)
{
    if (in_array($m['state'], array('pending', 'scheduled', 'checkin', 'cancelled'), true) || trim((string) $m['stateReason']) === 'bye') {
        return array('', '');
    }
    if ($m['state'] !== 'live' && $m['state'] !== 'warmup' && $m['state'] !== 'paused' && in_array(trim((string) $m['stateReason']), array('organiser', 'tournament'), true)
        && !(int) $m['score1'] && !(int) $m['score2'] && !(int) $m['mapsWon1'] && !(int) $m['mapsWon2']) {
        return array('', '');   // decided without being played
    }
    if ($maps > 1) {
        return array((int) $m['mapsWon1'], (int) $m['mapsWon2']);
    }
    // The daemon writes the points of a match at the end of each map: while its one map is played, they are the
    // points of that map (MATCH_LIVE_SCORE in the query)
    if ($m['state'] !== 'finished' && isset($m['liveScore1'], $m['liveScore2'])) {
        return array((int) $m['liveScore1'], (int) $m['liveScore2']);
    }
    return array((int) $m['score1'], (int) $m['score2']);
}

// For a query on hlstats_Matches AS m: the points of the map being played
const MATCH_LIVE_SCORE = "(SELECT x.score1 FROM hlstats_Match_Maps AS x WHERE x.matchId = m.matchId AND x.mapOrder = m.currentMap) AS liveScore1,
               (SELECT x.score2 FROM hlstats_Match_Maps AS x WHERE x.matchId = m.matchId AND x.mapOrder = m.currentMap) AS liveScore2";

/**
 * A setting of the matches (Admin > Plugins > Matches), as a number: matchOption('match_book_ahead', 30) is the
 * setting book_ahead. (The settings of the plugin: pluginSetting().)
 */
function matchOption($key, $default = 0)
{
    $value = matchSetting(preg_replace('/^match_/', '', $key), null);
    return is_numeric($value) ? (int) $value : (int) $default;
}

/**
 * A setting of the matches as it is kept, and saving one.
 */
function matchSetting($key, $default = '')
{
    $plugin = pluginLoad('matches');
    return $plugin ? pluginSetting($plugin, $key, $default) : $default;
}

function matchSettingSave($key, $value)
{
    $plugin = pluginLoad('matches');
    return $plugin && pluginSettingSave($plugin, $key, $value);
}

/**
 * An address of the public Matches pages.
 */
function matchUrl(array $params = array())
{
    global $g_options;
    return $g_options['scripturl'] . '?' . http_build_query(array('mode' => 'matches') + $params);
}

/**
 * The visitor: id64 and steamId ('' when not signed in with Steam), siteAdmin (an admin of HLstatsZ), matchAdmin
 * (an admin, or a player the admins made match admin, while those rights last) and a name for an admin signed in
 * with a password only.
 */
function matchUser()
{
    global $db;
    static $user = null;
    if ($user !== null) {
        return $user;
    }

    $id64    = isset($_SESSION['ID64']) && preg_match('/^7656119\d{10}$/', (string) $_SESSION['ID64']) ? (string) $_SESSION['ID64'] : '';
    $steamId = $id64 !== '' ? (string) matchSteamId($id64) : '';
    $panel   = !empty($_SESSION['loggedin']) && (int) ($_SESSION['acclevel'] ?? 0) >= 100;
    $admin   = $panel || ($id64 !== '' && isSteamAdmin($id64));

    $matchAdmin = $admin;
    // Who can book a server outside its hours (Admin > Plugins > Matches): the admins of HLstatsZ (the admin panel, and the
    // Steam admins of config.php) always, a match admin when the admins let them
    $anyHours   = $admin;
    if (!$matchAdmin && $steamId !== '' && matchInstalled()) {
        $db->query("SHOW COLUMNS FROM hlstats_Match_Admins LIKE 'bypassHours'");
        $bypass = $db->num_rows() > 0 ? 'bypassHours' : '0';
        $db->query("
            SELECT $bypass FROM hlstats_Match_Admins
            WHERE steamId = '" . $db->escape($steamId) . "' AND (expiresAt = 0 OR expiresAt > " . time() . ")
        ");
        $row        = $db->fetch_row();
        $matchAdmin = (bool) $row;
        $anyHours   = $row && (int) $row[0] === 1;
    }

    return $user = array(
        'id64'       => $id64,
        'steamId'    => $steamId,
        'signed'     => $steamId !== '',
        'siteAdmin'  => $admin,
        'matchAdmin' => $matchAdmin,
        'anyHours'   => $anyHours,
        'adminName'  => $panel && is_string($_SESSION['username'] ?? null) ? $_SESSION['username'] : '',
    );
}

/**
 * What HLstatsZ knows of a player: array(playerId in that game or null, name or ''). The name is the one of that
 * game, else the one last seen on any game.
 */
function matchPlayerLookup($steamId, $game)
{
    global $db;
    $db->query("
        SELECT u.game, p.playerId, p.lastName
        FROM hlstats_PlayerUniqueIds AS u
        JOIN hlstats_Players AS p ON p.playerId = u.playerId
        WHERE u.uniqueId = '" . $db->escape($steamId) . "'
        ORDER BY u.game = '" . $db->escape($game) . "' DESC, p.last_event DESC
        LIMIT 1
    ");
    $row = $db->fetch_array();
    if (!$row) {
        return array(null, '');
    }
    return array($row['game'] === $game ? (int) $row['playerId'] : null, matchText($row['lastName']));
}

/**
 * The players whose name is, or holds, the text given, on any game: array(array(steamId, name, exact), …). A player
 * is listed once, under the name that fits (the one of $game first, else the one last seen). The exact names come
 * first, then the players of $game, then the most recently seen. Bots and players without a Steam ID are left out.
 */
function matchPlayersByName($name, $game, $limit = 6)
{
    global $db;
    $name = trim((string) $name);
    if ($name === '') {
        return array();
    }
    // The daemon and the old pages keep some names with HTML entities: both spellings are looked for
    $exact = array();
    $like  = array();
    foreach (array_unique(array($name, htmlspecialchars($name, ENT_QUOTES))) as $spelling) {
        $exact[] = "p.lastName = '" . $db->escape($spelling) . "'";
        $like[]  = "p.lastName LIKE '%" . $db->escape(addcslashes($spelling, '\\%_')) . "%'";
    }
    $own = "p.game = '" . $db->escape($game) . "'";
    $db->query("
        SELECT u.uniqueId AS steamId,
               SUBSTRING_INDEX(GROUP_CONCAT(p.lastName ORDER BY $own DESC, p.last_event DESC SEPARATOR '\n'), '\n', 1) AS lastName,
               MAX(" . implode(' OR ', $exact) . ") AS exact
        FROM hlstats_Players AS p
        JOIN hlstats_PlayerUniqueIds AS u ON u.playerId = p.playerId AND u.game = p.game
        WHERE u.uniqueId REGEXP '^[01]:[0-9]+$'
          AND (" . implode(' OR ', $like) . ")
        GROUP BY u.uniqueId
        ORDER BY exact DESC, MAX($own) DESC, MAX(p.last_event) DESC
        LIMIT " . max(1, (int) $limit));
    $players = array();
    while ($row = $db->fetch_array()) {
        $players[] = array($row['steamId'], matchText($row['lastName']), (bool) $row['exact']);
    }
    return $players;
}

/**
 * The name a player has on Steam, for one HLstatsZ has never seen. '' when Steam does not answer.
 */
function matchSteamName($steamId)
{
    $id64 = matchSteam64($steamId);
    if ($id64 === '' || !defined('STEAM_API') || !is_string(STEAM_API) || !preg_match('/\A[a-f0-9]{32}\z/i', STEAM_API)) {
        return '';
    }
    $context = stream_context_create(array('http' => array('timeout' => 4), 'ssl' => hlstatsSsl()));
    $reply   = @file_get_contents('https://api.steampowered.com/ISteamUser/GetPlayerSummaries/v0002/?key=' . STEAM_API . '&steamids=' . $id64, false, $context);
    $data    = $reply === false ? null : json_decode($reply, true);
    $name    = $data['response']['players'][0]['personaname'] ?? '';
    return is_string($name) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? ''), 0, 64) : '';
}

/**
 * The name to show for a player: the one HLstatsZ has, else the one on Steam, else the Steam ID.
 * Returns array(playerId or null, name).
 */
function matchPlayerName($steamId, $game)
{
    list($playerId, $name) = matchPlayerLookup($steamId, $game);
    if ($name === '') {
        $name = matchSteamName($steamId);
    }
    return array($playerId, $name !== '' ? $name : matchSteam2($steamId));
}

/**
 * Hours a player has spent on the tracked servers, of one game or of all.
 */
function matchPlaytime($steamId, $game = null)
{
    global $db;
    $db->query("
        SELECT SUM(p.connection_time)
        FROM hlstats_PlayerUniqueIds AS u
        JOIN hlstats_Players AS p ON p.playerId = u.playerId
        WHERE u.uniqueId = '" . $db->escape($steamId) . "'" . ($game !== null ? " AND u.game = '" . $db->escape($game) . "'" : ''));
    list($seconds) = $db->fetch_row() ?: array(0);
    return (int) $seconds / 3600;
}

/**
 * Whether the visitor can set up a tournament. $why: the reason when not.
 */
function matchCanCreate(array $user, &$why = '')
{
    global $db;
    if ($user['matchAdmin']) {
        return true;
    }
    if (!$user['signed']) {
        $why = mt('perm.signin');
        return false;
    }
    $rule = matchOption('match_create');
    if ($rule === 0) {
        $why = mt('perm.create.admins');
        return false;
    }
    $hours = matchOption('match_min_playtime');
    if ($rule === 1 && matchPlaytime($user['steamId']) < $hours) {
        $why = mt('perm.create.hours', array('{n}' => $hours));
        return false;
    }
    $max = matchOption('match_max_upcoming', 1);
    if ($max > 0) {
        $db->query("
            SELECT COUNT(*) FROM hlstats_Tournaments
            WHERE organiser = '" . $db->escape($user['steamId']) . "' AND state IN ('registration', 'running')
        ");
        list($open) = $db->fetch_row();
        if ((int) $open >= $max) {
            $why = mt('perm.create.max', array('{n}' => $max));
            return false;
        }
    }
    return true;
}

/**
 * Whether the visitor can register into a team of a tournament of a game. $why: the reason when not.
 */
function matchCanRegister(array $user, $game, &$why = '')
{
    if (!$user['signed']) {
        $why = mt('perm.signin');
        return false;
    }
    if ($user['matchAdmin'] || matchOption('match_register', 2) !== 1) {
        return true;
    }
    // Hours on every tracked server, whatever the game: a regular of the community registers for a game that is
    // new to them. With 0 hours asked, having been seen once on a server is enough.
    $hours = matchOption('match_register_playtime');
    list(, $known) = matchPlayerLookup($user['steamId'], $game);
    if ($known === '' || matchPlaytime($user['steamId']) < $hours) {
        $why = $hours > 0 ? mt('perm.register.hours', array('{n}' => $hours)) : mt('perm.register.known');
        return false;
    }
    return true;
}

/**
 * A game for HTML: its icon (hlstatsimg/games/<game>/game.*, else the one of the game it is a mod of) and its name.
 */
function matchGameHtml($game, $name = null)
{
    global $db;
    static $games = array();
    if (!isset($games[$game])) {
        $db->query("SELECT name, realgame FROM hlstats_Games WHERE code = '" . $db->escape($game) . "'");
        $row   = $db->fetch_array() ?: array('name' => $game, 'realgame' => $game);
        $image = preg_match('/^[A-Za-z0-9_\-]+$/', (string) $game) ? getImage("/games/$game/game") : false;
        if (!$image && preg_match('/^[A-Za-z0-9_\-]+$/', (string) $row['realgame'])) {
            $image = getImage('/games/' . $row['realgame'] . '/game');
        }
        $games[$game] = array(matchText($row['name']), $image ? $image['url'] : IMAGE_PATH . '/game.png');
    }
    return '<span class="match-game"><img src="' . matchH($games[$game][1]) . '" alt="">' . matchH($name ?? $games[$game][0]) . '</span>';
}

/**
 * The games tournaments can be set up for: code => name.
 */
function matchGames()
{
    global $db;
    $db->query("
        SELECT g.code, g.name
        FROM hlstats_Match_Games AS mg
        JOIN hlstats_Games AS g ON g.code = mg.game
        WHERE g.hidden = '0'
        ORDER BY g.name
    ");
    $games = array();
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $games[$row['code']] = matchText($row['name']);
    }
    return $games;
}

/**
 * The servers of a game that can be reserved for a match: serverId => row (name, address, port, publicaddress,
 * rcon: whether it has an RCON password, without which the daemon cannot change its map).
 */
function matchServers($game)
{
    global $db;
    $db->query("
        SELECT s.serverId, s.name, s.address, s.port, s.publicaddress, s.country, s.rcon_password <> '' AS rcon
        FROM hlstats_Match_Servers AS ms
        JOIN hlstats_Servers AS s ON s.serverId = ms.serverId
        WHERE s.game = '" . $db->escape($game) . "'
        ORDER BY s.name, s.serverId
    ");
    $servers = array();
    foreach ($db->fetch_row_set() ?: array() as $row) {
        $servers[(int) $row['serverId']] = $row;
    }
    return $servers;
}

/**
 * The flag of the country of a server, as an image (the option countrydata of Admin > Options turns flags on):
 * '' when it is off or the country of the server is not known. The daemon writes the country of a server by the
 * name GeoIP gives it (hlstats_Servers.country: "United States"); hlstats_Countries names the flags its own way
 * ("United States of America"): the name, the start of a name, or one of the names below finds the flag.
 */
const MATCH_COUNTRY_NAMES = array(
    'united states' => 'US', 'united kingdom' => 'GB', 'czechia' => 'CZ', 'south korea' => 'KR', 'north korea' => 'KP', 'iran' => 'IR', 'vietnam' => 'VN', 'laos' => 'LA',
    'ivory coast' => 'CI', "côte d'ivoire" => 'CI', 'dr congo' => 'CD', 'congo republic' => 'CG', 'north macedonia' => 'MK',
    'palestine' => 'PS', 'macao' => 'MO', 'eswatini' => 'SZ', 'cabo verde' => 'CV', 'türkiye' => 'TR', 'turkey' => 'TR',
    'myanmar' => 'MM', 'brunei' => 'BN', 'russia' => 'RU', 'syria' => 'SY', 'tanzania' => 'TZ', 'micronesia' => 'FM',
    'vatican city' => 'VA', 'hong kong' => 'HK', 'bosnia and herzegovina' => 'BA', 'the netherlands' => 'NL', 'netherlands' => 'NL',
);

function matchServerFlag($serverId)
{
    global $db, $g_options;
    static $flags = null;
    if (empty($g_options['countrydata'])) {
        return '';
    }
    if ($flags === null) {
        $flags = array();
        $db->query("SELECT flag, name FROM hlstats_Countries");
        $byName = array();
        foreach ($db->fetch_row_set() ?: array() as $row) {
            $byName[mb_strtolower(trim($row['name']))] = $row['flag'];
        }
        $db->query("SELECT serverId, country, address, publicaddress FROM hlstats_Servers");
        foreach ($db->fetch_row_set() ?: array() as $row) {
            $name = mb_strtolower(trim((string) $row['country']));
            $name = $name === 'unknown' ? '' : $name;   // what the daemon writes when GeoIP has no country
            $flag = $name === '' ? '' : ($byName[$name] ?? (MATCH_COUNTRY_NAMES[$name] ?? ''));
            if ($flag === '' && mb_strlen($name) >= 4) {
                // The shortest name that starts so: "Taiwan" is "Taiwan, Province of China"
                $best = null;
                foreach ($byName as $known => $code) {
                    if (strpos($known, $name) === 0 && ($best === null || strlen($known) < strlen($best))) {
                        $best = $known;
                        $flag = $code;
                    }
                }
            }
            // No country the daemon could find (it writes 'Unknown', or nothing): the GeoIP database of the site, from
            // the address players connect to
            if ($flag === '' && ($code = matchServerFlagByIp($row)) !== '') {
                $flag = strtoupper($code);
                $row['country'] = array_search($flag, $byName, true);
                $row['country'] = $row['country'] !== false ? ucwords($row['country']) : $flag;
            }
            if ($flag !== '') {
                $flags[(int) $row['serverId']] = array('flag' => $flag, 'country' => $row['country']);
            }
        }
    }
    $row = $flags[(int) $serverId] ?? null;
    if (!$row) {
        return '';
    }
    return '<span class="hlstats-flag"><img src="' . matchH(getFlag($row['flag'])) . '" alt="' . matchH($row['flag']) . '" data-tooltip="'
         . matchH(matchText($row['country'])) . '"></span>';
}

/**
 * The country code of a server by its public address, from the GeoIP database the site has for SourceBans
 * (pages/sourcebans/GeoLite2-Country.mmdb and the geoip2 package): '' without them, or for a private address.
 */
function matchServerFlagByIp(array $server)
{
    static $ready = null;
    if ($ready === null) {
        $autoload = PAGE_PATH . '/../vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        }
        $ready = function_exists('getFlagByIP') && file_exists(PAGE_PATH . '/sourcebans/GeoLite2-Country.mmdb')
              && class_exists('\\GeoIp2\\Database\\Reader');
    }
    if (!$ready) {
        return '';
    }
    // The IP players connect to, as for the links: the public address resolved, else the address
    $ip = preg_replace('/:\d+$/', '', serverConnectUrl(trim((string) ($server['publicaddress'] ?? '')), (string) $server['address']));
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return '';
    }
    return getFlagByIP($ip);
}

/**
 * The address shown for a server: its public address as written, else address:port.
 */
function matchServerAddressText(array $server)
{
    return serverDisplayAddress($server['publicaddress'] ?? '', $server['address'], $server['port']);
}

/**
 * The address players connect a server by, for a steam://connect/ link (a host name resolved to its IP).
 */
function matchServerAddress(array $server)
{
    return serverConnectUrl(serverConnectAddress($server['publicaddress'] ?? '', $server['address'], $server['port']),
                            $server['address'] . ':' . $server['port']);
}

/**
 * The maps a match of a game can be played on (the admins' list), in alphabetical order.
 */
function matchPool($game)
{
    global $db;
    $db->query("SELECT map FROM hlstats_Match_MapPool WHERE game = '" . $db->escape($game) . "' AND enabled = 1 ORDER BY map");
    $maps = array();
    while (list($map) = $db->fetch_row()) {
        if (preg_match(MATCH_MAP_PATTERN, $map)) {
            $maps[] = $map;
        }
    }
    return $maps;
}

/**
 * The token the forms of the match pages carry, and whether a posted form has it.
 */
function matchToken()
{
    return $_SESSION['match_token'] ??= bin2hex(random_bytes(16));
}

function matchTokenOk()
{
    return is_string($_POST['match_token'] ?? null) && hash_equals(matchToken(), $_POST['match_token']);
}

/**
 * A message for the next page shown (a form is answered with a redirect): 'ok' or 'error'.
 * matchFlashes() gives them, once.
 */
function matchFlash($type, $text)
{
    $_SESSION['match_flash'][] = array($type === 'ok' ? 'ok' : 'error', (string) $text);
}

function matchFlashes()
{
    $list = is_array($_SESSION['match_flash'] ?? null) ? $_SESSION['match_flash'] : array();
    unset($_SESSION['match_flash']);
    return $list;
}

/**
 * A line of text a visitor typed: no control characters, single spaces, cut to a length.
 */
function matchClean($text, $max)
{
    $text = is_string($text) ? $text : '';
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, $max);
}
