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

require_once __DIR__ . '/lib.php';

$h = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES);

echo '<div class="panel kast-admin">';
echo '<input type="hidden" name="kast_do" value="save">';

if (!kastReady()) {
    message('warning', 'The tables of KAST are not in the database. Open <a href="?mode=admin&amp;task=plugins">Plugins &rsaquo; Manage Plugins</a>: it makes them.');
    echo '</div>';
    return;
}
// Its settings are declared in Kast.plib: the daemon says them when it loads the plugin
if (!pluginSettingsDeclared($plugin)) {
    message('warning', 'The settings of KAST show here once its side on the daemon has started: within a minute of it.');
    echo '</div>';
    return;
}

// The games there are, and their servers
$games = array();
$db->query("SELECT code, name, realgame FROM hlstats_Games WHERE hidden = '0' ORDER BY name");
while ($row = $db->fetch_array()) {
    $games[$row['code']] = $row + array('servers' => array());
}
$db->query("SELECT serverId, name, game FROM hlstats_Servers ORDER BY sortorder, name");
while ($row = $db->fetch_array()) {
    if (isset($games[$row['game']])) {
        $games[$row['game']]['servers'][(int) $row['serverId']] = $row['name'];
    }
}

if (($_POST['kast_do'] ?? '') === 'save') {
    $said = array();
    $ticked = array_values(array_intersect(array_keys($games), is_array($_POST['games'] ?? null) ? $_POST['games'] : array()));
    pluginSettingSave($plugin, 'games', implode(',', $ticked));
    $servers = array();
    foreach ($games as $game) {
        $servers += $game['servers'];
    }
    $out = array_values(array_intersect(array_keys($servers), array_map('intval', is_array($_POST['skip'] ?? null) ? $_POST['skip'] : array())));
    pluginSettingSave($plugin, 'skip', implode(',', $out));
    // The servers it is not strict on (the setting loose, as Kast.plib reads it): their ids
    $free = array_values(array_intersect(array_keys($servers), array_map('intval', is_array($_POST['loose'] ?? null) ? $_POST['loose'] : array())));
    pluginSettingSave($plugin, 'loose', implode(',', $free));
    // (the settings Kast.plib declares, each between what it can be: all of them are in this form)
    pluginSettingsSave($plugin, $_POST);
    if (!empty($_POST['erase'])) {
        foreach (array('Players', 'Daily', 'Sides', 'Maps', 'Mvps') as $table) {
            $db->query("DELETE FROM hlstats_Kast_$table");
        }
        $said[] = 'every KAST, and the MVPs, are erased';
    }
    message('success', 'Saved' . ($said ? ': ' . implode(', ', $said) : '') . '. HLstatsZ picks it up within a minute.');
}

// What is in the database now
$value   = fn($key) => kastSetting($plugin, $key);
$counted = array_flip(kastGames($plugin));
$skipped = array_flip(array_map('intval', array_filter(explode(',', (string) pluginSetting($plugin, 'skip', '')), 'is_numeric')));
$loose   = array_flip(kastLoose($plugin));

if (!$counted) {
    message('warning', 'KAST is counted for no game: tick the games it is for.');
}
$db->query("SELECT COUNT(*), COALESCE(SUM(rounds), 0) FROM hlstats_Kast_Players");
list($players, $rounds) = array_map('intval', $db->fetch_row());
$db->query("SELECT COUNT(*) FROM hlstats_Kast_Mvps");
$mvps = (int) $db->fetch_row()[0];

$field = fn($key, $label, $tip, $unit = '') => '<label><span' . ($tip !== '' ? ' data-tooltip="' . $h($tip) . '"' : '') . '>' . $h($label) . '</span>'
       . '<span>' . pluginSettingInput($plugin, $key) . ' ' . $h($unit) . '</span></label>';
$tick  = fn($key, $label, $tip = '', $on = null, $class = '') => '<label class="kast-tick' . ($class !== '' ? " $class" : '') . '"><input type="checkbox" name="' . $key . '" value="1"' . (($on ?? $value($key)) ? ' checked' : '') . '> '
       . '<span' . ($tip !== '' ? ' data-tooltip="' . $h($tip) . '"' : '') . '>' . $h($label) . '</span></label>';
?>
<div class="hlstats-admin-propgroup">
<b>Games</b> <span class="kast-note"><?= nf($players) ?> players &middot; <?= nf($rounds) ?> rounds counted &middot; <?= nf($mvps) ?> MVPs</span>
<p class="kast-note">KAST is for games played in rounds where a dead player waits for the next one: Counter-Strike. In a game where the players come back (Team Fortress 2, Day of Defeat, Half-Life 2 Deathmatch...) "survived the round" means nothing: a round where a player dies twice is not counted. The games of each server are listed with their servers: tick <i>Not counted</i> on a server of a game it is for to leave it out (a deathmatch, a fun mod).</p>
<p class="kast-note"><i>Non-strict</i> is for those other games, any with two teams (Left 4 Dead against bots too, where HLstatsZ counts the bots: IgnoreBots off in the settings of that server). On a server ticked so, where the players come back each life is a round: with a kill or an assist before he died, or his death traded, and survived when he still lived as the round or the map ended. A round needs no end line from the game there, and what HLstatsZ itself does not count is not counted: a kill on a server with fewer players than its MinPlayers, or in its bonus round (BonusRoundIgnore). A round nobody comes back in is counted as ever. Not for a deathmatch where every player is on his own (no teams, or a server whose Game Type is deathmatch): KAST is of two teams, nothing is counted there.</p>
<div class="kast-games-admin">
<?php
foreach ($games as $code => $game) {
    echo '<div class="kast-game-admin"><label class="kast-tick"><input type="checkbox" name="games[]" value="' . $h($code) . '"' . (isset($counted[$code]) ? ' checked' : '') . '> <b>' . $h($game['name']) . '</b></label>';
    foreach ($game['servers'] as $serverId => $server) {
        echo '<div class="kast-server-row"><label class="kast-tick kast-server"><input type="checkbox" name="skip[]" value="' . $serverId . '"' . (isset($skipped[$serverId]) ? ' checked' : '') . '> <span>' . $h($server) . '</span> <small>Not counted</small></label>'
           . '<label class="kast-tick kast-loose"><input type="checkbox" name="loose[]" value="' . $serverId . '"' . (isset($loose[$serverId]) ? ' checked' : '') . '> <small>Non-strict</small></label></div>';
    }
    echo '</div>';
}
?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>A round</b>
<div class="kast-fields">
    <?= $field('trade', 'Traded within', 'A player killed by an enemy who is killed by one of his team mates within that many seconds was traded. Stat sites use 3 to 5.', 'seconds') ?>
    <?= $field('assist', 'Damage for an assist', 'To an enemy a team mate killed in that round. Counter-Strike 2 gives an assist for 41. In Counter-Strike 2 and Global Offensive the game says who has an assist itself, and that is what is counted.', 'health') ?>
    <?= $tick('flash', 'A flash assist is an assist', 'Counter-Strike 2 and Global Offensive: an enemy killed while he is blinded by your flashbang') ?>
    <?= $tick('logdetail', 'Switch the logging of hits on', 'The assists and the ADR come from the hits (mp_logdetail). A game server that does not log them is told to (mp_logdetail 1 or 3, by rcon), at each map.') ?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>The ladder</b>
<div class="kast-fields">
    <?= $field('min_rounds', 'Rounds to be on it', 'Fewer rounds say little: 50 rounds are two or three maps', 'rounds') ?>
    <?= $field('days', 'The last days', 'The second ladder, the form of a player, the MVPs of the last days', 'days') ?>
    <?= $field('recent_rounds', 'Rounds in those days', 'To be on the ladder of the last days', 'rounds') ?>
    <?= $field('keep', 'Keep each day', 'For the ladder of the last days and the form of the players. 0: always.', 'days') ?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>The MVP of each map</b>
<div class="kast-fields">
    <?= $tick('mvp', 'An MVP for each map', 'The best KAST of the map, told in game when the next map has started (Counter-Strike 2: when the match ends). Each game it is counted on has the daily award KAST MVP, the player who was MVP most often that day: Game Settings > the game > Plyr Action Awards') ?>
    <?= $field('mvp_rounds', 'Played at least', 'Rounds of the map, to be its MVP. Where each life is a round (Non-strict): his kills, assists and deaths together.', 'rounds') ?>
    <?= $field('mvp_players', 'Players who did', 'A map has an MVP when that many players played enough of it', 'players') ?>
    <?= $field('mvp_kast', 'KAST at least', '', '%') ?>
    <?= $field('mvp_adr', 'ADR at least', 'A player who survives every round hiding has a high KAST and a low ADR: this keeps him from being the MVP. Only where the hits are logged. 0: no minimum.', '') ?>
    <?= $field('points', 'Points for the MVP', 'Points of the ranking of HLstatsZ. 0: none.', 'points') ?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>Daily awards</b>
<p class="kast-note">The best of each day in each game KAST is counted on, given by HLstatsZ with its other awards (hlstats-awards.pl, each night): on the Daily Awards page and with the awards of the player, and who leads since the start on the Global Awards page. With KAST MVP, the player who was MVP most often that day. Each game has them from the start: Game Settings &rsaquo; the game &rsaquo; Plugin Awards, where they are renamed or taken off. One taken off comes back when HLstatsZ starts again, while it is ticked here; unticked, nobody gets it any more.</p>
<div class="kast-fields">
    <?= $tick('award_assists', 'KAST Assists', 'The most assists of the day (with the flash assists, when they are assists)') ?>
    <?= $tick('award_adr', 'KAST ADR', 'The best ADR of the day, where the hits are logged. Since the start: among the players on the ladder.') ?>
    <?= $tick('award_percent', 'KAST %', 'The best KAST of the day. Since the start: the first of the ladder.') ?>
    <?= $tick('award_trades', 'KAST Trades', 'The most trade kills of the day: an enemy killed a few seconds after he killed a team mate') ?>
    <?= $field('award_rounds', 'Played that day', 'Rounds, for KAST ADR and KAST %: a few good rounds say little', 'rounds') ?>
    <?= $tick('ribbons', 'Ribbons', 'Bronze, silver and gold, for the players who won KAST MVP or one of these awards 5, 10 and 25 times: Game Settings > the game > Ribbons') ?>
</div>
</div>

<div class="hlstats-admin-propgroup">
<b>In game</b>
<div class="kast-fields">
    <?= $tick('say', 'Tell the players', 'The MVP of the map, and !kast (a player\'s KAST) and !kast top (the three best)') ?>
    <?= $tick('summary', 'Each his KAST of the map', 'When a map ends, each player who played 3 rounds of it reads his KAST, K, A, S, T and ADR') ?>
    <?= $tick('erase', 'Erase every KAST', 'And the MVPs. The settings stay.', false, 'kast-danger') ?>
</div>
</div>

<div class="kast-bar"><button type="submit" class="hlstats-btn is-primary">Save</button></div>
</div>
