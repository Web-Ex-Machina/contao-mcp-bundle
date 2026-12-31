<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Mcp;

use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Server;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Tool\McpToolInterface;

/**
 * The only place that builds an SDK server: keeps SDK types out of the rest of
 * the bundle.
 */
class ServerFactory
{
    public const INSTRUCTIONS = 'Read tools show this Contao site. Changes are proposals: a human approves them in the back office or, if the user allows it, in the chat.';

    public const APPROVE_INSTRUCTIONS = "With approve_proposals and reject_proposals: list what will change and call them only after the user's explicit yes in the chat.";

    /**
     * @param iterable<McpToolInterface> $tools
     */
    public function __construct(
        #[AutowireIterator('contao_mcp.tool')]
        private readonly iterable $tools,
        private readonly TokenManager $tokenManager,
        #[Autowire(service: 'monolog.logger.contao.general')]
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'contao_mcp.version')]
        private readonly string $version,
    ) {
    }

    public function create(McpTokenModel $token): Builder
    {
        $builder = Server::builder()
            ->setServerInfo('Contao MCP', $this->version)
            ->setInstructions($this->tokenManager->hasScope($token, McpToolInterface::SCOPE_APPROVE) ? self::INSTRUCTIONS . ' ' . self::APPROVE_INSTRUCTIONS : self::INSTRUCTIONS)
        ;

        foreach ($this->tools as $tool) {
            if (! $this->tokenManager->hasScope($token, $tool->getScope())) {
                continue;
            }

            $builder->add(
                new Tool($tool->getName(), null, $tool->getInputSchema(), $tool->getDescription(), $this->annotations($tool->getScope())),
                new ToolHandler($tool, $token, $this->logger),
            );
        }

        return $builder;
    }

    private function annotations(string $scope): ToolAnnotations|null
    {
        return match ($scope) {
            McpToolInterface::SCOPE_READ => new ToolAnnotations(readOnlyHint: true),
            McpToolInterface::SCOPE_PROPOSE => new ToolAnnotations(readOnlyHint: false, destructiveHint: false),
            McpToolInterface::SCOPE_APPROVE => new ToolAnnotations(readOnlyHint: false, destructiveHint: true),
            default => null,
        };
    }
}
