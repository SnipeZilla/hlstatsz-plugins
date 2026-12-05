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

$edit = null;
if ($view === 'edit') {
    $edit = tournamentLoad($tid);
    // A tournament cancelled before it was played gets another start time here: it opens again
    if (!$edit || !tournamentCanManage($edit, $user) || !(in_array($edit['state'], array('registration', 'running'), true) || tournamentReschedulable($edit))) {
        printSectionTitle(mt('edit.title'));
        echo '<p class="match-empty">' . mt($edit && tournamentCanManage($edit, $user) ? 'err.over' : 'err.rights') . '</p>';
        echo '<p><a class="hlstats-btn is-small" href="' . matchH(matchUrl($edit ? array('t' => $tid) : array())) . '">&larr; ' . mt('title') . '</a></p>';
        return;
    }
}
// Once the tournament runs: its name, description, prize and link only
$limited = $edit && $edit['state'] === 'running';

$why = '';
if (!$edit && !matchCanCreate($user, $why)) {
    printSectionTitle(mt('new.title'));
    echo '<p class="match-empty">' . matchH($why) . '</p>';
    echo '<p><a class="hlstats-btn is-small" href="' . matchH(matchUrl()) . '">&larr; ' . mt('title') . '</a></p>';
    return;
}

$games = matchGames();
if ($edit) {
    $games = array($edit['game'] => $edit['gameName']);
} elseif (!$games) {
    printSectionTitle(mt('new.title'));
    echo '<p class="match-empty">' . mt('new.nogame') . '</p>';
    return;
}

if ($edit) {
    // What a save that was refused held, else the tournament as it is
    $cfg   = $edit['cfg'];
    $draft = is_array($_SESSION['match_edit'][$tid] ?? null) ? $_SESSION['match_edit'][$tid] : array(
        'game' => $edit['game'], 'title' => matchText($edit['title']), 'description' => $edit['description'], 'prize' => matchText($edit['prizeText']),
        'link' => $edit['link'], 'planned' => (int) $edit['plannedStart'], 'teams' => (int) $edit['teams'], 'format' => $cfg['format'],
        // (two teams play one match, the final: its maps are the ones shown)
        'substitutes' => $cfg['substitutes'], 'classRule' => $cfg['classRule'], 'maps' => (int) $edit['teams'] <= 2 ? $cfg['finalMaps'] : $cfg['maps'], 'finalMaps' => $cfg['finalMaps'],
        'minutes' => $cfg['minutesPerMap'], 'grace' => $cfg['graceMinutes'], 'early' => $cfg['earlyMinutes'], 'walkIn' => $cfg['walkIn'], 'winRule' => $cfg['winRule'], 'ranked' => $cfg['ranked'],
        'joinRule' => $cfg['joinRule'] === 'approval' ? 'approval' : 'open', 'seeding' => $cfg['seeding'], 'mapList' => $cfg['mapList'],
        'roundTimes' => $cfg['roundTimes'], 'servers' => array_keys(tournamentServers($edit['game'], $cfg)),
    );
    unset($_SESSION['match_edit'][$tid]);
} else {
    $draft = is_array($_SESSION['match_draft'] ?? null) ? $_SESSION['match_draft'] : array();
}
$d     = $draft + array(
    'game' => '', 'title' => '', 'description' => '', 'prize' => '', 'link' => '', 'planned' => 0, 'teams' => 4, 'format' => 1,
    'substitutes' => 0, 'classRule' => 'all', 'maps' => 1, 'finalMaps' => 2, 'minutes' => 20, 'grace' => 10, 'early' => 0, 'walkIn' => 1, 'winRule' => 'points',
    'ranked' => 0, 'joinRule' => 'open', 'seeding' => 'order', 'mapList' => array(), 'roundTimes' => array(0, 0, 0, 0),
    'note' => '', 'announce' => 1,
);
// Where a new tournament is posted (Admin > Plugins > Matches > Announcements): 0 nowhere, 1 always, 2 its organiser chooses
$announce = $edit ? 0 : announceMode();
$game = $edit ? $edit['game']
      : (is_string($_GET['g'] ?? null) && isset($games[$_GET['g']]) ? $_GET['g'] : (isset($games[$d['game']]) ? $d['game'] : array_key_first($games)));
$classes = matchClasses($game);
$pool    = matchPool($game);
$servers = matchServers($game);
if ($game !== $d['game'] || !isset($d['servers'])) {
    // Another game: its own classes, maps and servers (all of them, until some are left out)
    if ($game !== $d['game']) {
        $d['classRule'] = 'all';
        $d['mapList']   = array();
    }
    $d['servers'] = array_keys($servers);
}
if ($edit) {
    // The maps it has stay on offer, were they taken off the list of the admins since
    $pool = array_values(array_unique(array_merge($pool, $edit['cfg']['mapList'])));
    sort($pool);
}

/* ---------------------------------------------------------------------------------------------------------------
 * The review
 * ------------------------------------------------------------------------------------------------------------- */
if (!$edit && ($_GET['step'] ?? '') === 'review' && $draft && isset($games[$draft['game'] ?? ''])) {
    $cfg = tournamentSettings(json_encode(array(
        'classRule' => $d['classRule'], 'format' => $d['format'], 'maps' => $d['maps'], 'minutesPerMap' => $d['minutes'],
        'winRule' => $d['winRule'], 'ranked' => $d['ranked'], 'joinRule' => $d['joinRule'], 'graceMinutes' => $d['grace'], 'walkIn' => $d['walkIn'],
        'earlyMinutes' => $d['early'], 'finalMaps' => $d['finalMaps'], 'substitutes' => $d['substitutes'], 'seeding' => $d['seeding'], 'mapList' => $d['mapList'],
        'roundTimes' => $d['roundTimes'], 'servers' => $d['servers'],
    )));
    $reviewRounds = tournamentRounds($d['teams']);
    ?>
    <div class="match-hero">
        <div>
            <div class="match-hero-title"><?= mt('new.review.title') ?></div>
            <p><?= mt('new.review.intro') ?></p>
        </div>
    </div>
    <div class="match-card match-thead">
        <div class="match-thead-top"><?= tournamentBadge('registration') ?><span class="match-tcard-game"><?= matchGameHtml($d['game']) ?></span></div>
        <div class="match-title"><?= matchH($d['title']) ?></div>
        <?php if ($d['description'] !== ''): ?><p class="match-description"><?= nl2br(matchH($d['description'])) ?></p><?php endif; ?>
        <dl class="match-facts">
            <dt><?= mt('t.teams') ?></dt>
            <dd><?= mt('new.review.teams', array('{n}' => $d['teams'])) ?>, <?= mt($cfg['substitutes'] ? 'rule.teamsize.subs' : 'rule.teamsize.text', array('{n}' => $cfg['format'], '{subs}' => $cfg['substitutes'])) ?></dd>
            <?php foreach (matchRulesText($cfg, $classes, $d['teams'] <= 2 ? $cfg['finalMaps'] : $cfg['maps']) as $label => $text): ?>
            <dt><?= matchH($label) ?></dt><dd><?= matchH($text) ?></dd>
            <?php endforeach; ?>
            <?php if ($d['teams'] > 2): ?>
            <dt><?= mt('rule.final') ?></dt>
            <dd><?= mt($cfg['finalMaps'] > 1 ? 'rule.maps.many' : 'rule.maps.one', array('{n}' => $cfg['finalMaps'], '{min}' => $cfg['minutesPerMap'])) ?></dd>
            <?php endif; ?>
            <dt><?= mt('rule.maplist') ?></dt><dd><?= matchH(implode(', ', $cfg['mapList'])) ?></dd>
            <dt><?= mt('rule.registration') ?></dt>
            <dd><?= mt($cfg['joinRule'] === 'approval' ? 'rule.registration.approval' : 'rule.registration.open') ?></dd>
            <dt><?= mt('rule.bracket') ?></dt>
            <dd><?= mt($cfg['seeding'] === 'random' ? 'rule.bracket.random' : 'rule.bracket.order') ?></dd>
            <dt><?= mt('t.planned') ?></dt><dd><?= matchTime($d['planned'], true) ?></dd>
            <dt><?= mt('t.servers') ?></dt>
            <dd><?= implode(', ', array_map(fn($id, $row) => matchServerFlag($id) . matchH(matchText($row['name'])), array_keys($list = tournamentServers($d['game'], $cfg)), $list)) ?></dd>
            <?php if (!empty($d['anyHours'])): ?><dt><?= mt('hours.title') ?></dt><dd><?= mt('hours.bypassed') ?></dd><?php endif; ?>
            <?php for ($round = 2; $round <= $reviewRounds; $round++): ?>
            <dt><?= matchH(tournamentRoundName($round, $reviewRounds)) ?></dt>
            <dd><?= ($when = tournamentRoundTime($cfg, $round, $reviewRounds)) ? matchTime($when) : mt('new.review.after') ?></dd>
            <?php endfor; ?>
            <?php if ($d['prize'] !== ''): ?><dt><?= mt('t.prize') ?></dt><dd><?= matchH($d['prize']) ?></dd><?php endif; ?>
            <?php if ($d['link'] !== ''): ?><dt><?= mt('t.link') ?></dt><dd><?= matchH($d['link']) ?></dd><?php endif; ?>
            <?php if ($announce && ($announce === 1 || $d['announce'])): ?>
            <dt><?= mt('ann.review') ?></dt><dd><?= matchH(announcePlaces()) ?></dd>
            <?php if ($d['note'] !== ''): ?><dt><?= mt('ann.f.note') ?></dt><dd><?= nl2br(matchH($d['note'])) ?></dd><?php endif; ?>
            <?php endif; ?>
        </dl>
    </div>
    <ul class="match-checks">
        <li class="is-ok"><?= mt('new.check.servers') ?></li>
        <li class="is-ok"><?= mt('new.check.next') ?></li>
    </ul>
    <div class="match-actions">
        <a class="hlstats-btn" href="<?= matchH(matchUrl(array('view' => 'new'))) ?>">&larr; <?= mt('new.change') ?></a>
        <?= matchButton('create_confirm', mt('new.create'), array(), 'hlstats-btn is-primary') ?>
    </div>
    <?php
    return;
}

/* ---------------------------------------------------------------------------------------------------------------
 * The form
 * ------------------------------------------------------------------------------------------------------------- */
$db->query("SELECT name, settings FROM hlstats_Match_Rulesets WHERE game = '" . $db->escape($game) . "' ORDER BY preset DESC, name");
$rulesets = $db->fetch_row_set() ?: array();

$select = function ($name, array $options, $current) {
    $html = '<select name="' . $name . '" id="match-' . $name . '">';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . matchH($value) . '"' . ((string) $value === (string) $current ? ' selected' : '') . '>' . matchH($label) . '</option>';
    }
    return $html . '</select>';
};
$range = fn($from, $to) => array_combine(range($from, $to), range($from, $to));
?>
<div class="match-hero">
    <div>
        <div class="match-hero-title"><?= mt($edit ? 'edit.title' : 'new.title') ?></div>
        <p><?= mt($edit ? ($limited ? 'edit.intro.running' : ($edit['state'] === 'cancelled' ? 'edit.intro.reschedule' : 'edit.intro')) : 'new.intro') ?></p>
    </div>
</div>

<?php if (count($games) > 1): ?>
<?php // The game comes first: the rules, the maps and the servers of the form are the ones of that game ?>
<div class="match-card match-gamepick">
    <b><?= mt('new.game.title') ?></b>
    <p class="match-muted"><?= mt('new.game.hint') ?></p>
    <div class="match-gamepick-list">
        <?php foreach ($games as $code => $name): ?>
        <a class="match-gamepick-item<?= $code === $game ? ' is-active" aria-current="true' : '' ?>" href="<?= matchH(matchUrl(array('view' => 'new', 'g' => $code))) ?>"><?= matchGameHtml($code, $name) ?></a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if (!$pool && !$limited): ?>
<div class="match-flash is-error"><?= mt('err.pool') ?></div>
<?php endif; ?>
<?php if (!$servers): ?>
<div class="match-flash is-error"><?= mt('new.check.noserver') ?></div>
<?php endif; ?>
<?php
// What the script checks while the form is filled in: when the servers are taken
$taken = $servers && !$limited ? tournamentTaken(array_keys($servers), $edit ? $tid : 0) : array();
// and when the servers can be reserved at all (Admin > Plugins > Matches: the hours of the servers)
$openings = $servers ? matchServerOpenings(array_keys($servers)) : array();
$hours    = matchServerHours();
?>

<form method="post" action="<?= matchH(matchUrl()) ?>" class="match-form" id="match-new" data-taken="<?= matchH(json_encode($taken)) ?>" data-open="<?= matchH(json_encode((object) $openings)) ?>"<?= $user['anyHours'] ? ' data-any-hours="1"' : '' ?> data-warmup="<?= MATCH_WARMUP_MINUTES ?>">
    <input type="hidden" name="match_do" value="<?= $edit ? 'update' : 'create' ?>">
    <?php if ($edit): ?><input type="hidden" name="t" value="<?= $tid ?>"><?php endif; ?>
    <input type="hidden" name="match_token" value="<?= matchToken() ?>">
    <input type="hidden" name="game" value="<?= matchH($game) ?>">
    <input type="hidden" name="planned_ts" value="<?= (int) $d['planned'] ?>">

    <div class="match-card">
        <b><?= mt('new.s.what') ?> <span class="match-muted">&middot; <?= matchGameHtml($game) ?></span></b>
        <div class="match-fields">
            <label class="is-wide"><?= mt('new.f.title') ?>
                <input type="text" name="title" value="<?= matchH($d['title']) ?>" maxlength="100" minlength="3" required placeholder="<?= matchH(mt('new.f.title.hint')) ?>">
            </label>
            <label class="is-wide"><?= mt('new.f.description') ?>
                <textarea name="description" rows="3" maxlength="2000" placeholder="<?= matchH(mt('new.f.description.hint')) ?>"><?= matchH($d['description']) ?></textarea>
            </label>
            <label><?= mt('new.f.prize') ?>
                <input type="text" name="prize" value="<?= matchH($d['prize']) ?>" maxlength="255" placeholder="<?= matchH(mt('new.f.prize.hint')) ?>">
            </label>
            <label class="is-wide"><?= mt('new.f.link') ?>
                <input type="text" name="link" value="<?= matchH($d['link']) ?>" maxlength="255" placeholder="https://">
                <small><?= mt('new.f.link.hint') ?></small>
            </label>
            <?php if ($announce): ?>
            <?php if ($announce === 2): ?>
            <label class="is-wide match-check"><span><input type="checkbox" name="announce" value="1"<?= $d['announce'] ? ' checked' : '' ?>>
                <?= mt('ann.f.post', array('{places}' => matchH(announcePlaces()))) ?></span></label>
            <?php else: ?>
            <input type="hidden" name="announce" value="1">
            <?php endif; ?>
            <label class="is-wide"><?= mt('ann.f.note') ?>
                <textarea name="note" rows="2" maxlength="500" placeholder="<?= matchH(mt('ann.f.note.hint')) ?>"><?= matchH($d['note']) ?></textarea>
                <small><?= mt($announce === 1 ? 'ann.f.note.always' : 'ann.f.note.choose', array('{places}' => matchH(announcePlaces()))) ?></small>
            </label>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // How many rounds the bracket has: of its team slots, or as it was drawn
    $roundsNow = $limited ? max(1, count(tournamentMatches($tid))) : 0;
    ?>
    <div class="match-card" id="match-when">
        <b><?= mt('new.s.when') ?></b>
        <p class="match-muted"><?= mt($limited ? 'edit.when.hint' : 'new.when.hint') ?></p>
        <div class="match-fields">
            <?php if (!$limited): ?>
            <label><?= mt('new.f.planned') ?>
                <input type="datetime-local" id="match-start" data-ts="planned_ts" data-value-ts="<?= (int) $d['planned'] ?>" data-min-lead="1" data-days="<?= max(1, matchOption('match_book_ahead', 30)) ?>" required>
                <small><?= mt('new.f.planned.hint') ?></small>
            </label>
            <?php endif; ?>
            <div class="match-field<?= $limited ? ' is-wide' : '' ?>"><?= mt('new.f.servers') ?>
                <div class="match-checklist">
                    <?php foreach ($servers as $id => $server): ?>
                    <label><input type="checkbox" name="servers[]" value="<?= $id ?>"<?= in_array($id, $d['servers'], true) ? ' checked' : '' ?>>
                        <span><?= matchServerFlag($id) ?><?= matchH(matchText($server['name'])) ?>
                            <?php if (isset($hours[$id])): ?><small class="match-hours" data-server="<?= $id ?>"><?= mt('hours.label', array('{hours}' => matchH(matchHoursText($hours[$id]) . ' ' . date('T')))) ?></small><?php endif; ?>
                        </span></label>
                    <?php endforeach; ?>
                </div>
                <small><?= mt('new.f.servers.hint') ?></small>
            </div>
        </div>
        <?php if (!$limited): ?><p class="match-reserve-msg" id="match-when-msg" role="status"></p><?php endif; ?>

        <div id="match-rounds" data-rounds="<?= $roundsNow ?>">
            <b><?= mt('new.s.dates') ?></b>
            <p class="match-muted"><?= mt('new.dates.hint') ?></p>
            <div class="match-fields">
                <?php for ($left = 2; $left >= 0; $left--): ?>
                <label data-left="<?= $left ?>"<?= $limited && $left >= $roundsNow - 1 ? ' hidden' : '' ?>><?= matchH(tournamentRoundName(4 - $left, 4)) ?>
                    <input type="hidden" name="round_ts[<?= $left ?>]" value="<?= (int) $d['roundTimes'][$left] ?>">
                    <input type="datetime-local" data-ts="round_ts[<?= $left ?>]" data-value-ts="<?= (int) $d['roundTimes'][$left] ?>" data-days="<?= max(1, matchOption('match_book_ahead', 30)) + 30 ?>">
                </label>
                <?php endfor; ?>
            </div>
        </div>
    </div>

    <?php if (!$limited): ?>
    <div class="match-card">
        <b><?= mt('new.s.teams') ?></b>
        <div class="match-fields">
            <label><?= mt('new.f.teams') ?>
                <?= $select('teams', array_combine(TOURNAMENT_TEAM_SIZES, TOURNAMENT_TEAM_SIZES), tournamentTeamSlots($d['teams'])) ?>
                <small><?= mt($edit ? 'edit.f.teams.hint' : 'new.f.teams.hint') ?></small>
            </label>
            <label><?= mt('new.f.format') ?>
                <?= $select('format', MATCH_FORMATS, $d['format']) ?>
            </label>
            <label><?= mt('new.f.substitutes') ?>
                <?= $select('substitutes', $range(0, TOURNAMENT_MAX_SUBS), $d['substitutes']) ?>
            </label>
            <label><?= mt('rule.registration') ?>
                <?= $select('joinRule', array('open' => mt('new.o.open'), 'approval' => mt('new.o.approval')), $d['joinRule']) ?>
            </label>
            <label><?= mt('new.f.seeding') ?>
                <?= $select('seeding', array('order' => mt('new.o.order'), 'random' => mt('new.o.random')), $d['seeding']) ?>
                <small><?= mt('new.f.seeding.hint') ?></small>
            </label>
        </div>
    </div>

    <div class="match-card">
        <b><?= mt('new.s.rules') ?></b>
        <div class="match-fields">
            <?php if ($rulesets): ?>
            <label class="is-wide"><?= mt('new.f.ruleset') ?>
                <select id="match-ruleset">
                    <option value=""><?= mt('new.f.ruleset.none') ?></option>
                    <?php foreach ($rulesets as $ruleset): ?>
                    <option value="<?= matchH(json_encode(matchSettings($ruleset['settings']))) ?>"><?= matchH(matchText($ruleset['name'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label><?= mt('rule.class') ?>
                <?= $select('classRule', $classes, $d['classRule']) ?>
            </label>
            <label><?= mt('new.f.maps') ?>
                <?= $select('maps', $range(1, 9), $d['maps']) ?>
            </label>
            <?php /* Two teams play one match, the final: the maps of a match are its maps (actions.php) */ ?>
            <label id="match-final-maps"<?= tournamentTeamSlots($d['teams']) <= 2 ? ' hidden' : '' ?>><?= mt('new.f.finalmaps') ?>
                <?= $select('finalMaps', $range(1, 9), $d['finalMaps']) ?>
            </label>
            <label><?= mt('new.f.minutes') ?>
                <input type="number" name="minutes" id="match-minutes" value="<?= (int) $d['minutes'] ?>" min="1" max="60" required>
            </label>
            <label><?= mt('rule.winner') ?>
                <?= $select('winRule', array('bestof' => mt('new.f.win.bestof'), 'points' => mt('new.f.win.points')), $d['winRule']) ?>
            </label>
            <label><?= mt('rule.ranking') ?>
                <?= $select('ranked', array(0 => mt('new.o.unranked'), 1 => mt('new.o.ranked')), $d['ranked']) ?>
                <small><?= mt('new.f.ranked.hint') ?></small>
            </label>
            <label><?= mt('new.f.grace') ?>
                <?php /* (a time of before, longer than the longest offered, is that one) */
                $grace = max(1, min(max(MATCH_WAIT), (int) $d['grace']));
                $waits = array_unique(array_merge(MATCH_WAIT, array($grace)));
                sort($waits); ?>
                <?= $select('grace', array_combine($waits, array_map(fn($min) => mt('new.o.min', array('{min}' => $min)), $waits)), $grace) ?>
                <small><?= mt('new.f.grace.hint') ?></small>
            </label>
            <label><?= mt('rule.early') ?>
                <?= $select('early', array_combine(array_unique(array_merge(MATCH_EARLY, array((int) $d['early']))), array_map(
                    fn($min) => $min ? mt('new.o.early', array('{min}' => $min)) : mt('new.o.early.no'), array_unique(array_merge(MATCH_EARLY, array((int) $d['early'])))
                )), $d['early']) ?>
                <small><?= mt('new.f.early.hint') ?></small>
            </label>
            <label><?= mt('new.f.walkin') ?>
                <?= $select('walkIn', array(1 => mt('new.o.walkin.yes'), 0 => mt('new.o.walkin.no')), $d['walkIn']) ?>
                <small><?= mt('new.f.walkin.hint') ?></small>
            </label>
        </div>
    </div>

    <div class="match-card">
        <b><?= mt('new.s.maps') ?></b>
        <p class="match-muted"><?= mt('new.maps.hint') ?></p>
        <div class="match-fields" id="match-maps">
            <?php for ($i = 0; $i < 9; $i++): ?>
            <label class="match-map-row"<?= $i >= max(1, count($d['mapList'])) ? ' hidden' : '' ?>><?= mt('new.f.map', array('{n}' => $i + 1)) ?>
                <select name="map[]">
                    <option value=""></option>
                    <?php foreach ($pool as $map): ?>
                    <option value="<?= matchH($map) ?>"<?= ($d['mapList'][$i] ?? '') === $map ? ' selected' : '' ?>><?= matchH($map) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endfor; ?>
        </div>
        <button type="button" class="hlstats-btn is-small" id="match-map-more"><?= mt('new.maps.more') ?></button>
    </div>
    <?php endif; ?>

    <div class="match-actions">
        <a class="hlstats-btn" href="<?= matchH(matchUrl($edit ? array('t' => $tid) : array())) ?>"><?= mt('new.cancel') ?></a>
        <?php if ($edit): ?>
        <button type="submit" class="hlstats-btn is-primary"><?= mt('save') ?></button>
        <?php else: ?>
        <button type="submit" class="hlstats-btn is-primary"<?= $pool && $servers ? '' : ' disabled' ?>><?= mt('new.review') ?> &rarr;</button>
        <?php endif; ?>
    </div>
</form>
