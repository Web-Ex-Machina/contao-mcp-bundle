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

use Contao\CoreBundle\Monolog\ContaoContext;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Psr\Log\LoggerInterface;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Tool\McpToolInterface;
use WebExMachina\McpBundle\Tool\ToolException;

/**
 * @internal adapter between our tools and the SDK
 */
final readonly class ToolHandler implements ToolHandlerInterface
{
    public function __construct(
        private McpToolInterface $tool,
        private McpTokenModel $token,
        private LoggerInterface $logger,
    ) {
    }

    public function execute(array $arguments, ClientGateway $gateway): CallToolResult
    {
        try {
            $data = $this->tool->execute($arguments);
        } catch (ToolException $e) {
            $this->log('error');

            return CallToolResult::error([new TextContent($e->getMessage())]);
        }

        $this->log('ok');

        return CallToolResult::success([new TextContent(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))]);
    }

    private function log(string $status): void
    {
        $this->logger->info(
            \sprintf('MCP tool "%s" called by user ID %d with token %s…: %s', $this->tool->getName(), $this->token->pid, $this->token->token_prefix, $status),
            ['contao' => new ContaoContext(__METHOD__, ContaoContext::GENERAL)],
        );
    }
}
