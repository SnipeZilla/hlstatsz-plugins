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

$h   = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$now = time();

echo '<div class="panel elo-admin">';
echo '<input type="hidden" name="elo_do" value="save">';

$db->query("SHOW TABLES LIKE 'hlstats_Elo_Results'");
if ($db->num_rows() < 1) {
    message('warning', 'The tables of ELO are not in the database. Open <a href="?mode=admin&amp;task=plugins">Plugins &rsaquo; Manage Plugins</a>: it makes them.');
    echo '</div>';
    return;
}

// Its settings are declared in Elo.plib: the daemon says them when it loads the plugin
if (!pluginSettingsDeclared($plugin)) {
    message('warning', 'The settings of ELO show here once its side on the daemon has started: within a minute of it.');
    echo '</div>';
    return;
}
$every = array(0 => 'Never', 1 => 'Month', 2 => '2 months', 3 => '3 months', 4 => '4 months', 6 => '6 months', 12 => 'Year');

// The servers there are, by game
$servers = array();
$db->query("
    SELECT s.serverId, s.name, s.game, g.name AS gameName
    FROM hlstats_Servers AS s
    LEFT JOIN hlstats_Games AS g ON g.code = s.game
    ORDER BY g.name, s.game, s.sortorder, s.name
");
while ($row = $db->fetch_array()) {
    $servers[(int) $row['serverId']] = $row;
}

if (($_POST['elo_do'] ?? '') === 'save') {
    $said = array();

    $rated = array_intersect_key($servers, array_flip(array_map('intval', is_array($_POST['servers'] ?? null) ? $_POST['servers'] : array())));
    $db->query("DELETE FROM hlstats_Elo_Servers");
    foreach (array_keys($rated) as $serverId) {
        $db->query("INSERT INTO hlstats_Elo_Servers (serverId) VALUES ($serverId)");
    }
    // What a rated server has of its own, "Played at least" (the setting per_server, as Elo.plib reads it: id of a
    // server => {"minutes": 5}), between what the setting can be. An empty box: the setting of all.
    $declared = pluginSettingsDeclared($plugin);
    $posted   = is_array($_POST['own'] ?? null) ? $_POST['own'] : array();
    $own      = array();
    foreach (array_keys($rated) as $serverId) {
        $given = $posted[$serverId]['minutes'] ?? '';
        if (isset($declared['minutes']) && is_scalar($given) && preg_match('/^\d{1,6}$/', trim((string) $given))) {
            $own[$serverId]['minutes'] = max($declared['minutes']['min'], min($declared['minutes']['max'], (int) $given));
        }
    }
    pluginSettingSave($plugin, 'per_server', $own ? json_encode($own, JSON_FORCE_OBJECT) : null);
    // (the settings Elo.plib declares, each between what it can be: all of them are in this form)
    pluginSettingsSave($plugin, $_POST);
    $months = (int) ($_POST['season_months'] ?? 0);
    pluginSettingSave($plugin, 'season_months', isset($every[$months]) ? $months : 0);

    if (!empty($_POST['start_over'])) {
        // Everything that was rated, and the seasons: season 1 starts now. The rated servers and the settings stay.
        foreach (array('Players', 'Matches', 'Results', 'Seasons') as $table) {
            $db->query("DELETE FROM hlstats_Elo_$table");
        }
        $db->query("INSERT INTO hlstats_Elo_Seasons (season, startTime) VALUES (1, $now)");
        $said[] = 'every ELO and every match is erased: season 1 starts now';
    } elseif (!empty($_POST['new_season'])) {
        $db->query("SELECT COALESCE(MAX(season), 0) + 1 FROM hlstats_Elo_Seasons");
        $next = (int) $db->fetch_row()[0];
        $db->query("INSERT INTO hlstats_Elo_Seasons (season, startTime) VALUES ($next, $now)");
        $said[] = "season $next starts now";
    }
    message('success', 'Saved' . ($said ? ': ' . implode(', ', $said) : '') . '. HLstatsZ picks it up within a minute.');
}

// What is in the database now
$value = fn($key) => (int) pluginSetting($plugin, $key);
$rated = array();
$db->query("SELECT serverId FROM hlstats_Elo_Servers");
while ($row = $db->fetch_row()) {
    $rated[(int) $row[0]] = true;
}
$own = json_decode((string) pluginSetting($plugin, 'per_server', ''), true);
$own = is_array($own) ? $own : array();
$db->query("SELECT season, startTime FROM hlstats_Elo_Seasons WHERE startTime <= $now ORDER BY season DESC LIMIT 1");
list($season, $since) = array_map('intval', $db->fetch_row() ?: array(1, $now));
$db->query("SELECT COUNT(*) FROM hlstats_Elo_Matches WHERE season = $season");
$played = (int) $db->fetch_row()[0];
$months = (int) pluginSetting($plugin, 'season_months');
$months = isset($every[$months]) ? $months : 0;
// (the next one starts with a month: so many months after the month this one started in)
$next   = $months ? mktime(0, 0, 0, (int) date('n', $since) + $months, 1, (int) date('Y', $since)) : 0;

if (!$rated) {
    message('warning', 'No server is rated yet: tick the ones whose maps are matches.');
}

$field = fn($key, $label, $tip, $unit = '') => '<label><span' . ($tip !== '' ? ' data-tooltip="' . $h($tip) . '"' : '') . '>' . $h($label) . '</span>'
       . '<span>' . pluginSettingInput($plugin, $key) . ' ' . $h($unit) . '</span></label>';
$tick  = fn($key, $label, $tip = '', $on = null, $class = '') => '<label class="elo-tick' . ($class !== '' ? " $class" : '') . '"><input type="checkbox" name="' . $key . '" value="1"' . (($on ?? $value($key)) ? ' checked' : '') . '> '
       . '<span' . ($tip !== '' ? ' data-tooltip="' . $h($tip) . '"' : '') . '>' . $h($label) . '</span></label>';
// A rated server's own "Played at least": empty, it has the setting of all (grey in the box)
$declared = pluginSettingsDeclared($plugin);
$ownBox   = fn($serverId, $key, $unit, $tip) => '<label class="elo-own"><input type="number" name="own[' . $serverId . '][' . $key . ']" value="' . $h($own[$serverId][$key] ?? '') . '"'
          . ' min="' . $declared[$key]['min'] . '" max="' . $declared[$key]['max'] . '" placeholder="' . $value($key) . '"> <small data-tooltip="' . $h($tip) . '">' . $h($unit) . '</small></label>';
?>
<div class="hlstats-admin-propgroup">
<b>Rated servers</b>
<p class="elo-note">ELO rates matches between two teams of players, like matchmaking platforms do. Bots count where HLstatsZ counts them (IgnoreBots 0 or -1, e.g. Left 4 Dead): players against bots is then a match. A map without teams, or a server whose game type is deathmatch, is rated free-for-all: player against player, by kills.<br>
A match needs the players HLstatsZ needs to give points on its server (MinPlayers), and a player on each team who was there for enough of it. A rated server can have its own <i>Played at least</i>: left empty, it has the one of all, below.</p>
<div class="elo-games-admin">
<?php
// (the servers of each game: a server's name, its tick, and what it has of its own, in columns)
$game = null;
foreach ($servers as $serverId => $server) {
    if ($server['game'] !== $game) {
        echo ($game !== null ? '</div>' : '') . '<div class="elo-game-admin"><b class="elo-game">' . $h($server['gameName'] ?? $server['game']) . '</b>';
        $game = $server['game'];
    }
    echo '<div class="elo-server-row"><span class="elo-server-name">' . $h($server['name']) . '</span>'
       . '<label class="elo-tick elo-rated"><input type="checkbox" name="servers[]" value="' . $serverId . '"' . (isset($rated[$serverId]) ? ' checked' : '') . '> <small>Rated</small></label>'
       . $ownBox($serverId, 'minutes', 'min', 'Played at least, on this server. Empty: ' . $value('minutes') . ' minutes, the setting of all.') . '</div>';
}
echo $game !== null ? '</div>' : '';
?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>A match</b>
<div class="elo-fields">
    <?= $field('minutes', 'Played at least', 'A shorter map is not rated. A rated server can have its own, above.', 'minutes') ?>
    <?= $field('share', 'A player was there for', 'Of the match, on one team. Also when he left before the end.', '% at least') ?>
    <?= $field('bot_elo', 'ELO of a team of bots', 'Where HLstatsZ counts the bots (IgnoreBots 0 or -1). Beating the bots gives less and less to a player above it, and losing to them takes more.', '') ?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>ELO</b>
<div class="elo-fields">
    <?= $field('points', 'An even match', 'What two teams of the same ELO play for. More for beating a stronger team, less for a weaker one.', 'points') ?>
    <?= $field('placement', 'Placement matches', 'The first matches of a season: they count double, and the ELO shows when they are played. 0: none.', '') ?>
    <?= $tick('say', 'Tell the players in game', 'Each player who played a match is told what it did when he joins a team again (on the next map): the score, and his ELO. And a player who types elo in the chat is told his ELO.') ?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>Seasons</b> <span class="elo-note">Season <?= $season ?>, since <?= $h(date('Y-m-d', $since)) ?> &middot; <?= $played ?> matches<?= $next ? ' &middot; season ' . ($season + 1) . ' on ' . $h(date('Y-m-d', $next)) : '' ?></span>
<div class="elo-fields">
    <label><span data-tooltip="It starts with a month">A new season every</span>
        <select name="season_months"><?php foreach ($every as $n => $label) { echo '<option value="' . $n . '"' . ($n === $months ? ' selected' : '') . '>' . $h($label) . '</option>'; } ?></select></label>
    <?= $field('season_keep', 'A player keeps', 'Of the distance between 1,000 and where he finished. 0: everyone starts at 1,000 again. 100: nothing changes.', '%') ?>
    <?= $field('reward_1', 'Points for the 1st', 'Points of the ranking of HLstatsZ, given to the first of each game when a season ends. Two with the same ELO have the same place. 0: none.', 'points') ?>
    <?= $field('reward_2', 'Points for the 2nd', '', 'points') ?>
    <?= $field('reward_3', 'Points for the 3rd', '', 'points') ?>
    <?= $tick('awards', 'Awards for the first three', 'ELO Gold, Silver and Bronze: in the awards of each game of a rated server from the start (Global Awards), and when a season ends its first three get them (the awards of the player). Renamed in Game Settings > the game > Plugin Awards. Taken off there, they come back: untick this to stop them.') ?>
    <?= $tick('new_season', 'Start season ' . ($season + 1) . ' now', '', false) ?>
    <?= $tick('start_over', 'Erase every ELO and match', 'Season 1 starts now. The rated servers and these settings stay.', false, 'elo-danger') ?>
</div>
</div>

<div class="elo-bar"><button type="submit" class="hlstats-btn is-primary">Save</button></div>
</div>
