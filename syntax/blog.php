<?php

use dokuwiki\Extension\SyntaxPlugin;
use dokuwiki\Form\Form;
use dokuwiki\Parsing\Handler;

/**
 * Blog Plugin: displays a number of recent entries from the blog subnamespace
 *
 * @license  GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author   Esther Brunner <wikidesign@gmail.com>
 * @author   Robert Rackl <wiki@doogie.de>
 */
class syntax_plugin_blog_blog extends SyntaxPlugin
{
    /** @var array<string, bool> */
    private array $included_pages = [];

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
        return 307;
    }

    /** @inheritDoc */
    public function connectTo($mode)
    {
        $this->Lexer->addSpecialPattern('\{\{blog>.*?\}\}', $mode, 'plugin_blog_blog');
    }

    /** @inheritDoc */
    public function handle($match, $state, $pos, Handler $handler)
    {
        global $ID;

        $match = substr($match, 7, -2); // strip {{blog> from start and }} from end
        [$match, $flagStr] = array_pad(explode('&', $match, 2), 2, '');
        $flags = $flagStr !== '' ? explode('&', $flagStr) : [];
        // always make the first header of a blog entry a permalink (unless nolink is set)
        array_unshift($flags, 'link');
        [$match, $refine] = array_pad(explode(' ', $match, 2), 2, '');
        [$ns, $num] = array_pad(explode('?', $match, 2), 2, '');

        if (!is_numeric($num)) {
            if (is_numeric($ns)) {
                $num = (int)$ns;
                $ns = '';
            } else {
                $num = 5;
            }
        } else {
            $num = (int)$num;
        }
        $num = max(1, $num);

        if ($ns === '') {
            $ns = cleanID((string)$this->getConf('namespace'));
        } elseif ($ns === '*' || $ns === ':') {
            $ns = '';
        } elseif ($ns === '.') {
            $ns = getNS((string)$ID);
        } else {
            $ns = cleanID($ns);
        }

        return [$ns, $num, $flags, $refine];
    }

    /** @inheritDoc */
    public function render($mode, Doku_Renderer $renderer, $data)
    {
        global $INPUT;

        if (!is_array($data)) {
            return false;
        }

        [$ns, $num, $flags, $refine] = $data;
        $num = max(1, (int)$num);
        $first = max(0, $INPUT->int('first'));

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

        // Normalize flags
        $blog_flags = $my->getFlags($flags);
        $formpos = $blog_flags['formpos'];
        $newentrytitle = $blog_flags['newentrytitle'];
        $pagingcontrols = $blog_flags['pagingcontrols'];

        if ($mode === 'xhtml') {
            // prevent caching to ensure the included pages are always fresh
            $renderer->nocache();
        }

        if (!$entries) {
            if ((auth_quickaclcheck($ns . ':*') >= AUTH_CREATE) && ($mode === 'xhtml')) {
                if ($formpos !== 'none') {
                    $renderer->doc .= $this->_newEntryForm($ns, $newentrytitle);
                }
            }
            return true; // nothing to display
        }

        // slice the needed chunk of pages
        $isMore = count($entries) > ($first + $num);
        $entries = array_slice($entries, $first, $num);

        // load the include helper plugin
        /** @var helper_plugin_include|null $include */
        if (plugin_isdisabled('include') || (!$include = plugin_load('helper', 'include'))) {
            msg($this->getLang('missing_includeplugin'), -1);
            return false;
        }

        // current section level
        $clevel = 0;

        $perm_create = (auth_quickaclcheck($ns . ':*') >= AUTH_CREATE);
        $include_flags = $include->getFlags($flags);
        $isInline = !empty($include_flags['inline']);

        if ($mode === 'xhtml') {
            // show new entry form
            if ($perm_create && $formpos === 'top') {
                $renderer->doc .= $this->_newEntryForm($ns, $newentrytitle);
            }

            // get current section level
            preg_match_all('|<div class="level(\d)">|i', $renderer->doc, $matches, PREG_SET_ORDER);
            $n = count($matches) - 1;
            if ($n > -1) {
                $clevel = (int)$matches[$n][1];
            }

            // close current section
            if ($clevel && !$isInline) {
                $renderer->doc .= '</div>' . DOKU_LF;
            }
            $renderer->doc .= '<div class="hfeed">' . DOKU_LF;
        }

        // now include the blog entries
        foreach ($entries as $entry) {
            if ($mode === 'xhtml' || $mode === 'code') {
                if (isset($entry['id']) && (auth_quickaclcheck($entry['id']) >= AUTH_READ)) {
                    // prevent blog include loops
                    if (empty($this->included_pages[$entry['id']])) {
                        $this->included_pages[$entry['id']] = true;
                        try {
                            $renderer->nest(
                                $include->getInstructions($entry['id'], '', 'page', $clevel, $include_flags)
                            );
                        } finally {
                            $this->included_pages[$entry['id']] = false;
                        }
                    }
                }
            } elseif ($mode === 'metadata' && isset($entry['id']) && empty($entry['draft'])) {
                /** @var Doku_Renderer_metadata $renderer */
                $renderer->meta['relation']['haspart'][$entry['id']] = true;
            }
        }

        if ($mode === 'xhtml') {
            // resume the section
            $renderer->doc .= '</div>' . DOKU_LF;
            if ($clevel && !$isInline) {
                $renderer->doc .= '<div class="level' . $clevel . '">' . DOKU_LF;
            }

            // show older / newer entries links
            if ($pagingcontrols) {
                $renderer->doc .= $this->_browseEntriesLinks($isMore, $first, $num);
            }

            // show new entry form
            if ($perm_create && $formpos === 'bottom') {
                $renderer->doc .= $this->_newEntryForm($ns, $newentrytitle);
            }
        }

        return in_array($mode, ['xhtml', 'metadata', 'code'], true);
    }

    /* ---------- (X)HTML Output Functions ---------- */

    /**
     * Displays links to older / newer entries of the blog namespace
     *
     * @param bool $more
     * @param int $first
     * @param int $num
     * @return string
     */
    public function _browseEntriesLinks($more, $first, $num)
    {
        global $ID;

        $ret = '';
        $last = $first + $num;
        if ($first > 0) {
            $prev = max(0, $first - $num);
            $ret .= '<p class="centeralign">' . DOKU_LF
                . '<a href="' . hsc(wl($ID, ['first' => $prev], false, '&')) . '" class="wikilink1">'
                . '&lt;&lt; ' . hsc($this->getLang('newer')) . '</a>';
            if ($more) {
                $ret .= ' | ';
            } else {
                $ret .= '</p>';
            }
        } elseif ($more) {
            $ret .= '<p class="centeralign">' . DOKU_LF;
        }
        if ($more) {
            $ret .= '<a href="' . hsc(wl($ID, ['first' => $last], false, '&')) . '" class="wikilink1">'
                . hsc($this->getLang('older')) . ' &gt;&gt;</a>' . DOKU_LF . '</p>' . DOKU_LF;
        }
        return $ret;
    }

    /**
     * Displays a form to enter the title of a new entry in the blog namespace
     * and then open that page in edit/preview mode
     *
     * @param string $ns
     * @param string $newentrytitle
     * @return string
     */
    public function _newEntryForm($ns, $newentrytitle)
    {
        global $lang;
        global $ID;

        $form = new Form([
            'id' => 'blog__newentry_form',
            'method' => 'post',
            'action' => wl((string)$ID, '', false, '&'),
        ]);
        $form->addFieldsetOpen((string)$newentrytitle);
        $form->setHiddenField('id', (string)$ID);
        $form->setHiddenField('do', 'newentry');
        $form->setHiddenField('ns', (string)$ns);
        $form->addTextInput('title')
            ->id('blog__newentry_title')
            ->addClass('edit')
            ->attr('size', '40')
            ->attr('tabindex', '1')
            ->useInput(false);
        $form->addButton('', (string)($lang['btn_create'] ?? 'Create'))
            ->attr('type', 'submit')
            ->addClass('button')
            ->attr('tabindex', '2');
        $form->addFieldsetClose();

        return '<div class="newentry_form">' . DOKU_LF . $form->toHTML() . '</div>' . DOKU_LF;
    }
}
// vim:ts=4:sw=4:et:enc=utf-8:
