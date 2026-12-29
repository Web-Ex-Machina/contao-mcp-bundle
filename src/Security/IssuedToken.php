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

use WebExMachina\McpBundle\Model\McpTokenModel;

/**
 * A freshly created token. The plain value exists only here: it is shown once,
 * never stored.
 */
final readonly class IssuedToken
{
    public function __construct(
        public string $plain,
        public McpTokenModel $model,
    ) {
    }
}
