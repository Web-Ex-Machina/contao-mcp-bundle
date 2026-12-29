<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Controller;

use Contao\BackendUser;
use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use WebExMachina\McpBundle\Mcp\AllowedHosts;
use WebExMachina\McpBundle\Mcp\ServerFactory;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Security\UserContext;

/**
 * MCP over HTTP for remote AIs. Off until an admin enables it in the settings.
 *
 * No Contao scope on purpose: no firewall redirects to a login page, the bearer
 * token is checked here.
 */
#[Route('/mcp', name: 'contao_mcp', defaults: ['_stateless' => true], methods: ['GET', 'POST', 'DELETE', 'OPTIONS'])]
class McpController
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly TokenManager $tokenManager,
        private readonly UserContext $userContext,
        private readonly ServerFactory $serverFactory,
        private readonly AllowedHosts $allowedHosts,
        #[Autowire(service: 'limiter.contao_mcp_ip')]
        private readonly RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.contao_mcp_token')]
        private readonly RateLimiterFactoryInterface $tokenLimiter,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $this->framework->initialize();

        if (! $this->framework->getAdapter(Config::class)->get('mcpHttpEnabled')) {
            return new Response('Not Found', Response::HTTP_NOT_FOUND);
        }

        if (! $this->ipLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return new Response('Too Many Requests', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $authorization = (string) $request->headers->get('Authorization');
        $token = str_starts_with($authorization, 'Bearer ') ? $this->tokenManager->authenticate(substr($authorization, 7)) : null;

        // Logs the token's user in; refused when the user lost the "Use MCP" right
        if (! $token instanceof McpTokenModel || ! $this->userContext->login($token) instanceof BackendUser) {
            return new Response('Unauthorized', Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        if (! $this->tokenLimiter->create((string) $token->id)->consume()->isAccepted()) {
            return new Response('Too Many Requests', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $psr17 = new Psr17Factory();
        $transport = new StreamableHttpTransport(
            (new PsrHttpFactory($psr17, $psr17, $psr17, $psr17))->createRequest($request),
            $psr17,
            $psr17,
            null,
            [new CorsMiddleware(), new DnsRebindingProtectionMiddleware($this->allowedHosts->list($request->getHost()))],
        );

        $response = $this->serverFactory->create($token)->build()->run($transport);

        return (new HttpFoundationFactory())->createResponse($response);
    }
}
