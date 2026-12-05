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

// The brackets of the running tournaments, brought up to date with what the daemon wrote; the tournaments whose
// start time has come that cannot start are cancelled; the ones not played for too long are deleted
foreach (matchTournamentRows("t.state = 'running' OR (t.state = 'registration' AND t.plannedStart > 0 AND t.plannedStart <= UNIX_TIMESTAMP())", 't.startedAt DESC', 50) as $row) {
    $row['cfg'] = tournamentSettings($row['settings']);
    $row['state'] === 'running' ? tournamentSync($row) : tournamentExpire($row);
}
tournamentPurge();

// Matches left behind by a tournament that was cancelled or is gone are cancelled too, before the lists are read
tournamentOrphans();

$open    = matchTournamentRows("t.state = 'registration'", 't.plannedStart = 0, t.plannedStart, t.createdAt DESC', 50);
$running = matchTournamentRows("t.state = 'running'", 't.startedAt DESC', 50);
$live    = matchRows("m.state IN ('warmup', 'live', 'paused')", 'm.startTime, m.matchId', 20);
$coming  = matchRows("m.state IN ('scheduled', 'checkin')", 'm.startTime, m.matchId', 50);

$why       = '';
$canCreate = matchCanCreate($user, $why);

// The visitor's tournaments that were cancelled before they were played: to be given another start time
// (cancelled at their start time in the last 7 days; one its organiser cancelled is left alone)
$mine = $user['signed'] ? matchTournamentRows("t.state = 'cancelled' AND t.stateReason IN ('teams', 'maps', 'settings') AND t.updatedAt > " . (time() - 7 * 86400) . "
        AND t.organiser = '" . $db->escape($user['steamId']) . "'
        AND NOT EXISTS (SELECT 1 FROM hlstats_Matches AS b WHERE b.tournamentId = t.tournamentId AND b.round > 0)", 't.updatedAt DESC', 5) : array();
?>
<div class="match-hero is-home">
    <div>
        <div class="match-hero-title"><?= mt('title') ?></div>
        <p><?= mt('home.intro') ?></p>
    </div>
    <div class="match-hero-actions">
        <?php if ($canCreate): ?>
        <a class="hlstats-btn is-primary" href="<?= matchH(matchUrl(array('view' => 'new'))) ?>"><?= mt('home.new') ?></a>
        <?php elseif (!$user['signed']): ?>
        <span class="match-muted"><?= mt('home.signin') ?></span>
        <?php endif; ?>
    </div>
</div>

<?php
// What Matches are for, and how they work: open until the visitor closes it (script.js remembers it)
$howCards = array(
    array('users',  'how.clan'),
    array('medal',  'how.cup'),
    array('target', 'how.rules'),
    array('lock',   'how.join'),
    array('list',   'how.ranked'),
    array('server', 'how.auto'),
);
$howPlaces = announceMode() ? announcePlaces() : '';
if ($howPlaces !== '') {
    $howCards[] = array('chat', 'how.ann');
}
?>
<details class="match-how" data-remember="match-how" open>
    <summary><?= mt('how.title') ?></summary>
    <div class="match-how-grid">
        <?php foreach ($howCards as list($icon, $key)): ?>
        <div class="match-how-card">
            <span class="match-how-icon"><?= svgIcon($icon, 18) ?></span>
            <b><?= mt("$key.t") ?></b>
            <p><?= matchH(mt("$key.d", array('{places}' => $howPlaces))) ?></p>
        </div>
        <?php endforeach; ?>
    </div>
    <ol class="match-how-steps">
        <?php for ($i = 1; $i <= 4; $i++): ?>
        <li><span><?= $i ?></span><?= mt("how.s$i") ?></li>
        <?php endfor; ?>
    </ol>
</details>

<?php foreach ($mine as $row): ?>
<div class="match-note is-todo">
    <?= mt('home.reschedule', array('{title}' => matchH(matchText($row['title'])))) ?>
    <a class="hlstats-btn is-small is-primary" href="<?= matchH(matchUrl(array('view' => 'edit', 't' => (int) $row['tournamentId']))) ?>"><?= mt('t.reschedule') ?></a>
</div>
<?php endforeach; ?>

<?php if ($live): ?>
<?php printSectionTitle(mt('home.live')); ?>
<div class="match-list is-live" data-match-reload="45">
    <?php foreach ($live as $m) { echo matchRowHtml($m); } ?>
</div>
<?php endif; ?>

<?php printSectionTitle(mt('home.open')); ?>
<?php if ($open): ?>
<div class="match-tcards">
    <?php foreach ($open as $row) { echo matchTournamentCard($row); } ?>
</div>
<?php else: ?>
<p class="match-empty"><?= mt('home.open.none') ?><?= $canCreate ? ' ' . mt('home.open.first') : '' ?></p>
<?php endif; ?>

<?php if ($running): ?>
<?php printSectionTitle(mt('home.running')); ?>
<div class="match-tcards">
    <?php foreach ($running as $row) { echo matchTournamentCard($row); } ?>
</div>
<?php endif; ?>

<?php printSectionTitle(mt('home.coming')); ?>
<?php if ($coming): ?>
<div class="match-list">
    <?php foreach ($coming as $m) { echo matchRowHtml($m); } ?>
</div>
<?php else: ?>
<p class="match-empty"><?= mt('home.coming.none') ?></p>
<?php endif; ?>

<p class="match-more"><a href="<?= matchH(matchUrl(array('view' => 'past'))) ?>"><?= mt('home.past') ?> &rarr;</a></p>
