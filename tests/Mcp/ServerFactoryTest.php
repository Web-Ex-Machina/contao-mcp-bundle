<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Mcp;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\TestCase\ContaoTestCase;
use Psr\Log\NullLogger;
use WebExMachina\McpBundle\Mcp\ServerFactory;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Tests\Fixtures\McpRequests;
use WebExMachina\McpBundle\Tool\McpToolInterface;
use WebExMachina\McpBundle\Tool\ToolException;

final class ServerFactoryTest extends ContaoTestCase
{
    use McpRequests;

    public function testOnlyToolsMatchingTokenScopesAreRegistered(): void
    {
        $responses = $this->rpc($this->factory()->create($this->token(['read'])), [
            ['jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list'],
        ]);

        $names = array_column($responses[1]['result']['tools'], 'name');
        $this->assertSame(['read_tool'], $names);
    }

    public function testInstructionsMentionChatApprovalOnlyWithTheApproveScope(): void
    {
        $without = $this->rpc($this->factory()->create($this->token(['read'])), [])['init']['result']['instructions'];
        $with = $this->rpc($this->factory()->create($this->token(['read', 'approve'])), [])['init']['result']['instructions'];

        $this->assertStringContainsString('in the back office or, if the user allows it, in the chat', $without);
        $this->assertStringNotContainsString('approve_proposals', $without);
        $this->assertStringContainsString("only after the user's explicit yes in the chat", $with);
        $this->assertStringStartsWith($without, $with);
    }

    public function testToolAnnotationsFollowScope(): void
    {
        $responses = $this->rpc(
            $this->factory()->create($this->token(['read', 'propose', 'approve', 'odd'])),
            [
                ['jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => 'tools/list'],
            ],
        );

        $annotations = array_column($responses[1]['result']['tools'], 'annotations', 'name');
        $this->assertSame(['readOnlyHint' => true], $annotations['read_tool']);
        $this->assertSame(['readOnlyHint' => false,
            'destructiveHint' => false], $annotations['propose_tool']);
        $this->assertSame(['readOnlyHint' => false,
            'destructiveHint' => true], $annotations['approve_tool']);
        $this->assertArrayNotHasKey('annotations', $responses[1]['result']['tools'][3]);
    }

    public function testResultIsJsonText(): void
    {
        $responses = $this->rpc($this->factory()->create($this->token(['read'])), [$this->call('read_tool', ['id' => 5])]);

        $result = $responses[1]['result'];
        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame(['echo' => ['id' => 5],
            'text' => 'é'], json_decode($result['content'][0]['text'], true));
        $this->assertStringContainsString('é', $result['content'][0]['text']);
    }

    public function testToolExceptionBecomesErrorResult(): void
    {
        $responses = $this->rpc($this->factory()->create($this->token(['read', 'propose'])), [$this->call('propose_tool')]);

        $result = $responses[1]['result'];
        $this->assertTrue($result['isError']);
        $this->assertSame('Nope.', $result['content'][0]['text']);
    }

    private function factory(): ServerFactory
    {
        $read = new class() implements McpToolInterface {
            public function getName(): string
            {
                return 'read_tool';
            }

            public function getDescription(): string
            {
                return 'Reads.';
            }

            public function getInputSchema(): array
            {
                return ['type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']]];
            }

            public function getScope(): string
            {
                return 'read';
            }

            public function execute(array $arguments): array
            {
                return ['echo' => $arguments,
                    'text' => 'é'];
            }
        };

        $propose = new class() implements McpToolInterface {
            public function getName(): string
            {
                return 'propose_tool';
            }

            public function getDescription(): string
            {
                return 'Proposes.';
            }

            public function getInputSchema(): array
            {
                return ['type' => 'object'];
            }

            public function getScope(): string
            {
                return 'propose';
            }

            public function execute(array $arguments): array
            {
                throw new ToolException('Nope.');
            }
        };

        return new ServerFactory([$read, $propose, $this->tool('approve_tool', 'approve'), $this->tool('odd_tool', 'odd')], new TokenManager($this->createStub(ContaoFramework::class)), new NullLogger(), 'test');
    }

    private function tool(string $name, string $scope): McpToolInterface
    {
        return new readonly class($name, $scope) implements McpToolInterface {
            public function __construct(
                private string $name,
                private string $scope
            ) {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getDescription(): string
            {
                return 'Tool.';
            }

            public function getInputSchema(): array
            {
                return ['type' => 'object'];
            }

            public function getScope(): string
            {
                return $this->scope;
            }

            public function execute(array $arguments): array
            {
                return [];
            }
        };
    }

    /**
     * @param list<string> $scopes
     */
    private function token(array $scopes): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 1,
            'pid' => 1,
            'token_prefix' => 'abcdefgh',
            'scopes' => serialize($scopes)]);
    }
}
