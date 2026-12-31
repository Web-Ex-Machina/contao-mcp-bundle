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

use Contao\TestCase\ContaoTestCase;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Security\UserContext;
use WebExMachina\McpBundle\Tool\McpToolInterface;
use WebExMachina\McpBundle\Tool\ToolException;
use WebExMachina\McpBundle\Tool\WithdrawProposalTool;

final class WithdrawProposalToolTest extends ContaoTestCase
{
    public function testWithdrawReturnsIds(): void
    {
        $token = $this->createClassWithPropertiesStub(McpTokenModel::class, [
            'id' => 7,
            'pid' => 3,
        ]);
        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->once())
            ->method('withdraw')
            ->with($token, 5, 'Not needed')
            ->willReturn([5, 6])
        ;
        $context = $this->createStub(UserContext::class);
        $context
            ->method('current')
            ->willReturn($token)
        ;

        $tool = new WithdrawProposalTool($service, $context);

        $this->assertSame(McpToolInterface::SCOPE_PROPOSE, $tool->getScope());
        $this->assertSame(['withdrawn' => [5, 6]], $tool->execute(['proposal' => '5',
            'reason' => 'Not needed']));
    }

    public function testProposalIsRequired(): void
    {
        $this->expectException(ToolException::class);

        (new WithdrawProposalTool($this->createStub(ProposalService::class), $this->createStub(UserContext::class)))->execute(['proposal' => 'x']);
    }
}
