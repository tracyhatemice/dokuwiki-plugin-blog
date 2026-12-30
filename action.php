<?php

use dokuwiki\Cache\CacheParser;
use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

/**
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Esther Brunner <wikidesign@gmail.com>
 */
class action_plugin_blog extends ActionPlugin
{
    /**
     * Register the event handlers
     *
     * @param EventHandler $controller
     */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handle_act_preprocess', []);
        $controller->register_hook('FEED_ITEM_ADD', 'BEFORE', $this, 'handle_feed_item');
        $controller->register_hook('PARSER_CACHE_USE', 'BEFORE', $this, 'handle_cache');
    }

    /**
     * Checks if 'newentry' was given as action, if so we
     * do handle the event ourselves and no further checking takes place
     *
     * @param Event $event
     * @param mixed $param
     */
    public function handle_act_preprocess(Event $event, $param)
    {
        if (act_clean($event->data) !== 'newentry') {
            return; // nothing to do for us
        }

        $event->data = $this->_handle_newEntry($event);
    }

    /**
     * Removes draft entries from feeds
     *
     * @param Event $event
     * @param mixed $param
     *
     * @author Michael Klier <chi@chimeric.de>
     */
    public function handle_feed_item(Event $event, $param)
    {
        global $conf;

        $ditem = is_array($event->data['ditem'] ?? null) ? $event->data['ditem'] : [];
        if (($ditem['mode'] ?? '') === 'media' || isset($ditem['media'])) {
            return;
        }

        $id = cleanID((string)($ditem['id'] ?? ''));

        // Fallback to URL parsing only when ditem['id'] is not provided
        if ($id === '' && isset($event->data['item']->link) && is_string($event->data['item']->link)) {
            $url = parse_url($event->data['item']->link);
            if (is_array($url)) {
                $baseUrl = getBaseURL();
                $query = (string)($url['query'] ?? '');
                $path = (string)($url['path'] ?? '');

                switch ($conf['userewrite'] ?? 0) {
                    case 0:
                        if (preg_match('#(?:^|&)id=([^&]*)#', $query, $match) === 1) {
                            $rawId = rawurldecode($match[1]);
                            if ($baseUrl !== '/' && str_starts_with($rawId, $baseUrl)) {
                                $rawId = substr($rawId, strlen($baseUrl));
                            }
                            $id = cleanID($rawId);
                        }
                        break;

                    case 1:
                        $relPath = ($baseUrl !== '/' && str_starts_with($path, $baseUrl))
                            ? substr($path, strlen($baseUrl))
                            : $path;
                        $id = cleanID(str_replace('/', ':', rawurldecode($relPath)));
                        break;

                    case 2:
                        if (preg_match('#doku\.php/([^?&]*)#', $path, $match) === 1) {
                            $rawId = rawurldecode($match[1]);
                            if ($baseUrl !== '/' && str_starts_with($rawId, $baseUrl)) {
                                $rawId = substr($rawId, strlen($baseUrl));
                            }
                            $id = cleanID($rawId);
                        }
                        break;
                }
            }
        }

        // Don't add drafts to the feed (render missing metadata so newly synced drafts cannot leak)
        if ($id !== '' && p_get_metadata($id, 'type', METADATA_RENDER_USING_SIMPLE_CACHE) === 'draft') {
            $event->preventDefault();
        }
    }

    /**
     * Creates a new entry page
     *
     * @param Event $event
     * @return string
     */
    public function _handle_newEntry(Event $event)
    {
        global $ID, $INFO, $INPUT;

        if (
            strtoupper($INPUT->server->str('REQUEST_METHOD')) !== 'POST'
            || !checkSecurityToken($INPUT->post->str('sectok'))
        ) {
            return 'show';
        }

        $ns = cleanID($INPUT->post->str('ns'));
        $title = trim($INPUT->post->str('title'));
        $strippedTitle = trim(str_replace([':', ';', '#', '&', '%', '/', '\\', '?'], '', $title));
        if ($strippedTitle === '' || cleanID($strippedTitle) === '') {
            return 'show';
        }

        $newId = $this->_newEntryID($ns, $title);
        if ($newId === '' || $newId === $ns) {
            return 'show';
        }

        $ID = $newId;
        $INFO = pageinfo();

        // check if we are allowed to create this file
        if (($INFO['perm'] ?? AUTH_NONE) >= AUTH_CREATE) {
            // prepare the new thread file with default stuff
            if (!page_exists($ID)) {
                // check if locked by anyone - if not lock for myself
                if (!empty($INFO['locked'])) {
                    return 'locked';
                }
                lock($ID);

                global $TEXT;

                $TEXT = pageTemplate($ID);
                if (!$TEXT) {
                    // if there is no page template, load our custom one
                    $TEXT = io_readFile(DOKU_PLUGIN . 'blog/_template.txt');
                }

                $data = ['id' => $ID, 'ns' => $ns, 'title' => $title];
                // Apply replacements regardless if they have already been applied by DokuWiki in order to
                // make custom replacements like @TITLE@ available in standard page templates.
                $TEXT = $this->_pageTemplate($TEXT, $data);

                return 'preview';
            }

            return 'edit';
        }

        return 'show';
    }

    /**
     * Adapted version of pageTemplate() function
     *
     * @param string $text
     * @param array{id: string, ns: string, title: string} $data
     * @return string
     */
    public function _pageTemplate($text, $data)
    {
        global $INFO, $INPUT;

        $id = (string)($data['id'] ?? '');
        $user = $INPUT->server->str('REMOTE_USER');
        $userinfo = is_array($INFO['userinfo'] ?? null) ? $INFO['userinfo'] : [];

        // standard replacements
        $replace = [
            '@ID@' => $id,
            '@NS@' => (string)($data['ns'] ?? ''),
            '@PAGE@' => strtr(noNS($id), '_', ' '),
            '@USER@' => $user,
            '@NAME@' => (string)($userinfo['name'] ?? ''),
            '@MAIL@' => (string)($userinfo['mail'] ?? ''),
            '@DATE@' => dformat(),
        ];

        // additional replacements
        $replace['@TITLE@'] = (string)($data['title'] ?? '');

        // tag if tag plugin is available
        if (!plugin_isdisabled('tag') && file_exists(DOKU_PLUGIN . 'tag/syntax/tag.php')) {
            $replace['@TAG@'] = "\n\n{{tag>}}";
        } else {
            $replace['@TAG@'] = '';
        }

        // discussion if discussion plugin is available
        if (!plugin_isdisabled('discussion') && file_exists(DOKU_PLUGIN . 'discussion/syntax/comments.php')) {
            $replace['@DISCUSSION@'] = '~~DISCUSSION~~';
        } else {
            $replace['@DISCUSSION@'] = '';
        }

        // linkbacks if linkback plugin is available
        if (!plugin_isdisabled('linkback') && file_exists(DOKU_PLUGIN . 'linkback/syntax.php')) {
            $replace['@LINKBACK@'] = '~~LINKBACK~~';
        } else {
            $replace['@LINKBACK@'] = '';
        }

        // do the replace
        return str_replace(array_keys($replace), array_values($replace), (string)$text);
    }

    /**
     * Returns the ID of a new entry based on its namespace, title and the date prefix
     *
     * @param string $ns
     * @param string $title
     * @return string
     *
     * @author  Michael Arlt <michael.arlt@sk-chwanstetten.de>
     * @author  Esther Brunner <wikidesign@gmail.com>
     */
    public function _newEntryID($ns, $title)
    {
        $dateprefix = (string)$this->getConf('dateprefix');
        if (str_starts_with($dateprefix, '<')) {
            // <9?%y1-%y2:%d.%m._   ->  05-06:31.08._ | 06-07:01.09._
            $parts = explode('?', substr($dateprefix, 1), 2);
            if (count($parts) === 2) {
                [$newmonth, $dateprefix] = $parts;
                $currentYear = (int)date('Y');
                if ((int)date('n') < (int)$newmonth) {
                    $longyear2 = $currentYear;
                    $longyear1 = $longyear2 - 1;
                } else {
                    $longyear1 = $currentYear;
                    $longyear2 = $longyear1 + 1;
                }
                $shortyear1 = substr((string)$longyear1, 2);
                $shortyear2 = substr((string)$longyear2, 2);
                $dateprefix = str_replace(
                    ['%Y1', '%Y2', '%y1', '%y2'],
                    [(string)$longyear1, (string)$longyear2, $shortyear1, $shortyear2],
                    $dateprefix
                );
            } else {
                $dateprefix = '';
            }
        }

        // Guard empty/'0' $dateprefix so dformat() does not fall back to $conf['dformat']
        $pre = ($dateprefix !== '' && $dateprefix !== '0') ? dformat(null, $dateprefix) : $dateprefix;
        $title = str_replace([':', ';', '#', '&', '%', '/', '\\', '?'], '', (string)$title);
        $ns = cleanID((string)$ns);

        return cleanID(($ns !== '' ? $ns . ':' : '') . $pre . $title);
    }

    /**
     * Expire the renderer cache of archive pages whenever a page is updated or a comment or linkback is added
     *
     * @param Event $event
     * @param mixed $params
     *
     * @author Michael Hamann <michael@content-space.de>
     */
    public function handle_cache(Event $event, $params)
    {
        global $conf;
        /** @var CacheParser $cache */
        $cache = $event->data;
        if (!in_array($cache->mode, ['xhtml', 'metadata'], true)) {
            return;
        }
        $page = $cache->page;

        // try to extract the page id from the file if possible
        if (empty($page)) {
            $datadir = rtrim((string)($conf['datadir'] ?? ''), '/');
            if ($datadir !== '' && str_starts_with((string)$cache->file, $datadir . '/')) {
                $page = pathID(substr((string)$cache->file, strlen($datadir) + 1));
            } else {
                return;
            }
        }

        $meta = p_get_metadata($page, 'plugin_blog', METADATA_DONT_RENDER);
        if (!is_array($meta)) {
            return;
        }

        if (!empty($meta['purgefile_cache'])) {
            $cache->depends['files'][] = $conf['cachedir'] . '/purgefile';
            $cache->depends['files'][] = $conf['metadir'] . '/_comments.changes';
            $cache->depends['files'][] = $conf['metadir'] . '/_linkbacks.changes';
        }

        // purge the cache when a draft is listed that the current user cannot create/view
        if (isset($meta['archive_drafts']) && is_array($meta['archive_drafts'])) {
            foreach ($meta['archive_drafts'] as $draftPage) {
                if (auth_quickaclcheck((string)$draftPage) < AUTH_CREATE) {
                    $cache->depends['purge'] = true;
                    return;
                }
            }
        }

        // purge the cache when a page is listed that the current user can't access
        if (isset($meta['archive_pages']) && is_array($meta['archive_pages'])) {
            foreach ($meta['archive_pages'] as $archivePage) {
                if (auth_quickaclcheck((string)$archivePage) < AUTH_READ) {
                    $cache->depends['purge'] = true;
                    return;
                }
            }
        }
    }
}
