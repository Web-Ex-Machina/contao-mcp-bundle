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

class ListSitesTool extends AbstractReadTool
{
    public function getName(): string
    {
        return 'list_sites';
    }

    public function getDescription(): string
    {
        return 'Lists the websites (root pages) of this Contao installation: one per domain and language.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
        ];
    }

    public function execute(array $arguments): array
    {
        $sites = [];

        foreach ($this->reader->rootPages() as $root) {
            if (! $this->permissions->canRead('tl_page', $root)) {
                continue;
            }

            $sites[] = [
                'id' => (int) $root['id'],
                'title' => (string) $root['title'],
                'dns' => (string) $root['dns'],
                'language' => (string) $root['language'],
                'fallback' => (bool) $root['fallback'],
                'published' => (bool) $root['published'],
            ];
        }

        return ['sites' => $sites];
    }
}
