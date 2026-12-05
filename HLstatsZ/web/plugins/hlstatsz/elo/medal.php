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

/*
 * The medals of a season that ended: gold, silver and bronze for the first three of its ladder
 * Icons design can be specific to a game (awardIcon()), /gawards or /dawards
 */
return (function ($game, $realgame) {
    $icons = array();
    return function ($rank, $tip = '', $small = false) use ($game, $realgame, &$icons) {
        $rank = (int) $rank;
        if ($rank < 1 || $rank > 3) {
            return '';
        }
        $icons[$rank] ??= awardIcon($game, $realgame, 'Z', "elo_$rank", array('gawards', 'dawards'));
        $url = $icons[$rank];
        if ($url === IMAGE_PATH . '/award.png') {
            return '';
        }
        $tip = htmlspecialchars((string) $tip, ENT_QUOTES);
        return '<span class="elo-medal' . ($small ? ' is-small' : '') . '"' . ($tip !== '' ? ' data-tooltip="' . $tip . '"' : '') . '>'
             . '<img src="' . htmlspecialchars($url, ENT_QUOTES) . '" alt="' . ($tip !== '' ? $tip : '#' . $rank) . '"></span>';
    };
})((string) ($game ?? ''), (string) ($realgame ?? (empty($game) ? '' : (getRealGame($game)[0] ?? ''))));
