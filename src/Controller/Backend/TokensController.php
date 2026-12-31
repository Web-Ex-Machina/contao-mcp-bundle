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
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Message;
use Contao\StringUtil;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\McpAccess;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Tool\McpToolInterface;

#[Route('%contao.backend.route_prefix%/mcp/tokens', name: self::ROUTE, defaults: ['_scope' => 'backend'])]
class TokensController extends AbstractMcpController
{
    public const ROUTE = 'contao_mcp_tokens';

    private const array SCOPES = [McpToolInterface::SCOPE_READ, McpToolInterface::SCOPE_PROPOSE, McpToolInterface::SCOPE_APPROVE];

    public function __construct(
        private readonly TokenManager $tokenManager,
        ContaoFramework $framework,
        #[Autowire(service: 'contao.csrf.token_manager')]
        CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire(param: 'contao.csrf_token_name')]
        string $csrfTokenName,
    ) {
        parent::__construct($framework, $csrfTokenManager, $csrfTokenName);
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->backendUser(McpAccess::canUse(...));
        $newToken = null;

        if ($request->isMethod('POST')) {
            $this->checkRequestToken($request);

            if ($request->request->get('action') === 'revoke') {
                $this->revoke((int) $request->request->get('id'), $user);

                return new RedirectResponse($request->getUri(), Response::HTTP_SEE_OTHER);
            }

            // Rendered right away, never stored: the plain token is shown this once only
            $newToken = $this->create($request, $user);
        }

        $adapter = $this->framework->getAdapter(McpTokenModel::class);
        $tokens = $user->admin ? $adapter->findAll(['order' => 'tstamp DESC']) : $adapter->findBy(['pid=?'], [(int) $user->id], ['order' => 'tstamp DESC']);

        $rows = [];

        foreach ($tokens ?? [] as $token) {
            $rows[] = [
                'id' => (int) $token->id,
                'name' => (string) $token->name,
                'prefix' => TokenManager::PREFIX . $token->token_prefix . '…',
                'scopes' => StringUtil::deserialize($token->scopes, true),
                'user' => $this->userName((int) $token->pid),
                'expires' => $token->expires_at ? (int) $token->expires_at : null,
                'lastUsed' => (int) $token->last_used_at ?: null,
            ];
        }

        return $this->render('@Contao/mcp/tokens.html.twig', [
            'title' => $this->trans('tokens'),
            'headline' => $this->trans('tokens'),
            'tokens' => $rows,
            'newToken' => $newToken,
            'isAdmin' => (bool) $user->admin,
            'scopes' => $this->offeredScopes($user),
            'requestToken' => $this->requestToken(),
            'messages' => $this->messages(),
        ]);
    }

    private function create(Request $request, BackendUser $user): string
    {
        $name = trim((string) $request->request->get('name')) ?: 'MCP token';

        // Read access is the base of every token
        $scopes = array_values(array_unique([McpToolInterface::SCOPE_READ, ...array_intersect($this->offeredScopes($user), $request->request->all('scopes'))]));

        $expires = (string) $request->request->get('expires');
        $expiresAt = $expires !== '' && false !== ($time = strtotime($expires . ' 23:59:59')) ? $time : null;

        $issued = $this->tokenManager->issue((int) $user->id, $name, $scopes, $expiresAt);

        return $issued->plain;
    }

    /**
     * @return list<string>
     */
    private function offeredScopes(BackendUser $user): array
    {
        // Approving from the chat acts as the user, so only reviewers may grant it
        return McpAccess::canReview($user)
            ? self::SCOPES
            : array_values(array_diff(self::SCOPES, [McpToolInterface::SCOPE_APPROVE]));
    }

    private function revoke(int $id, BackendUser $user): void
    {
        $token = $this->framework->getAdapter(McpTokenModel::class)->findById($id);

        if (! $token instanceof McpTokenModel) {
            $this->framework->getAdapter(Message::class)->addError($this->trans('token_not_found'));

            return;
        }

        if (! $user->admin && (int) $token->pid !== (int) $user->id) {
            throw new AccessDeniedException('This token belongs to another user.');
        }

        $this->tokenManager->revoke($token);
        $this->framework->getAdapter(Message::class)->addConfirmation($this->trans('token_revoked'));
    }
}
