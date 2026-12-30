<?php

use dokuwiki\Extension\Plugin;

/**
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Esther Brunner <wikidesign@gmail.com>
 */
class helper_plugin_blog extends Plugin
{
    /** @var string sort key */
    public $sort = '';

    /**
     * Constructor
     */
    public function __construct()
    {
        // load sort key from settings
        $this->sort = $this->getConf('sortkey');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getMethods()
    {
        $result = [];
        $result[] = [
            'name' => 'getBlog',
            'desc' => 'returns blog entries in reverse chronological order',
            'params' => [
                'namespace' => 'string',
                'number (optional)' => 'integer',
            ],
            'return' => ['pages' => 'array'],
        ];
        $result[] = [
            'name' => 'getFlags',
            'desc' => 'get values for flags, or defaults where not supplied',
            'params' => ['flags' => 'array'],
            'return' => ['flags' => 'array'],
        ];
        return $result;
    }

    /**
     * Get blog entries from a given namespace
     *
     * @param string $ns
     * @param int|null $num
     * @param string|null $author
     * @return array<string, array<string, mixed>>
     */
    public function getBlog($ns, $num = null, $author = null)
    {
        global $conf;

        $result = [];
        $pages = [];
        $unique_keys_memoize = [];

        $ns = cleanID((string)$ns);
        $dir = $ns !== '' ? utf8_encodeFN(str_replace(':', '/', $ns)) : '';
        search($pages, $conf['datadir'], 'search_pagename', ['query' => '.txt'], $dir);

        $excluded_pages = (string)$this->getConf('excluded_pages');
        $hasExcludedRegex = $excluded_pages !== '' && @preg_match($excluded_pages, '') !== false;
        $sortKey = (string)$this->sort;

        foreach ($pages as $page) {
            $id = (string)($page['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $file = wikiFN($id);

            // do some checks first
            if (isHiddenPage($id)) {
                continue; // skip excluded pages
            }
            if ($hasExcludedRegex && @preg_match($excluded_pages, $id) === 1) {
                continue;
            }
            if ($ns !== '' && !str_starts_with($id, $ns . ':')) {
                continue; // filter namespaces
            }
            if (!file_exists($file)) {
                continue; // skip deleted
            }

            $perm = auth_quickaclcheck($id);
            if ($perm < AUTH_READ) {
                continue; // check ACL
            }

            // skip drafts unless for users with create privilege
            $meta = p_get_metadata($id, '', METADATA_DONT_RENDER);
            if (!is_array($meta)) {
                $meta = [];
            }
            $draft = ($meta['type'] ?? '') === 'draft';
            if ($draft && $perm < AUTH_CREATE) {
                continue;
            }

            // filter by author
            if ($author !== null && $author !== '' && (($meta['user'] ?? '') !== $author)) {
                continue;
            }

            $date = (int)($meta['date']['modified'] ?? 0);
            if (!$date) {
                $date = (int)@filemtime($file);
            }
            if ($sortKey !== 'mdate') {
                $cdate = (int)($meta['date']['created'] ?? 0);
                if (!$cdate) {
                    $cdate = (int)@filectime($file);
                }
                // prefer the date further in the past
                if ($cdate > 0) {
                    $date = $date > 0 ? min($date, $cdate) : $cdate;
                }
            }

            $title = (isset($meta['title']) && is_string($meta['title']) && $meta['title'] !== '')
                ? $meta['title']
                : $id;

            // determine the sort key
            if ($sortKey === 'id') {
                $key = $id;
            } elseif ($sortKey === 'pagename') {
                $key = noNS($id);
            } elseif ($sortKey === 'title') {
                $key = $title;
            } else {
                $key = $date;
            }

            // get a unique sortable key
            $key = $this->_uniqueKey($key, $unique_keys_memoize);

            $result[$key] = [
                'id' => $id,
                'title' => $title,
                'date' => $date,
                'user' => (string)($meta['creator'] ?? ''),
                'desc' => (string)($meta['description']['abstract'] ?? ''),
                'exists' => true,
                'perm' => $perm,
                'draft' => $draft,
            ];
        }

        // finally sort by sort key
        if ($this->getConf('sortorder') === 'ascending') {
            ksort($result);
        } else {
            krsort($result);
        }

        if (is_numeric($num) && (int)$num >= 0) {
            $result = array_slice($result, 0, (int)$num);
        }

        return $result;
    }

    /**
     * Turn a list of user-supplied flags into a complete list of all flags
     * required by the Blog plugin (not including those for the Include plugin),
     * using global configuration options or plugin defaults where flags have
     * not been supplied.
     *
     * Currently handles 'formpos', 'newentrytitle', and 'pagingcontrols'.
     *
     * @author Sam Wilson <sam@samwilson.id.au>
     * @param array $setflags Flags that have been set by the user
     * @return array<string, mixed> All flags required by the Blog plugin (only)
     */
    public function getFlags($setflags)
    {
        $setflags = is_array($setflags) ? array_map('strval', $setflags) : [];
        $flags = [];

        // Form Position
        $flags['formpos'] = $this->getConf('formposition');
        if (in_array('topform', $setflags, true)) {
            $flags['formpos'] = 'top';
        } elseif (in_array('bottomform', $setflags, true)) {
            $flags['formpos'] = 'bottom';
        } elseif (in_array('noform', $setflags, true)) {
            $flags['formpos'] = 'none';
        }

        // New Entry Title
        $newentrytitle = '';
        $matches = preg_grep('/^newentrytitle=.*$/s', $setflags) ?: [];
        if ($matches !== []) {
            $lastFlag = end($matches);
            $parts = explode('=', (string)$lastFlag, 2);
            $newentrytitle = trim($parts[1] ?? '');
        }

        $confTitle = (string)$this->getConf('newentrytitle');
        if ($newentrytitle !== '') {
            $flags['newentrytitle'] = $newentrytitle;
        } elseif ($confTitle !== '') {
            $flags['newentrytitle'] = $confTitle;
        } else {
            $flags['newentrytitle'] = $this->getLang('newentry');
        }

        // Paging Controls
        $flags['pagingcontrols'] = !in_array('nopagingcontrols', $setflags, true);

        return $flags;
    }

    /**
     * Function to create sortable, unique array keys
     *
     * @param string|int $key
     * @param array<string, int> $unique_keys_memoize
     * @return string
     *
     * @author    Esther Brunner <wikidesign@gmail.com>
     * @author    Ilya S. Lebedev <ilya@lebedev.net>
     * @author    Balazs Attila-Mihaly <x_at_y_or_z@yahoo.com>
     */
    public function _uniqueKey($key, &$unique_keys_memoize)
    {
        // convert numeric keys to string
        if (is_numeric($key)) {
            $key = sprintf('%08x', (int)$key);
        }
        $key = (string)$key;
        if (!array_key_exists($key, $unique_keys_memoize)) {
            $unique_keys_memoize[$key] = 0;
        }

        return sprintf('%s_%s', $key, $unique_keys_memoize[$key]++);
    }
}
