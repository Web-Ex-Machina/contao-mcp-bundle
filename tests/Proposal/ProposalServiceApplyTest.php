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

use Contao\BackendUser;
use Contao\CoreBundle\Framework\Adapter;
use Contao\Model\Collection;
use Contao\TestCase\ContaoTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Proposal\ProposalTargetInterface;
use WebExMachina\McpBundle\Tool\ToolException;

final class ProposalServiceApplyTest extends ContaoTestCase
{
    private string $live = 'Old title';

    private bool $canEdit = true;

    /**
     * @var array<int, McpProposalModel>
     */
    private array $byId = [];

    /**
     * @var list<string>
     */
    private array $applied = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->live = 'Old title';
        $this->canEdit = true;
        $this->applied = [];
        $this->byId = [];
    }

    public function testApproveAppliesAndMarksApproved(): void
    {
        $proposal = $this->proposal();

        $this->assertSame(ProposalStatus::Approved, $this->service()->approve($proposal, $this->reviewer()));
        $this->assertSame(['10|pageTitle||New title'], $this->applied);
        $this->assertSame('approved', $proposal->status);
        $this->assertSame(5, $proposal->reviewed_by);
        $this->assertGreaterThan(0, $proposal->reviewed_at);
    }

    public function testConflictWhenLiveValueChanged(): void
    {
        $this->live = 'Edited by a human';
        $proposal = $this->proposal();

        $this->assertSame(ProposalStatus::Conflict, $this->service()->approve($proposal, $this->reviewer()));
        $this->assertSame([], $this->applied);
        $this->assertSame('conflict', $proposal->status);
    }

    public function testForceApproveAfterConflict(): void
    {
        $this->live = 'Edited by a human';
        $proposal = $this->proposal(['status' => 'conflict']);

        $this->assertSame(ProposalStatus::Approved, $this->service()->approve($proposal, $this->reviewer(), null, true));
        $this->assertSame(['10|pageTitle||New title'], $this->applied);
    }

    public function testEditedValueWins(): void
    {
        $proposal = $this->proposal();

        $this->service()->approve($proposal, $this->reviewer(), '  Edited <b>title</b> ');

        $this->assertSame(['10|pageTitle||normalized:  Edited <b>title</b> '], $this->applied);
        $this->assertSame('normalized:  Edited <b>title</b> ', $proposal->new_value);
    }

    public function testReviewerWithoutRightsIsRefused(): void
    {
        $this->canEdit = false;

        $this->expectException(AccessDeniedException::class);

        try {
            $this->service()->approve($this->proposal(), $this->reviewer());
        } finally {
            $this->assertSame([], $this->applied);
        }
    }

    public function testDeletedTargetBecomesConflict(): void
    {
        $this->live = '__deleted__';

        $this->assertSame(ProposalStatus::Conflict, $this->service()->approve($this->proposal(), $this->reviewer(), null, true));
        $this->assertSame([], $this->applied);
    }

    public function testApprovedProposalCannotBeApprovedAgain(): void
    {
        $this->expectException(\LogicException::class);

        $this->service()->approve($this->proposal(['status' => 'approved']), $this->reviewer());
    }

    public function testRejectWritesNothing(): void
    {
        $proposal = $this->proposal();
        $this->service()->reject($proposal, $this->reviewer());

        $this->assertSame([], $this->applied);
        $this->assertSame('rejected', $proposal->status);
        $this->assertSame(5, $proposal->reviewed_by);
    }

    public function testFindReviewableHidesForeignMounts(): void
    {
        $mine = $this->proposal(['id' => 1,
            'target_id' => '10']);
        $foreign = $this->proposal(['id' => 2,
            'target_id' => '20']);

        $service = $this->service(
            new Collection([$mine, $foreign], 'tl_mcp_proposal'),
            static fn (string $id): bool => $id === '10',
        );

        $this->assertSame([$mine], $service->findReviewable(['status' => 'pending']));
    }

    public function testFindReviewableWithoutFiltersUsesFindAll(): void
    {
        $proposal = $this->proposal();

        // Contao's findBy() builds "WHERE ORDER BY" with no columns
        $adapter = $this->createAdapterStub(['findBy', 'findAll']);
        $adapter
            ->method('findBy')
            ->willReturnCallback(static fn (array $columns): never => throw new \RuntimeException('findBy() needs columns'))
        ;

        $adapter
            ->method('findAll')
            ->willReturn(new Collection([$proposal], 'tl_mcp_proposal'))
        ;

        $target = $this->createStub(ProposalTargetInterface::class);
        $target
            ->method('getType')
            ->willReturn('page')
        ;

        $target
            ->method('canEdit')
            ->willReturn(true)
        ;

        $service = $this->build([$target], $adapter);

        $this->assertSame([$proposal], $service->findReviewable());
    }

    public function testFindReviewableByIdsLoadsOnlyThoseAndChecksRights(): void
    {
        $mine = $this->proposal(['id' => 1,
            'target_id' => '10']);
        $foreign = $this->proposal(['id' => 2,
            'target_id' => '20']);

        $adapter = $this->createAdapterMock(['findMultipleByIds']);
        $adapter
            ->expects($this->once())
            ->method('findMultipleByIds')
            ->with([1, 2])
            ->willReturn(new Collection([$mine, $foreign], 'tl_mcp_proposal'))
        ;

        $target = $this->createStub(ProposalTargetInterface::class);
        $target
            ->method('getType')
            ->willReturn('page')
        ;

        $target
            ->method('canEdit')
            ->willReturnCallback(static fn (string $id): bool => $id === '10')
        ;

        $service = $this->build([$target], $adapter);

        $this->assertSame([$mine], $service->findReviewableByIds([1, 2]));
    }

    public function testFindReviewableFiltersBySite(): void
    {
        $inSite = $this->proposal(['id' => 1,
            'target_id' => '10']);
        $otherSite = $this->proposal(['id' => 2,
            'target_id' => '20']);

        $service = $this->service(new Collection([$inSite, $otherSite], 'tl_mcp_proposal'));

        $this->assertSame([$inSite], $service->findReviewable(['root' => 1]));
    }

    public function testWithdrawWorksForFieldProposals(): void
    {
        $this->byId[1] = $this->proposal();
        $this->byId[2] = $this->proposal(['id' => 2,
            'status' => 'conflict']);

        $this->assertSame([1], $this->service()->withdraw($this->token(), 1));
        $this->assertSame([2], $this->service()->withdraw($this->token(), 2));
        $this->assertSame('withdrawn', $this->byId[1]->status);
        $this->assertSame('withdrawn', $this->byId[2]->status);
        $this->assertSame(0, $this->byId[1]->reviewed_by);
        $this->assertSame([], $this->applied);
    }

    public function testWithdrawAppendsReasonToStoredReason(): void
    {
        $this->byId[1] = $this->proposal(['reason' => 'Because']);
        $this->byId[2] = $this->proposal(['id' => 2,
            'reason' => '']);

        $this->service()->withdraw($this->token(), 1, 'Changed my mind');
        $this->service()->withdraw($this->token(), 2, 'Nope');

        $this->assertSame("Because\nWithdrawn: Changed my mind", $this->byId[1]->reason);
        $this->assertSame('Withdrawn: Nope', $this->byId[2]->reason);
    }

    /**
     * Depth within the given set; same depth keeps the given order; a parent not in
     * the set counts as none; a cycle does not loop.
     */
    public function testParentsFirstOrdersByDepth(): void
    {
        $create = ['action' => 'create',
            'target_id' => ''];
        $grandChild = $this->proposal(['id' => 4,
            'parent_proposal' => 3,
            ...$create]);
        $field = $this->proposal(['id' => 9,
            'parent_proposal' => 0]);
        $child = $this->proposal(['id' => 3,
            'parent_proposal' => 2,
            ...$create]);
        $orphan = $this->proposal(['id' => 5,
            'parent_proposal' => 77,
            ...$create]);
        $parent = $this->proposal(['id' => 2,
            'parent_proposal' => 0,
            'action' => 'create']);
        $cycleA = $this->proposal(['id' => 6,
            'parent_proposal' => 7,
            ...$create]);
        $cycleB = $this->proposal(['id' => 7,
            'parent_proposal' => 6,
            ...$create]);

        $sorted = ProposalService::parentsFirst([$grandChild, $field, $child, $orphan, $parent, $cycleA, $cycleB]);

        $this->assertSame([9, 5, 2, 3, 6, 7, 4], array_map(static fn (McpProposalModel $proposal): int => (int) $proposal->id, $sorted));
        $this->assertSame([], ProposalService::parentsFirst([]));
    }

    public function testWithdrawRefusesReviewedOrForeign(): void
    {
        $cases = [
            'Proposal 1 not found.' => ['user' => 4],
            'Proposal 1 was already reviewed.' => ['status' => 'approved'],
            'Proposal 1 was already withdrawn.' => ['status' => 'withdrawn'],
        ];

        foreach ($cases as $message => $properties) {
            $this->byId[1] = $this->proposal($properties);

            try {
                $this->service()->withdraw($this->token(), 1);
                $this->fail('Withdrawn: ' . $message);
            } catch (ToolException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Proposal 9 not found.');

        $this->service()->withdraw($this->token(), 9);
    }

    /**
     * @param list<ProposalTargetInterface> $targets
     * @param Adapter<McpProposalModel>     $adapter
     */
    private function build(array $targets, Adapter $adapter): ProposalService
    {
        $framework = $this->createContaoFrameworkStub([McpProposalModel::class => $adapter]);

        return new ProposalService($targets, $framework, new CreationService([], $framework, $this->createStub(Connection::class)));
    }

    private function token(): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);
    }

    /**
     * @param Collection<McpProposalModel>|null $found
     * @param (\Closure(string): bool)|null     $canEdit
     */
    private function service(Collection|null $found = null, \Closure|null $canEdit = null): ProposalService
    {
        $target = $this->createStub(ProposalTargetInterface::class);
        $target
            ->method('getType')
            ->willReturn('page')
        ;

        $target
            ->method('readValue')
            ->willReturnCallback(fn (): string|null => $this->live === '__deleted__' ? null : $this->live)
        ;

        $target
            ->method('canEdit')
            ->willReturnCallback(fn (string $id): bool => $canEdit instanceof \Closure ? $canEdit($id) : $this->canEdit)
        ;

        $target
            ->method('normalize')
            ->willReturnCallback(static fn (string $id, string $field, string $value): string => 'normalized:' . $value)
        ;

        $target
            ->method('getRootPageId')
            ->willReturnCallback(static fn (string $id): int => $id === '10' ? 1 : 2)
        ;
        $target
            ->method('apply')
            ->willReturnCallback(
                function (string $id, string $field, string $language, string $value): void {
                    $this->applied[] = "{$id}|{$field}|{$language}|{$value}";
                }
            )
        ;

        $adapter = $this->createAdapterStub(['findBy', 'findAll', 'findById']);
        $adapter
            ->method('findBy')
            ->willReturn($found)
        ;

        $adapter
            ->method('findById')
            ->willReturnCallback(fn (int $id): McpProposalModel|null => $this->byId[$id] ?? null)
        ;

        $adapter
            ->method('findAll')
            ->willReturn($found)
        ;

        return $this->build([$target], $adapter);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function proposal(array $properties = []): McpProposalModel
    {
        return $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => 1,
            'user' => 3,
            'action' => 'update',
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '10',
            'field' => 'pageTitle',
            'language' => '',
            'old_value' => 'Old title',
            'new_value' => 'New title',
            'status' => 'pending',
            'reviewed_by' => 0,
            'reviewed_at' => 0,
            ...$properties,
        ]);
    }

    private function reviewer(): BackendUser
    {
        return $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 5]);
    }
}
