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

/**
 * Some MCP clients send integers as numeric strings.
 */
final class IntegerArgument
{
    /**
     * @param array<string, mixed> $arguments
     *
     * @throws ToolException
     */
    public static function optional(array $arguments, string $name): int|null
    {
        if (! isset($arguments[$name])) {
            return null;
        }

        $value = $arguments[$name];

        if (\is_int($value) || (\is_string($value) && preg_match('/^\d+$/', $value))) {
            return (int) $value;
        }

        throw new ToolException(\sprintf('Argument "%s" must be an integer.', $name));
    }
}
