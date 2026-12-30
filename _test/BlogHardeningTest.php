<?php

namespace dokuwiki\plugin\blog\test;

use action_plugin_blog;
use dokuwiki\Cache\CacheParser;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\PluginController;
use dokuwiki\Parsing\Handler;
use dokuwiki\Parsing\ModeRegistry;
use Doku_Renderer_metadata;
use Doku_Renderer_xhtml;
use DokuWikiTest;
use helper_plugin_blog;
use syntax_plugin_blog_archive;
use syntax_plugin_blog_autoarchive;
use syntax_plugin_blog_blog;
use syntax_plugin_blog_draft;

/**
 * Security, hardening, and DokuWiki master / PHP 8.5 compatibility tests for the blog plugin.
 *
 * @group plugin_blog
 * @group plugins
 */
class BlogHardeningTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['blog'];

    /** @var array<string, mixed> */
    private array $savedServer = [];
    /** @var array<string, mixed> */
    private array $savedRequest = [];
    /** @var array<string, mixed> */
    private array $savedPost = [];
    /** @var mixed */
    private $savedId;
    /** @var mixed */
    private $savedInfo;
    /** @var mixed */
    private $savedText;
    /** @var mixed */
    private $savedUserinfo;
    /** @var mixed */
    private $savedAuthAcl;

    public function setUp(): void
    {
        global $ID, $INFO, $TEXT, $USERINFO, $AUTH_ACL;
        parent::setUp();

        $this->savedServer = $_SERVER;
        $this->savedRequest = $_REQUEST;
        $this->savedPost = $_POST;
        $this->savedId = $ID;
        $this->savedInfo = $INFO;
        $this->savedText = $TEXT;
        $this->savedUserinfo = $USERINFO;
        $this->savedAuthAcl = $AUTH_ACL;
    }

    public function tearDown(): void
    {
        global $ID, $INFO, $TEXT, $USERINFO, $AUTH_ACL;

        $_SERVER = $this->savedServer;
        $_REQUEST = $this->savedRequest;
        $_POST = $this->savedPost;
        $ID = $this->savedId;
        $INFO = $this->savedInfo;
        $TEXT = $this->savedText;
        $USERINFO = $this->savedUserinfo;
        $AUTH_ACL = $this->savedAuthAcl;

        parent::tearDown();
    }

    /**
     * Run a callback while capturing any PHP warnings, notices, or deprecations.
     *
     * @template T
     * @param callable(): T $callback
     * @return array{result: T, errors: string[]}
     */
    private function capturePhpErrors(callable $callback): array
    {
        $errors = [];
        set_error_handler(
            static function (int $severity, string $message, string $file, int $line) use (&$errors): bool {
                if (!(error_reporting() & $severity)) {
                    return false;
                }
                $errors[] = sprintf('[%d] %s (%s:%d)', $severity, $message, basename($file), $line);
                return true;
            },
            E_ALL
        );

        try {
            $result = $callback();
        } finally {
            restore_error_handler();
        }

        return ['result' => $result, 'errors' => $errors];
    }

    public function testNewEntryRequiresPostAndValidSectokAndNonEmptyTitle(): void
    {
        global $conf, $ID, $INFO, $TEXT, $INPUT, $AUTH_ACL, $USERINFO;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');

        /** @var action_plugin_blog $action */
        $action = plugin_load('action', 'blog');
        $action->loadConfig();

        // 1. GET request with valid logged-in sectok must be rejected without locking
        $INPUT->server->set('REMOTE_USER', 'alice');
        $USERINFO = ['name' => 'Alice', 'mail' => 'alice@example.com', 'grps' => ['user']];
        $INPUT->server->set('REQUEST_METHOD', 'GET');
        $aliceToken = getSecurityToken();
        $_REQUEST = ['ns' => 'blog', 'title' => 'Get Attack', 'sectok' => $aliceToken];
        $INPUT->set('sectok', $aliceToken);
        $act = 'newentry';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $action->handle_act_preprocess($event, null);
        $this->assertSame('show', $event->data);
        $this->assertFalse(checklock('blog:get_attack'));

        // 2. POST with invalid sectok (or query-only sectok missing from POST body) must be rejected
        $INPUT->server->set('REQUEST_METHOD', 'POST');
        $INPUT->post->set('ns', 'blog');
        $INPUT->post->set('title', 'Csrf Attack');
        $INPUT->set('sectok', $aliceToken);
        $INPUT->post->remove('sectok');
        $_REQUEST = ['ns' => 'blog', 'title' => 'Csrf Attack', 'sectok' => $aliceToken];
        $act = 'newentry';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $action->handle_act_preprocess($event, null);
        $this->assertSame('show', $event->data);
        $this->assertFalse(checklock('blog:csrf_attack'));

        // 3. POST request with punctuation-only or underscore-only title (even with dateprefix) must be rejected
        $conf['plugin']['blog'] = ['dateprefix' => '%Y-%m-'];
        $action->loadConfig();
        $INPUT->post->set('sectok', $aliceToken);
        $INPUT->post->set('ns', 'blog');
        $INPUT->post->set('title', '___');
        $act = 'newentry';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $action->handle_act_preprocess($event, null);
        $this->assertSame('show', $event->data);
        $conf['plugin']['blog'] = ['dateprefix' => ''];
        $action->loadConfig();

        // 4. Valid logged-in POST replaces @USER@, @NAME@, @MAIL@ cleanly
        $INPUT->post->set('ns', 'blog');
        $INPUT->post->set('title', 'Alice Entry');
        $act = 'newentry';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $action->handle_act_preprocess($event, null);
        $this->assertSame('preview', $event->data);
        $this->assertSame('blog:alice_entry', $ID);
        unlock($ID);

        // 5. Valid POST + sectok + AUTH_CREATE works cleanly for anonymous user ($INFO['userinfo'] === null)
        $INPUT->server->set('REMOTE_USER', '');
        $USERINFO = null;
        $validAnonToken = getSecurityToken();
        $INPUT->post->set('sectok', $validAnonToken);
        $INPUT->post->set('ns', 'blog');
        $INPUT->post->set('title', 'Hello World');
        $_REQUEST = ['ns' => 'blog', 'title' => 'Hello World', 'sectok' => $validAnonToken];
        $act = 'newentry';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);

        $run = $this->capturePhpErrors(static function () use ($action, $event): void {
            $action->handle_act_preprocess($event, null);
        });

        $this->assertSame([], $run['errors']);
        $this->assertSame('preview', $event->data);
        $this->assertSame('blog:hello_world', $ID);
        $this->assertStringContainsString('Hello World', (string)$TEXT);
        unlock($ID);
    }

    public function testNewEntryIdHandlesEmptyAndConfiguredDatePrefixWithoutStrftime(): void
    {
        global $conf;

        /** @var action_plugin_blog $action */
        $action = plugin_load('action', 'blog');

        // Empty dateprefix must NOT prepend $conf['dformat']
        $conf['plugin']['blog'] = ['dateprefix' => ''];
        $action->loadConfig();
        $runEmpty = $this->capturePhpErrors(static fn() => $action->_newEntryID('blog', 'My Post'));
        $this->assertSame([], $runEmpty['errors']);
        $this->assertSame('blog:my_post', $runEmpty['result']);

        // Standard strftime-style prefix formatted cleanly without PHP 8.5 deprecation
        $conf['plugin']['blog'] = ['dateprefix' => '%Y-%m-'];
        $action->loadConfig();
        $runPrefix = $this->capturePhpErrors(static fn() => $action->_newEntryID('blog', 'My Post'));
        $this->assertSame([], $runPrefix['errors']);
        $this->assertSame('blog:' . date('Y-m-') . 'my_post', $runPrefix['result']);

        // Academic-year '<month?prefix' format and malformed '<noquestionmark' must not warn
        $conf['plugin']['blog'] = ['dateprefix' => '<9?%y1-%y2:'];
        $action->loadConfig();
        $runAcademic = $this->capturePhpErrors(static fn() => $action->_newEntryID('blog', 'My Post'));
        $this->assertSame([], $runAcademic['errors']);
        $this->assertMatchesRegularExpression('/^blog:\d{2}-\d{2}:my_post$/', $runAcademic['result']);

        $conf['plugin']['blog'] = ['dateprefix' => '<malformed'];
        $action->loadConfig();
        $runMalformed = $this->capturePhpErrors(static fn() => $action->_newEntryID('blog', 'My Post'));
        $this->assertSame([], $runMalformed['errors']);
        $this->assertSame('blog:my_post', $runMalformed['result']);
    }

    public function testFeedItemBlocksDraftsViaDitemIdAcrossRewriteModes(): void
    {
        global $conf;

        saveWikiText('blog:secret_draft', '====== Secret Draft ======', 'test');
        p_set_metadata('blog:secret_draft', ['type' => 'draft']);
        saveWikiText('blog:published_post', '====== Published ======', 'test');
        p_set_metadata('blog:published_post', ['type' => '']);

        /** @var action_plugin_blog $action */
        $action = plugin_load('action', 'blog');

        foreach ([0, 1, 2] as $rewriteMode) {
            $conf['userewrite'] = $rewriteMode;

            // Draft item must be prevented cleanly without URL-parsing warnings
            $item = (object)['link' => 'https://example.org/custom-link-without-id'];
            $data = ['item' => $item, 'ditem' => ['id' => 'blog:secret_draft']];
            $event = new Event('FEED_ITEM_ADD', $data);
            $runDraft = $this->capturePhpErrors(static function () use ($action, $event): void {
                $action->handle_feed_item($event, null);
            });
            $this->assertSame([], $runDraft['errors']);
            $this->assertFalse($event->mayRunDefault());

            // Published item must be allowed
            $dataPub = ['item' => $item, 'ditem' => ['id' => 'blog:published_post']];
            $eventPub = new Event('FEED_ITEM_ADD', $dataPub);
            $runPub = $this->capturePhpErrors(static function () use ($action, $eventPub): void {
                $action->handle_feed_item($eventPub, null);
            });
            $this->assertSame([], $runPub['errors']);
            $this->assertTrue($eventPub->mayRunDefault());

            // Media item must not trigger warnings or be blocked
            $dataMedia = ['item' => $item, 'ditem' => ['id' => 'blog:photo.png', 'mode' => 'media']];
            $eventMedia = new Event('FEED_ITEM_ADD', $dataMedia);
            $runMedia = $this->capturePhpErrors(static function () use ($action, $eventMedia): void {
                $action->handle_feed_item($eventMedia, null);
            });
            $this->assertSame([], $runMedia['errors']);
            $this->assertTrue($eventMedia->mayRunDefault());
        }

        // Unrendered draft page (written directly on disk without prior .meta) must still be blocked
        io_saveFile(wikiFN('blog:unrendered_draft'), "====== Unrendered ======\n\n~~DRAFT~~\n");
        $metaFile = metaFN('blog:unrendered_draft', '.meta');
        if (file_exists($metaFile)) {
            @unlink($metaFile);
        }
        $unrenderedData = ['item' => (object)['link' => ''], 'ditem' => ['id' => 'blog:unrendered_draft']];
        $unrenderedEvent = new Event('FEED_ITEM_ADD', $unrenderedData);
        $action->handle_feed_item($unrenderedEvent, null);
        $this->assertFalse($unrenderedEvent->mayRunDefault());

        // URL fallback when ditem['id'] is absent works cleanly under userewrite = 0
        $conf['userewrite'] = 0;
        $fallbackData = ['item' => (object)['link' => 'https://example.org/doku.php?id=blog:secret_draft&rev=1']];
        $fallbackEvent = new Event('FEED_ITEM_ADD', $fallbackData);
        $action->handle_feed_item($fallbackEvent, null);
        $this->assertFalse($fallbackEvent->mayRunDefault());
    }

    public function testHandleCachePurgesForUnreadablePagesAndDrafts(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        saveWikiText('blog:archive', 'Archive', 'test');
        p_set_metadata('blog:archive', [
            'plugin_blog' => [
                'purgefile_cache' => true,
                'archive_pages' => ['blog:post1'],
                'archive_drafts' => ['blog:draft1'],
            ],
        ]);

        /** @var action_plugin_blog $action */
        $action = plugin_load('action', 'blog');

        // Read-only user (AUTH_READ < AUTH_CREATE) must purge cache containing a draft
        $AUTH_ACL = ["*\t@ALL\t1"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');

        $cache = new CacheParser('blog:archive', wikiFN('blog:archive'), 'xhtml');
        $event = new Event('PARSER_CACHE_USE', $cache);
        $action->handle_cache($event, null);
        $this->assertTrue(!empty($cache->depends['purge']));

        // Author (AUTH_CREATE) can reuse cache
        $AUTH_ACL = ["*\t@ALL\t4"];
        $cacheAuthor = new CacheParser('blog:archive', wikiFN('blog:archive'), 'xhtml');
        $eventAuthor = new Event('PARSER_CACHE_USE', $cacheAuthor);
        $action->handle_cache($eventAuthor, null);
        $this->assertEmpty($cacheAuthor->depends['purge'] ?? false);
    }

    public function testHelperGetBlogAndGetFlagsHardenMetadataNonAsciiRegexAndStrictNotices(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');

        // Non-ASCII namespace + sparse metadata (missing date/creator/description)
        saveWikiText('日志:post1', 'Hello', 'test');
        p_set_metadata('日志:post1', ['title' => 'Unicode Post']);

        /** @var helper_plugin_blog $helper */
        $helper = plugin_load('helper', 'blog');
        $conf['plugin']['blog'] = [
            'excluded_pages' => '[invalid-regex',
            'sortkey' => 'cdate',
            'sortorder' => 'descending',
            'formposition' => 'bottom',
            'newentrytitle' => 'Default Title',
        ];
        $helper->loadConfig();

        $runBlog = $this->capturePhpErrors(static fn() => $helper->getBlog('日志', -5));
        $this->assertSame([], $runBlog['errors']);
        $this->assertCount(1, $runBlog['result']);
        $entry = array_values($runBlog['result'])[0];
        $this->assertSame('日志:post1', $entry['id']);
        $this->assertSame('Unicode Post', $entry['title']);

        // getFlags must not emit strict notice and must fall back cleanly on empty newentrytitle=
        $runFlags = $this->capturePhpErrors(static fn() => $helper->getFlags([
            'topform',
            'nopagingcontrols',
            'newentrytitle=Custom Title',
        ]));
        $this->assertSame([], $runFlags['errors']);
        $this->assertSame('top', $runFlags['result']['formpos']);
        $this->assertFalse($runFlags['result']['pagingcontrols']);
        $this->assertSame('Custom Title', $runFlags['result']['newentrytitle']);

        $runEmptyTitle = $this->capturePhpErrors(static fn() => $helper->getFlags(['newentrytitle=']));
        $this->assertSame([], $runEmptyTitle['errors']);
        $this->assertSame('Default Title', $runEmptyTitle['result']['newentrytitle']);
    }

    public function testBlogSyntaxCallsIncludeGetFlagsAndGetInstructionsDirectlyWithoutDeprecatedCall(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT, $plugin_controller;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');

        saveWikiText('blog_include:post1', '====== Post 1 ======', 'test');
        p_set_metadata('blog_include:post1', ['title' => 'Post 1', 'date' => ['created' => 1700000000]]);
        saveWikiText('blog_include:post2', '====== Post 2 ======', 'test');
        p_set_metadata('blog_include:post2', ['title' => 'Post 2', 'date' => ['created' => 1700000100]]);

        $includeStub = new class {
            public int $getFlagsCalls = 0;
            public int $getInstructionsCalls = 0;
            /** @var string[] */
            public array $includedPages = [];

            public function isSingleton(): bool
            {
                return true;
            }

            public function __call(string $name, array $args)
            {
                throw new \RuntimeException('Deprecated helper_plugin_include::__call() invoked for ' . $name);
            }

            /** @return array<string, mixed> */
            public function getFlags(array $flags): array
            {
                $this->getFlagsCalls++;
                return ['inline' => false];
            }

            /** @return array<int, mixed> */
            public function getInstructions(
                string $page,
                string $sect,
                string $mode,
                int $lvl,
                array $flags
            ): array {
                $this->getInstructionsCalls++;
                $this->includedPages[] = $page;
                return [['cdata', ['Included:' . $page], 0]];
            }
        };

        $origController = $plugin_controller;
        $plugin_controller = new class ($origController, $includeStub) extends PluginController {
            private PluginController $inner;
            private object $includeStub;

            public function __construct(PluginController $inner, object $includeStub)
            {
                $this->inner = $inner;
                $this->includeStub = $includeStub;
            }

            public function isEnabled($plugin)
            {
                if ($plugin === 'include') {
                    return true;
                }
                return $this->inner->isEnabled($plugin);
            }

            public function load($type, $name, $new = false, $disabled = false)
            {
                if ($type === 'helper' && $name === 'include') {
                    return $this->includeStub;
                }
                return $this->inner->load($type, $name, $new, $disabled);
            }
        };

        try {
            /** @var syntax_plugin_blog_blog $syntax */
            $syntax = plugin_load('syntax', 'blog_blog');
            $handler = new Handler(new ModeRegistry('dw'));

            // Syntax without '&flags' must not trigger explode(null) deprecation
            $handled = $this->capturePhpErrors(
                static fn() => $syntax->handle('{{blog>blog_include?2}}', DOKU_LEXER_SPECIAL, 0, $handler)
            );
            $this->assertSame([], $handled['errors']);

            $renderer = new Doku_Renderer_xhtml();
            $INPUT->set('first', 0);

            $rendered = $this->capturePhpErrors(
                static fn() => $syntax->render('xhtml', $renderer, $handled['result'])
            );

            $this->assertSame([], $rendered['errors']);
            $this->assertTrue($rendered['result']);
            $this->assertSame(1, $includeStub->getFlagsCalls);
            $this->assertSame(2, $includeStub->getInstructionsCalls);
            $this->assertSame(['blog_include:post2', 'blog_include:post1'], $includeStub->includedPages);
            $this->assertStringContainsString('Included:blog_include:post2', $renderer->doc);

            // Draft entries must not leak into cached relation.haspart metadata
            saveWikiText('blog_include:draft1', 'Draft', 'test');
            p_set_metadata('blog_include:draft1', [
                'title' => 'Draft',
                'type' => 'draft',
                'date' => ['created' => 1700000200],
            ]);
            $metaRenderer = new Doku_Renderer_metadata();
            $syntax->render('metadata', $metaRenderer, $handled['result']);
            $this->assertArrayNotHasKey('blog_include:draft1', $metaRenderer->meta['relation']['haspart'] ?? []);
            $this->assertArrayHasKey('blog_include:post2', $metaRenderer->meta['relation']['haspart'] ?? []);
        } finally {
            $plugin_controller = $origController;
        }
    }

    public function testBlogSyntaxFormAndPaginationLinksAvoidDoubleEscapingUnderDefaultRewrite(): void
    {
        global $ID, $conf;

        $conf['userewrite'] = 0;
        $ID = 'blog:start';
        /** @var syntax_plugin_blog_blog $syntax */
        $syntax = plugin_load('syntax', 'blog_blog');

        $html = $syntax->_newEntryForm('blog"onclick="x', '<script>alert(1)</script>');

        $this->assertStringContainsString('id="blog__newentry_form"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('name="sectok"', $html);
        $this->assertStringContainsString('id="blog__newentry_title"', $html);
        $this->assertStringContainsString('class="edit"', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('value="blog"onclick="x"', $html);

        // Pagination links under userewrite=0 must encode '&' once (&amp;first=), never &amp;amp;first=
        $links = $syntax->_browseEntriesLinks(true, 5, 5);
        $this->assertStringContainsString('&amp;first=0', $links);
        $this->assertStringContainsString('&amp;first=10', $links);
        $this->assertStringNotContainsString('&amp;amp;', $links);
    }

    public function testBlogSyntaxClampsNegativeFirstAndNonPositiveNum(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT, $plugin_controller;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');

        saveWikiText('blog_clamp:p1', 'P1', 'test');
        p_set_metadata('blog_clamp:p1', ['title' => 'P1', 'date' => ['created' => 1700000001]]);
        saveWikiText('blog_clamp:p2', 'P2', 'test');
        p_set_metadata('blog_clamp:p2', ['title' => 'P2', 'date' => ['created' => 1700000002]]);
        saveWikiText('blog_clamp:p3', 'P3', 'test');
        p_set_metadata('blog_clamp:p3', ['title' => 'P3', 'date' => ['created' => 1700000003]]);

        $includeStub = new class {
            /** @var string[] */
            public array $includedPages = [];

            public function isSingleton(): bool
            {
                return true;
            }

            public function getFlags(array $flags): array
            {
                return ['inline' => false];
            }

            public function getInstructions(
                string $page,
                string $sect,
                string $mode,
                int $lvl,
                array $flags
            ): array {
                $this->includedPages[] = $page;
                return [];
            }
        };

        $origController = $plugin_controller;
        $plugin_controller = new class ($origController, $includeStub) extends PluginController {
            private PluginController $inner;
            private object $includeStub;

            public function __construct(PluginController $inner, object $includeStub)
            {
                $this->inner = $inner;
                $this->includeStub = $includeStub;
            }

            public function isEnabled($plugin)
            {
                return $plugin === 'include' ? true : $this->inner->isEnabled($plugin);
            }

            public function load($type, $name, $new = false, $disabled = false)
            {
                if ($type === 'helper' && $name === 'include') {
                    return $this->includeStub;
                }
                return $this->inner->load($type, $name, $new, $disabled);
            }
        };

        try {
            /** @var syntax_plugin_blog_blog $syntax */
            $syntax = plugin_load('syntax', 'blog_blog');
            $handler = new Handler(new ModeRegistry('dw'));

            // Negative ?first=-1 must clamp to 0 (newest post p3, NOT oldest post p1)
            $data = $syntax->handle('{{blog>blog_clamp?1}}', DOKU_LEXER_SPECIAL, 0, $handler);
            $INPUT->set('first', -1);
            $renderer = new Doku_Renderer_xhtml();
            $syntax->render('xhtml', $renderer, $data);
            $this->assertSame(['blog_clamp:p3'], $includeStub->includedPages);

            // Non-positive num (?0 or ?-3) clamps to >= 1
            $dataZero = $syntax->handle('{{blog>blog_clamp?0}}', DOKU_LEXER_SPECIAL, 0, $handler);
            $this->assertGreaterThanOrEqual(1, $dataZero[1]);
        } finally {
            $plugin_controller = $origController;
            $INPUT->remove('first');
        }
    }

    public function testArchiveEscapesXssFixesIsoYearAndHandlesEmptyOrInvalidRanges(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');
        $conf['plugin']['blog'] = [
            'showhistogram' => 1,
            'max_months' => 100,
            'histogram_height' => 50,
            'sortkey' => 'cdate',
            'sortorder' => 'descending',
            'excluded_pages' => '',
        ];

        // 2024-12-30 is ISO week-year 2025 under date('o') — must group under calendar year 2024!
        $dec30 = mktime(12, 0, 0, 12, 30, 2024);
        saveWikiText('arch_ns:xss_post', 'Post', 'test');
        p_set_metadata('arch_ns:xss_post', [
            'title' => '<script>alert(1)</script>',
            'date' => ['created' => $dec30, 'modified' => $dec30],
        ]);
        saveWikiText('arch_ns:draft_post', 'Draft', 'test');
        p_set_metadata('arch_ns:draft_post', [
            'title' => 'Draft Entry',
            'type' => 'draft',
            'date' => ['created' => $dec30, 'modified' => $dec30],
        ]);

        /** @var syntax_plugin_blog_archive $archive */
        $archive = plugin_load('syntax', 'blog_archive');
        $archive->loadConfig();
        $handler = new Handler(new ModeRegistry('dw'));

        // Handle '{{archive>arch_ns?*}}' without '&flags' (must not warn on explode)
        $handled = $this->capturePhpErrors(
            static fn() => $archive->handle('{{archive>arch_ns?*}}', DOKU_LEXER_SPECIAL, 0, $handler)
        );
        $this->assertSame([], $handled['errors']);
        $this->assertIsArray($handled['result']);

        // Render xhtml: escapes XSS title, groups under 2024 (not 2025), and calls nocache() under useacl=1
        $xhtml = new Doku_Renderer_xhtml();
        $rendered = $this->capturePhpErrors(
            static fn() => $archive->render('xhtml', $xhtml, $handled['result'])
        );
        $this->assertSame([], $rendered['errors']);
        $this->assertTrue($rendered['result']);
        $this->assertFalse($xhtml->info['cache']);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $xhtml->doc);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $xhtml->doc);
        $this->assertStringContainsString('<h2>2024</h2>', $xhtml->doc);
        $this->assertStringNotContainsString('<h2>2025</h2>', $xhtml->doc);

        // Render metadata: records archive_drafts for draft posts
        $metaRenderer = new Doku_Renderer_metadata();
        $archive->render('metadata', $metaRenderer, $handled['result']);
        $this->assertContains('arch_ns:draft_post', $metaRenderer->meta['plugin_blog']['archive_drafts'] ?? []);

        // Date range with 0 matching posts must not emit orphan </ul>
        $handledEmpty = $archive->handle('{{archive>arch_ns?2020}}', DOKU_LEXER_SPECIAL, 0, $handler);
        $xhtmlEmpty = new Doku_Renderer_xhtml();
        $renderedEmpty = $this->capturePhpErrors(
            static fn() => $archive->render('xhtml', $xhtmlEmpty, $handledEmpty)
        );
        $this->assertSame([], $renderedEmpty['errors']);
        $this->assertStringNotContainsString('</ul>', $xhtmlEmpty->doc);

        // Invalid date (Feb 31) and pre-1970 two-digit-mangled year (0050) return false cleanly
        $invalid = $this->capturePhpErrors(
            static fn() => $archive->handle('{{archive>arch_ns?2024-02-31}}', DOKU_LEXER_SPECIAL, 0, $handler)
        );
        $this->assertSame([], $invalid['errors']);
        $this->assertFalse($invalid['result']);
        $this->assertFalse($archive->handle('{{archive>arch_ns?0050}}', DOKU_LEXER_SPECIAL, 0, $handler));
        $this->assertFalse($archive->render('xhtml', new Doku_Renderer_xhtml(), false));

        // max_months = 0 must not emit empty <p></p>
        $conf['plugin']['blog']['max_months'] = 0;
        $archive->loadConfig();
        $this->assertSame('', $archive->_build_histogram(['2024-12' => 2], 2));

        // Empty namespace in metadata mode still sets purgefile_cache for future posts
        $handledEmptyNs = $archive->handle('{{archive>empty_blog_ns?*}}', DOKU_LEXER_SPECIAL, 0, $handler);
        $metaEmpty = new Doku_Renderer_metadata();
        $archive->render('metadata', $metaEmpty, $handledEmptyNs);
        $this->assertTrue($metaEmpty->meta['plugin_blog']['purgefile_cache'] ?? false);
    }

    public function testAutoarchiveHandlesMissingQueryParamEscapesOutputAndAvoidsStrftime(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT, $ID, $plugin_controller;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $ID = 'auto_ns:archive';
        $INPUT->server->set('REMOTE_USER', '');
        unset($_REQUEST['blogarchive']);
        $INPUT->remove('blogarchive');

        $nowTs = time();
        saveWikiText('auto_ns:p1', 'Post 1', 'test');
        p_set_metadata('auto_ns:p1', [
            'title' => 'Current Post',
            'date' => ['created' => $nowTs, 'modified' => $nowTs],
        ]);

        $pagelistStub = new class {
            /** @var string[] */
            public array $pages = [];

            public function isSingleton(): bool
            {
                return true;
            }

            public function setFlags(array $flags): void
            {
            }

            public function startList(): void
            {
            }

            public function addPage(array $entry): void
            {
                $this->pages[] = (string)($entry['id'] ?? '');
            }

            public function finishList(): string
            {
                return '<div>pagelist</div>';
            }
        };

        $origController = $plugin_controller;
        $plugin_controller = new class ($origController, $pagelistStub) extends PluginController {
            private PluginController $inner;
            private object $pagelistStub;

            public function __construct(PluginController $inner, object $pagelistStub)
            {
                $this->inner = $inner;
                $this->pagelistStub = $pagelistStub;
            }

            public function isEnabled($plugin)
            {
                return $plugin === 'pagelist' ? true : $this->inner->isEnabled($plugin);
            }

            public function load($type, $name, $new = false, $disabled = false)
            {
                if ($type === 'helper' && $name === 'pagelist') {
                    return $this->pagelistStub;
                }
                return $this->inner->load($type, $name, $new, $disabled);
            }
        };

        try {
            $conf['userewrite'] = 0;
            /** @var syntax_plugin_blog_autoarchive $auto */
            $auto = plugin_load('syntax', 'blog_autoarchive');
            $handler = new Handler(new ModeRegistry('dw'));

            $handled = $this->capturePhpErrors(
                static fn() => $auto->handle('{{autoarchive>auto_ns}}', DOKU_LEXER_SPECIAL, 0, $handler)
            );
            $this->assertSame([], $handled['errors']);

            // Truly missing blogarchive param works with zero warnings and no &amp;amp; double-escaping
            $xhtmlMissing = new Doku_Renderer_xhtml();
            $renderedMissing = $this->capturePhpErrors(
                static fn() => $auto->render('xhtml', $xhtmlMissing, $handled['result'])
            );
            $this->assertSame([], $renderedMissing['errors']);
            $this->assertTrue($renderedMissing['result']);
            $this->assertStringContainsString('&amp;blogarchive=' . date('Y-m'), $xhtmlMissing->doc);
            $this->assertStringNotContainsString('&amp;amp;', $xhtmlMissing->doc);

            // Invalid month 2024-99 falls back to current month with zero warnings
            $pagelistStub->pages = [];
            $INPUT->set('blogarchive', '2024-99');
            $xhtml = new Doku_Renderer_xhtml();
            $rendered = $this->capturePhpErrors(
                static fn() => $auto->render('xhtml', $xhtml, $handled['result'])
            );
            $this->assertSame([], $rendered['errors']);
            $this->assertTrue($rendered['result']);
            $this->assertSame(['auto_ns:p1'], $pagelistStub->pages);
            $this->assertStringContainsString('<div>pagelist</div>', $xhtml->doc);
        } finally {
            $plugin_controller = $origController;
            $INPUT->remove('blogarchive');
        }

        // Missing pagelist must return false without leaving an unclosed section <div>
        $xhtmlNoPagelist = new Doku_Renderer_xhtml();
        $auto = plugin_load('syntax', 'blog_autoarchive');
        $handler = new Handler(new ModeRegistry('dw'));
        $handled = $auto->handle('{{autoarchive>auto_ns}}', DOKU_LEXER_SPECIAL, 0, $handler);
        $this->assertFalse($auto->render('xhtml', $xhtmlNoPagelist, $handled));
        $this->assertStringNotContainsString('<div class="level2">', $xhtmlNoPagelist->doc);
    }

    public function testDraftSyntaxReturnsTrueInXhtmlAndMetadataModes(): void
    {
        /** @var syntax_plugin_blog_draft $draft */
        $draft = plugin_load('syntax', 'blog_draft');

        $xhtml = new Doku_Renderer_xhtml();
        $this->assertTrue($draft->render('xhtml', $xhtml, true));
        $this->assertSame('', $xhtml->doc);

        $meta = new Doku_Renderer_metadata();
        $this->assertTrue($draft->render('metadata', $meta, true));
        $this->assertSame('draft', $meta->meta['type'] ?? null);
    }
}
