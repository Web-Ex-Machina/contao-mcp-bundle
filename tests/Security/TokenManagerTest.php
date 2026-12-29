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

use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use PHPUnit\Framework\MockObject\MockObject;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;

final class TokenManagerTest extends ContaoTestCase
{
    public function testIssueReturnsPlainOnceAndStoresHash(): void
    {
        /** @var McpTokenModel&MockObject $model */
        $model = $this->createClassWithPropertiesMock(McpTokenModel::class);
        $model
            ->expects($this->once())
            ->method('save')
        ;

        $framework = $this->createContaoFrameworkStub([], [McpTokenModel::class => $model]);
        $issued = (new TokenManager($framework))->issue(3, 'Claude', ['read', 'propose'], null);

        $this->assertMatchesRegularExpression('/^cmcp_[A-Za-z0-9]{40}$/', $issued->plain);
        $this->assertSame($model, $issued->model);
        $this->assertSame(3, $model->pid);
        $this->assertSame('Claude', $model->name);
        $this->assertSame(hash('sha256', $issued->plain), $model->token_hash);
        $this->assertSame(substr($issued->plain, 5, 8), $model->token_prefix);
        $this->assertSame(['read', 'propose'], unserialize($model->scopes));
    }

    public function testTwoIssuedTokensDiffer(): void
    {
        $framework = $this->createContaoFrameworkStub([], [McpTokenModel::class => $this->createClassWithPropertiesStub(McpTokenModel::class)]);
        $manager = new TokenManager($framework);

        $this->assertNotSame($manager->issue(1, 'a', ['read'], null)->plain, $manager->issue(1, 'b', ['read'], null)->plain);
    }

    public function testAuthenticateFindsByHash(): void
    {
        $plain = 'cmcp_' . str_repeat('a', 40);
        /** @var McpTokenModel&MockObject $token */
        $token = $this->token(hash('sha256', $plain), [], true);
        $token
            ->expects($this->once())
            ->method('save')
        ;

        $manager = $this->manager($token, $this->user());
        $this->assertSame($token, $manager->authenticate($plain));
        $this->assertGreaterThan(0, $token->last_used_at);
    }

    public function testRejectsDisabledUserAndExpiredToken(): void
    {
        $plain = 'cmcp_' . str_repeat('a', 40);
        $hash = hash('sha256', $plain);

        $this->assertNull($this->manager($this->token($hash), $this->user(['disable' => true]))->authenticate($plain));
        $this->assertNull($this->manager($this->token($hash), $this->user(['stop' => (string) (time() - 10)]))->authenticate($plain));
        $this->assertNull($this->manager($this->token($hash), $this->user(['start' => (string) (time() + 100)]))->authenticate($plain));
        $this->assertNull($this->manager($this->token($hash, ['expires_at' => time() - 1]), $this->user())->authenticate($plain));
        $this->assertNull($this->manager($this->token($hash), null)->authenticate($plain));
    }

    public function testUnknownTokenReturnsNull(): void
    {
        $this->assertNull($this->manager(null, $this->user())->authenticate('cmcp_' . str_repeat('b', 40)));
        $this->assertNull($this->manager(null, $this->user())->authenticate('not-a-token'));
    }

    public function testHasScope(): void
    {
        $token = $this->token('x', ['scopes' => serialize(['read'])]);
        $manager = $this->manager(null, null);

        $this->assertTrue($manager->hasScope($token, 'read'));
        $this->assertFalse($manager->hasScope($token, 'propose'));
    }

    private function manager(McpTokenModel|null $token, UserModel|null $user): TokenManager
    {
        return new TokenManager($this->createContaoFrameworkStub([
            McpTokenModel::class => $this->createConfiguredAdapterStub(['findOneBy' => $token]),
            UserModel::class => $this->createConfiguredAdapterStub(['findById' => $user]),
        ]));
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function token(string $hash, array $properties = [], bool $mock = false): McpTokenModel
    {
        $method = $mock ? 'createClassWithPropertiesMock' : 'createClassWithPropertiesStub';

        return $this->{$method}(McpTokenModel::class, [
            'id' => 7,
            'pid' => 3,
            'token_hash' => $hash,
            'scopes' => serialize(['read']),
            'expires_at' => null,
            'last_used_at' => 0,
            ...$properties,
        ]);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function user(array $properties = []): UserModel
    {
        return $this->createClassWithPropertiesStub(UserModel::class, ['id' => 3,
            'disable' => false,
            'start' => '',
            'stop' => '',
            ...$properties]);
    }
}
