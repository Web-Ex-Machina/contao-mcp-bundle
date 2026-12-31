<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Proposal;

use Contao\Config;
use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Framework\Adapter;
use Contao\DcaLoader;
use Contao\Input;
use Doctrine\DBAL\Connection;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Proposal\ProposalTargetInterface;
use WebExMachina\McpBundle\Proposal\Target\ArticleTarget;
use WebExMachina\McpBundle\Proposal\Target\ContentTarget;
use WebExMachina\McpBundle\Proposal\Target\FileTarget;
use WebExMachina\McpBundle\Proposal\Target\PageTarget;
use WebExMachina\McpBundle\Security\Permissions;

/**
 * In-memory site with real targets on top of stubbed reader and permissions.
 */
trait ProposalTestTrait
{
    public const FIELDS = [
        'page' => ['pageTitle', 'description'],
        'article' => ['title', 'teaser'],
        'content' => ['headline', 'text', 'alt', 'imageTitle', 'caption'],
        'file' => ['title', 'alt', 'caption'],
    ];

    /**
     * @var array<string, array<int|string, array<string, mixed>>>
     */
    private array $rows = [];

    /**
     * @var list<string> "table::id::field" the user may not edit
     */
    private array $readOnly = [];

    private function seed(): void
    {
        // ContaoTestCase::tearDown() unsets TL_CONFIG, so load it again for each test
        include __DIR__ . '/../../vendor/contao/core-bundle/contao/config/default.php';

        $this->rows = [
            'tl_page' => [10 => ['id' => 10,
                'pid' => 1,
                'title' => 'Accueil',
                'pageTitle' => 'Old title',
                'description' => '']],
            'tl_article' => [100 => ['id' => 100,
                'pid' => 10,
                'title' => 'Intro',
                'teaser' => '']],
            'tl_content' => [
                1000 => ['id' => 1000,
                    'pid' => 100,
                    'ptable' => 'tl_article',
                    'headline' => serialize(['unit' => 'h3',
                        'value' => 'Bonjour']),
                    'text' => '<p>Salut</p>',
                    'overwriteMeta' => false,
                    'alt' => '',
                    'imageTitle' => '',
                    'caption' => ''],
            ],
            'tl_files' => ['6e1c0d7a-0000-11ef-8000-000000000001' => ['id' => 5,
                'uuid' => '6e1c0d7a-0000-11ef-8000-000000000001',
                'path' => 'files/a.jpg',
                'meta' => serialize(['fr' => ['title' => 'Titre',
                    'alt' => 'Texte',
                    'caption' => '']])]],
        ];
        $this->readOnly = [];
    }

    /**
     * @return array<string, ProposalTargetInterface>
     */
    private function targets(): array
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

        $reader
            ->method('content')
            ->willReturnCallback(fn (int $id): array|null => $this->rows['tl_content'][$id] ?? null)
        ;

        $reader
            ->method('file')
            ->willReturnCallback(fn (string $uuid): array|null => $this->rows['tl_files'][$uuid] ?? null)
        ;

        $permissions = $this->createStub(Permissions::class);
        $permissions
            ->method('canEdit')
            ->willReturnCallback(fn (string $table, array $row, string $field): bool => ! \in_array($table . '::' . $row['id'] . '::' . $field, $this->readOnly, true))
        ;

        $permissions
            ->method('canEditFile')
            ->willReturnCallback(fn (string $path): bool => ! \in_array('tl_files::' . $path, $this->readOnly, true))
        ;

        $framework = $this->createContaoFrameworkStub(
            [Input::class => new Adapter(Input::class),
                Config::class => new Adapter(Config::class)],
            [DcaLoader::class => $this->createStub(DcaLoader::class)],
        );
        $connection = $this->createStub(Connection::class);

        return [
            'page' => new PageTarget($reader, $permissions, $framework, $connection, $this->createStub(CacheTagManager::class), self::FIELDS),
            'article' => new ArticleTarget($reader, $permissions, $framework, $connection, $this->createStub(CacheTagManager::class), self::FIELDS),
            'content' => new ContentTarget($reader, $permissions, $framework, $connection, $this->createStub(CacheTagManager::class), self::FIELDS),
            'file' => new FileTarget($reader, $permissions, $framework, $connection, $this->createStub(CacheTagManager::class), self::FIELDS),
        ];
    }
}
