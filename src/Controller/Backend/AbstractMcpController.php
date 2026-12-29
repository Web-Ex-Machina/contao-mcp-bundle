<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Controller\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Controller\Backend\AbstractBackendController;
use Contao\CoreBundle\Exception\InvalidRequestTokenException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Message;
use Contao\System;
use Contao\UserModel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

abstract class AbstractMcpController extends AbstractBackendController
{
    /**
     * @var array<int, string>
     */
    private array $userNames = [];

    public function __construct(
        protected readonly ContaoFramework $framework,
        #[Autowire(service: 'contao.csrf.token_manager')]
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire(param: 'contao.csrf_token_name')]
        private readonly string $csrfTokenName,
    ) {
    }

    /**
     * @param callable(BackendUser): bool $check
     */
    protected function backendUser(callable $check): BackendUser
    {
        $user = $this->getUser();

        if (! $user instanceof BackendUser || ! $check($user)) {
            throw new AccessDeniedException('Missing MCP permission.');
        }

        return $user;
    }

    protected function checkRequestToken(Request $request): void
    {
        if (! $this->csrfTokenManager->isTokenValid(new CsrfToken($this->csrfTokenName, (string) $request->request->get('REQUEST_TOKEN')))) {
            throw new InvalidRequestTokenException('Invalid CSRF token.');
        }
    }

    protected function requestToken(): string
    {
        return $this->csrfTokenManager->getToken($this->csrfTokenName)->getValue();
    }

    /**
     * Back end strings from contao/languages/<lang>/mcp.php.
     */
    protected function trans(string $key, int|string ...$arguments): string
    {
        $this->framework->getAdapter(System::class)->loadLanguageFile('mcp');

        return \sprintf($GLOBALS['TL_LANG']['MCP'][$key] ?? $key, ...$arguments);
    }

    /**
     * Confirmations and errors added with Contao\Message, printed at the top of the screen.
     */
    protected function messages(): string
    {
        return (string) $this->framework->getAdapter(Message::class)->generate();
    }

    protected function userName(int $id): string
    {
        return $this->userNames[$id] ??= (string) ($this->framework->getAdapter(UserModel::class)->findById($id)->name ?? '#' . $id);
    }
}
