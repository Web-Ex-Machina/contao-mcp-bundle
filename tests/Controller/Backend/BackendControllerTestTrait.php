<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Controller\Backend;

use Contao\BackendUser;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

trait BackendControllerTestTrait
{
    /**
     * @param list<string> $mcp
     */
    private function user(int $id = 3, bool $admin = false, array $mcp = []): BackendUser
    {
        $user = $this->createClassWithPropertiesStub(BackendUser::class, ['id' => $id,
            'admin' => $admin,
            'name' => 'User ' . $id,
            'username' => 'u' . $id]);

        $user
            ->method('hasAccess')
            ->willReturnCallback(static fn (string $field, string $array): bool => $array === 'mcp' && \in_array($field, $mcp, true))
        ;

        $user
            ->method('getRoles')
            ->willReturn($admin ? ['ROLE_ADMIN', 'ROLE_USER'] : ['ROLE_USER'])
        ;

        $user
            ->method('getUserIdentifier')
            ->willReturn('u' . $id)
        ;

        return $user;
    }

    private function container(BackendUser $user): Container
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'contao_backend', $user->getRoles()));

        $container = new Container();
        $container->set('security.token_storage', $tokenStorage);

        return $container;
    }

    private function csrf(): CsrfTokenManagerInterface
    {
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf
            ->method('isTokenValid')
            ->willReturnCallback(static fn (CsrfToken $token): bool => $token->getValue() === 'good')
        ;

        return $csrf;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function post(array $post, string $token = 'good'): Request
    {
        $request = Request::create('/contao/mcp', 'POST', ['REQUEST_TOKEN' => $token,
            ...$post]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function get(): Request
    {
        $request = Request::create('/contao/mcp');
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }
}
