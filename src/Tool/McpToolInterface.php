<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tool;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One MCP tool. Other bundles add tools by implementing this interface.
 */
#[AutoconfigureTag('contao_mcp.tool')]
interface McpToolInterface
{
    public const SCOPE_READ = 'read';

    public const SCOPE_PROPOSE = 'propose';

    public const SCOPE_APPROVE = 'approve';

    public function getName(): string;

    public function getDescription(): string;

    /**
     * @return array<string, mixed> JSON schema of the arguments
     */
    public function getInputSchema(): array;

    /**
     * The token scope needed to see and call this tool: SCOPE_READ,
     * SCOPE_PROPOSE or SCOPE_APPROVE.
     */
    public function getScope(): string;

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     *
     * @throws ToolException with a message meant for the AI
     */
    public function execute(array $arguments): array;
}
