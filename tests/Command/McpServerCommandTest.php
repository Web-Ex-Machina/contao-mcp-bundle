<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Command;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use Mcp\Server\Transport\StdioTransport;
use Mcp\Server\Transport\TransportInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use WebExMachina\McpBundle\Command\McpServerCommand;
use WebExMachina\McpBundle\Mcp\ServerFactory;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Security\UserContext;

final class McpServerCommandTest extends ContaoTestCase
{
    public function testMissingTokenFails(): void
    {
        $tester = new CommandTester($this->command());

        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('Invalid or missing MCP token.', $tester->getDisplay());
    }

    public function testInvalidTokenFails(): void
    {
        $tester = new CommandTester($this->command());

        $this->assertSame(1, $tester->execute(['--token' => 'cmcp_wrong']));
        $this->assertStringContainsString('Invalid or missing MCP token.', $tester->getDisplay());
    }

    public function testValidTokenServesTools(): void
    {
        $plain = 'cmcp_' . str_repeat('c', 40);
        $token = $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 1,
            'pid' => 3,
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => 'cccccccc',
            'scopes' => serialize(['read']),
            'expires_at' => null]);
        $userModel = $this->createClassWithPropertiesStub(UserModel::class, ['id' => 3,
            'username' => 'jane',
            'disable' => false,
            'start' => '',
            'stop' => '']);

        $framework = $this->createContaoFrameworkStub([
            McpTokenModel::class => $this->createConfiguredAdapterStub(['findOneBy' => $token]),
            UserModel::class => $this->createConfiguredAdapterStub(['findById' => $userModel]),
        ]);

        $provider = $this->createStub(UserProviderInterface::class);
        $provider
            ->method('loadUserByIdentifier')
            ->willReturn($this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
                'admin' => true]))
        ;

        $tokenStorage = new TokenStorage();
        $tokenManager = new TokenManager($framework);
        $requestStack = new RequestStack();

        $input = fopen('php://memory', 'r+');
        fwrite($input, json_encode(['jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 't',
                    'version' => '1']]]) . "\n");
        rewind($input);
        $outputFile = (string) tempnam(sys_get_temp_dir(), 'mcp');
        $output = fopen($outputFile, 'w');

        $command = new class($framework, $tokenManager, new UserContext($framework, $provider, $tokenStorage), new ServerFactory([], $tokenManager, new NullLogger(), 'test'), $requestStack, $input, $output) extends McpServerCommand {
            /**
             * @param resource $in
             * @param resource $out
             */
            public function __construct(
                ContaoFramework $framework,
                TokenManager $tokenManager,
                UserContext $userContext,
                ServerFactory $serverFactory,
                RequestStack $requestStack,
                private $in,
                private $out
            ) {
                parent::__construct($framework, $tokenManager, $userContext, $serverFactory, $requestStack);
            }

            /**
             * @return TransportInterface<int>
             */
            protected function createTransport(): TransportInterface
            {
                return new StdioTransport($this->in, $this->out);
            }
        };

        $this->assertSame(0, (new CommandTester($command))->execute(['--token' => $plain]));
        $this->assertStringContainsString('Contao MCP', (string) file_get_contents($outputFile));
        $this->assertInstanceOf(TokenInterface::class, $tokenStorage->getToken());

        // Contao's version history reads the current request (writes fail without one)
        $this->assertSame('backend', $requestStack->getCurrentRequest()?->attributes->get('_scope'));
        unlink($outputFile);
    }

    private function command(): McpServerCommand
    {
        $framework = $this->createContaoFrameworkStub([
            McpTokenModel::class => $this->createConfiguredAdapterStub(['findOneBy' => null]),
        ]);
        $tokenManager = new TokenManager($framework);

        return new McpServerCommand(
            $framework,
            $tokenManager,
            new UserContext($framework, $this->createStub(UserProviderInterface::class), new TokenStorage()),
            new ServerFactory([], $tokenManager, new NullLogger(), 'test'),
            new RequestStack(),
        );
    }
}
