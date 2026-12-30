<?php

use dokuwiki\Extension\SyntaxPlugin;
use dokuwiki\Parsing\Handler;

/**
 * Archive Plugin: displays links to all wiki pages from a given month
 *
 * @license  GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author   Esther Brunner <wikidesign@gmail.com>
 */
class syntax_plugin_blog_archive extends SyntaxPlugin
{
    /** @inheritDoc */
    public function getType()
    {
        return 'substition';
    }

    /** @inheritDoc */
    public function getPType()
    {
        return 'block';
    }

    /** @inheritDoc */
    public function getSort()
    {
        return 309;
    }

    /** @inheritDoc */
    public function connectTo($mode)
    {
        $this->Lexer->addSpecialPattern('\{\{archive>.*?\}\}', $mode, 'plugin_blog_archive');
    }

    /** @inheritDoc */
    public function handle($match, $state, $pos, Handler $handler)
    {
        global $ID;

        $match = substr($match, 10, -2); // strip {{archive> from start and }} from end
        [$match, $flagStr] = array_pad(explode('&', $match, 2), 2, '');
        $flags = $flagStr !== '' ? explode('&', $flagStr) : [];
        [$match, $refine] = array_pad(explode(' ', $match, 2), 2, '');
        [$ns, $rest] = array_pad(explode('?', $match, 2), 2, '');

        $author = null;
        foreach ($flags as $i => $flag) {
            if (preg_match('/^(\w+)\s*=(.+)$/', $flag, $temp) === 1 && $temp[1] === 'author') {
                $author = trim($temp[2]);
                unset($flags[$i]);
            }
        }
        $flags = array_values($flags);

        if ($rest === '') {
            $rest = $ns;
            $ns = '';
        }

        if ($ns === '') {
            $ns = cleanID((string)$this->getConf('namespace'));
        } elseif ($ns === '*' || $ns === ':') {
            $ns = '';
        } elseif ($ns === '.') {
            $ns = getNS((string)$ID);
        } else {
            $ns = cleanID($ns);
        }

        $rest = trim($rest);

        // daily archive
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rest, $m) === 1) {
            $year = (int)$m[1];
            $month = (int)$m[2];
            $day = (int)$m[3];
            if ($year < 1970 || !checkdate($month, $day, $year)) {
                return false;
            }

            $start = mktime(0, 0, 0, $month, $day, $year);
            $end = mktime(0, 0, 0, $month, $day + 1, $year);

            // monthly archive
        } elseif (preg_match('/^(\d{4})-(\d{2})$/', $rest, $m) === 1) {
            $year = (int)$m[1];
            $month = (int)$m[2];
            if ($year < 1970 || $month < 1 || $month > 12) {
                return false;
            }

            $nextmonth = $month + 1;
            $year2 = $year;
            if ($nextmonth > 12) {
                $nextmonth = 1;
                $year2 = $year + 1;
            }

            $start = mktime(0, 0, 0, $month, 1, $year);
            $end = mktime(0, 0, 0, $nextmonth, 1, $year2);

            // a whole year
        } elseif (preg_match('/^(\d{4})$/', $rest, $m) === 1) {
            $year = (int)$m[1];
            if ($year < 1970) {
                return false;
            }
            $start = mktime(0, 0, 0, 1, 1, $year);
            $end = mktime(0, 0, 0, 1, 1, $year + 1);

            // all entries from that namespace up to now
        } elseif ($rest === '*') {
            $start = 0;
            $end = PHP_INT_MAX;

            // unknown format
        } else {
            return false;
        }

        if ($start === false || $end === false) {
            return false;
        }

        return [$ns, $start, $end, $flags, $refine, $author];
    }

    /** @inheritDoc */
    public function render($mode, Doku_Renderer $renderer, $data)
    {
        global $conf;

        if (!is_array($data)) {
            return false;
        }

        [$ns, $start, $end, $flags, $refine, $author] = $data;

        if ($mode === 'xhtml' && !empty($conf['useacl'])) {
            $renderer->nocache();
        }

        // get the blog entries for our namespace
        /** @var helper_plugin_blog|null $my */
        if ($my = plugin_load('helper', 'blog')) {
            $entries = $my->getBlog($ns, null, $author);
        } else {
            return false;
        }

        // use tag refinements?
        if ($refine) {
            /** @var helper_plugin_tag|null $tag */
            if (plugin_isdisabled('tag') || (!$tag = plugin_load('helper', 'tag'))) {
                msg($this->getLang('missing_tagplugin'), -1);
            } else {
                $entries = $tag->tagRefine($entries, $refine);
            }
        }

        if (!$entries) {
            if ($mode === 'metadata' && time() < $end) {
                /** @var Doku_Renderer_metadata $renderer */
                $renderer->meta['plugin_blog']['purgefile_cache'] = true;
            }
            return true; // nothing to display
        }

        if ($mode === 'xhtml') {
            if ($this->getConf('showhistogram')) {
                $alt_list = $this->_build_alternative_list($start, $end, $entries);

                // Add histogram and posts list
                $renderer->doc .= '<div class="level1">';
                $renderer->doc .= '<h1>' . hsc($this->getLang('archive_title')) . '</h1>';
                $renderer->doc .= $alt_list;
                $renderer->doc .= '</div>' . DOKU_LF;
            } else {
                // let Pagelist Plugin do the work for us
                if (plugin_isdisabled('pagelist') || (!$pagelist = plugin_load('helper', 'pagelist'))) {
                    msg($this->getLang('missing_pagelistplugin'), -1);
                    return false;
                }
                /** @var helper_plugin_pagelist $pagelist */
                $pagelist->setFlags($flags);
                $pagelist->startList();
                foreach ($entries as $entry) {
                    // entry in the right date range?
                    if ($start > $entry['date'] || $entry['date'] >= $end) {
                        continue;
                    }

                    $pagelist->addPage($entry);
                }
                $renderer->doc .= $pagelist->finishList();
            }
            return true;

            // for metadata renderer
        } elseif ($mode === 'metadata') {
            /** @var Doku_Renderer_metadata $renderer */
            // use the blog plugin cache handler in order to ensure that the cache is expired whenever a page, comment
            // or linkback is added
            if (time() < $end) {
                $renderer->meta['plugin_blog']['purgefile_cache'] = true;
            }

            foreach ($entries as $entry) {
                // entry in the right date range?
                if ($start > $entry['date'] || $entry['date'] >= $end) {
                    continue;
                }

                $renderer->meta['relation']['references'][$entry['id']] = true;
                $renderer->meta['plugin_blog']['archive_pages'][] = $entry['id'];
                if (!empty($entry['draft'])) {
                    $renderer->meta['plugin_blog']['archive_drafts'][] = $entry['id'];
                }
            }

            return true;
        }
        return false;
    }

    /**
     * Generate alternative posts list with monthly histogram
     *
     * @param int $start
     * @param int $end
     * @param array<string, array<string, mixed>> $entries
     * @return string
     */
    public function _build_alternative_list($start, $end, $entries)
    {
        $current_year = '';
        $current_month = '';
        $ul_open = false;

        $histogram_count = [];
        $histogram_higher = 0;

        $list = '';
        foreach ($entries as $entry) {
            $ts = (int)($entry['date'] ?? 0);
            // entry in the right date range?
            if ($start > $ts || $ts >= $end) {
                continue;
            }

            $entryYear = date('Y', $ts);
            $entryMonth = date('m', $ts);
            $entryYm = $entryYear . '-' . $entryMonth;

            if ($current_year !== $entryYear) {
                if ($ul_open) {
                    $list .= '</ul>' . DOKU_LF;
                    $ul_open = false;
                }
                $current_year = $entryYear;
                $list .= '<h2>' . hsc($current_year) . '</h2>' . DOKU_LF;
                $current_month = '';
            }
            if ($current_month !== $entryMonth) {
                if ($ul_open) {
                    $list .= '</ul>' . DOKU_LF;
                }
                $current_month = $entryMonth;
                $list .= '<h3 id="m' . hsc($entryYm) . '">'
                    . hsc($this->getLang('month_' . $current_month))
                    . '</h3><ul>' . DOKU_LF;
                $ul_open = true;
            }
            $histogram_count[$entryYm] = ($histogram_count[$entryYm] ?? 0) + 1;
            if ($histogram_higher < $histogram_count[$entryYm]) {
                $histogram_higher = $histogram_count[$entryYm];
            }
            $entryId = (string)($entry['id'] ?? '');
            $entryTitle = (string)($entry['title'] ?? $entryId);
            $list .= '<li>' . date('d', $ts) . ' - <a href="' . hsc(wl($entryId, '', false, '&'))
                . '" title="' . hsc($entryId) . '">' . hsc($entryTitle) . '</a></li>' . DOKU_LF;
        }
        if ($ul_open) {
            $list .= '</ul>' . DOKU_LF;
        }

        $histogram = $this->_build_histogram($histogram_count, $histogram_higher);

        return $histogram . $list;
    }

    /**
     * Generate histogram bar chart HTML
     *
     * @param array<string, int> $histogram_count
     * @param int $histogram_higher
     * @return string
     */
    public function _build_histogram($histogram_count, $histogram_higher)
    {
        if (empty($histogram_count)) {
            return '';
        }

        $max_months = max(0, (int)$this->getConf('max_months'));
        if ($max_months === 0) {
            return '';
        }

        $histogram = '<p>';
        $histogram_height = max(1, (int)$this->getConf('histogram_height'));
        $histogram_higher = max(1, (int)$histogram_higher);
        $histogram_count = array_reverse($histogram_count, true);
        $month_count = 0;

        foreach ($histogram_count as $key => $month_reference) {
            // Check the max_months parameter
            if ($month_count >= $max_months) {
                break;
            }
            if ($month_reference > 0) {
                $current_height = max(1, (int)round($histogram_height / $histogram_higher * $month_reference));
            } else {
                $current_height = 1;
            }
            // Generate the alt attribute
            $alt = $key . ': ' . $month_reference . ' ';
            if ($month_reference > 1) {
                $alt .= $this->getLang('entries');
            } else {
                $alt .= $this->getLang('entry');
            }
            $escapedAlt = hsc($alt);
            $histogram .= '<a href="#m' . hsc((string)$key) . '" title="' . $escapedAlt . '">';
            $histogram .= '<img class="blog_archive_bar" alt="' . $escapedAlt
                . '" style="height: ' . $current_height . 'px;" src="'
                . hsc(DOKU_BASE) . 'lib/images/blank.gif"/></a>' . DOKU_LF;
            $month_count++;
        }
        $histogram .= '</p>';

        return $histogram;
    }
}
// vim:ts=4:sw=4:et:enc=utf-8:
