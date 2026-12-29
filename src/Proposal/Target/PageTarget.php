<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Proposal\Target;

class PageTarget extends AbstractTarget
{
    public function getType(): string
    {
        return 'page';
    }

    public function getTable(): string
    {
        return 'tl_page';
    }

    public function getRootPageId(string $id): int|null
    {
        return $this->rootOfPage((int) $id);
    }

    protected function row(string $id): array|null
    {
        return $this->reader->page((int) $id);
    }
}
