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

use Contao\Model\Collection;
use Contao\TestCase\ContaoTestCase;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Security\UserContext;
use WebExMachina\McpBundle\Tool\ListProposalsTool;
use WebExMachina\McpBundle\Tool\ProposeChangeTool;
use WebExMachina\McpBundle\Tool\ToolException;

final class ProposeChangeToolTest extends ContaoTestCase
{
    public function testReturnsPendingProposal(): void
    {
        $token = $this->token();
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => 42,
            'status' => 'pending',
            'old_value' => 'Old',
            'new_value' => 'New',
        ]);

        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->once())
            ->method('propose')
            ->with($token, 'page', '10', 'pageTitle', null, 'New', 'Better')
            ->willReturn($proposal)
        ;

        $result = (new ProposeChangeTool($service, $this->context($token)))->execute([
            'target' => 'page',
            'id' => 10,
            'field' => 'pageTitle',
            'value' => 'New',
            'reason' => 'Better',
        ]);

        $this->assertSame(
            [
                'proposalId' => 42,
                'status' => 'pending',
                'oldValue' => 'Old',
                'newValue' => 'New',
            ],
            $result,
        );
    }

    public function testMissingArgumentsAreRefused(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Arguments "target", "id", "field" and "value" are required.');

        (new ProposeChangeTool($this->createStub(ProposalService::class), $this->context($this->token())))->execute(['target' => 'page']);
    }

    public function testListsOwnProposals(): void
    {
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, ['id' => 42,
            'target_type' => 'page',
            'target_id' => '10',
            'field' => 'pageTitle',
            'language' => '',
            'old_value' => 'Old',
            'new_value' => 'New',
            'reason' => null,
            'status' => 'pending',
            'action' => 'create',
            'parent_proposal' => 0,
            'created_id' => 0,
            'tstamp' => 1767000000]);

        $adapter = $this->createAdapterMock(['findBy']);
        $adapter
            ->expects($this->once())
            ->method('findBy')
            ->with(['user=?', 'status=?'], [3, 'approved'], ['order' => 'tstamp DESC',
                'limit' => 200])
            ->willReturn(new Collection([$proposal], 'tl_mcp_proposal'))
        ;

        $result = (new ListProposalsTool($this->createContaoFrameworkStub([McpProposalModel::class => $adapter]), $this->context($this->token())))->execute(['status' => 'approved']);

        $this->assertSame(42, $result['proposals'][0]['id']);
        $this->assertSame('pageTitle', $result['proposals'][0]['field']);
    }

    public function testListShowsCreationColumns(): void
    {
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, ['id' => 43,
            'action' => 'create',
            'target_type' => 'article',
            'target_id' => '',
            'field' => '',
            'language' => '',
            'old_value' => '',
            'new_value' => '{}',
            'reason' => null,
            'status' => 'approved',
            'parent_proposal' => 42,
            'created_id' => 77,
            'tstamp' => 1767000000]);

        $adapter = $this->createAdapterMock(['findBy']);
        $adapter
            ->expects($this->once())
            ->method('findBy')
            ->willReturn(new Collection([$proposal], 'tl_mcp_proposal'))
        ;

        $tool = new ListProposalsTool($this->createContaoFrameworkStub([McpProposalModel::class => $adapter]), $this->context($this->token()));
        $item = $tool->execute([])['proposals'][0];

        $this->assertSame('create', $item['action']);
        $this->assertSame(42, $item['parentProposal']);
        $this->assertSame(77, $item['createdId']);
        $this->assertContains('withdrawn', $tool->getInputSchema()['properties']['status']['enum']);
    }

    private function token(): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);
    }

    private function context(McpTokenModel $token): UserContext
    {
        $context = $this->createStub(UserContext::class);
        $context
            ->method('current')
            ->willReturn($token)
        ;

        return $context;
    }
}
