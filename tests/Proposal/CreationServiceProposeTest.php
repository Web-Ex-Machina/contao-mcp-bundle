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
use Contao\PageModel;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\Stub;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\Creation\ArticleCreation;
use WebExMachina\McpBundle\Proposal\Creation\ContentCreation;
use WebExMachina\McpBundle\Proposal\Creation\PageCreation;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\Permissions;
use WebExMachina\McpBundle\Tool\ToolException;

final class CreationServiceProposeTest extends ContaoTestCase
{
    use ProposalTestTrait;

    public const array CREATE_FIELDS = [
        'page' => ['title', 'alias', 'pageTitle', 'description'],
        'article' => ['title', 'teaser', 'inColumn'],
        'content' => ['headline', 'headlineUnit', 'text'],
    ];

    /**
     * @var array<int, McpProposalModel>
     */
    private array $proposals = [];

    /**
     * @var list<McpProposalModel>
     */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->rows['tl_page'][1] = ['id' => 1,
            'pid' => 0,
            'type' => 'root',
            'sorting' => 128,
            'title' => 'Site'];
        $this->rows['tl_page'][2] = ['id' => 2,
            'pid' => 1,
            'type' => 'regular',
            'sorting' => 64,
            'title' => 'Services'];
        $this->rows['tl_page'][10] += ['type' => 'regular',
            'sorting' => 128];
        $this->rows['tl_page'][11] = ['id' => 11,
            'pid' => 1,
            'type' => 'regular',
            'sorting' => 256,
            'title' => 'Contact'];
        $this->proposals = [];
        $this->saved = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_DCA']);
        parent::tearDown();
    }

    public function testStoresPendingCreationUnderExistingParent(): void
    {
        $proposal = $this->service()->propose($this->token(), 'page', 1, null, null, ['title' => 'Coffrage'], 'Section');

        $this->assertSame('create', $proposal->action);
        $this->assertSame('page', $proposal->target_type);
        $this->assertSame('tl_page', $proposal->target_table);
        $this->assertSame('1', $proposal->target_id);
        $this->assertSame(0, $proposal->parent_proposal);
        $this->assertSame('', $proposal->field);
        $this->assertSame('', $proposal->language);
        $this->assertSame('', $proposal->old_value);
        $this->assertSame('{"fields":{"title":"Coffrage"},"after":null}', $proposal->new_value);
        $this->assertSame('Section', $proposal->reason);
        $this->assertSame(ProposalStatus::Pending->value, $proposal->status);
        $this->assertSame(3, $proposal->user);
        $this->assertSame(7, $proposal->token);
        $this->assertCount(1, $this->saved);
        $this->assertSame(['title' => 'Coffrage'], $this->service()->fields($proposal));
        $this->assertNull($this->service()->after($proposal));
    }

    public function testListsTypes(): void
    {
        $this->assertSame(['page', 'article', 'content'], $this->service()->getTypes());
        $this->assertInstanceOf(ArticleCreation::class, $this->service()->getTarget('article'));
        $this->assertNull($this->service()->getTarget('news'));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Unknown type "news". Use one of: page, article, content.');

        $this->service()->propose($this->token(), 'news', 1, null, null, ['title' => 'A'], null);
    }

    public function testExactlyOneOfParentAndParentProposal(): void
    {
        $this->proposals[24] = $this->proposal(['id' => 24]);

        foreach ([[1, 24], [null, null]] as [$parent, $parentProposal]) {
            try {
                $this->service()->propose($this->token(), 'page', $parent, $parentProposal, null, ['title' => 'A'], null);
                $this->fail('Accepted parent ' . var_export($parent, true) . ' with parentProposal ' . var_export($parentProposal, true));
            } catch (ToolException $exception) {
                $this->assertStringContainsString('parentProposal', $exception->getMessage());
            }
        }

        $this->assertSame([], $this->saved);
    }

    public function testRefusesMissingParentOrWrongKind(): void
    {
        try {
            $this->service()->propose($this->token(), 'page', 999, null, null, ['title' => 'A'], null);
            $this->fail('Missing parent accepted');
        } catch (ToolException $exception) {
            $this->assertSame('Page 999 not found or not accessible.', $exception->getMessage());
        }

        try {
            $this->service()->propose($this->token(), 'content', 999, null, null, ['text' => '<p>A</p>'], null);
            $this->fail('Missing article accepted');
        } catch (ToolException $exception) {
            $this->assertSame('Article 999 not found or not accessible.', $exception->getMessage());
        }

        // An article cannot go directly under a root page
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Page 1 is a root page: an article goes on a regular page.');

        $this->service()->propose($this->token(), 'article', 1, null, null, ['title' => 'A'], null);
    }

    public function testUnreadableRootPageIsNotFound(): void
    {
        $this->readOnly = ['read::tl_page::1'];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Page 1 not found or not accessible.');

        $this->service()->propose($this->token(), 'article', 1, null, null, ['title' => 'A'], null);
    }

    public function testRefusesWithoutCreateRight(): void
    {
        $this->readOnly = ['create::tl_page'];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not create a page under page 1.');

        $this->service()->propose($this->token(), 'page', 1, null, null, ['title' => 'A'], null);
    }

    public function testInvalidFieldsAreRefused(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Field "title" is required.');

        $this->service()->propose($this->token(), 'page', 1, null, null, ['pageTitle' => 'A'], null);
    }

    public function testAfterMustBeSiblingAndNeedsParent(): void
    {
        $proposal = $this->service()->propose($this->token(), 'page', 1, null, 11, ['title' => 'A'], null);
        $this->assertSame('{"fields":{"title":"A"},"after":11}', $proposal->new_value);
        $this->assertSame(11, $this->service()->after($proposal));

        try {
            $this->service()->propose($this->token(), 'page', 2, null, 10, ['title' => 'A'], null);
            $this->fail('Non-sibling accepted');
        } catch (ToolException $exception) {
            $this->assertSame('Page 10 is not directly under page 2.', $exception->getMessage());
        }

        $this->proposals[24] = $this->proposal(['id' => 24]);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('"after"');

        $this->service()->propose($this->token(), 'page', null, 24, 10, ['title' => 'A'], null);
    }

    public function testParentProposalMustBeOwnPendingCreationOfRightKind(): void
    {
        $this->proposals[20] = $this->proposal(['id' => 20,
            'user' => 4]);
        $this->proposals[21] = $this->proposal(['id' => 21,
            'action' => 'update',
            'field' => 'pageTitle']);
        $this->proposals[22] = $this->proposal(['id' => 22,
            'status' => ProposalStatus::Approved->value]);
        $this->proposals[23] = $this->proposal(['id' => 23,
            'target_type' => 'content',
            'target_table' => 'tl_content',
            'target_id' => '100',
            'new_value' => '{"fields":{"text":"<p>A<\/p>"},"after":null}']);
        $this->proposals[24] = $this->proposal(['id' => 24]);

        foreach ([20, 21, 22, 23, 99] as $id) {
            try {
                $this->service()->propose($this->token(), 'article', null, $id, null, ['title' => 'A'], null);
                $this->fail('Parent proposal ' . $id . ' accepted');
            } catch (ToolException $exception) {
                $this->assertStringContainsString('Proposal ' . $id, $exception->getMessage());
            }
        }

        try {
            $this->service()->propose($this->token(), 'content', null, 24, null, ['text' => '<p>A</p>'], null);
            $this->fail('Text under a page proposal accepted');
        } catch (ToolException $exception) {
            $this->assertSame('Proposal 24 creates a page; a content element goes under an article.', $exception->getMessage());
        }

        $proposal = $this->service()->propose($this->token(), 'article', null, 24, null, ['title' => 'A'], null);

        $this->assertSame('article', $proposal->target_type);
        $this->assertSame('tl_article', $proposal->target_table);
        $this->assertSame('', $proposal->target_id);
        $this->assertSame(24, $proposal->parent_proposal);
        $this->assertCount(1, $this->saved);
    }

    public function testChainedParentChecksCreateRightOnAnchor(): void
    {
        $this->proposals[24] = $this->proposal(['id' => 24]);
        $this->proposals[25] = $this->proposal(['id' => 25,
            'target_id' => '',
            'parent_proposal' => 24,
            'new_value' => '{"fields":{"title":"Sub"},"after":null}']);

        $this->assertSame(['type' => 'page',
            'id' => 1], $this->service()->anchor($this->proposals[25]));

        $proposal = $this->service()->propose($this->token(), 'article', null, 25, null, ['title' => 'A'], null);
        $this->assertSame(25, $proposal->parent_proposal);

        $this->readOnly = ['create::tl_page'];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not create a page under page 1.');

        $this->service()->propose($this->token(), 'article', null, 25, null, ['title' => 'A'], null);
    }

    /**
     * Besides the anchor's own check, the chained record's kind is checked: a page
     * against the nearest existing page, an article or a text in a proposed article
     * by the module (and for a text the element) rights.
     */
    public function testChainedProposalChecksItsOwnKind(): void
    {
        $this->proposals[24] = $this->proposal(['id' => 24]);
        $this->proposals[25] = $this->proposal(['id' => 25,
            'target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '2']);

        $cases = [
            'You may not create a page under proposal 24.' => [['create::tl_page::Sub'], 'page', 24, ['title' => 'Sub']],
            'You may not create an article under proposal 24.' => [['module::article'], 'article', 24, ['title' => 'A']],
            'You may not create a content element under proposal 25.' => [['module::article'], 'content', 25, ['text' => '<p>A</p>']],
            ' You may not create a content element under proposal 25.' => [['element::text'], 'content', 25, ['text' => '<p>A</p>']],
        ];

        foreach ($cases as $message => [$denied, $type, $parentProposal, $fields]) {
            $this->readOnly = [];
            $this->assertSame($parentProposal, $this->service()->propose($this->token(), $type, null, $parentProposal, null, $fields, null)->parent_proposal);

            $this->readOnly = $denied;

            try {
                $this->service()->propose($this->token(), $type, null, $parentProposal, null, $fields, null);
                $this->fail('Accepted without ' . implode(', ', $denied));
            } catch (ToolException $exception) {
                $this->assertSame(trim($message), $exception->getMessage());
            }
        }

        // The same checks on edit
        $this->proposals[26] = $this->proposal(['id' => 26,
            'target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 24]);
        $this->readOnly = ['module::article'];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not create an article under proposal 24.');

        $this->service()->edit($this->token(), 26, ['title' => 'B'], null, null);
    }

    public function testAnchorIsNullWhenChainIsBroken(): void
    {
        $orphan = $this->proposal(['id' => 26,
            'target_id' => '',
            'parent_proposal' => 98]);

        $this->assertNull($this->service()->anchor($orphan));

        $this->proposals[27] = $this->proposal(['id' => 27,
            'target_id' => '',
            'parent_proposal' => 28]);
        $this->proposals[28] = $this->proposal(['id' => 28,
            'target_id' => '',
            'parent_proposal' => 27]);

        $this->assertNull($this->service()->anchor($this->proposals[27]));
    }

    public function testEditMergesFieldsAndRemovesEmptyOptional(): void
    {
        $this->proposals[5] = $this->proposal(['id' => 5,
            'new_value' => '{"fields":{"title":"A","pageTitle":"T"},"after":null}']);

        $proposal = $this->service()->edit($this->token(), 5, ['title' => 'B',
            'pageTitle' => ''], null, 'Shorter');

        $this->assertSame($this->proposals[5], $proposal);
        $this->assertSame(5, $proposal->id);
        $this->assertSame('{"fields":{"title":"B"},"after":null}', $proposal->new_value);
        $this->assertSame('Shorter', $proposal->reason);
        $this->assertGreaterThan(1, $proposal->tstamp);
        $this->assertSame(ProposalStatus::Pending->value, $proposal->status);
        $this->assertSame([$proposal], $this->saved);
    }

    public function testEditKeepsOrReplacesAfterAndReason(): void
    {
        $this->proposals[5] = $this->proposal(['id' => 5,
            'new_value' => '{"fields":{"title":"A"},"after":11}']);

        $proposal = $this->service()->edit($this->token(), 5, ['description' => 'D'], null, null);
        $this->assertSame('{"fields":{"title":"A","description":"D"},"after":11}', $proposal->new_value);
        $this->assertSame('Old reason', $proposal->reason);

        $proposal = $this->service()->edit($this->token(), 5, [], 10, null);
        $this->assertSame(10, $this->service()->after($proposal));
    }

    public function testEditRerunsChecks(): void
    {
        $this->proposals[5] = $this->proposal(['id' => 5,
            'target_id' => '2']);

        try {
            $this->service()->edit($this->token(), 5, [], 10, null);
            $this->fail('Non-sibling accepted');
        } catch (ToolException $exception) {
            $this->assertSame('Page 10 is not directly under page 2.', $exception->getMessage());
        }

        $this->readOnly = ['create::tl_page'];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not create a page under page 2.');

        $this->service()->edit($this->token(), 5, ['title' => 'B'], null, null);
    }

    public function testEditRefusesRequiredRemovalForeignOrReviewed(): void
    {
        $this->proposals[5] = $this->proposal(['id' => 5]);

        try {
            $this->service()->edit($this->token(), 5, ['title' => ''], null, null);
            $this->fail('Required field removed');
        } catch (ToolException $exception) {
            $this->assertSame('Field "title" is required.', $exception->getMessage());
        }

        $cases = [
            'Proposal 5 not found.' => ['user' => 4],
            'Proposal 5 was already reviewed.' => ['status' => ProposalStatus::Approved->value],
            'Proposal 5 was withdrawn.' => ['status' => ProposalStatus::Withdrawn->value],
            'Proposal 5 is in conflict and cannot be edited.' => ['status' => ProposalStatus::Conflict->value],
            'Proposal 5 is not a creation.' => ['action' => 'update',
                'field' => 'pageTitle'],
        ];

        foreach ($cases as $message => $properties) {
            $this->proposals[5] = $this->proposal(['id' => 5] + $properties);

            try {
                $this->service()->edit($this->token(), 5, ['title' => 'B'], null, null);
                $this->fail('Edit accepted: ' . $message);
            } catch (ToolException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Proposal 99 not found.');

        $this->service()->edit($this->token(), 99, ['title' => 'B'], null, null);
    }

    /**
     * An own pending page creation under the root page 1, unless overridden.
     *
     * @param array<string, mixed> $properties
     */
    private function proposal(array $properties): McpProposalModel
    {
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, $properties + [
            'tstamp' => 1,
            'token' => 7,
            'user' => 3,
            'action' => 'create',
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '1',
            'parent_proposal' => 0,
            'field' => '',
            'language' => '',
            'old_value' => '',
            'new_value' => '{"fields":{"title":"A"},"after":null}',
            'reason' => 'Old reason',
            'status' => ProposalStatus::Pending->value,
        ]);

        $proposal
            ->method('save')
            ->willReturnCallback(
                function () use ($proposal): Stub {
                    $this->saved[] = $proposal;

                    return $proposal;
                }
            )
        ;

        return $proposal;
    }

    private function service(): CreationService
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
            ->willReturnCallback(fn (string $table, array $row): bool => isset($row['pid'], $row['sorting'])
                && array_intersect(['create::' . $table, 'create::' . $table . '::' . ($row['title'] ?? '')], $this->readOnly) === [])
        ;

        $permissions
            ->method('canAccessModule')
            ->willReturnCallback(fn (string $module): bool => ! \in_array('module::' . $module, $this->readOnly, true))
        ;

        $permissions
            ->method('canAccessElementType')
            ->willReturnCallback(fn (string $type): bool => ! \in_array('element::' . $type, $this->readOnly, true))
        ;

        $page = $this->createClassWithPropertiesStub(PageModel::class, ['rootId' => 1]);

        $pageAdapter = $this->createAdapterStub(['findWithDetails']);
        $pageAdapter
            ->method('findWithDetails')
            ->willReturnCallback(fn (int $id): PageModel|null => isset($this->rows['tl_page'][$id]) ? $page : null)
        ;

        $targetFramework = $this->createContaoFrameworkStub(
            [Input::class => new Adapter(Input::class),
                Config::class => new Adapter(Config::class),
                System::class => new Adapter(System::class),
                PageModel::class => $pageAdapter],
            [DcaLoader::class => $this->createStub(DcaLoader::class)],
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

                    return array_values(array_map(static fn (array $row): array => ['id' => $row['id'],
                        'sorting' => $row['sorting'] ?? 0], $rows));
                }
            )
        ;

        $targets = [];

        foreach ([PageCreation::class, ArticleCreation::class, ContentCreation::class] as $class) {
            $targets[] = new $class($reader, $permissions, $targetFramework, $connection, $this->createStub(CacheTagManager::class), self::CREATE_FIELDS);
        }

        $adapter = $this->createAdapterStub(['findById']);
        $adapter
            ->method('findById')
            ->willReturnCallback(fn (int $id): McpProposalModel|null => $this->proposals[$id] ?? null)
        ;

        $new = $this->createClassWithPropertiesStub(McpProposalModel::class);
        $new
            ->method('save')
            ->willReturnCallback(
                function () use ($new): Stub {
                    $this->saved[] = $new;

                    return $new;
                }
            )
        ;

        $framework = $this->createContaoFrameworkStub([McpProposalModel::class => $adapter], [McpProposalModel::class => $new]);

        return new CreationService($targets, $framework, $connection);
    }

    private function token(): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);
    }
}
