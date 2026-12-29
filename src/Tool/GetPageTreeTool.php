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

class GetPageTreeTool extends AbstractReadTool
{
    public function getName(): string
    {
        return 'get_page_tree';
    }

    public function getDescription(): string
    {
        return 'Returns the sub pages of a page or site, at every depth unless "depth" is given. "pageTitle" is the SEO title, "title" the page name.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'integer',
                    'description' => 'ID of the parent page or root page',
                ],
                'depth' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Levels to return (default: all)',
                ],
            ],
            'required' => ['id'],
        ];
    }

    public function execute(array $arguments): array
    {
        $id = $this->intArgument($arguments, 'id');
        $this->readablePage($id);

        $depth = isset($arguments['depth']) ? max(1, (int) $arguments['depth']) : null;

        return ['pages' => $this->children($id, $depth)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function children(int $pid, int|null $depth): array
    {
        $pages = [];

        foreach ($this->reader->childPages($pid) as $page) {
            if (! $this->permissions->canRead('tl_page', $page)) {
                continue;
            }

            $pages[] = [
                'id' => (int) $page['id'],
                'pid' => (int) $page['pid'],
                'title' => (string) $page['title'],
                'pageTitle' => (string) $page['pageTitle'],
                'type' => (string) $page['type'],
                'published' => (bool) $page['published'],
                'hidden' => (bool) $page['hide'],
                'children' => $depth === 1 ? [] : $this->children((int) $page['id'], $depth === null ? null : $depth - 1),
            ];
        }

        return $pages;
    }
}
