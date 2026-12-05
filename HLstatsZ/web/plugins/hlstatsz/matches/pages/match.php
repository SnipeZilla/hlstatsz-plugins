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

$db->query("
    SELECT m.*, s.name AS serverName, s.address, s.port, s.publicaddress, g.name AS gameName
    FROM hlstats_Matches AS m
    LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
    LEFT JOIN hlstats_Games AS g ON g.code = m.game
    WHERE m.matchId = $mid
");
$m = $db->fetch_array();
if (!$m) {
    echo '<p class="match-empty">' . mt('err.match') . '</p>';
    return;
}

$t = (int) $m['tournamentId'] ? tournamentLoad((int) $m['tournamentId']) : null;
if ($t && tournamentSync($t)) {
    // The match may just have been given back by the daemon, or its teams be known now
    $t = tournamentLoad((int) $m['tournamentId']);
    $db->query("
        SELECT m.*, s.name AS serverName, s.address, s.port, s.publicaddress, g.name AS gameName
        FROM hlstats_Matches AS m
        LEFT JOIN hlstats_Servers AS s ON s.serverId = m.serverId
        LEFT JOIN hlstats_Games AS g ON g.code = m.game
        WHERE m.matchId = $mid
    ");
    $m = $db->fetch_array();
}

$cfg     = matchSettings($m['settings']);
$state   = $m['state'];
$teams   = $t ? tournamentTeams($t) : array();
$slots   = array(1 => (int) $m['team1Slot'], 2 => (int) $m['team2Slot']);
$names   = array();
foreach ($slots as $side => $slot) {
    $names[$side] = isset($teams[$slot]) ? $teams[$slot]['name'] : matchText($m["team{$side}Name"]);
    if ($names[$side] === '') {
        $names[$side] = mt('team.tbd');
    }
}
$manager = $t && tournamentCanManage($t, $user);
$known   = $slots[1] && $slots[2];
$running = $t && $t['state'] === 'running';
// Another server or another time, from who manages the tournament: until the match starts
$move    = $manager && $running && $known && (in_array($state, array('scheduled', 'checkin'), true)
           || ($state === 'pending' && trim((string) $m['stateReason']) !== ''));

$db->query("SELECT mapOrder, map, score1, score2, winner, startedAt, endedAt FROM hlstats_Match_Maps WHERE matchId = $mid ORDER BY mapOrder");
$maps = $db->fetch_row_set() ?: array();

$db->query("
    SELECT mp.*, IFNULL(mp.playerId, u.playerId) AS knownId, p.lastName, tp.name AS registeredName
    FROM hlstats_Match_Players AS mp
    LEFT JOIN hlstats_PlayerUniqueIds AS u ON u.uniqueId = mp.steamId AND u.game = '" . $db->escape($m['game']) . "'
    LEFT JOIN hlstats_Players AS p ON p.playerId = IFNULL(mp.playerId, u.playerId)
    LEFT JOIN hlstats_Tournament_Players AS tp ON tp.tournamentId = " . (int) $m['tournamentId'] . " AND tp.steamId = mp.steamId
    WHERE mp.matchId = $mid
    ORDER BY mp.team, FIELD(mp.role, 'player', 'substitute', 'waitlist'), " . MATCH_SCORE_SQL . " DESC, mp.kills DESC, p.lastName, mp.steamId
");
$sides = array(1 => array(), 2 => array());
foreach ($db->fetch_row_set() ?: array() as $p) {
    if (isset($sides[(int) $p['team']])) {
        $sides[(int) $p['team']][] = $p;
    }
}
$played = $sides[1] || $sides[2];

foreach ($maps as $map) {
    if ((int) $map['mapOrder'] === (int) $m['currentMap']) {
        $m['liveScore1'] = $map['score1'];
        $m['liveScore2'] = $map['score2'];
    }
}
$count  = max(1, $maps ? count($maps) : $cfg['maps']);
$score  = matchScore($m, $count);
$win    = (int) $m['winner'];
$reason = trim((string) $m['stateReason']);
?>
<div class="match-details" data-match-id="<?= $mid ?>" data-match-state="<?= matchH($state) ?>"<?php
    // Being played, or about to: the script reads it again every 15 seconds
    if (in_array($state, array('checkin', 'warmup', 'live', 'paused'), true)) { echo ' data-match-live="' . matchH(matchUrl(array('m' => $mid))) . '"'; } ?>>

<?php if (!is_ajax()): ?>
<p class="match-crumb">
    <?php if ($t): ?>
    <a href="<?= matchH(matchUrl(array('t' => (int) $t['tournamentId']))) ?>">&larr; <?= matchH(matchText($t['title'])) ?></a>
    <?php else: ?>
    <a href="<?= matchH(matchUrl()) ?>">&larr; <?= mt('title') ?></a>
    <?php endif; ?>
</p>
<?php endif; ?>

<div class="match-card match-head">
    <div class="match-head-title">
        <div class="match-title"><?= matchH(matchText($m['title'])) ?></div>
        <?= matchBadge($state) ?>
        <span class="match-tcard-game"><?= matchGameHtml($m['game']) ?></span>
    </div>
    <div class="match-versus">
        <div class="match-side<?= $win === 1 ? ' is-winner' : '' ?>"><?= matchH($names[1]) ?></div>
        <div class="match-score">
            <?php if ($score[0] !== ''): ?>
            <b><?= $score[0] ?> &ndash; <?= $score[1] ?></b>
            <span><?= $count > 1
                ? mt('m.score.maps') . ' &middot; ' . (int) $m['score1'] . ' &ndash; ' . (int) $m['score2'] . ' ' . mt('m.score.points')
                : mt('m.score.points') ?></span>
            <?php else: ?>
            <b>vs</b>
            <?php endif; ?>
        </div>
        <div class="match-side<?= $win === 2 ? ' is-winner' : '' ?>"><?= matchH($names[2]) ?></div>
    </div>
    <?php if ($state === 'finished'): ?>
    <div class="match-result"><?= $win ? mt('m.wins', array('{team}' => matchH($names[$win]))) : mt('box.draw') ?></div>
    <?php endif; ?>
    <?php if ($reason !== ''): ?>
    <div class="match-reason"><?= ($state === 'pending' ? mt('m.lasttry') . ' ' : '') . matchH(matchReason($reason)) ?></div>
    <?php endif; ?>
</div>

<?php if ($state === 'warmup'): ?>
<div class="match-note"><?= mt('m.note.warmup', array('{n}' => max(1, (int) $m['currentMap']))) ?><?= $cfg['walkIn'] ? ' ' . mt('m.note.walkin') : '' ?>
    <?= mt('m.note.warmup.until', array('{time}' => matchTime($m['reservedUntil']))) ?></div>
<?php elseif ($state === 'live'): ?>
<div class="match-note"><?= mt('m.note.live', array('{n}' => max(1, (int) $m['currentMap']))) ?></div>
<?php elseif ($state === 'scheduled' || $state === 'checkin'): ?>
<div class="match-note"><?= mt('m.note.scheduled', array('{min}' => max(MATCH_WARMUP_OPENS, $cfg['earlyMinutes']))) ?><?= $cfg['earlyMinutes'] ? ' ' . mt('m.note.early', array('{min}' => $cfg['earlyMinutes'])) : '' ?></div>
<?php endif; ?>

<?php if ($state === 'pending' && $running): ?>
<div class="match-note"><?= mt(!$known ? 'm.note.waiting' : ($reason === '' ? 'm.note.booking' : 'm.note.organiser')) ?></div>
<?php endif; ?>

<?php if ((int) $m['startTime'] > 0): ?>
<div class="match-card">
    <dl class="match-facts">
        <dt><?= mt($state === 'scheduled' || $state === 'checkin' ? 'm.starts' : 'm.started') ?></dt>
        <dd><?= matchTime($m['startTime'], $state === 'scheduled' || $state === 'checkin') ?></dd>
        <dt><?= mt('m.server') ?></dt><dd><?= matchServerHtml($m) ?></dd>
        <?php if ($state === 'scheduled' || $state === 'checkin'): ?>
        <dt><?= mt('m.until') ?></dt><dd><?= matchTime($m['reservedUntil']) ?></dd>
        <?php endif; ?>
    </dl>
</div>
<?php endif; ?>

<?php if ($maps): ?>
<div class="responsive-table">
<table class="match-table">
    <thead><tr><th class="left">#</th><th class="left"><?= mt('m.map') ?></th><th><?= matchH($names[1]) ?></th><th><?= matchH($names[2]) ?></th><th class="left"><?= mt('rule.winner') ?></th></tr></thead>
    <tbody>
    <?php foreach ($maps as $map):
        $done    = (int) $map['endedAt'] > 0;
        $current = !$done && (int) $map['mapOrder'] === (int) $m['currentMap'] && in_array($state, array('warmup', 'live', 'paused'), true);
    ?>
    <tr<?= $current ? ' class="is-current"' : '' ?>>
        <td class="left"><?= (int) $map['mapOrder'] ?></td>
        <td class="left"><?= matchH($map['map']) ?></td>
        <td><?= $done || $current ? (int) $map['score1'] : '' ?></td>
        <td><?= $done || $current ? (int) $map['score2'] : '' ?></td>
        <td class="left"><?= $done ? ((int) $map['winner'] ? matchH($names[(int) $map['winner']]) : mt('box.draw')) : ($current ? matchBadge($state) : '') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<div class="match-grid">
<?php foreach (array(1, 2) as $side): ?>
    <div class="match-roster">
        <?php if ($played): ?>
        <div class="responsive-table">
        <table class="match-table">
            <thead><tr>
                <th class="left"><?= matchH($names[$side]) ?></th>
                <th data-tooltip="<?= matchH(mt('m.kills')) ?>">K</th><th data-tooltip="<?= matchH(mt('m.deaths')) ?>">D</th>
                <th data-tooltip="<?= matchH(mt('m.headshots')) ?>">HS</th><th data-tooltip="<?= matchH(mt('m.points')) ?>">Pts</th>
            </tr></thead>
            <tbody>
            <?php if (!$sides[$side]): ?>
            <tr><td class="left match-muted" colspan="5"><?= mt('m.noplayer') ?></td></tr>
            <?php endif; ?>
            <?php foreach ($sides[$side] as $p):
                $name = $p['lastName'] !== null && $p['lastName'] !== '' ? matchText($p['lastName']) : ((string) $p['registeredName'] !== '' ? $p['registeredName'] : matchSteam2($p['steamId']));
                $tags = '';
                if ($p['role'] !== 'player') {
                    $tags .= ' <span class="match-tag">' . mt('tag.substitute') . '</span>';
                } elseif ($state === 'warmup') {
                    $tags .= (int) $p['ready'] ? ' <span class="match-tag is-ok">' . mt('tag.ready') . '</span>' : ' <span class="match-tag">' . mt('tag.notready') . '</span>';
                }
                if ((int) $p['disconnects'] > 0) {
                    $tags .= ' <span class="match-tag is-warn" data-tooltip="' . matchH(mt('tag.left.tip')) . '">' . mt('tag.left', array('{n}' => (int) $p['disconnects'])) . '</span>';
                }
            ?>
            <tr>
                <td class="left"><?= matchPlayerHtml($p['knownId'], $name, $p['steamId']) . $tags ?></td>
                <td><?= (int) $p['kills'] ?></td>
                <td><?= (int) $p['deaths'] ?></td>
                <td><?= (int) $p['headshots'] ?></td>
                <td><b><?= (int) $p['kills'] - (int) $p['suicides'] - (int) $p['teamKills'] ?></b></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
        <div class="match-card">
            <b><?= matchH($names[$side]) ?></b>
            <ul class="match-team-players">
                <?php $n = 0; foreach ($teams[$slots[$side]]['players'] ?? array() as $p): if ((int) $p['approved']): $n++; ?>
                <li><span class="match-team-player"><?= matchPlayerHtml($p['playerId'], $p['shown'], $p['steamId']) ?></span>
                    <?php if ($n > $cfg['format']): ?><span class="match-tag"><?= mt('tag.substitute') ?></span><?php endif; ?></li>
                <?php endif; endforeach; ?>
                <?php if (!$n): ?><li class="is-free"><?= mt('m.noplayer') ?></li><?php endif; ?>
            </ul>
        </div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
</div>

<?php
/* Who manages the tournament decides a match that is not played, or has one played again */
// Before it has a server: the one it is planned on (the daemon books it there)
$planForm = $manager && $running && $state === 'pending' && count($planServers = tournamentServers($m['game'], $t['cfg'])) > 1;
if ($manager && ($known || $planForm) && $reason !== 'bye'):
    $decide = $running && (in_array($state, array('pending', 'scheduled', 'checkin'), true) || ($state === 'finished' && !$win));
    $again  = in_array($t['state'], array('running', 'finished'), true) && in_array($state, array('finished', 'forfeit'), true);
    $stop   = $running && in_array($state, array('warmup', 'live', 'paused'), true);
    if ($decide || $again || $stop || $move || $planForm): ?>
<div class="match-card match-tools">
    <b><?= mt('m.tools') ?></b>
    <?php if ($planForm):
        $planned = tournamentServerPlan($t, tournamentMatches((int) $t['tournamentId']))[(int) $m['round']][(int) $m['bracketPos']] ?? 0; ?>
    <form method="post" action="<?= matchH(matchUrl()) ?>" class="match-reserve-form">
        <input type="hidden" name="match_do" value="plan_server">
        <input type="hidden" name="match_token" value="<?= matchToken() ?>">
        <input type="hidden" name="m" value="<?= $mid ?>">
        <label><?= mt('m.plan.server') ?>
            <select name="server" required>
                <?php foreach ($planServers as $id => $server): ?>
                <option value="<?= $id ?>"<?= (int) $id === (int) $planned ? ' selected' : '' ?>><?= matchH(matchText($server['name'])) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="hlstats-btn is-small"><?= mt('save') ?></button>
    </form>
    <p class="match-muted"><?= mt('m.plan.hint') ?></p>
    <?php endif; ?>
    <?php if ($move):
        $servers = matchServers($m['game']);
        $roundsN = count(tournamentMatches((int) $t['tournamentId']));
        $list    = tournamentMaps($t['cfg'], (int) $m['round'], $roundsN);
        $minutes = (int) ceil(matchReservedUntil(0, $t['cfg'], max(1, count($list))) / 60);
        // What the script checks before the form is sent: the slots taken by the other matches
        $busy    = array_values(array_filter(tournamentTaken(array_keys($servers), (int) $t['tournamentId']),
                       fn($row) => !($row[0] === (int) $m['serverId'] && $row[1] === (int) $m['startTime'])));
        $current = (int) $m['serverId'] ?: (int) (array_key_first(tournamentServers($m['game'], $t['cfg'])) ?? 0);
    ?>
    <?php if ($servers): ?>
    <form method="post" action="<?= matchH(matchUrl()) ?>" class="match-reserve-form" data-taken="<?= matchH(json_encode($busy)) ?>" data-open="<?= matchH(json_encode((object) matchServerOpenings(array_keys($servers)))) ?>"<?= $user['anyHours'] ? ' data-any-hours="1"' : '' ?> data-minutes="<?= $minutes ?>">
        <input type="hidden" name="match_do" value="reserve">
        <input type="hidden" name="match_token" value="<?= matchToken() ?>">
        <input type="hidden" name="m" value="<?= $mid ?>">
        <input type="hidden" name="start_ts" value="0">
        <label><?= mt('m.reserve.server') ?>
            <select name="server" required>
                <?php foreach ($servers as $id => $server): ?>
                <option value="<?= $id ?>"<?= $id === $current ? ' selected' : '' ?>><?= matchH(matchText($server['name']) . (trim((string) $server['country']) !== '' ? ' (' . matchText($server['country']) . ')' : '')) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?= mt('m.reserve.when') ?>
            <?php // A match that has its time keeps it unless it is changed: another server only ?>
            <input type="datetime-local" data-ts="start_ts" data-days="<?= max(1, matchOption('match_book_ahead', 30)) ?>"<?= $state === 'pending' ? ' data-min-lead="' . (TOURNAMENT_LEAD_MINUTES + 1) . '"' : ' data-value-ts="' . (int) $m['startTime'] . '"' ?> required>
        </label>
        <button type="submit" class="hlstats-btn is-small is-primary"><?= mt($state === 'pending' ? 'm.reserve.go' : 'm.reserve.move') ?></button>
        <span class="match-reserve-msg" role="status"></span>
    </form>
    <p class="match-muted"><?= ($state === 'pending' ? '' : mt('m.reserve.hint') . ' ') . mt('m.reserve.text', array('{min}' => $minutes, '{maps}' => matchH(implode(', ', $list)))) ?></p>
    <?php else: ?>
    <p class="match-muted"><?= mt('m.reserve.noserver') ?></p>
    <?php endif; ?>
    <?php endif; ?>
    <div class="match-bar">
        <?php if ($decide): foreach (array(1, 2) as $side): ?>
        <?= matchButton('winner', mt('m.tools.winner', array('{team}' => matchH($names[$side]))), array('m' => $mid, 'side' => $side), 'hlstats-btn is-small',
                mt('confirm.winner', array('{team}' => $names[$side]))) ?>
        <?php endforeach; endif; ?>
        <?php if ($stop): ?>
        <?= matchButton('stop', mt('m.tools.stop'), array('m' => $mid), 'hlstats-btn is-small is-danger', mt('confirm.stop')) ?>
        <?php endif; ?>
        <?php if ($again): ?>
        <?= matchButton('reset', mt('m.tools.reset'), array('m' => $mid), 'hlstats-btn is-small is-danger', mt('confirm.reset')) ?>
        <?php endif; ?>
    </div>
    <?php if ($decide || $again || $stop): ?>
    <p class="match-muted"><?= mt($stop ? 'm.tools.stop.hint' : ($decide ? 'm.tools.hint' : 'm.tools.reset.hint')) ?></p>
    <?php endif; ?>
</div>
<?php endif;
endif; ?>

<?php
/* A match without a tournament (set up before tournaments were): an admin cancels it */
if (!$t && $user['matchAdmin'] && in_array($state, array('pending', 'scheduled', 'checkin', 'warmup', 'live', 'paused'), true)): ?>
<div class="match-card match-tools">
    <b><?= mt('m.tools') ?></b>
    <div class="match-bar">
        <?= matchButton('match_cancel', mt('m.cancel'), array('m' => $mid), 'hlstats-btn is-small is-danger', mt('confirm.mcancel')) ?>
    </div>
    <p class="match-muted"><?= mt('m.cancel.hint') ?></p>
</div>
<?php endif; ?>

</div>
