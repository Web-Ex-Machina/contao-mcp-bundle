<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Proposal\Creation;

use Contao\Config;
use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Framework\Adapter;
use Contao\DcaLoader;
use Contao\Input;
use Contao\PageModel;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Proposal\Creation\ArticleCreation;
use WebExMachina\McpBundle\Proposal\Creation\ContentCreation;
use WebExMachina\McpBundle\Proposal\Creation\CreationTargetInterface;
use WebExMachina\McpBundle\Proposal\Creation\PageCreation;
use WebExMachina\McpBundle\Security\Permissions;
use WebExMachina\McpBundle\Tests\Proposal\ProposalTestTrait;
use WebExMachina\McpBundle\Tool\ToolException;

final class CreationTargetTest extends ContaoTestCase
{
    use ProposalTestTrait;

    public const array CREATE_FIELDS = [
        'page' => ['title', 'alias', 'pageTitle', 'description'],
        'article' => ['title', 'teaser', 'inColumn'],
        'content' => ['headline', 'headlineUnit', 'text'],
    ];

    private const int NEW_ID = 42;

    /**
     * Calls made on the connection, in order: [method, ...arguments].
     *
     * @var list<array<int, mixed>>
     */
    private array $calls = [];

    /**
     * Permissions::canEdit() calls: [table, row, field, new value if given].
     *
     * @var list<array<int, mixed>>
     */
    private array $editChecks = [];

    private Versions $versions;

    private CacheTagManager $tags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->rows['tl_page'][1] = ['id' => 1,
            'pid' => 0,
            'type' => 'root',
            'sorting' => 128,
            'title' => 'Site'];
        $this->rows['tl_page'][10] += ['type' => 'regular',
            'sorting' => 128];
        $this->rows['tl_page'][11] = ['id' => 11,
            'pid' => 1,
            'type' => 'regular',
            'sorting' => 256,
            'title' => 'Contact'];
        $this->rows['tl_article'][100]['sorting'] = 128;
        $this->rows['tl_content'][1000]['sorting'] = 128;
        $this->calls = [];
        $this->editChecks = [];
        $this->versions = $this->createStub(Versions::class);
        $this->tags = $this->createStub(CacheTagManager::class);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_DCA']);
        parent::tearDown();
    }

    public function testNormalizeStripsTagsAndRefusesBadUnit(): void
    {
        $this->assertSame(['title' => 'Coffragex'], $this->target('page')->normalize(['title' => '<b>Coffrage</b><script>x</script>']));
        $this->assertSame(['text' => '<p>A</p>',
            'headlineUnit' => 'h3'], $this->target('content')->normalize(['text' => '<p>A</p><script>x</script>',
                'headlineUnit' => 'h3']));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('h1–h6');

        $this->target('content')->normalize(['text' => '<p>A</p><script>x</script>',
            'headlineUnit' => 'h7']);
    }

    public function testNormalizeRefusesUnknownAndMissingFields(): void
    {
        try {
            $this->target('page')->normalize(['title' => 'A',
                'cssClass' => 'x']);
            $this->fail('Unknown field accepted');
        } catch (ToolException $exception) {
            $this->assertStringContainsString('"cssClass"', $exception->getMessage());
            $this->assertStringContainsString('title, alias, pageTitle, description', $exception->getMessage());
        }

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Field "title" is required.');

        $this->target('article')->normalize([]);
    }

    public function testParentKinds(): void
    {
        $this->assertSame(1, $this->target('page')->parentRow(1)['id'] ?? null);
        $this->assertNull($this->target('article')->parentRow(1));
        $this->assertSame(10, $this->target('article')->parentRow(10)['id'] ?? null);
        $this->assertSame(100, $this->target('content')->parentRow(100)['id'] ?? null);
        $this->assertNull($this->target('content')->parentRow(10));
        $this->assertNull($this->target('page')->parentRow(999));

        $this->assertSame('Page 1 is a root page: an article goes on a regular page.', $this->target('article')->wrongParentKind(1));
        $this->assertNull($this->target('article')->wrongParentKind(10));
        $this->assertNull($this->target('article')->wrongParentKind(999));
        $this->assertNull($this->target('page')->wrongParentKind(1));

        $this->assertSame('page', $this->target('article')->getParentType());
        $this->assertSame('article', $this->target('content')->getParentType());
    }

    public function testParentMustBeReadable(): void
    {
        $this->readOnly = ['read::tl_page::10'];

        $this->assertNull($this->target('article')->parentRow(10));
    }

    public function testIsSibling(): void
    {
        $this->assertTrue($this->target('page')->isSibling(1, 11));
        $this->assertFalse($this->target('page')->isSibling(10, 11));
        $this->assertTrue($this->target('content')->isSibling(100, 1000));
        $this->assertFalse($this->target('content')->isSibling(100, 999));
    }

    public function testCanCreateChecksTheRowToInsert(): void
    {
        $this->readOnly = ['create::tl_content'];

        $this->assertTrue($this->target('page')->canCreate(1, ['title' => 'A']));
        $this->assertFalse($this->target('content')->canCreate(100, ['text' => '<p>A</p>']));
    }

    public function testGetRootPageId(): void
    {
        $this->assertSame(1, $this->target('page')->getRootPageId(10));
        $this->assertSame(1, $this->target('content')->getRootPageId(100));
        $this->assertNull($this->target('content')->getRootPageId(999));
    }

    public function testInsertPageIsUnpublishedRegularAfterSibling(): void
    {
        $versions = $this->createMock(Versions::class);
        $versions
            ->expects($this->once())
            ->method('initialize')
        ;

        $versions
            ->expects($this->once())
            ->method('create')
        ;

        $this->versions = $versions;

        $tags = $this->createMock(CacheTagManager::class);
        $tags
            ->expects($this->once())
            ->method('invalidateTags')
            ->with(['contao.db.tl_page.1'])
        ;

        $this->tags = $tags;

        $this->assertSame(self::NEW_ID, $this->target('page')->insert(1, 10, ['title' => 'Coffrage'], 7));

        $row = $this->inserted('tl_page');
        $this->assertSame(1, $row['pid']);
        $this->assertSame('regular', $row['type']);
        $this->assertSame(0, $row['published']);
        $this->assertSame('Coffrage', $row['title']);
        $this->assertSame(192, $row['sorting']);
        $this->assertGreaterThan(0, $row['tstamp']);
        $this->assertContains(['commit'], $this->calls);
    }

    /**
     * Like DC_Table::create(): the DCA defaults of the database fields, under the
     * values this bundle sets.
     */
    public function testInsertAppliesDcaDefaultsUnderTheComputedRow(): void
    {
        $GLOBALS['TL_DCA']['tl_page']['fields'] = [
            'enableCanonical' => ['default' => true,
                'sql' => ['type' => 'boolean']],
            'robots' => ['default' => 'index,follow',
                'sql' => "varchar(32) NOT NULL default ''"],
            'sitemap' => ['default' => ['map_default'],
                'sql' => 'blob NULL'],
            'published' => ['default' => '1',
                'sql' => ['type' => 'boolean']],
            'type' => ['default' => 'root',
                'sql' => 'varchar(64)'],
            'pageTitle' => ['default' => 'Default title',
                'sql' => 'varchar(255)'],
            'cuser' => ['default' => static fn (): int => 3,
                'sql' => 'int(10)'],
            'virtual' => ['default' => 'x'],
        ];

        $this->target('page')->insert(1, null, ['title' => 'Coffrage',
            'pageTitle' => 'Mine'], 7);

        $row = $this->inserted('tl_page');
        $this->assertSame(1, $row['enableCanonical']);
        $this->assertSame('index,follow', $row['robots']);
        $this->assertSame(serialize(['map_default']), $row['sitemap']);
        $this->assertSame(0, $row['published']);
        $this->assertSame('regular', $row['type']);
        $this->assertSame('Mine', $row['pageTitle']);
        $this->assertSame(1, $row['pid']);
        $this->assertArrayNotHasKey('cuser', $row);
        $this->assertArrayNotHasKey('virtual', $row);
    }

    public function testInsertRenumbersSiblingsWithoutGap(): void
    {
        $this->rows['tl_page'][11]['sorting'] = 129;

        $this->target('page')->insert(1, 10, ['title' => 'Coffrage'], 7);

        $this->assertContains(['update', 'tl_page', ['sorting' => 256], ['id' => 11]], $this->calls);
        $this->assertSame(192, $this->inserted('tl_page')['sorting']);
    }

    public function testInsertAppendsLastWhenAfterIsGone(): void
    {
        $this->target('page')->insert(1, 999, ['title' => 'Coffrage'], 7);
        $this->assertSame(384, $this->inserted('tl_page')['sorting']);

        $this->calls = [];
        $this->target('page')->insert(11, null, ['title' => 'Coffrage'], 7);
        $this->assertSame(128, $this->inserted('tl_page')['sorting']);
    }

    public function testPageAliasRunsSaveCallbacksAfterInsert(): void
    {
        $seen = [];
        $GLOBALS['TL_DCA']['tl_page']['fields']['alias']['save_callback'] = [
            function (string $value, $dc) use (&$seen): string {
                $seen = [$value, $dc->id, $dc->field, $this->inserted('tl_page')['title']];

                return 'coffrage';
            },
        ];

        $this->target('page')->insert(1, null, ['title' => 'Coffrage'], 7);

        $this->assertSame(['', self::NEW_ID, 'alias', 'Coffrage'], $seen);
        $this->assertContains(['update', 'tl_page', ['alias' => 'coffrage'], ['id' => self::NEW_ID]], $this->calls);
    }

    public function testPageInsertRollsBackWhenAliasCallbackThrows(): void
    {
        $GLOBALS['TL_DCA']['tl_page']['fields']['alias']['save_callback'] = [
            static fn (): string => throw new \RuntimeException('alias exists'),
        ];

        try {
            $this->target('page')->insert(1, null, ['title' => 'Coffrage',
                'alias' => 'contact'], 7);
            $this->fail('No exception');
        } catch (\RuntimeException $exception) {
            $this->assertSame('alias exists', $exception->getMessage());
        }

        $this->assertContains(['beginTransaction'], $this->calls);
        $this->assertContains(['rollBack'], $this->calls);
        $this->assertNotContains(['commit'], $this->calls);
    }

    public function testInsertArticleAndText(): void
    {
        $this->target('article')->insert(10, null, ['title' => 'Nouveau'], 7);

        $article = $this->inserted('tl_article');
        $this->assertSame(10, $article['pid']);
        $this->assertSame(1, $article['published']);
        $this->assertSame(7, $article['author']);
        $this->assertSame('main', $article['inColumn']);
        $this->assertSame(256, $article['sorting']);

        $this->calls = [];
        $this->target('content')->insert(100, 1000, ['text' => '<p>A</p>',
            'headline' => 'Hi'], 7);

        $content = $this->inserted('tl_content');
        $this->assertSame(100, $content['pid']);
        $this->assertSame('tl_article', $content['ptable']);
        $this->assertSame('text', $content['type']);
        $this->assertSame(0, $content['invisible']);
        $this->assertSame('<p>A</p>', $content['text']);
        $this->assertSame(serialize(['unit' => 'h2',
            'value' => 'Hi']), $content['headline']);
        $this->assertArrayNotHasKey('headlineUnit', $content);
        $this->assertSame(256, $content['sorting']);

        $this->calls = [];
        $this->target('content')->insert(100, null, ['text' => '<p>A</p>',
            'headline' => 'Hi',
            'headlineUnit' => 'h4'], 7);
        $this->assertSame(serialize(['unit' => 'h4',
            'value' => 'Hi']), $this->inserted('tl_content')['headline']);
    }

    /**
     * Decided once the page exists (Contao's page voter needs its ID), in the alias
     * update of the same transaction.
     */
    public function testPublishInsertsThePagePublished(): void
    {
        $this->target('page')->insert(1, 10, ['title' => 'Coffrage'], 7, true);

        $this->assertSame(0, $this->inserted('tl_page')['published']);
        $this->assertSame([['tl_page', ['alias' => '',
            'published' => 1], ['id' => self::NEW_ID]]], $this->pageUpdates());
        $this->assertContains(['commit'], $this->calls);

        $this->assertCount(1, $this->editChecks);
        [$table, $row, $field, $newValue] = $this->editChecks[0];
        $this->assertSame(['tl_page', self::NEW_ID, 1, 'regular', 'Coffrage', 'published', 1], [$table, $row['id'], $row['pid'], $row['type'], $row['title'], $field, $newValue]);
    }

    public function testPublishNeedsThePublishRight(): void
    {
        $this->readOnly[] = 'edit::tl_page::published';

        $this->target('page')->insert(1, 10, ['title' => 'Coffrage'], 7, true);

        $this->assertSame(0, $this->inserted('tl_page')['published']);
        $this->assertSame([['tl_page', ['alias' => ''], ['id' => self::NEW_ID]]], $this->pageUpdates());
    }

    public function testWithoutPublishThePageStaysUnpublished(): void
    {
        $this->target('page')->insert(1, 10, ['title' => 'Coffrage'], 7);

        $this->assertSame(0, $this->inserted('tl_page')['published']);
        $this->assertSame([['tl_page', ['alias' => ''], ['id' => self::NEW_ID]]], $this->pageUpdates());
        $this->assertSame([], $this->editChecks);
    }

    public function testArticlesAndTextsIgnorePublish(): void
    {
        $this->readOnly[] = 'edit::tl_article::published';
        $this->readOnly[] = 'edit::tl_content::invisible';

        $this->target('article')->insert(10, null, ['title' => 'Nouveau'], 7, true);
        $this->assertSame(1, $this->inserted('tl_article')['published']);

        $this->calls = [];
        $this->target('content')->insert(100, null, ['text' => '<p>A</p>'], 7, true);
        $this->assertSame(0, $this->inserted('tl_content')['invisible']);
        $this->assertSame([], $this->editChecks);
    }

    /**
     * Updates of tl_page rows other than the siblings' sorting.
     *
     * @return list<array<int, mixed>>
     */
    private function pageUpdates(): array
    {
        return array_values(array_map(
            static fn (array $call): array => \array_slice($call, 1),
            array_filter($this->calls, static fn (array $call): bool => $call[0] === 'update' && $call[1] === 'tl_page' && ! isset($call[2]['sorting'])),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function inserted(string $table): array
    {
        foreach ($this->calls as $call) {
            if ($call[0] === 'insert' && $call[1] === $table) {
                return $call[2];
            }
        }

        $this->fail('Nothing inserted in ' . $table);
    }

    private function target(string $type): CreationTargetInterface
    {
        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('page')
            ->willReturnCallback(fn (int $id): array|null => $this->rows['tl_page'][$id] ?? null)
        ;

        $reader
            ->method('article')
            ->willReturnCallback(fn (int $id): array|null => $this->rows['tl_article'][$id] ?? null)
        ;

        $permissions = $this->createStub(Permissions::class);
        $permissions
            ->method('canRead')
            ->willReturnCallback(fn (string $table, array $row): bool => ! \in_array('read::' . $table . '::' . $row['id'], $this->readOnly, true))
        ;

        $permissions
            ->method('canCreate')
            ->willReturnCallback(fn (string $table, array $row): bool => isset($row['pid']) && ! \in_array('create::' . $table, $this->readOnly, true))
        ;

        $permissions
            ->method('canEdit')
            ->willReturnCallback(
                function (string $table, array $row, string $field, mixed ...$newValue): bool {
                    $this->editChecks[] = [$table, $row, $field, ...$newValue];

                    return ! \in_array('edit::' . $table . '::' . $field, $this->readOnly, true);
                }
            )
        ;

        $page = $this->createClassWithPropertiesStub(PageModel::class, ['rootId' => 1]);

        $pageAdapter = $this->createAdapterStub(['findWithDetails']);
        $pageAdapter
            ->method('findWithDetails')
            ->willReturnCallback(fn (int $id): PageModel|null => isset($this->rows['tl_page'][$id]) ? $page : null)
        ;

        $framework = $this->createContaoFrameworkStub(
            [Input::class => new Adapter(Input::class),
                Config::class => new Adapter(Config::class),
                System::class => new Adapter(System::class),
                PageModel::class => $pageAdapter],
            [DcaLoader::class => $this->createStub(DcaLoader::class),
                Versions::class => $this->versions],
        );

        $connection = $this->createStub(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(
                function (string $sql, array $params): array {
                    preg_match('/FROM (\w+)/', $sql, $match);
                    $rows = array_filter(
                        $this->rows[$match[1]] ?? [],
                        static fn (array $row): bool => $row['pid'] === $params[0] && (! isset($params[1]) || $row['ptable'] === $params[1]),
                    );
                    usort($rows, static fn (array $a, array $b): int => $a['sorting'] <=> $b['sorting']);

                    return array_map(static fn (array $row): array => ['id' => $row['id'],
                        'sorting' => $row['sorting']], $rows);
                }
            )
        ;

        foreach (['insert', 'update', 'beginTransaction', 'commit', 'rollBack'] as $method) {
            $connection
                ->method($method)
                ->willReturnCallback(
                    function (mixed ...$arguments) use ($method): int|null {
                        // Without the optional parameters PHPUnit fills in (column types)
                        $this->calls[] = [$method, ...\array_slice($arguments, 0, $method === 'update' ? 3 : 2)];

                        // insert() and update() return the affected rows, the others nothing
                        return \in_array($method, ['insert', 'update'], true) ? 1 : null;
                    }
                )
            ;
        }

        $connection
            ->method('lastInsertId')
            ->willReturn((string) self::NEW_ID)
        ;

        $class = ['page' => PageCreation::class,
            'article' => ArticleCreation::class,
            'content' => ContentCreation::class][$type];

        return new $class($reader, $permissions, $framework, $connection, $this->tags, self::CREATE_FIELDS);
    }
}
