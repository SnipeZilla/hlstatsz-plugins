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

$perPage = 25;
$page    = max(1, (int) ($_GET['p'] ?? 1));
$games   = array();
$db->query("
    SELECT DISTINCT g.code, g.name
    FROM hlstats_Matches AS m
    JOIN hlstats_Games AS g ON g.code = m.game
    WHERE m.state IN ('finished', 'forfeit')
    ORDER BY g.name
");
foreach ($db->fetch_row_set() ?: array() as $row) {
    $games[$row['code']] = matchText($row['name']);
}
$filter = is_string($_GET['g'] ?? null) && isset($games[$_GET['g']]) ? $_GET['g'] : '';
$sqlG   = $filter !== '' ? " AND %s.game = '" . $db->escape($filter) . "'" : '';

$tournaments = matchTournamentRows("t.state = 'finished'" . sprintf($sqlG, 't'), 't.finishedAt DESC, t.tournamentId DESC', 12);

$where = "m.state IN ('finished', 'forfeit') AND m.stateReason <> 'bye'" . sprintf($sqlG, 'm');
$db->query("SELECT COUNT(*) FROM hlstats_Matches AS m WHERE $where");
list($total) = $db->fetch_row();
$pages   = max(1, (int) ceil((int) $total / $perPage));
$page    = min($page, $pages);
$matches = matchRows($where, 'm.updatedAt DESC, m.matchId DESC', $perPage, ($page - 1) * $perPage);
$link    = fn($p) => matchH(matchUrl(array('view' => 'past') + ($filter !== '' ? array('g' => $filter) : array()) + ($p > 1 ? array('p' => $p) : array())));
?>
<div class="match-hero">
    <div>
        <div class="match-hero-title"><?= mt('past.title') ?></div>
        <p><?= mt('past.intro') ?></p>
    </div>
    <?php if (count($games) > 1): ?>
    <div class="match-hero-actions">
        <a class="hlstats-btn is-small<?= $filter === '' ? ' is-active' : '' ?>" href="<?= matchH(matchUrl(array('view' => 'past'))) ?>"><?= mt('past.all') ?></a>
        <?php foreach ($games as $code => $name): ?>
        <a class="hlstats-btn is-small<?= $filter === $code ? ' is-active' : '' ?>" href="<?= matchH(matchUrl(array('view' => 'past', 'g' => $code))) ?>"><?= matchGameHtml($code, $name) ?></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($tournaments && $page === 1): ?>
<?php printSectionTitle(mt('past.tournaments')); ?>
<div class="match-tcards">
    <?php foreach ($tournaments as $row) { echo matchTournamentCard($row); } ?>
</div>
<?php endif; ?>

<?php printSectionTitle(mt('past.matches')); ?>
<?php if ($matches): ?>
<div class="match-list">
    <?php foreach ($matches as $m) { echo matchRowHtml($m); } ?>
</div>
<?php if ($pages > 1): ?>
<div class="match-pages">
    <?php if ($page > 1): ?><a class="hlstats-btn is-small" href="<?= $link($page - 1) ?>">&larr; <?= mt('past.newer') ?></a><?php endif; ?>
    <span class="match-muted"><?= mt('past.page', array('{n}' => $page, '{max}' => $pages)) ?></span>
    <?php if ($page < $pages): ?><a class="hlstats-btn is-small" href="<?= $link($page + 1) ?>"><?= mt('past.older') ?> &rarr;</a><?php endif; ?>
</div>
<?php endif; ?>
<?php else: ?>
<p class="match-empty"><?= mt('past.none') ?></p>
<?php endif; ?>
