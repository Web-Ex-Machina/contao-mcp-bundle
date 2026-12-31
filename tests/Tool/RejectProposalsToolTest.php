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
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\UserContext;
use WebExMachina\McpBundle\Tool\McpToolInterface;
use WebExMachina\McpBundle\Tool\RejectProposalsTool;
use WebExMachina\McpBundle\Tool\ToolException;

final class RejectProposalsToolTest extends ContaoTestCase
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

    public function testRejectsAndAppendsReason(): void
    {
        $this->add(5, ['reason' => 'Shorter']);
        $this->add(6, ['reason' => '',
            'status' => 'conflict']);
        $this->add(7, ['user' => 4]);
        $this->add(8, ['status' => 'rejected']);

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->exactly(2))
            ->method('reject')
            ->willReturnCallback(
                static function (McpProposalModel $proposal): void {
                    $proposal->status = ProposalStatus::Rejected->value;
                }
            )
        ;

        $tool = $this->tool($service);

        $this->assertSame(McpToolInterface::SCOPE_APPROVE, $tool->getScope());
        $this->assertSame(['proposals'], $tool->getInputSchema()['required']);

        $this->assertSame(
            [
                'rejected' => [5, 6],
                'failed' => [
                    ['id' => 7,
                        'message' => 'Proposal 7 not found.'],
                    ['id' => 8,
                        'message' => 'Proposal 8 was already reviewed.'],
                ],
            ],
            $tool->execute(['proposals' => [5, '6', 7, 8, 5],
                'reason' => 'Wrong tone']),
        );

        $this->assertSame("Shorter\nRejected: Wrong tone", $this->proposals[5]->reason);
        $this->assertSame('Rejected: Wrong tone', $this->proposals[6]->reason);
    }

    public function testPlainExceptionFailsOnlyItsId(): void
    {
        $this->add(5);
        $this->add(6);

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('reject')
            ->willReturnCallback(
                static function (McpProposalModel $proposal): void {
                    if ((int) $proposal->id === 5) {
                        throw new \Exception('DB broke.');
                    }

                    $proposal->status = ProposalStatus::Rejected->value;
                }
            )
        ;

        $this->assertSame(['rejected' => [6],
            'failed' => [['id' => 5,
                'message' => 'DB broke.']]], $this->tool($service)->execute(['proposals' => [5, 6]]));
    }

    public function testRejectCascadesAndLogs(): void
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
            ->method('reject')
            ->willReturnCallback(
                function (McpProposalModel $proposal): void {
                    foreach ([10, 11, 12] as $id) {
                        $this->proposals[$id]->status = ProposalStatus::Rejected->value;
                    }
                }
            )
        ;

        // 11 is listed too: rejected along with its parent
        $this->assertSame(['rejected' => [10, 11, 12],
            'failed' => []], $this->tool($service, [10 => [11, 12]])->execute(['proposals' => [10, 11]]));
        $this->assertNull($this->proposals[11]->reason);
        $this->assertSame(
            [
                'MCP proposal 10 rejected by user jane with token cmcp_abcd…',
                'MCP proposal 11 rejected by user jane with token cmcp_abcd…',
                'MCP proposal 12 rejected by user jane with token cmcp_abcd…',
            ],
            $this->logged,
        );
    }

    public function testRefusedWithoutReviewRight(): void
    {
        $this->add(5);

        $user = $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
            'username' => 'jane',
            'admin' => false]);

        $user
            ->method('hasAccess')
            ->willReturn(false)
        ;

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->never())
            ->method('reject')
        ;

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Your user may not review proposals.');

        $this->tool($service, [], $user)->execute(['proposals' => [5]]);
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

    /**
     * @param array<int, list<int>> $descendants
     */
    private function tool(ProposalService $service, array $descendants = [], BackendUser|null $user = null): RejectProposalsTool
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
            ->willReturn($user ?? $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
                'username' => 'jane',
                'admin' => true]))
        ;

        $adapter = $this->createAdapterStub(['findById']);
        $adapter
            ->method('findById')
            ->willReturnCallback(fn (int $id): McpProposalModel|null => $this->proposals[$id] ?? null)
        ;

        $creations = $this->createStub(CreationService::class);
        $creations
            ->method('descendants')
            ->willReturnCallback(fn (int $id): array => array_map(fn (int $child): McpProposalModel => $this->proposals[$child], $descendants[$id] ?? []))
        ;

        $logger = $this->createStub(LoggerInterface::class);
        $logger
            ->method('info')
            ->willReturnCallback(
                function (string $message, array $context): void {
                    $this->assertInstanceOf(ContaoContext::class, $context['contao'] ?? null);
                    $this->logged[] = $message;
                }
            )
        ;

        return new RejectProposalsTool($service, $creations, $context, $this->createContaoFrameworkStub([McpProposalModel::class => $adapter]), $logger);
    }
}
