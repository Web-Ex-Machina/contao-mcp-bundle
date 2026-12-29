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

use Contao\StringUtil;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Security\Permissions;

abstract class AbstractReadTool implements McpToolInterface
{
    public function __construct(
        protected readonly ContentReader $reader,
        protected readonly Permissions $permissions,
    ) {
    }

    public function getScope(): string
    {
        return self::SCOPE_READ;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function intArgument(array $arguments, string $name): int
    {
        if (! isset($arguments[$name]) || ! is_numeric($arguments[$name])) {
            throw new ToolException(\sprintf('Argument "%s" must be an integer.', $name));
        }

        return (int) $arguments[$name];
    }

    /**
     * Same message for "missing" and "denied": no leak of what exists.
     *
     * @return array<string, mixed>
     */
    protected function readablePage(int $id): array
    {
        $page = $this->reader->page($id);

        if (! $page || ! $this->permissions->canRead('tl_page', $page)) {
            throw new ToolException(\sprintf('Page %d not found or not accessible.', $id));
        }

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    protected function readableArticle(int $id): array
    {
        $article = $this->reader->article($id);

        if (! $article || ! $this->permissions->canRead('tl_article', $article)) {
            throw new ToolException(\sprintf('Article %d not found or not accessible.', $id));
        }

        return $article;
    }

    /**
     * @return array<string, array{title: string, alt: string, caption: string}>
     */
    protected function fileMeta(mixed $meta): array
    {
        $result = [];

        foreach (StringUtil::deserialize($meta, true) as $language => $values) {
            $result[(string) $language] = [
                'title' => (string) ($values['title'] ?? ''),
                'alt' => (string) ($values['alt'] ?? ''),
                'caption' => (string) ($values['caption'] ?? ''),
            ];
        }

        return $result;
    }
}
