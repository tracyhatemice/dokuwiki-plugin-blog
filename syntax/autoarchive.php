<?php

use dokuwiki\Extension\SyntaxPlugin;
use dokuwiki\Parsing\Handler;

/**
 * Dynamic Archive Plugin: dynamically displays monthly blog entries
 *
 * @license  GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author   Esther Brunner <wikidesign@gmail.com>
 */
class syntax_plugin_blog_autoarchive extends SyntaxPlugin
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
        $this->Lexer->addSpecialPattern('\{\{autoarchive>.*?\}\}', $mode, 'plugin_blog_autoarchive');
    }

    /** @inheritDoc */
    public function handle($match, $state, $pos, Handler $handler)
    {
        global $ID;

        $match = substr($match, 14, -2); // strip {{autoarchive> from start and }} from end
        [$match, $flagStr] = array_pad(explode('?', $match, 2), 2, '');
        $flags = $flagStr !== '' ? explode('&', $flagStr) : [];
        [$ns, $refine] = array_pad(explode(' ', $match, 2), 2, '');

        if ($ns === '') {
            $ns = cleanID((string)$this->getConf('namespace'));
        } elseif ($ns === '*' || $ns === ':') {
            $ns = '';
        } elseif ($ns === '.') {
            $ns = getNS((string)$ID);
        } else {
            $ns = cleanID($ns);
        }

        return [$ns, $flags, $refine, $pos];
    }

    /** @inheritDoc */
    public function render($mode, Doku_Renderer $renderer, $data)
    {
        global $INPUT;

        if (!is_array($data) || $mode !== 'xhtml') {
            return false;
        }

        [$ns, $flags, $refine, $pos] = $data;

        // no caching for dynamic content
        $renderer->nocache();

        // get the blog entries for our namespace
        /** @var helper_plugin_blog|null $my */
        if ($my = plugin_load('helper', 'blog')) {
            $entries = $my->getBlog($ns);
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
            return true; // nothing to display
        }

        // what to display
        $requested = $INPUT->str('blogarchive');
        if (preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', $requested) === 1) {
            $now = $requested;
        } else {
            $now = date('Y-m'); // current month
        }
        [$y, $m] = explode('-', $now, 2);

        // let Pagelist Plugin do the work for us (check before opening section)
        if (plugin_isdisabled('pagelist') || (!$pagelist = plugin_load('helper', 'pagelist'))) {
            msg($this->getLang('missing_pagelistplugin'), -1);
            return false;
        }

        // display the archive overview
        $cnt = $this->_buildTimeChooser($renderer, $entries, $now);

        $renderer->header($this->_posts($cnt, $m, $y), 2, $pos);
        $renderer->section_open(2);

        /** @var helper_plugin_pagelist $pagelist */
        $pagelist->setFlags($flags);
        $pagelist->startList();
        foreach ($entries as $entry) {
            $date = date('Y-m', (int)($entry['date'] ?? 0));
            // entry in the right date range?
            if ($date !== $now) {
                continue;
            }
            $pagelist->addPage($entry);
        }
        $renderer->doc .= $pagelist->finishList();

        $renderer->section_close();
        return true;
    }

    /**
     * Creates a list of monthly archive links
     *
     * @param Doku_Renderer $R the XHTML renderer
     * @param array<string, array<string, mixed>> $entries all entries metadata
     * @param string $now currently selected month ('YYYY-MM')
     * @return int number of posts for selected month
     */
    public function _buildTimeChooser($R, $entries, $now)
    {
        global $ID;

        // get the months where posts exist
        $months = [];
        foreach ($entries as $entry) {
            $ts = (int)($entry['date'] ?? 0);
            $y = date('Y', $ts);
            $m = date('m', $ts);
            $months[$y][$m] = ($months[$y][$m] ?? 0) + 1;
        }

        $ret = 0;
        // output
        $R->doc .= '<div class="autoarchive_selector">';
        foreach ($months as $y => $mdata) {
            $R->listu_open();
            $R->listitem_open(1);
            $R->listcontent_open();
            $R->doc .= hsc((string)$y) . '<span>:</span>';
            $R->listcontent_close();
            ksort($mdata);
            foreach ($mdata as $m => $cnt) {
                $ym = sprintf('%s-%s', $y, $m);
                $R->listu_open();
                $R->listitem_open(2);
                $R->listcontent_open();
                if ($ym === $now) {
                    $R->doc .= '<span class="cur">';
                }
                $R->doc .= '<a href="' . hsc(wl((string)$ID, ['blogarchive' => $ym], false, '&'))
                    . '" class="wikilink1" title="' . hsc($this->_posts($cnt, (string)$m, (string)$y)) . '">';
                $R->doc .= hsc($this->getLang('month_' . $m));
                $R->doc .= '</a>';
                if ($ym === $now) {
                    $R->doc .= '</span>';
                    $ret = $cnt;
                }
                $R->listcontent_close();
                $R->listitem_close();
                $R->listu_close();
            }
            $R->listitem_close();
            $R->listu_close();
        }
        $R->doc .= '</div>';
        return $ret;
    }

    /**
     * Format monthly post count label
     *
     * @param int $num
     * @param string $month
     * @param string $year
     * @return string
     */
    public function _posts($num, $month, $year)
    {
        return sprintf(
            $this->getLang('autoarchive'),
            $num,
            $this->getLang('month_' . $month),
            $year
        );
    }
}
// vim:ts=4:sw=4:et:enc=utf-8:
