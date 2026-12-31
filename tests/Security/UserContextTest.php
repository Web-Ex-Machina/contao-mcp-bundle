<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Security;

use Contao\BackendUser;
use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\UserContext;

final class UserContextTest extends ContaoTestCase
{
    public function testLoginSetsBackendUserToken(): void
    {
        $user = $this->createClassWithPropertiesStub(BackendUser::class, [
            'id' => 3,
            'username' => 'jane',
            'admin' => true,
        ]);

        $user
            ->method('getRoles')
            ->willReturn(['ROLE_USER'])
        ;

        $provider = $this->createMock(UserProviderInterface::class);
        $provider
            ->expects($this->once())
            ->method('loadUserByIdentifier')
            ->with('jane')
            ->willReturn($user)
        ;

        $tokenStorage = new TokenStorage();
        $context = new UserContext(
            $this->createContaoFrameworkStub([UserModel::class => $this->createConfiguredAdapterStub(['findById' => $this->createClassWithPropertiesStub(UserModel::class, ['id' => 3,
                'username' => 'jane'])])]),
            $provider,
            $tokenStorage,
        );

        $token = $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 9,
            'pid' => 3]);

        $this->assertSame($user, $context->login($token));
        $this->assertSame($user, $tokenStorage->getToken()?->getUser());
        $this->assertSame(['ROLE_USER'], $tokenStorage->getToken()->getRoleNames());
        $this->assertSame($token, $context->current());
        $this->assertSame($user, $context->user());
    }

    public function testUserWithoutMcpRightIsRefused(): void
    {
        $user = $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 3,
            'username' => 'jane',
            'admin' => false]);

        $user
            ->method('hasAccess')
            ->willReturn(false)
        ;

        $provider = $this->createStub(UserProviderInterface::class);
        $provider
            ->method('loadUserByIdentifier')
            ->willReturn($user)
        ;

        $tokenStorage = new TokenStorage();
        $context = new UserContext(
            $this->createContaoFrameworkStub([UserModel::class => $this->createConfiguredAdapterStub(['findById' => $this->createClassWithPropertiesStub(UserModel::class, ['id' => 3,
                'username' => 'jane'])])]),
            $provider,
            $tokenStorage,
        );

        $this->assertNull($context->login($this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 9,
            'pid' => 3])));
        $this->assertNull($tokenStorage->getToken());
    }

    public function testCurrentWithoutLoginThrows(): void
    {
        $context = new UserContext($this->createContaoFrameworkStub(), $this->createStub(UserProviderInterface::class), new TokenStorage());

        $this->expectException(\LogicException::class);
        $context->current();
    }

    public function testUserWithoutLoginThrows(): void
    {
        $context = new UserContext($this->createContaoFrameworkStub(), $this->createStub(UserProviderInterface::class), new TokenStorage());

        $this->expectException(\LogicException::class);
        $context->user();
    }
}
