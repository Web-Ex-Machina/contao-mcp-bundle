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

/**
 * The two MCP permissions of back end users and groups (field "mcp").
 */
final class McpAccess
{
    public static function canUse(BackendUser $user): bool
    {
        return $user->admin || $user->hasAccess('use', 'mcp');
    }

    public static function canReview(BackendUser $user): bool
    {
        return $user->admin || $user->hasAccess('review', 'mcp');
    }
}
