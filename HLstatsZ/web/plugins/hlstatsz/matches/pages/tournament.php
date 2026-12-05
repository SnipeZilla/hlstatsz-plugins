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

$t = tournamentLoad($tid);
if (!$t) {
    echo '<p class="match-empty">' . mt('err.gone') . '</p>';
    echo '<p><a class="hlstats-btn is-small" href="' . matchH(matchUrl()) . '">&larr; ' . mt('title') . '</a></p>';
    return;
}
if (tournamentSync($t) || tournamentExpire($t)) {
    $t = tournamentLoad($tid);
}

$cfg      = $t['cfg'];
$teams    = tournamentTeams($t);
$rounds   = $t['state'] === 'registration' ? array() : tournamentMatches($tid);
$manager  = tournamentCanManage($t, $user);
$approved = false;
$mySlot   = $user['signed'] ? tournamentTeamOf($teams, $user['steamId'], $approved) : 0;
$size     = $cfg['format'] + $cfg['substitutes'];
$open     = $t['state'] === 'registration';
$active   = $open || $t['state'] === 'running';
$why      = '';
$canJoin  = $open && matchCanRegister($user, $t['game'], $why);
$classes  = matchClasses($t['game']);
$players  = 0;
$filled   = 0;
foreach ($teams as $team) {
    $players += count($team['players']);
    $filled  += tournamentCaptain($team) !== '' ? 1 : 0;
}

// The visitor's next match (it has a server, or is being played), and whether a match is being played
$mine = null;
$busy = false;
foreach ($rounds as $matches) {
    foreach ($matches as $m) {
        $busy = $busy || in_array($m['state'], array('checkin', 'warmup', 'live', 'paused'), true);
        if (!$mine && in_array($m['state'], array('scheduled', 'checkin', 'warmup', 'live', 'paused'), true) && $mySlot && $approved
            && ($mySlot === (int) $m['team1Slot'] || $mySlot === (int) $m['team2Slot'])) {
            $mine = $m;
        }
    }
}
$now      = time();
$start    = (int) $t['plannedStart'];
// Its start time has come: the daemon draws the bracket within 15 seconds, and the page is read again until then
$starting = $open && $start > 0 && $start <= $now;
$servers  = tournamentServers($t['game'], $cfg);
$ready    = $open ? tournamentReady($t, $teams) : '';
$reason   = trim((string) ($t['stateReason'] ?? ''));
?>
<p class="match-crumb"><a href="<?= matchH(matchUrl()) ?>">&larr; <?= mt('title') ?></a></p>

<div class="match-card match-thead">
    <div class="match-thead-top">
        <?= tournamentBadge($t['state']) ?>
        <span class="match-tcard-game"><?= matchGameHtml($t['game']) ?></span>
        <?php if ($mySlot): ?><span class="match-tag is-ok"><?= mt('card.mine') ?></span><?php endif; ?>
    </div>
    <div class="match-title"><?= matchH(matchText($t['title'])) ?></div>
    <div class="match-thead-rules"><?= matchRulesLine($t) ?></div>
    <?php if (trim($t['description']) !== ''): ?>
    <p class="match-description"><?= nl2br(matchH($t['description'])) ?></p>
    <?php endif; ?>
    <dl class="match-facts">
        <dt><?= mt('t.organiser') ?></dt>
        <dd><?php
            list($orgId, $orgName) = $t['organiser'] !== '' ? matchPlayerLookup($t['organiser'], $t['game']) : array(null, '');
            echo $t['organiser'] !== ''
                ? matchPlayerHtml($orgId, $orgName !== '' ? $orgName : ($t['organiserName'] !== '' ? $t['organiserName'] : matchSteam2($t['organiser'])), $t['organiser'])
                : matchH($t['organiserName'] !== '' ? $t['organiserName'] : 'Admin');
        ?></dd>
        <dt><?= mt('t.teams') ?></dt>
        <dd><?= mt('t.teams.text', array('{n}' => $filled, '{max}' => (int) $t['teams'], '{players}' => $players)) ?></dd>
        <?php if ($start > 0 && $open): ?>
        <dt><?= mt('t.planned') ?></dt><dd><b><?= matchTime($start, true) ?></b></dd>
        <?php elseif ((int) $t['startedAt'] > 0 && $t['state'] !== 'cancelled'): ?>
        <dt><?= mt('m.started') ?></dt><dd><?= matchTime($t['startedAt']) ?></dd>
        <?php endif; ?>
        <?php if ($active && $servers): ?>
        <dt><?= mt('t.servers') ?></dt>
        <dd><?= implode(', ', array_map(fn($id, $row) => matchServerFlag($id) . matchH(matchText($row['name'])), array_keys($servers), $servers)) ?></dd>
        <?php endif; ?>
        <?php if (trim($t['prizeText']) !== ''): ?>
        <dt><?= mt('t.prize') ?></dt><dd><?= matchH(matchText($t['prizeText'])) ?></dd>
        <?php endif; ?>
        <?php
        // Its discussion: the thread of the forum and the message on Discord it was posted as, and a link its organiser
        // gave
        $talk = array();
        if (preg_match('#^https?://#i', (string) ($t['forumUrl'] ?? ''))) {
            $talk[] = '<a class="match-talk is-forum" href="' . matchH($t['forumUrl']) . '" target="_blank" rel="noopener">' . mt('ann.forum.link') . '</a>';
        }
        if (preg_match('#^https?://#i', (string) ($t['discordUrl'] ?? ''))) {
            $talk[] = '<a class="match-talk is-discord" href="' . matchH($t['discordUrl']) . '" target="_blank" rel="noopener">' . mt('ann.discord.link') . '</a>';
        }
        if (trim($t['link']) !== '' && preg_match('#^https?://#i', $t['link']) && !in_array($t['link'], array($t['forumUrl'] ?? '', $t['discordUrl'] ?? ''), true)) {
            $talk[] = '<a href="' . matchH($t['link']) . '" target="_blank" rel="noopener nofollow">' . matchH(preg_replace('#^https?://#i', '', $t['link'])) . '</a>';
        }
        ?>
        <?php if ($talk): ?>
        <dt><?= mt('t.link') ?></dt><dd class="match-talks"><?= implode(' ', $talk) ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($manager && $active): ?>
    <div class="match-bar">
        <a class="hlstats-btn" href="<?= matchH(matchUrl(array('view' => 'edit', 't' => $tid))) ?>"><?= mt('t.edit') ?></a>
        <?php if ($open && !$starting && $ready === ''): ?>
        <?= matchButton('start', mt('t.start'), array('t' => $tid), 'hlstats-btn',
                mt($filled < (int) $t['teams'] ? 'confirm.start.short' : 'confirm.start', array('{n}' => $filled, '{max}' => (int) $t['teams']))) ?>
        <?php endif; ?>
        <?= matchButton('cancel', mt('t.cancel'), array('t' => $tid), 'hlstats-btn is-danger', mt('confirm.cancel')) ?>
        <span class="match-muted"><?= mt($open ? 't.manage.open' : 't.manage.running') ?></span>
    </div>
    <?php endif; ?>
</div>

<?php
// Who manages the tournament posts it on the forum and Discord where it is not yet: it failed, or its organiser left
// it out
if ($manager && $active && announceMode()):
    $annSettings = announceSettings();
    $annMissing  = (announceForumReady($annSettings) && (string) ($t['forumUrl'] ?? '') === '')
                || (announceDiscordReady($annSettings) && (string) ($t['discordUrl'] ?? '') === '');
    $annError    = trim((string) ($t['announceError'] ?? ''));
    if ($annMissing):
?>
<div class="match-note<?= $annError !== '' ? ' is-todo' : '' ?>">
    <?php if ($annError !== '' && $user['matchAdmin']): ?>
    <?= mt('ann.failed') ?> <code><?= matchH($annError) ?></code>
    <?php elseif ($annError !== ''): ?>
    <?= mt('ann.failed') ?>
    <?php else: ?>
    <?= mt('ann.notyet', array('{places}' => matchH(announcePlaces()))) ?>
    <?php endif; ?>
    <details class="match-manage is-wide">
        <summary><?= mt($annError !== '' ? 'ann.retry' : 'ann.post') ?></summary>
        <form method="post" action="<?= matchH(matchUrl()) ?>" class="match-manage-menu">
            <input type="hidden" name="match_do" value="announce">
            <input type="hidden" name="match_token" value="<?= matchToken() ?>">
            <input type="hidden" name="t" value="<?= $tid ?>">
            <textarea name="note" rows="2" maxlength="500" placeholder="<?= matchH(mt('ann.f.note.hint')) ?>" aria-label="<?= matchH(mt('ann.f.note')) ?>"><?= matchH((string) ($t['announceNote'] ?? '')) ?></textarea>
            <button type="submit" class="hlstats-btn is-small is-primary"><?= mt('ann.post.go', array('{places}' => matchH(announcePlaces()))) ?></button>
        </form>
    </details>
</div>
<?php endif; endif; ?>

<?php if ($t['state'] === 'cancelled' && $manager && tournamentReschedulable($t)): ?>
<div class="match-note is-todo">
    <?= in_array($reason, array('teams', 'maps', 'settings'), true) ? mt("treason.$reason") . ' ' : '' ?><?= mt('t.note.reschedule') ?>
    <a class="hlstats-btn is-small is-primary" href="<?= matchH(matchUrl(array('view' => 'edit', 't' => $tid))) ?>"><?= mt('t.reschedule') ?></a>
</div>
<?php elseif ($t['state'] === 'cancelled' && in_array($reason, array('teams', 'maps', 'settings'), true)): ?>
<div class="match-note"><?= mt("treason.$reason") ?></div>
<?php endif; ?>

<?php if ($starting): ?>
<div class="match-note is-todo" data-match-reload="15">
    <?= mt($now - $start > 120 ? 't.note.starting.late' : 't.note.starting') ?>
</div>
<?php elseif ($open && $start <= 0): ?>
<div class="match-note is-todo">
    <?= mt('t.note.nostart') ?>
    <?php if ($manager): ?><a class="hlstats-btn is-small is-primary" href="<?= matchH(matchUrl(array('view' => 'edit', 't' => $tid))) ?>"><?= mt('t.edit') ?></a><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($open): ?>
<div class="match-note">
    <?php if ($mySlot && !$approved): ?>
    <?= mt('t.note.wait') ?>
    <?php elseif ($mySlot): ?>
    <?= mt('t.note.in', array('{team}' => matchH($teams[$mySlot]['name']))) ?>
    <?php elseif ($canJoin): ?>
    <?= mt($cfg['joinRule'] === 'approval' ? 't.note.pick.approval' : 't.note.pick') ?>
    <?php else: ?>
    <?= matchH($why) ?>
    <?php endif; ?>
</div>
<?php elseif ($mine): ?>
<div class="match-note is-todo">
    <?php $other = (int) $mine['team1Slot'] === $mySlot ? (int) $mine['team2Slot'] : (int) $mine['team1Slot']; ?>
    <?= mt(in_array($mine['state'], array('scheduled', 'checkin'), true) ? 't.note.mine' : 't.note.mine.now', array(
            '{team}' => matchH($teams[$other]['name'] ?? mt('team.tbd')), '{time}' => matchTime($mine['startTime'], true), '{server}' => matchServerHtml($mine))) ?>
    <a class="hlstats-btn is-small" href="<?= matchH(matchUrl(array('m' => (int) $mine['matchId']))) ?>" data-match="<?= (int) $mine['matchId'] ?>"><?= mt('t.note.mine.open') ?></a>
</div>
<?php endif; ?>

<?php if ($open): ?>
<?php printSectionTitle(mt('t.bracket')); ?>
<?= matchBracketHtml($t, tournamentPreview($t), $teams, $user) ?>
<p class="match-hint"><?= mt($cfg['seeding'] === 'random' ? 't.preview.random' : 't.preview.hint') ?></p>
<?php endif; ?>

<?php if ($rounds): ?>
<?php printSectionTitle(mt('t.bracket')); ?>
<div id="match-bracket" data-match-refresh="<?= matchH(matchUrl(array('t' => $tid, 'part' => 'bracket'))) ?>" data-every="<?= $busy ? 20 : 60 ?>"<?= $t['state'] === 'running' ? '' : ' data-off="1"' ?>>
    <?= matchBracketHtml($t, $rounds, $teams, $user) ?>
</div>
<?php if ($t['state'] === 'running'): ?>
<p class="match-hint"><?= mt('t.bracket.hint') ?></p>
<?php endif; ?>
<?php endif; ?>

<?php if ($rounds): ?>
<?php printSectionTitle(mt('t.ranking')); ?>
<div id="match-ranking" class="match-ranking" data-match-part="<?= matchH(matchUrl(array('t' => $tid, 'part' => 'ranking'))) ?>">
    <?= matchRankingHtml($t, $rounds, $teams, (string) ($_GET['rank'] ?? ''), (string) ($_GET['sort'] ?? ''), (string) ($_GET['order'] ?? '')) ?>
</div>
<?php endif; ?>

<?php printSectionTitle(mt('t.teamslots')); ?>
<div class="match-teams">
<?php foreach ($teams as $slot => $team):
    // Once the tournament has started, the slots nobody took are not shown
    if (!$open && !$team['players']) {
        continue;
    }
    $captain   = tournamentCaptain($team);
    $canRename = $active && ($manager || ($slot === $mySlot && $approved));
    $free      = max(0, $size - count($team['players']));
    $n         = 0;
?>
    <div class="match-team<?= $slot === $mySlot ? ' is-mine' : '' ?><?= (int) $t['winnerTeam'] === $slot ? ' is-winner' : '' ?>">
        <div class="match-team-head">
            <?php if ($team['seed']): ?><span class="match-box-seed"><?= $team['seed'] ?></span><?php endif; ?>
            <b><?= matchH($team['name']) ?></b>
            <span class="match-muted"><?= count($team['players']) ?>/<?= $size ?></span>
        </div>
        <ul class="match-team-players">
            <?php foreach ($team['players'] as $p):
                $ok = (bool) (int) $p['approved'];
                $n += $ok ? 1 : 0;
            ?>
            <li>
                <span class="match-team-player"><?= matchPlayerHtml($p['playerId'], $p['shown'], $p['steamId']) ?></span>
                <?php if (!$ok): ?><span class="match-tag is-warn"><?= mt('tag.pending') ?></span>
                <?php elseif ($p['steamId'] === $captain && $size > 1): ?><span class="match-tag"><?= mt('tag.captain') ?></span>
                <?php elseif ($n > $cfg['format']): ?><span class="match-tag"><?= mt('tag.substitute') ?></span>
                <?php endif; ?>
                <?php if ($manager && $active): ?>
                <details class="match-manage">
                    <summary data-tooltip="<?= matchH(mt('manage.player')) ?>">&#8943;</summary>
                    <div class="match-manage-menu">
                        <?php if (!$ok): ?><?= matchButton('approve', mt('manage.approve'), array('t' => $tid, 'steam' => $p['steamId'])) ?><?php endif; ?>
                        <form method="post" action="<?= matchH(matchUrl()) ?>" class="match-inline">
                            <input type="hidden" name="match_do" value="move">
                            <input type="hidden" name="match_token" value="<?= matchToken() ?>">
                            <input type="hidden" name="t" value="<?= $tid ?>">
                            <input type="hidden" name="steam" value="<?= matchH($p['steamId']) ?>">
                            <select name="team" aria-label="<?= matchH(mt('manage.move')) ?>">
                                <?php foreach ($teams as $other => $o): if ($other !== $slot): ?>
                                <option value="<?= $other ?>"><?= matchH($o['name']) ?></option>
                                <?php endif; endforeach; ?>
                            </select>
                            <button type="submit" class="hlstats-btn is-small"><?= mt('manage.move') ?></button>
                        </form>
                        <?= matchButton('remove', mt('manage.remove'), array('t' => $tid, 'steam' => $p['steamId']), 'hlstats-btn is-small is-danger',
                                mt('confirm.remove', array('{player}' => $p['shown']))) ?>
                    </div>
                </details>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
            <?php if ($open): for ($i = 0; $i < $free; $i++): ?>
            <li class="is-free"><?= mt(count($team['players']) + $i < $cfg['format'] ? 'team.free' : 'team.free.sub') ?></li>
            <?php endfor; endif; ?>
        </ul>
        <div class="match-team-foot">
            <?php if ($open && $slot === $mySlot): ?>
            <?= matchButton('leave', mt('team.leave'), array('t' => $tid), 'hlstats-btn is-small', mt('confirm.leave')) ?>
            <?php elseif ($canJoin && $free > 0): ?>
            <?= matchButton('join', mt($mySlot ? 'team.switch' : 'team.join'), array('t' => $tid, 'team' => $slot), 'hlstats-btn is-small' . ($mySlot ? '' : ' is-primary')) ?>
            <?php elseif ($open && $free < 1): ?>
            <span class="match-muted"><?= mt('team.full') ?></span>
            <?php endif; ?>
            <?php if ($canRename): ?>
            <details class="match-manage is-wide">
                <summary><?= mt('team.rename') ?></summary>
                <form method="post" action="<?= matchH(matchUrl()) ?>" class="match-manage-menu">
                    <input type="hidden" name="match_do" value="team_name">
                    <input type="hidden" name="match_token" value="<?= matchToken() ?>">
                    <input type="hidden" name="t" value="<?= $tid ?>">
                    <input type="hidden" name="team" value="<?= $slot ?>">
                    <input type="text" name="name" value="<?= matchH($team['name']) ?>" maxlength="40" required aria-label="<?= matchH(mt('team.rename')) ?>">
                    <button type="submit" class="hlstats-btn is-small"><?= mt('save') ?></button>
                </form>
            </details>
            <?php endif; ?>
            <?php if ($manager && $active && $free > 0): ?>
            <details class="match-manage is-wide">
                <summary><?= mt('manage.add') ?></summary>
                <form method="post" action="<?= matchH(matchUrl()) ?>" class="match-manage-menu">
                    <input type="hidden" name="match_do" value="add">
                    <input type="hidden" name="match_token" value="<?= matchToken() ?>">
                    <input type="hidden" name="t" value="<?= $tid ?>">
                    <input type="hidden" name="team" value="<?= $slot ?>">
                    <input type="text" name="steam" placeholder="<?= matchH(mt('manage.add.hint')) ?>" maxlength="120" required autocomplete="off" aria-label="<?= matchH(mt('manage.add.hint')) ?>"
                           data-suggest="<?= matchH(matchUrl(array('t' => $tid, 'part' => 'players'))) ?>" data-none="<?= matchH(mt('m.noplayer')) ?>">
                    <button type="submit" class="hlstats-btn is-small"><?= mt('manage.add.go') ?></button>
                </form>
            </details>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
</div>

<?php printSectionTitle(mt('t.rules')); ?>
<div class="match-grid">
    <div class="match-card">
        <dl class="match-facts">
            <?php foreach (matchRulesText($cfg, $classes, (int) $t['teams'] <= 2 ? $cfg['finalMaps'] : $cfg['maps']) as $label => $text): ?>
            <dt><?= matchH($label) ?></dt><dd><?= matchH($text) ?></dd>
            <?php endforeach; ?>
            <dt><?= mt('rule.teamsize') ?></dt>
            <dd><?= mt($cfg['substitutes'] ? 'rule.teamsize.subs' : 'rule.teamsize.text', array('{n}' => $cfg['format'], '{subs}' => $cfg['substitutes'])) ?></dd>
            <dt><?= mt('rule.registration') ?></dt>
            <dd><?= mt($cfg['joinRule'] === 'approval' ? 'rule.registration.approval' : 'rule.registration.open') ?></dd>
            <dt><?= mt('rule.bracket') ?></dt>
            <dd><?= mt($cfg['seeding'] === 'random' ? 'rule.bracket.random' : 'rule.bracket.order') ?></dd>
        </dl>
    </div>
    <div class="match-card">
        <dl class="match-facts">
            <?php if ($rounds):
                foreach (array_keys($rounds) as $round): ?>
            <dt><?= matchH(tournamentRoundName($round, count($rounds))) ?></dt>
            <dd><?= matchH(implode(', ', tournamentMaps($cfg, $round, count($rounds)))) ?><?php
                if ($when = tournamentRoundTime($cfg, $round, count($rounds))) { echo ' &middot; ' . matchTime($when); } ?></dd>
            <?php endforeach;
            else: ?>
            <dt><?= mt('rule.maplist') ?></dt>
            <dd><?= matchH(implode(', ', $cfg['mapList'])) ?></dd>
            <?php $previewRounds = count(tournamentPreview($t));
            for ($round = 2; $round <= $previewRounds; $round++): if ($when = tournamentRoundTime($cfg, $round, $previewRounds)): ?>
            <dt><?= matchH(tournamentRoundName($round, $previewRounds)) ?></dt><dd><?= matchTime($when, true) ?></dd>
            <?php endif; endfor; ?>
            <?php if ((int) $t['teams'] > 2): ?>
            <dt><?= mt('rule.final') ?></dt>
            <dd><?= mt($cfg['finalMaps'] > 1 ? 'rule.maps.many' : 'rule.maps.one', array('{n}' => $cfg['finalMaps'], '{min}' => $cfg['minutesPerMap'])) ?></dd>
            <?php endif; ?>
            <?php endif; ?>
            <dt><?= mt('rule.how') ?></dt>
            <dd><?= mt('rule.how.text') ?></dd>
        </dl>
    </div>
</div>
