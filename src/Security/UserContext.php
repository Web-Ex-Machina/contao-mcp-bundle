<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Security;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\UserModel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use WebExMachina\McpBundle\Model\McpTokenModel;

/**
 * Logs the token's back end user in for the current request or process, so
 * Contao's own permission checks apply.
 */
class UserContext
{
    private McpTokenModel|null $token = null;

    private BackendUser|null $user = null;

    /**
     * @param UserProviderInterface<UserInterface> $backendUserProvider
     */
    public function __construct(
        private readonly ContaoFramework $framework,
        #[Autowire(service: 'contao.security.backend_user_provider')]
        private readonly UserProviderInterface $backendUserProvider,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * Returns null if the user no longer has the "Use MCP" right: removing the right
     * stops their tokens.
     */
    public function login(McpTokenModel $token): BackendUser|null
    {
        $model = $this->framework->getAdapter(UserModel::class)->findById((int) $token->pid);

        if (! $model instanceof UserModel) {
            throw new \RuntimeException(\sprintf('User ID %d of MCP token ID %d not found.', $token->pid, $token->id));
        }

        $user = $this->backendUserProvider->loadUserByIdentifier((string) $model->username);

        if (! $user instanceof BackendUser) {
            throw new \RuntimeException('MCP tokens belong to back end users only.');
        }

        if (! McpAccess::canUse($user)) {
            return null;
        }

        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'contao_backend', $user->getRoles()));
        $this->token = $token;
        $this->user = $user;

        return $user;
    }

    public function current(): McpTokenModel
    {
        return $this->token ?? throw new \LogicException('No MCP token is logged in.');
    }

    /**
     * The back end user the current token logged in.
     */
    public function user(): BackendUser
    {
        return $this->user ?? throw new \LogicException('No MCP token is logged in.');
    }
}
