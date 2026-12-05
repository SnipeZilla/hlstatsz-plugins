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

require_once __DIR__ . '/match_tournament.php';

// 0: nothing is posted; 1: every new tournament; 2: its organiser chooses (the box of the form is ticked to start with)
const ANNOUNCE_MODES = array(0 => 'Off', 1 => 'Every new tournament', 2 => 'The organiser chooses (ticked to start with)');

const ANNOUNCE_DEFAULTS = array(
    'mode'           => '0',
    'site_url'       => '',
    'xf_url'         => '',
    'xf_key'         => '',
    'xf_user'        => '',
    'xf_node'        => '',
    'xf_prefix'      => '0',
    'xf_tags'        => '',
    'xf_title'       => '[{game}] {title}',
    'xf_body'        => "[SIZE=5][B]{title}[/B][/SIZE]\n"
                      . "A {game} tournament organised by {organiser_link}\n"
                      . "\n"
                      . "{description}\n"
                      . "\n"
                      . "[QUOTE]{note}[/QUOTE]\n"
                      . "\n"
                      . "[B]Starts:[/B] {start}\n"
                      . "[B]Teams:[/B] {teams}\n"
                      . "[B]Rules:[/B] {rules}\n"
                      . "[B]Maps:[/B] {maps}\n"
                      . "[B]Servers:[/B] {servers}\n"
                      . "[B]Prize:[/B] {prize}\n"
                      . "\n"
                      . "[URL={url}][B]Register on the tournament page »[/B][/URL]",
    'dc_webhook'     => '',
    'dc_forum'       => '0',
    'dc_name'        => '',
    'dc_mention'     => '',
    'dc_color'       => '#f39c12',
    'dc_body'        => "**{game}** tournament by {organiser_link}\n"
                      . "\n"
                      . "{description}\n"
                      . "\n"
                      . "> {note}\n"
                      . "\n"
                      . ":calendar: **Starts:** {start}\n"
                      . ":busts_in_silhouette: **Teams:** {teams}\n"
                      . ":gear: **Rules:** {rules}\n"
                      . ":map: **Maps:** {maps}\n"
                      . ":trophy: **Prize:** {prize}\n"
                      . ":speech_balloon: **Discussion:** {forum_url}\n"
                      . "\n"
                      . "**[Register on the tournament page]({url})**",
    // Kept by HLstatsZ: the Discord server of the webhook, for the address of a message
    'dc_guild'       => '',
);

// What a template can hold, and what it is (shown in Admin > Plugins > Matches)
const ANNOUNCE_PLACEHOLDERS = array(
    '{title}'          => 'The name of the tournament',
    '{game}'           => 'Its game',
    '{organiser}'      => 'The name of its organiser',
    '{organiser_link}' => 'The name of its organiser, as a link to their Steam profile',
    '{steam_url}'      => 'The address of the Steam profile of its organiser',
    '{description}'    => 'Its description',
    '{note}'           => 'The note its organiser wrote for this post',
    '{start}'          => 'Its start time (on Discord, in the time of whoever reads it)',
    '{teams}'          => 'Team slots and team size: 8 teams, 2 per team',
    '{format}'         => '1v1, 2v2…',
    '{rules}'          => 'Its rules in a line: 2v2 · Sniper only · Best of 3 · 20 min',
    '{maps}'           => 'Its maps',
    '{servers}'        => 'Its servers',
    '{prize}'          => 'Its prize',
    '{registration}'   => 'Open, or the organiser accepts each player',
    '{url}'            => 'The address of its page, to register',
    '{forum_url}'      => 'Discord only: the address of its forum thread',
);

// What a tournament keeps of its announcements
const ANNOUNCE_COLUMNS = array(
    'announceNote'  => "varchar(500) NOT NULL default ''",
    'forumThreadId' => "int(10) unsigned NOT NULL default '0'",
    'forumUrl'      => "varchar(255) NOT NULL default ''",
    'discordUrl'    => "varchar(255) NOT NULL default ''",
    'announcedAt'   => "int(10) unsigned NOT NULL default '0'",
    'announceError' => "varchar(255) NOT NULL default ''",
);

/**
 * Whether the tables of the announcements are there.
 */
function announceInstalled()
{
    global $db;
    static $installed = null;
    if ($installed === null) {
        $db->query("SHOW TABLES LIKE 'hlstats_Match_Settings'");
        $installed = $db->num_rows() > 0;
        if ($installed) {
            $db->query("SHOW COLUMNS FROM hlstats_Tournaments LIKE 'announceError'");
            $installed = $db->num_rows() > 0;
        }
    }
    return $installed;
}

/**
 * Makes the tables and the columns of the announcements, where they are missing (update 93 does the same): what
 * was done, in lines.
 */
function announceInstall()
{
    global $db;
    $done = array();
    $db->query("SHOW TABLES LIKE 'hlstats_Match_Settings'");
    if ($db->num_rows() < 1) {
        $db->query("
            CREATE TABLE IF NOT EXISTS `hlstats_Match_Settings` (
              `keyname` varchar(64) NOT NULL default '',
              `value` text NOT NULL,
              PRIMARY KEY  (`keyname`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $done[] = 'hlstats_Match_Settings created';
    }
    foreach (ANNOUNCE_COLUMNS as $column => $type) {
        $db->query("SHOW COLUMNS FROM hlstats_Tournaments LIKE '$column'");
        if ($db->num_rows() < 1) {
            $db->query("ALTER TABLE hlstats_Tournaments ADD COLUMN `$column` $type");
            $done[] = "hlstats_Tournaments.$column added";
        }
    }
    return $done;
}


/**
 * The settings of the announcements, with the defaults for what was never saved.
 */
function announceSettings($reload = false)
{
    global $db;
    static $settings = null;
    if ($settings === null || $reload) {
        $settings = ANNOUNCE_DEFAULTS;
        if (announceInstalled()) {
            $db->query("SELECT keyname, value FROM hlstats_Match_Settings");
            foreach ($db->fetch_row_set() ?: array() as $row) {
                if (array_key_exists($row['keyname'], ANNOUNCE_DEFAULTS)) {
                    $settings[$row['keyname']] = (string) $row['value'];
                }
            }
        }
    }
    return $settings;
}

function announceSave($key, $value)
{
    global $db;
    $db->query("
        INSERT INTO hlstats_Match_Settings (keyname, value) VALUES ('" . $db->escape($key) . "', '" . $db->escape((string) $value) . "')
        ON DUPLICATE KEY UPDATE value = VALUES(value)
    ");
}

/**
 * Whether each place is set up enough to post to.
 */
function announceForumReady(array $s)
{
    return $s['xf_url'] !== '' && $s['xf_key'] !== '' && (int) $s['xf_node'] > 0;
}

function announceDiscordReady(array $s)
{
    return announceWebhookOk($s['dc_webhook']);
}

function announceWebhookOk($url)
{
    return (bool) preg_match('#^https://(?:(?:canary|ptb)\.)?discord(?:app)?\.com/api/webhooks/\d{5,25}/[A-Za-z0-9_\-]{20,100}$#', (string) $url);
}

/**
 * Whether new tournaments are posted somewhere: 0 (no), 1 (all of them), 2 (when their organiser ticks the box).
 */
function announceMode()
{
    if (!announceInstalled()) {
        return 0;
    }
    $s = announceSettings();
    if (!announceForumReady($s) && !announceDiscordReady($s)) {
        return 0;
    }
    return max(0, min(2, (int) $s['mode']));
}

/**
 * Where it is posted, in words, for the form of a tournament: "the forum and Discord".
 */
function announcePlaces()
{
    $s      = announceSettings();
    $places = array();
    if (announceForumReady($s)) {
        $places[] = mt('ann.forum');
    }
    if (announceDiscordReady($s)) {
        $places[] = mt('ann.discord');
    }
    return implode(' ' . mt('ann.and') . ' ', $places);
}

/**
 * An address of the site as anybody can open it: from the address set in Admin > Plugins > Matches > Announcements (the one
 * of hlstats.php), else from the request.
 */
function announceAbsolute($url)
{
    $url = (string) $url;
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    $site = trim(announceSettings()['site_url']);
    if ($site !== '' && preg_match('#^https?://#i', $site)) {
        // The address of hlstats.php: what comes after it is the query
        $query = strpos($url, '?') !== false ? substr($url, strpos($url, '?')) : '';
        return preg_replace('/\?.*$/', '', $site) . $query;
    }
    $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host   = preg_replace('/[^A-Za-z0-9\.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return ($https ? 'https' : 'http') . '://' . $host . ($url !== '' && $url[0] === '/' ? '' : '/') . $url;
}

/**
 * What Steam says of a player: array(name, avatar address, profile address). Empty strings when it does not answer.
 */
function announceSteamProfile($steamId)
{
    $id64 = matchSteam64($steamId);
    if ($id64 === '') {
        return array('', '', '');
    }
    $url = 'https://steamcommunity.com/profiles/' . $id64;
    if (!defined('STEAM_API') || !is_string(STEAM_API) || !preg_match('/\A[a-f0-9]{32}\z/i', STEAM_API)) {
        return array('', '', $url);
    }
    list(, $data) = announceHttp('GET', 'https://api.steampowered.com/ISteamUser/GetPlayerSummaries/v0002/?key=' . STEAM_API . '&steamids=' . $id64);
    $player = $data['response']['players'][0] ?? array();
    $name   = is_string($player['personaname'] ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $player['personaname']) ?? ''), 0, 64) : '';
    $avatar = is_string($player['avatarfull'] ?? null) && preg_match('#^https://#', $player['avatarfull']) ? $player['avatarfull'] : '';
    return array($name, $avatar, $url);
}

/**
 * A request to another site: array(HTTP status or 0, the JSON it answered or null, an error in words or '').
 * $body: an array is sent as a form, a string as it is (JSON).
 */
function announceHttp($method, $url, array $headers = array(), $body = null)
{
    $method = strtoupper($method);
    if (is_array($body)) {
        $body      = http_build_query($body);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif (is_string($body)) {
        $headers[] = 'Content-Type: application/json';
    }
    $headers[] = 'User-Agent: HLstatsZ';

    // php.ini needs allow_url_fopen = On, its default.
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return array(0, null, 'allow_url_fopen is Off in php.ini: HLstatsZ cannot reach other sites');
    }
    $context = stream_context_create(array(
        'http' => array(
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => (string) $body, 'timeout' => 10, 'ignore_errors' => true,
            'follow_location' => 0,
        ),
        'ssl'  => hlstatsSsl(),
    ));
    // fopen(): the headers of the answer are in its meta data ($http_response_header is deprecated in PHP 8.5)
    $fp     = @fopen($url, 'r', false, $context);
    $reply  = false;
    $status = 0;
    $error  = '';
    if ($fp === false) {
        $last  = error_get_last();
        $error = 'no answer' . (is_array($last) ? ': ' . preg_replace('/^fopen\([^)]*\): /', '', $last['message']) : '');
    } else {
        foreach (stream_get_meta_data($fp)['wrapper_data'] ?? array() as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        $reply = stream_get_contents($fp);
        fclose($fp);
    }
    $data = is_string($reply) && $reply !== '' ? json_decode($reply, true) : null;
    if ($error === '' && ($status < 200 || $status >= 300)) {
        $error = 'HTTP ' . $status . announceApiError($data);
    }
    return array($status, is_array($data) ? $data : null, $error);
}

/**
 * The reason an API gives for an error (XenForo: errors[].message; Discord: message), after a colon.
 */
function announceApiError($data)
{
    if (!is_array($data)) {
        return '';
    }
    $text = $data['errors'][0]['message'] ?? ($data['message'] ?? '');
    return is_string($text) && $text !== '' ? ': ' . mb_substr($text, 0, 150) : '';
}

/**
 * The values of the placeholders of the templates for a tournament ($t: tournamentLoad()), for one place: 'forum'
 * (BBCode) or 'discord' (Markdown). $forumUrl: the thread posted before, for Discord.
 */
function announceValues(array $t, $place, $forumUrl = '', ?array $profile = null)
{
    $cfg     = $t['cfg'];
    $discord = $place === 'discord';
    list($steamName, , $steamUrl) = $profile ?? array('', '', matchSteam64($t['organiser']) !== '' ? 'https://steamcommunity.com/profiles/' . matchSteam64($t['organiser']) : '');

    $organiser = '';
    if ($t['organiser'] !== '') {
        list(, $organiser) = matchPlayerLookup($t['organiser'], $t['game']);
    }
    $organiser = $organiser !== '' ? $organiser : ($t['organiserName'] !== '' ? matchText($t['organiserName']) : ($steamName !== '' ? $steamName : 'Admin'));
    $link      = $steamUrl === '' ? $organiser : ($discord ? '[' . announceMarkdown($organiser) . '](' . $steamUrl . ')' : '[URL=' . $steamUrl . ']' . announceBbcode($organiser) . '[/URL]');

    $start = (int) $t['plannedStart'];
    if ($start <= 0) {
        $when = '';
    } elseif ($discord) {
        $when = '<t:' . $start . ':F> (<t:' . $start . ':R>)';
    } else {
        $when = date('D j M Y, H:i', $start) . ' ' . date('T', $start);
    }

    $classes = matchClasses($t['game']);
    $esc     = $discord ? 'announceMarkdown' : 'announceBbcode';
    $servers = array_map(fn($row) => matchText($row['name']), tournamentServers($t['game'], $cfg));

    return array(
        '{title}'          => $esc(matchText($t['title'])),
        '{game}'           => $esc(matchText($t['gameName'] ?? $t['game'])),
        '{organiser}'      => $esc($organiser),
        '{organiser_link}' => $steamUrl === '' ? $esc($organiser) : $link,
        '{steam_url}'      => $steamUrl,
        '{description}'    => $esc(trim((string) $t['description'])),
        '{note}'           => $esc(trim((string) ($t['announceNote'] ?? ''))),
        '{start}'          => $when,
        '{teams}'          => mt('new.review.teams', array('{n}' => (int) $t['teams'])) . ', '
                            . mt($cfg['substitutes'] ? 'rule.teamsize.subs' : 'rule.teamsize.text', array('{n}' => $cfg['format'], '{subs}' => $cfg['substitutes'])),
        '{format}'         => MATCH_FORMATS[$cfg['format']],
        '{rules}'          => matchRulesLineText($t, $classes),
        '{maps}'           => $esc(implode(', ', $cfg['mapList'])),
        '{servers}'        => $esc(implode(', ', $servers)),
        '{prize}'          => $esc(matchText(trim((string) $t['prizeText']))),
        '{registration}'   => mt($cfg['joinRule'] === 'approval' ? 'rule.registration.approval' : 'rule.registration.open'),
        '{url}'            => announceAbsolute(matchUrl(array('t' => (int) $t['tournamentId']))),
        '{forum_url}'      => $discord ? $forumUrl : '',
        // Not a placeholder: the name as it is, for the author of a Discord message
        '_organiser'       => $organiser,
    );
}

/**
 * The rules of a tournament in a line, as plain text: 2v2 · Sniper only · Best of 3 · 20 min.
 */
function matchRulesLineText(array $t, array $classes)
{
    $cfg  = $t['cfg'];
    $maps = (int) ($t['teams'] ?? 0) === 2 ? $cfg['finalMaps'] : $cfg['maps'];    // (two teams: one match, the final)
    return implode(' · ', array(
        MATCH_FORMATS[$cfg['format']],
        $classes[$cfg['classRule']] ?? mt('class.only', array('{class}' => ucfirst($cfg['classRule']))),
        $maps > 1 ? ($cfg['winRule'] === 'points' ? mt('line.maps', array('{n}' => $maps)) : mt('line.bestof', array('{n}' => $maps))) : mt('line.onemap'),
        mt('line.minutes', array('{n}' => $cfg['minutesPerMap'])),
    ));
}

/**
 * A text typed by a player, made harmless in BBCode (no tag of theirs works) and in Markdown (no mention pings).
 */
function announceBbcode($text)
{
    return strtr((string) $text, array('[' => '[PLAIN][[/PLAIN]', ']' => '[PLAIN]][/PLAIN]'));
}

function announceMarkdown($text)
{
    $text = preg_replace('/([\\\\*_~`|>\[\]()#])/', '\\\\$1', (string) $text);
    return str_replace('@', "@\u{200B}", $text);
}

/**
 * A template filled in. A line that holds a placeholder whose value is empty is left out (no "Prize:" without a
 * prize), and so are the empty lines that leaves one after the other. In a line that starts with "> " (a quote on
 * Discord), a value of several lines stays in the quote.
 */
function announceRender($template, array $values)
{
    $lines = array();
    foreach (preg_split('/\r?\n/', (string) $template) as $line) {
        preg_match_all('/\{[a-z_]+\}/', $line, $found);
        $skip = false;
        foreach ($found[0] as $key) {
            if (array_key_exists($key, $values) && trim((string) $values[$key]) === '') {
                $skip = true;
                break;
            }
        }
        if ($skip) {
            continue;
        }
        $quote = strncmp($line, '> ', 2) === 0;
        $lines[] = preg_replace_callback('/\{[a-z_]+\}/', function ($m) use ($values, $quote) {
            if (!array_key_exists($m[0], $values)) {
                return $m[0];
            }
            $value = str_replace("\r", '', (string) $values[$m[0]]);
            return $quote ? str_replace("\n", "\n> ", $value) : $value;
        }, $line);
    }
    $text = implode("\n", $lines);
    return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
}

/**
 * Posts a tournament as a new thread of the forum: array(ok, thread address or error, threadId).
 */
function announceForum(array $t, array $s, ?array $profile = null)
{
    $values = announceValues($t, 'forum', '', $profile);
    $title  = mb_substr(str_replace(array('[PLAIN]', '[/PLAIN]'), '', announceRender($s['xf_title'], $values)), 0, 150);
    $title  = $title !== '' ? $title : matchText($t['title']);
    $body   = array(
        'node_id'         => (int) $s['xf_node'],
        'title'           => $title,
        'message'         => announceRender($s['xf_body'], $values),
        'discussion_open' => 1,
    );
    if ((int) $s['xf_prefix'] > 0) {
        $body['prefix_id'] = (int) $s['xf_prefix'];
    }
    $tags = array_values(array_filter(array_map('trim', explode(',', str_replace(array('{game}'), array(matchText($t['gameName'] ?? $t['game'])), $s['xf_tags'])))));
    if ($tags) {
        $body['tags'] = $tags;
    }
    $headers = array('XF-Api-Key: ' . $s['xf_key']);
    if ((int) $s['xf_user'] > 0) {
        $headers[] = 'XF-Api-User: ' . (int) $s['xf_user'];
    }
    list(, $data, $error) = announceHttp('POST', announceForumApi($s) . 'threads/', $headers, $body);
    $thread = $data['thread'] ?? null;
    if ($error !== '' || !is_array($thread) || empty($thread['thread_id'])) {
        return array(false, 'Forum: ' . ($error !== '' ? $error : 'no thread in the answer'), 0);
    }
    $url = is_string($thread['view_url'] ?? null) && preg_match('#^https?://#i', $thread['view_url'])
         ? $thread['view_url'] : rtrim($s['xf_url'], '/') . '/threads/' . (int) $thread['thread_id'] . '/';
    return array(true, $url, (int) $thread['thread_id']);
}

/**
 * The address of the REST API of the forum, from the address of the forum.
 */
function announceForumApi(array $s)
{
    $base = rtrim(preg_replace('#/(index\.php)?$#', '', trim($s['xf_url'])), '/');
    return preg_match('#/api$#', $base) ? $base . '/' : $base . '/api/';
}

/**
 * Posts a tournament on Discord: array(ok, message address or error).
 */
function announceDiscord(array $t, array $s, $forumUrl = '', ?array $profile = null)
{
    $values = announceValues($t, 'discord', $forumUrl, $profile);
    list($steamName, $avatar, $steamUrl) = $profile ?? array('', '', '');
    $color  = preg_match('/^#?([0-9a-f]{6})$/i', trim($s['dc_color']), $m) ? hexdec($m[1]) : 0xF39C12;
    $embed  = array(
        'title'       => mb_substr(matchText($t['title']), 0, 256),
        'url'         => $values['{url}'],
        'description' => mb_substr(announceRender($s['dc_body'], $values), 0, 4000),
        'color'       => $color,
        'footer'      => array('text' => mb_substr(matchText($t['gameName'] ?? $t['game']) . ' · HLstatsZ', 0, 200)),
    );
    if ((int) $t['plannedStart'] > 0) {
        $embed['timestamp'] = gmdate('c', (int) $t['plannedStart']);
    }
    if ($values['_organiser'] !== '') {
        $embed['author'] = array('name' => mb_substr($values['_organiser'], 0, 256));
        if ($steamUrl !== '') {
            $embed['author']['url'] = $steamUrl;
        }
        if ($avatar !== '') {
            $embed['author']['icon_url'] = $avatar;
        }
    }
    $payload = array('embeds' => array($embed), 'allowed_mentions' => array('parse' => array()));
    $mention = trim($s['dc_mention']);
    if ($mention !== '') {
        $payload['content'] = mb_substr($mention, 0, 200);
        // The mention typed by the admins pings: @everyone, @here, <@&role>
        $payload['allowed_mentions'] = array('parse' => array('everyone', 'roles'));
    }
    if (trim($s['dc_name']) !== '') {
        $payload['username'] = mb_substr(trim($s['dc_name']), 0, 80);
    }
    if ((int) $s['dc_forum']) {
        // A forum channel: each tournament is a post of its own
        $payload['thread_name'] = mb_substr(matchText($t['title']), 0, 100);
    }
    list(, $data, $error) = announceHttp('POST', $s['dc_webhook'] . '?wait=true', array(), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($error !== '' || !is_array($data) || empty($data['id'])) {
        return array(false, 'Discord: ' . ($error !== '' ? $error : 'no message in the answer'));
    }
    $guild = announceDiscordGuild($s);
    if ($guild === '') {
        return array(true, '');
    }
    $channel = (string) ($data['channel_id'] ?? '');
    // A post of a forum channel is a thread: its address is the one of the thread
    return array(true, 'https://discord.com/channels/' . $guild . '/' . $channel . ((int) $s['dc_forum'] ? '' : '/' . $data['id']));
}

/**
 * The Discord server of the webhook (what the address of a message needs), asked once and kept.
 */
function announceDiscordGuild(array $s)
{
    $key = substr(md5($s['dc_webhook']), 0, 8);
    if (preg_match('/^' . $key . ':(\d+)$/', $s['dc_guild'], $m)) {
        return $m[1];
    }
    list(, $data) = announceHttp('GET', $s['dc_webhook']);
    $guild = is_array($data) && preg_match('/^\d+$/', (string) ($data['guild_id'] ?? '')) ? (string) $data['guild_id'] : '';
    if ($guild !== '') {
        announceSave('dc_guild', "$key:$guild");
    }
    return $guild;
}

/**
 * Posts a tournament where it was not posted yet (a place that failed before is tried again; one that worked is
 * not posted twice), and keeps the addresses. Returns the errors (none when all went well).
 */
function tournamentAnnounce($tid)
{
    global $db;
    if (!announceInstalled()) {
        return array();
    }
    $t = tournamentLoad($tid);
    if (!$t) {
        return array();
    }
    $s       = announceSettings();
    $forum   = announceForumReady($s) && (string) ($t['forumUrl'] ?? '') === '';
    $discord = announceDiscordReady($s) && (string) ($t['discordUrl'] ?? '') === '';
    if (!$forum && !$discord) {
        return array();
    }
    $profile = $t['organiser'] !== '' ? announceSteamProfile($t['organiser']) : array('', '', '');
    $errors  = array();
    $set     = array();
    $forumUrl = (string) ($t['forumUrl'] ?? '');

    if ($forum) {
        list($ok, $text, $threadId) = announceForum($t, $s, $profile);
        if ($ok) {
            $forumUrl = $text;
            $set[]    = "forumUrl = '" . $db->escape(mb_substr($text, 0, 255)) . "', forumThreadId = " . (int) $threadId;
        } else {
            $errors[] = $text;
        }
    }
    if ($discord) {
        list($ok, $text) = announceDiscord($t, $s, $forumUrl, $profile);
        if ($ok) {
            // Posted, even when its address is not known: '#' keeps it from being posted twice
            $set[] = "discordUrl = '" . $db->escape(mb_substr($text !== '' ? $text : '#', 0, 255)) . "'";
        } else {
            $errors[] = $text;
        }
    }
    $set[] = "announceError = '" . $db->escape(mb_substr(implode(' · ', $errors), 0, 255)) . "'";
    if (count($errors) < (int) $forum + (int) $discord) {
        $set[] = 'announcedAt = ' . time();
    }
    $db->query("UPDATE hlstats_Tournaments SET " . implode(', ', $set) . " WHERE tournamentId = " . (int) $tid);
    // Also in the error log of PHP (_error.txt with DEBUG on in config.php), for the admins
    foreach ($errors as $error) {
        error_log('HLstatsZ announcement of tournament ' . (int) $tid . ': ' . $error);
    }
    return $errors;
}

/**
 * Checks the settings without posting anything: lines of array(ok, text), for Admin > Plugins > Matches.
 */
function announceCheck(array $s)
{
    $lines = array();
    if ($s['xf_url'] !== '' || $s['xf_key'] !== '') {
        if (!announceForumReady($s)) {
            $lines[] = array(false, 'Forum: the address, the API key and the forum ID are needed.');
        } else {
            $headers = array('XF-Api-Key: ' . $s['xf_key']);
            if ((int) $s['xf_user'] > 0) {
                $headers[] = 'XF-Api-User: ' . (int) $s['xf_user'];
            }
            list(, $data, $error) = announceHttp('GET', announceForumApi($s) . 'forums/' . (int) $s['xf_node'] . '/', $headers);
            $title = $data['forum']['title'] ?? '';
            if ($error !== '') {
                $lines[] = array(false, 'Forum: ' . $error . ' (' . announceForumApi($s) . ')');
            } else {
                list(, $me) = announceHttp('GET', announceForumApi($s) . 'me/', $headers);
                $who = $me['me']['username'] ?? '';
                $lines[] = array(true, 'Forum: threads go to <b>' . matchH($title) . '</b>' . ($who !== '' ? ', posted by <b>' . matchH($who) . '</b>' : '') . '.');
            }
        }
    }
    if ($s['dc_webhook'] !== '') {
        if (!announceDiscordReady($s)) {
            $lines[] = array(false, 'Discord: this is not the address of a webhook (https://discord.com/api/webhooks/…).');
        } else {
            list(, $data, $error) = announceHttp('GET', $s['dc_webhook']);
            $lines[] = $error !== ''
                ? array(false, 'Discord: ' . matchH($error))
                : array(true, 'Discord: messages are posted by the webhook <b>' . matchH($data['name'] ?? '') . '</b>.');
        }
    }
    if (!$lines) {
        $lines[] = array(false, 'Nothing is set up yet.');
    }
    return $lines;
}
