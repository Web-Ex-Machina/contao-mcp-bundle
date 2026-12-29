<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Controller;

use Contao\BackendUser;
use Contao\Config;
use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use WebExMachina\McpBundle\Controller\McpController;
use WebExMachina\McpBundle\Mcp\AllowedHosts;
use WebExMachina\McpBundle\Mcp\ServerFactory;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Security\UserContext;
use WebExMachina\McpBundle\Tool\McpToolInterface;

final class McpControllerTest extends ContaoTestCase
{
    private const string TOKEN = 'cmcp_dddddddddddddddddddddddddddddddddddddddd';

    public function testDisabledReturns404(): void
    {
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->controller(enabled: false)($this->request())->getStatusCode(), (string) $this->controller(enabled: false)($this->request())->getContent());
    }

    public function testMissingBearerReturns401(): void
    {
        $response = $this->controller()($this->request(token: null));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
    }

    public function testWrongBearerReturns401(): void
    {
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->controller()($this->request(token: 'cmcp_nope'))->getStatusCode(), (string) $this->controller()($this->request(token: 'cmcp_nope'))->getContent());
    }

    public function testRateLimitReturns429(): void
    {
        $controller = $this->controller(ipLimit: 1);

        $this->assertSame(Response::HTTP_OK, $controller($this->request())->getStatusCode(), (string) $controller($this->request())->getContent());
        $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $controller($this->request())->getStatusCode(), (string) $controller($this->request())->getContent());
    }

    public function testTokenRateLimitReturns429(): void
    {
        $controller = $this->controller(tokenLimit: 1);

        $this->assertSame(Response::HTTP_OK, $controller($this->request())->getStatusCode(), (string) $controller($this->request())->getContent());
        $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $controller($this->request(ip: '10.0.0.2'))->getStatusCode(), (string) $controller($this->request(ip: '10.0.0.2'))->getContent());
    }

    public function testValidTokenListsTools(): void
    {
        $controller = $this->controller();

        $response = $controller($this->request(body: [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('"ping_tool"', (string) $response->getContent());
    }

    public function testForeignOriginRefused(): void
    {
        $this->assertSame(Response::HTTP_FORBIDDEN, $this->controller()($this->request(origin: 'https://evil.example'))->getStatusCode(), (string) $this->controller()($this->request(origin: 'https://evil.example'))->getContent());
    }

    private function controller(bool $enabled = true, int $ipLimit = 100, int $tokenLimit = 100): McpController
    {
        $token = $this->createClassWithPropertiesStub(McpTokenModel::class, [
            'id' => 1,
            'pid' => 3,
            'token_hash' => hash('sha256', self::TOKEN),
            'token_prefix' => 'dddddddd',
            'scopes' => serialize(['read']),
            'expires_at' => null,
        ]);
        $userModel = $this->createClassWithPropertiesStub(UserModel::class, ['id' => 3,
            'username' => 'jane',
            'disable' => false,
            'start' => '',
            'stop' => '']);

        $framework = $this->createContaoFrameworkStub([
            Config::class => $this->createConfiguredAdapterStub(['get' => $enabled]),
            McpTokenModel::class => $this->createConfiguredAdapterStub(['findOneBy' => $token]),
            UserModel::class => $this->createConfiguredAdapterStub(['findById' => $userModel]),
        ]);

        $provider = $this->createStub(UserProviderInterface::class);
        $provider
            ->method('loadUserByIdentifier')
            ->willReturn($this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
                'admin' => true]))
        ;

        $tool = new class() implements McpToolInterface {
            public function getName(): string
            {
                return 'ping_tool';
            }

            public function getDescription(): string
            {
                return 'Ping.';
            }

            public function getInputSchema(): array
            {
                return ['type' => 'object'];
            }

            public function getScope(): string
            {
                return 'read';
            }

            public function execute(array $arguments): array
            {
                return [];
            }
        };

        $connection = $this->createStub(Connection::class);
        $connection
            ->method('fetchFirstColumn')
            ->willReturn(['www.example.com'])
        ;

        $tokenManager = new TokenManager($framework);

        return new McpController(
            $framework,
            $tokenManager,
            new UserContext($framework, $provider, new TokenStorage()),
            new ServerFactory([$tool], $tokenManager, new NullLogger(), 'test'),
            new AllowedHosts($connection),
            new RateLimiterFactory(['id' => 'ip',
                'policy' => 'fixed_window',
                'limit' => $ipLimit,
                'interval' => '1 minute'], new InMemoryStorage()),
            new RateLimiterFactory(['id' => 'token',
                'policy' => 'fixed_window',
                'limit' => $tokenLimit,
                'interval' => '1 minute'], new InMemoryStorage()),
        );
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(string|null $token = self::TOKEN, array|null $body = null, string|null $origin = null, string $ip = '10.0.0.1'): Request
    {
        $body ??= ['jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'test',
                    'version' => '1.0'],
            ]];

        $server = ['REMOTE_ADDR' => $ip,
            'HTTP_HOST' => 'www.example.com',
            'HTTPS' => 'on',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'];

        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        if ($origin !== null) {
            $server['HTTP_ORIGIN'] = $origin;
        }

        return Request::create('https://www.example.com/mcp', 'POST', [], [], [], $server, json_encode($body, JSON_THROW_ON_ERROR));
    }
}
