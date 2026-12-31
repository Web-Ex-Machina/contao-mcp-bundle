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

use Contao\BackendUser;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\TestCase\ContaoTestCase;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\UserContext;
use WebExMachina\McpBundle\Tool\ApproveProposalsTool;
use WebExMachina\McpBundle\Tool\McpToolInterface;
use WebExMachina\McpBundle\Tool\ToolException;

final class ApproveProposalsToolTest extends ContaoTestCase
{
    /**
     * @var array<int, McpProposalModel&Stub>
     */
    private array $proposals = [];

    /**
     * @var list<string>
     */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->proposals = [];
        $this->logged = [];
    }

    public function testApprovesOwnProposalsAndReturnsUrls(): void
    {
        $this->add(5, ['target_type' => 'page',
            'target_id' => '10']);
        $this->add(6, ['action' => 'create',
            'target_type' => 'page',
            'target_id' => '10']);
        $this->add(7, ['target_type' => 'content',
            'target_id' => '1000']);
        $this->add(8, ['target_type' => 'file',
            'target_id' => '6e1c0d7a-0000-11ef-8000-000000000001']);

        $user = $this->user();
        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->exactly(4))
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $proposal, BackendUser $reviewer, mixed $edited, bool $force, bool $withChildren, array $descendantFields, bool $publish) use ($user): ProposalStatus {
                    $this->assertSame($user, $reviewer);
                    $this->assertNull($edited);
                    $this->assertFalse($force);
                    // Ignored for field proposals
                    $this->assertSame($proposal->action === 'create', $withChildren);
                    $this->assertSame([], $descendantFields);
                    $this->assertTrue($publish);

                    return $this->approved($proposal, (int) $proposal->id === 6 ? 20 : 0);
                }
            )
        ;

        $tool = $this->tool($service, $this->creations(), $user);

        $this->assertSame(McpToolInterface::SCOPE_APPROVE, $tool->getScope());
        $this->assertSame(['proposals'], $tool->getInputSchema()['required']);
        $this->assertStringContainsString('explicit yes', $tool->getDescription());

        $this->assertSame(['results' => [
            ['id' => 5,
                'status' => 'approved',
                'url' => 'https://example.com/accueil.html'],
            ['id' => 6,
                'status' => 'approved',
                'createdId' => 20,
                'published' => true,
                'url' => 'https://example.com/new.html'],
            ['id' => 7,
                'status' => 'approved',
                'url' => 'https://example.com/accueil.html'],
            ['id' => 8,
                'status' => 'approved'],
        ]], $tool->execute(['proposals' => ['5', 6, 7, 8]]));
    }

    public function testRefusedWithoutReviewRight(): void
    {
        $this->add(5);

        $user = $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
            'username' => 'jane',
            'admin' => false]);

        $user
            ->method('hasAccess')
            ->willReturnCallback(static fn (string $right, string $field): bool => $right === 'use')
        ;

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->never())
            ->method('approve')
        ;

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Your user may not review proposals.');

        $this->tool($service, $this->creations(), $user)->execute(['proposals' => [5]]);
    }

    public function testForeignAndReviewedIdsFailAlone(): void
    {
        $this->add(5);
        $this->add(7, ['user' => 4]);
        $this->add(8, ['status' => 'approved']);
        $this->add(9, ['status' => 'withdrawn']);
        $this->add(10, ['status' => 'conflict']);

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->exactly(2))
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $proposal): ProposalStatus {
                    if ((int) $proposal->id === 10) {
                        // Still in conflict: no force from the chat
                        return ProposalStatus::Conflict;
                    }

                    return $this->approved($proposal);
                }
            )
        ;

        $result = $this->tool($service, $this->creations())->execute(['proposals' => [5, 7, 8, 'x', 99, 9, 5, 10]]);

        // Entries that are not IDs first, then the IDs as checked, then as processed
        $this->assertSame(['results' => [
            ['id' => 'x',
                'status' => 'failed',
                'message' => 'Proposal IDs must be integers.'],
            ['id' => 7,
                'status' => 'failed',
                'message' => 'Proposal 7 not found.'],
            ['id' => 8,
                'status' => 'failed',
                'message' => 'Proposal 8 was already reviewed.'],
            ['id' => 99,
                'status' => 'failed',
                'message' => 'Proposal 99 not found.'],
            ['id' => 9,
                'status' => 'failed',
                'message' => 'Proposal 9 was withdrawn.'],
            ['id' => 5,
                'status' => 'approved',
                'url' => 'https://example.com/accueil.html'],
            ['id' => 10,
                'status' => 'conflict',
                'message' => 'The current value changed since the proposal: see the back office.'],
        ]], $result);
        $this->assertCount(1, $this->logged);
    }

    public function testProposalsMustBeAList(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Argument "proposals" must be a list of proposal IDs.');

        $this->tool($this->createStub(ProposalService::class), $this->creations())->execute(['proposals' => '5']);
    }

    public function testParentsFirstAndOrphans(): void
    {
        // The child is listed before its parent; 12 waits for 13, which is not listed
        $this->add(11, ['action' => 'create',
            'target_type' => 'article',
            'target_id' => '',
            'parent_proposal' => 10]);
        $this->add(10, ['action' => 'create',
            'target_type' => 'page',
            'target_id' => '1']);
        $this->add(12, ['action' => 'create',
            'target_type' => 'article',
            'target_id' => '',
            'parent_proposal' => 13]);

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->exactly(3))
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $proposal, BackendUser $reviewer, mixed $edited, bool $force, bool $withChildren): ProposalStatus {
                    $this->assertFalse($withChildren);

                    if ((string) $proposal->target_id === '') {
                        throw new \LogicException('Approve the parent first.');
                    }

                    if ((int) $proposal->id === 10) {
                        // CreationService hands the new page to the waiting child
                        $this->proposals[11]->target_id = '20';

                        return $this->approved($proposal, 20);
                    }

                    return $this->approved($proposal, 30);
                }
            )
        ;

        $result = $this->tool($service, $this->creations())->execute(['proposals' => [11, 10, 12],
            'withChildren' => false]);

        $this->assertSame(['results' => [
            ['id' => 10,
                'status' => 'approved',
                'createdId' => 20,
                'published' => true,
                'url' => 'https://example.com/new.html'],
            ['id' => 12,
                'status' => 'failed',
                'message' => 'Approve the parent first.'],
            ['id' => 11,
                'status' => 'approved',
                'createdId' => 30,
                'url' => 'https://example.com/new.html'],
        ]], $result);
    }

    public function testWithChildrenReportsDescendants(): void
    {
        $this->add(10, ['action' => 'create',
            'target_type' => 'page',
            'target_id' => '1']);
        $this->add(11, ['action' => 'create',
            'target_type' => 'article',
            'target_id' => '',
            'parent_proposal' => 10]);
        $this->add(12, ['action' => 'create',
            'target_type' => 'content',
            'target_id' => '',
            'parent_proposal' => 11]);

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->once())
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $proposal, BackendUser $reviewer, mixed $edited, bool $force, bool $withChildren): ProposalStatus {
                    $this->assertSame(10, (int) $proposal->id);
                    $this->assertTrue($withChildren);

                    // The article goes in, the text fails and stays pending
                    $this->approved($this->proposals[11], 30);
                    $this->proposals[11]->target_id = '20';
                    $this->proposals[12]->target_id = '30';

                    return $this->approved($proposal, 20);
                }
            )
        ;

        // 11 is listed too: reported once
        $result = $this->tool($service, $this->creations([10 => [11, 12]]))->execute(['proposals' => [10, 11]]);

        $this->assertSame(['results' => [
            ['id' => 10,
                'status' => 'approved',
                'createdId' => 20,
                'published' => true,
                'url' => 'https://example.com/new.html'],
            ['id' => 11,
                'status' => 'approved',
                'createdId' => 30,
                'url' => 'https://example.com/new.html'],
            ['id' => 12,
                'status' => 'pending',
                'message' => 'Not approved: see the back office.'],
        ]], $result);
        $this->assertCount(2, $this->logged);
    }

    public function testPublishFalseKeepsPagesUnpublished(): void
    {
        $this->add(10, ['action' => 'create',
            'target_type' => 'page',
            'target_id' => '1']);

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->once())
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $proposal, BackendUser $reviewer, mixed $edited, bool $force, bool $withChildren, array $descendantFields, bool $publish): ProposalStatus {
                    $this->assertFalse($publish);

                    return $this->approved($proposal, 20);
                }
            )
        ;

        $result = $this->tool($service, $this->creations([], false))->execute(['proposals' => [10],
            'publish' => false]);

        $this->assertSame(['results' => [
            ['id' => 10,
                'status' => 'approved',
                'createdId' => 20,
                'published' => false,
                'url' => 'https://example.com/new.html'],
        ]], $result);
    }

    public function testPublishRequestedButInsertedUnpublishedSaysWhy(): void
    {
        $this->add(10, ['action' => 'create',
            'target_type' => 'page',
            'target_id' => '1']);

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('approve')
            ->willReturnCallback(fn (McpProposalModel $proposal): ProposalStatus => $this->approved($proposal, 20))
        ;

        $result = $this->tool($service, $this->creations([], false))->execute(['proposals' => [10]]);

        $this->assertFalse($result['results'][0]['published']);
        $this->assertSame('Inserted unpublished: you may not publish this page.', $result['results'][0]['message']);
    }

    public function testPlainExceptionFailsOnlyItsId(): void
    {
        $this->add(5);
        $this->add(6);

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $proposal): ProposalStatus {
                    if ((int) $proposal->id === 5) {
                        throw new \Exception('Callback broke.');
                    }

                    return $this->approved($proposal);
                }
            )
        ;

        $results = $this->tool($service, $this->creations())->execute(['proposals' => [5, 6]])['results'];

        $this->assertSame(['id' => 5,
            'status' => 'failed',
            'message' => 'Callback broke.'], $results[0]);
        $this->assertSame(6, $results[1]['id']);
        $this->assertSame('approved', $results[1]['status']);
    }

    public function testEachApprovalIsLogged(): void
    {
        $this->add(5);
        $this->add(6, ['action' => 'create',
            'target_type' => 'page',
            'target_id' => '10']);
        $this->add(7);
        $this->add(8);

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('approve')
            ->willReturnCallback(fn (McpProposalModel $proposal): ProposalStatus => match ((int) $proposal->id) {
                5 => $this->approved($proposal),
                6 => $this->approved($proposal, 20),
                7 => ProposalStatus::Conflict,
                default => throw new \RuntimeException('Database down'),
            })
        ;

        $result = $this->tool($service, $this->creations())->execute(['proposals' => [5, 6, 7, 8]]);

        $this->assertSame(['id' => 8,
            'status' => 'failed',
            'message' => 'Database down'], $result['results'][3]);
        $this->assertSame(
            [
                'MCP proposal 5 approved by user jane with token cmcp_abcd…',
                'MCP proposal 6 approved by user jane with token cmcp_abcd… (new page 20)',
            ],
            $this->logged,
        );
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function add(int $id, array $properties = []): void
    {
        $this->proposals[$id] = $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => $id,
            'user' => 3,
            'action' => 'update',
            'target_type' => 'page',
            'target_id' => '10',
            'parent_proposal' => 0,
            'created_id' => 0,
            'status' => 'pending',
            ...$properties,
        ]);
    }

    private function approved(McpProposalModel $proposal, int $createdId = 0): ProposalStatus
    {
        $proposal->status = ProposalStatus::Approved->value;
        $proposal->created_id = $createdId;

        return ProposalStatus::Approved;
    }

    private function user(): BackendUser&Stub
    {
        return $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
            'username' => 'jane',
            'admin' => true]);
    }

    /**
     * @param array<int, list<int>> $descendants
     */
    private function creations(array $descendants = [], bool $published = true): CreationService&Stub
    {
        $creations = $this->createStub(CreationService::class);
        $creations
            ->method('descendants')
            ->willReturnCallback(fn (int $id): array => array_map(fn (int $child): McpProposalModel => $this->proposals[$child], $descendants[$id] ?? []))
        ;

        $creations
            ->method('isPublished')
            ->willReturnCallback(static fn (McpProposalModel $proposal): bool|null => $proposal->action === 'create' && $proposal->target_type === 'page' && (int) $proposal->created_id > 0 ? $published : null)
        ;

        return $creations;
    }

    private function tool(ProposalService $service, CreationService $creations, BackendUser|null $user = null): ApproveProposalsTool
    {
        $token = $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 9,
            'pid' => 3,
            'token_prefix' => 'cmcp_abcd']);

        $context = $this->createStub(UserContext::class);
        $context
            ->method('current')
            ->willReturn($token)
        ;

        $context
            ->method('user')
            ->willReturn($user ?? $this->user())
        ;

        $adapter = $this->createAdapterStub(['findById']);
        $adapter
            ->method('findById')
            ->willReturnCallback(fn (int $id): McpProposalModel|null => $this->proposals[$id] ?? null)
        ;

        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('pageUrl')
            ->willReturnCallback(static fn (int $id): string|null => [10 => 'https://example.com/accueil.html',
                20 => 'https://example.com/new.html'][$id] ?? null)
        ;

        $reader
            ->method('article')
            ->willReturnCallback(static fn (int $id): array|null => [100 => ['id' => 100,
                'pid' => 10],
                30 => ['id' => 30,
                    'pid' => 20]][$id] ?? null)
        ;

        $reader
            ->method('content')
            ->willReturnCallback(static fn (int $id): array|null => [1000 => ['id' => 1000,
                'pid' => 100,
                'ptable' => 'tl_article']][$id] ?? null)
        ;

        $logger = $this->createStub(LoggerInterface::class);
        $logger
            ->method('info')
            ->willReturnCallback(
                function (string $message, array $context): void {
                    $this->assertInstanceOf(ContaoContext::class, $context['contao'] ?? null);
                    $this->assertSame(ContaoContext::GENERAL, $context['contao']->getAction());
                    $this->logged[] = $message;
                }
            )
        ;

        return new ApproveProposalsTool($service, $creations, $reader, $context, $this->createContaoFrameworkStub([McpProposalModel::class => $adapter]), $logger);
    }
}
