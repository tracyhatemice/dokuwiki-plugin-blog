<?php

use dokuwiki\Extension\SyntaxPlugin;
use dokuwiki\Parsing\Handler;

/**
 * Blog Plugin, draft component: marks the current page as draft
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Esther Brunner <wikidesign@gmail.com>
 */
class syntax_plugin_blog_draft extends SyntaxPlugin
{
    /** @inheritDoc */
    public function getType()
    {
        return 'substition';
    }

    /** @inheritDoc */
    public function getSort()
    {
        return 99;
    }

    /** @inheritDoc */
    public function connectTo($mode)
    {
        $this->Lexer->addSpecialPattern('~~DRAFT~~', $mode, 'plugin_blog_draft');
    }

    /** @inheritDoc */
    public function handle($match, $state, $pos, Handler $handler)
    {
        return true;
    }

    /**
     * Marks the current page as a draft in metadata without producing XHTML output.
     *
     * @inheritDoc
     */
    public function render($mode, Doku_Renderer $renderer, $data)
    {
        if ($mode === 'xhtml') {
            return true; // don't output anything
        }
        if ($mode === 'metadata') {
            /** @var Doku_Renderer_metadata $renderer */
            $renderer->meta['type'] = 'draft';
            return true;
        }
        return false;
    }
}
// vim:ts=4:sw=4:et:enc=utf-8:
