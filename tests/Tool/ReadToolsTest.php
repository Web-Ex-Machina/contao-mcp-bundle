<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Tool;

use PHPUnit\Framework\TestCase;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Security\Permissions;
use WebExMachina\McpBundle\Tool\GetArticleTool;
use WebExMachina\McpBundle\Tool\GetPageTool;
use WebExMachina\McpBundle\Tool\GetPageTreeTool;
use WebExMachina\McpBundle\Tool\ListFilesTool;
use WebExMachina\McpBundle\Tool\ListSitesTool;
use WebExMachina\McpBundle\Tool\ToolException;

final class ReadToolsTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $pages = [];

    /**
     * @var list<int>
     */
    private array $denied = [];

    protected function setUp(): void
    {
        $this->pages = [
            1 => $this->page(1, 0, 'root', 'Site FR', ['dns' => 'www.example.fr',
                'language' => 'fr',
                'fallback' => true]),
            2 => $this->page(2, 0, 'root', 'Site EN', ['dns' => 'www.example.com',
                'language' => 'en',
                'fallback' => false]),
            10 => $this->page(10, 1, 'regular', 'Accueil', ['pageTitle' => 'Bienvenue | Exemple']),
            11 => $this->page(11, 10, 'regular', 'Équipe'),
            12 => $this->page(12, 11, 'regular', 'Jane'),
            13 => $this->page(13, 1, 'regular', 'Privé'),
            14 => $this->page(14, 13, 'regular', 'Secret'),
        ];
        $this->denied = [];
    }

    public function testListsAllRoots(): void
    {
        $result = (new ListSitesTool($this->reader(), $this->permissions()))->execute([]);

        $this->assertSame([1, 2], array_column($result['sites'], 'id'));
        $this->assertSame(['id' => 2,
            'title' => 'Site EN',
            'dns' => 'www.example.com',
            'language' => 'en',
            'fallback' => false,
            'published' => true], $result['sites'][1]);
    }

    public function testListSitesSkipsDeniedRoots(): void
    {
        $this->denied = [2];

        $this->assertSame([1], array_column((new ListSitesTool($this->reader(), $this->permissions()))->execute([])['sites'], 'id'));
    }

    public function testTreeReturnsAllDepths(): void
    {
        $result = (new GetPageTreeTool($this->reader(), $this->permissions()))->execute(['id' => 1]);

        $this->assertSame([10, 13], array_column($result['pages'], 'id'));
        $this->assertSame(11, $result['pages'][0]['children'][0]['id']);
        $this->assertSame(12, $result['pages'][0]['children'][0]['children'][0]['id']);
        $this->assertSame('Bienvenue | Exemple', $result['pages'][0]['pageTitle']);
    }

    public function testTreeHonoursDepth(): void
    {
        $result = (new GetPageTreeTool($this->reader(), $this->permissions()))->execute(['id' => 1,
            'depth' => 1]);

        $this->assertSame([], $result['pages'][0]['children']);
    }

    public function testTreeSkipsInaccessibleSubtree(): void
    {
        $this->denied = [13];

        $result = (new GetPageTreeTool($this->reader(), $this->permissions()))->execute(['id' => 1]);

        $this->assertSame([10], array_column($result['pages'], 'id'));
    }

    public function testGetPageReturnsPageTitleNotTitle(): void
    {
        $result = (new GetPageTool($this->reader(), $this->permissions()))->execute(['id' => 10]);

        $this->assertSame('Accueil', $result['title']);
        $this->assertSame('Bienvenue | Exemple', $result['pageTitle']);
        $this->assertSame('https://www.example.fr/accueil', $result['url']);
    }

    public function testEmptyPageReturnsEmptyArticles(): void
    {
        $this->assertSame([], (new GetPageTool($this->reader(), $this->permissions()))->execute(['id' => 12])['articles']);
    }

    public function testUnknownIdThrowsToolException(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Page 999 not found or not accessible.');

        (new GetPageTool($this->reader(), $this->permissions()))->execute(['id' => 999]);
    }

    public function testDeniedIdThrowsSameMessage(): void
    {
        $this->denied = [13];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Page 13 not found or not accessible.');

        (new GetPageTool($this->reader(), $this->permissions()))->execute(['id' => 13]);
    }

    public function testGetArticleReturnsContents(): void
    {
        $result = (new GetArticleTool($this->reader(), $this->permissions()))->execute(['id' => 100]);

        $this->assertSame('Intro', $result['title']);
        $this->assertSame(['unit' => 'h2',
            'value' => 'Bonjour'], $result['contents'][0]['headline']);
        $this->assertSame('<p>Salut &amp; bienvenue</p>', $result['contents'][0]['html']);
        $this->assertSame('Salut & bienvenue', $result['contents'][0]['plain']);
    }

    public function testEmptyArticleReturnsEmptyContents(): void
    {
        $this->assertSame([], (new GetArticleTool($this->reader(), $this->permissions()))->execute(['id' => 101])['contents']);
    }

    public function testListFilesMissingAlt(): void
    {
        $result = (new ListFilesTool($this->reader(), $this->permissions()))->execute(['missingAlt' => 'en']);

        $this->assertSame(['files/b.jpg'], array_column($result['files'], 'path'));
        $this->assertSame(['title' => '',
            'alt' => '',
            'caption' => ''], $result['files'][0]['meta']['en']);
    }

    public function testListFilesDeniedPath(): void
    {
        $this->expectException(ToolException::class);

        (new ListFilesTool($this->reader(), $this->permissions(deniedPaths: ['files/private'])))->execute(['path' => 'files/private']);
    }

    private function reader(): ContentReader
    {
        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('rootPages')
            ->willReturnCallback(fn (): array => array_values(array_filter($this->pages, static fn (array $p): bool => $p['type'] === 'root')))
        ;

        $reader
            ->method('childPages')
            ->willReturnCallback(fn (int $pid): array => array_values(array_filter($this->pages, static fn (array $p): bool => $p['pid'] === $pid)))
        ;

        $reader
            ->method('page')
            ->willReturnCallback(fn (int $id): array|null => $this->pages[$id] ?? null)
        ;

        $reader
            ->method('pageUrl')
            ->willReturnCallback(static fn (int $id): string|null => $id === 10 ? 'https://www.example.fr/accueil' : null)
        ;

        $reader
            ->method('articlesOfPage')
            ->willReturnCallback(static fn (int $pid): array => $pid === 10 ? [['id' => 100,
                'pid' => 10,
                'title' => 'Intro',
                'inColumn' => 'main',
                'published' => true,
                'teaser' => '']] : [])
        ;

        $reader
            ->method('article')
            ->willReturnCallback(static fn (int $id): array|null => match ($id) {
                100 => ['id' => 100,
                    'pid' => 10,
                    'title' => 'Intro',
                    'teaser' => '',
                    'published' => true,
                    'inColumn' => 'main'],
                101 => ['id' => 101,
                    'pid' => 10,
                    'title' => 'Vide',
                    'teaser' => '',
                    'published' => true,
                    'inColumn' => 'main'],
                default => null,
            })
        ;
        $reader
            ->method('contentsOfArticle')
            ->willReturnCallback(static fn (int $pid): array => $pid === 100 ? [[
                'id' => 1000,
                'pid' => 100,
                'ptable' => 'tl_article',
                'type' => 'text',
                'headline' => serialize(['unit' => 'h2',
                    'value' => 'Bonjour']),
                'text' => '<p>Salut &amp; bienvenue</p>',
                'singleSRC' => null,
                'overwriteMeta' => false,
                'alt' => '',
                'imageTitle' => '',
                'caption' => '',
                'invisible' => false,
            ]] : [])
        ;

        $reader
            ->method('files')
            ->willReturn([
                ['uuid' => 'a-uuid',
                    'path' => 'files/a.jpg',
                    'extension' => 'jpg',
                    'size' => 10,
                    'meta' => serialize(['en' => ['title' => 'A',
                        'alt' => 'An A',
                        'caption' => '']])],
                ['uuid' => 'b-uuid',
                    'path' => 'files/b.jpg',
                    'extension' => 'jpg',
                    'size' => 20,
                    'meta' => null],
            ])
        ;

        return $reader;
    }

    /**
     * @param list<string> $deniedPaths
     */
    private function permissions(array $deniedPaths = []): Permissions
    {
        $permissions = $this->createStub(Permissions::class);
        $permissions
            ->method('canRead')
            ->willReturnCallback(fn (string $table, array $row): bool => $table !== 'tl_page' || ! \in_array($row['id'], $this->denied, true))
        ;

        $permissions
            ->method('canAccessPath')
            ->willReturnCallback(static fn (string $path): bool => ! \in_array($path, $deniedPaths, true))
        ;

        return $permissions;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function page(int $id, int $pid, string $type, string $title, array $extra = []): array
    {
        return ['id' => $id,
            'pid' => $pid,
            'type' => $type,
            'title' => $title,
            'pageTitle' => '',
            'description' => '',
            'alias' => '',
            'language' => '',
            'robots' => '',
            'dns' => '',
            'fallback' => false,
            'published' => true,
            'hide' => false,
            ...$extra];
    }
}
