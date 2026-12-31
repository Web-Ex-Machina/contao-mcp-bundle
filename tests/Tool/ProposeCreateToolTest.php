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
use PHPUnit\Framework\Attributes\DataProvider;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Security\UserContext;
use WebExMachina\McpBundle\Tool\McpToolInterface;
use WebExMachina\McpBundle\Tool\ProposeCreateTool;
use WebExMachina\McpBundle\Tool\ToolException;

final class ProposeCreateToolTest extends ContaoTestCase
{
    public function testScopeIsPropose(): void
    {
        $this->assertSame(McpToolInterface::SCOPE_PROPOSE, $this->tool($this->createStub(CreationService::class))->getScope());
        $this->assertSame(['fields'], $this->tool($this->createStub(CreationService::class))->getInputSchema()['required']);
    }

    public function testProposeCreateReturnsPendingProposal(): void
    {
        $token = $this->token();
        $service = $this->createMock(CreationService::class);
        $service
            ->expects($this->once())
            ->method('propose')
            ->with($token, 'page', 10, null, 4, ['title' => 'About'], 'Needed')
            ->willReturn($this->proposal(['target_id' => '10']))
        ;

        $service
            ->method('fields')
            ->willReturn(['title' => 'About'])
        ;

        $result = $this->tool($service, $token)->execute(['target' => 'page',
            'parent' => '10',
            'after' => 4,
            'fields' => ['title' => 'About'],
            'reason' => 'Needed']);

        $this->assertSame(['proposalId' => 42,
            'status' => 'pending',
            'fields' => ['title' => 'About'],
            'parent' => 10,
            'parentProposal' => null], $result);
    }

    /**
     * The MCP SDK decodes nested JSON objects as \stdClass.
     */
    public function testFieldsSentAsJsonObjectAreAccepted(): void
    {
        $service = $this->createMock(CreationService::class);
        $service
            ->expects($this->once())
            ->method('propose')
            ->with($this->anything(), 'page', 1, null, null, ['title' => 'Coffrage'], null)
            ->willReturn($this->proposal(['target_id' => '1']))
        ;

        $this->tool($service)->execute(['target' => 'page',
            'parent' => 1,
            'fields' => (object) ['title' => 'Coffrage']]);
    }

    public function testProposeCreateUnderProposal(): void
    {
        $service = $this->createMock(CreationService::class);
        $service
            ->expects($this->once())
            ->method('propose')
            ->with($this->anything(), 'article', null, 7, null, ['title' => 'T'], null)
            ->willReturn($this->proposal(['target_id' => '',
                'parent_proposal' => 7]))
        ;

        $service
            ->method('fields')
            ->willReturn(['title' => 'T'])
        ;

        $result = $this->tool($service)->execute(['target' => 'article',
            'parentProposal' => 7,
            'fields' => ['title' => 'T']]);

        $this->assertNull($result['parent']);
        $this->assertSame(7, $result['parentProposal']);
    }

    public function testProposeCreateWithProposalEdits(): void
    {
        $token = $this->token();
        $service = $this->createMock(CreationService::class);
        $service
            ->expects($this->never())
            ->method('propose')
        ;

        $service
            ->expects($this->once())
            ->method('edit')
            ->with($token, 42, ['title' => 'New'], null, 'Why')
            ->willReturn($this->proposal(['target_id' => '10']))
        ;

        $service
            ->method('fields')
            ->willReturn(['title' => 'New'])
        ;

        $result = $this->tool($service, $token)->execute(['proposal' => '42',
            'fields' => ['title' => 'New'],
            'reason' => 'Why']);

        $this->assertSame(42, $result['proposalId']);

        foreach (['target' => 'page',
            'parent' => 1,
            'parentProposal' => 2] as $name => $value) {
            try {
                $this->tool($service, $token)->execute(['proposal' => 42,
                    'fields' => ['title' => 'x'],
                    $name => $value]);
                $this->fail($name);
            } catch (ToolException $exception) {
                $this->assertStringContainsString('"' . $name . '"', $exception->getMessage());
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRefused(array $arguments): void
    {
        $this->expectException(ToolException::class);

        $this->tool($this->createStub(CreationService::class))->execute($arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'no fields' => [['target' => 'page',
            'parent' => 1]];
        yield 'fields list' => [['target' => 'page',
            'parent' => 1,
            'fields' => ['a', 'b']]];
        yield 'fields string' => [['target' => 'page',
            'parent' => 1,
            'fields' => 'title']];
        yield 'no target' => [['parent' => 1,
            'fields' => ['title' => 'x']]];
        yield 'bad parent' => [['target' => 'page',
            'parent' => 'abc',
            'fields' => ['title' => 'x']]];
        yield 'array after' => [['target' => 'page',
            'parent' => 1,
            'after' => [1],
            'fields' => ['title' => 'x']]];
    }

    public function testProposeCreateNeedsFieldsObject(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('"fields" must be an object');

        $this->tool($this->createStub(CreationService::class))->execute(['target' => 'page',
            'parent' => 1,
            'fields' => []]);
    }

    private function tool(CreationService $service, McpTokenModel|null $token = null): ProposeCreateTool
    {
        $context = $this->createStub(UserContext::class);
        $context
            ->method('current')
            ->willReturn($token ?? $this->token())
        ;

        return new ProposeCreateTool($service, $context);
    }

    private function token(): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function proposal(array $properties): McpProposalModel
    {
        return $this->createClassWithPropertiesStub(McpProposalModel::class, ['id' => 42,
            'status' => 'pending',
            'parent_proposal' => 0,
            ...$properties]);
    }
}
