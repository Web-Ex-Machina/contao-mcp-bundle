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
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Message;
use Contao\Model\Collection;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use WebExMachina\McpBundle\Controller\Backend\TokensController;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\IssuedToken;
use WebExMachina\McpBundle\Security\TokenManager;

final class TokensControllerTest extends ContaoTestCase
{
    use BackendControllerTestTrait;

    /**
     * @var array<string, mixed>
     */
    private array $rendered = [];

    /**
     * @var list<array<mixed>>
     */
    private array $queries = [];

    /**
     * @var list<list<string>>
     */
    private array $issued = [];

    public function testDeniedWithoutUse(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->controller($this->createStub(TokenManager::class), $this->user(mcp: ['review']))($this->get());
    }

    public function testTokenShownOnceAfterCreate(): void
    {
        $model = $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 9]);
        $manager = $this->createMock(TokenManager::class);
        $manager
            ->expects($this->once())
            ->method('issue')
            ->with(3, 'Claude Desktop', ['read', 'propose'], null)
            ->willReturn(new IssuedToken('cmcp_secret', $model))
        ;

        $this->controller($manager, $this->user(mcp: ['use']))($this->post(['action' => 'create',
            'name' => 'Claude Desktop',
            'scopes' => ['read', 'propose']]));
        $this->assertSame('cmcp_secret', $this->rendered['newToken']);

        $this->controller($manager, $this->user(mcp: ['use']))($this->get());
        $this->assertNull($this->rendered['newToken']);
    }

    public function testCreateNeedsReadScope(): void
    {
        $manager = $this->createMock(TokenManager::class);
        $manager
            ->expects($this->once())
            ->method('issue')
            ->with(3, 'x', ['read'], null)
            ->willReturn(new IssuedToken('cmcp_s', $this->createClassWithPropertiesStub(McpTokenModel::class)))
        ;

        $this->controller($manager, $this->user(mcp: ['use']))($this->post(['action' => 'create',
            'name' => 'x',
            'scopes' => ['bogus']]));
    }

    public function testApproveScopeIsOfferedOnlyToReviewers(): void
    {
        $this->controller($this->createStub(TokenManager::class), $this->user(mcp: ['use', 'review']))($this->get());
        $this->assertSame(['read', 'propose', 'approve'], $this->rendered['scopes']);

        $this->controller($this->createStub(TokenManager::class), $this->user(mcp: ['use']))($this->get());
        $this->assertSame(['read', 'propose'], $this->rendered['scopes']);
    }

    public function testApproveScopeNeedsReviewRight(): void
    {
        $manager = $this->createMock(TokenManager::class);
        $manager
            ->expects($this->exactly(2))
            ->method('issue')
            ->willReturnCallback(
                function (int $pid, string $name, array $scopes): IssuedToken {
                    $this->issued[] = $scopes;

                    return new IssuedToken('cmcp_s', $this->createClassWithPropertiesStub(McpTokenModel::class));
                }
            )
        ;

        $post = ['action' => 'create',
            'name' => 'x',
            'scopes' => ['propose', 'approve']];

        $this->controller($manager, $this->user(mcp: ['use']))($this->post($post));
        $this->controller($manager, $this->user(mcp: ['use', 'review']))($this->post($post));

        $this->assertSame([['read', 'propose'], ['read', 'propose', 'approve']], $this->issued);
    }

    public function testUserSeesOnlyOwnTokens(): void
    {
        $this->controller($this->createStub(TokenManager::class), $this->user(mcp: ['use']))($this->get());

        $this->assertSame([['pid=?'], [3]], $this->queries[0]);
    }

    public function testAdminSeesAllTokens(): void
    {
        $this->controller($this->createStub(TokenManager::class), $this->user(admin: true))($this->get());

        $this->assertSame(['all'], $this->queries[0]);
    }

    public function testCannotRevokeForeignToken(): void
    {
        $manager = $this->createMock(TokenManager::class);
        $manager
            ->expects($this->never())
            ->method('revoke')
        ;

        $this->expectException(AccessDeniedException::class);

        $this->controller($manager, $this->user(mcp: ['use']), $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 9,
            'pid' => 4]))($this->post(['action' => 'revoke',
                'id' => 9]));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function captured(array $parameters): void
    {
        $this->rendered = $parameters;
    }

    private function controller(TokenManager $manager, BackendUser $user, McpTokenModel|null $found = null): TokensController
    {
        $tokens = $this->createAdapterStub(['findBy', 'findAll', 'findById']);
        $tokens
            ->method('findAll')
            ->willReturnCallback(
                function (): Collection|null {
                    $this->queries[] = ['all'];

                    return null;
                }
            )
        ;
        $tokens
            ->method('findBy')
            ->willReturnCallback(
                function (array $columns, array $values): Collection|null {
                    $this->queries[] = [$columns, $values];

                    return null;
                }
            )
        ;
        $tokens
            ->method('findById')
            ->willReturn($found)
        ;

        $framework = $this->createContaoFrameworkStub([
            McpTokenModel::class => $tokens,
            UserModel::class => $this->createAdapterStub(['findById']),
            System::class => $this->createAdapterStub(['loadLanguageFile']),
            Message::class => $this->createAdapterStub(['addConfirmation', 'addError', 'generate']),
        ]);

        $controller = new class($manager, $framework, $this->csrf(), $this) extends TokensController {
            public function __construct(
                TokenManager $manager,
                ContaoFramework $framework,
                CsrfTokenManagerInterface $csrf,
                private readonly TokensControllerTest $test
            ) {
                parent::__construct($manager, $framework, $csrf, 'contao_csrf_token');
            }

            /**
             * @param array<string, mixed> $parameters
             */
            protected function render(string $view, array $parameters = [], Response|null $response = null, bool|null $includeChromeContext = null): Response
            {
                $this->test->captured($parameters);

                return new Response('rendered');
            }
        };

        $controller->setContainer($this->container($user));

        return $controller;
    }
}
