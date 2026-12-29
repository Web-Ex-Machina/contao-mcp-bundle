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

class ArticleTarget extends AbstractTarget
{
    public function getType(): string
    {
        return 'article';
    }

    public function getTable(): string
    {
        return 'tl_article';
    }

    public function normalize(string $id, string $field, string $value): string
    {
        // The teaser is rich text
        return $field === 'teaser' ? ContentTarget::cleanHtml($this->framework, $value) : $this->plain($value, $field);
    }

    public function getRootPageId(string $id): int|null
    {
        $article = $this->row($id);

        return $article ? $this->rootOfPage((int) $article['pid']) : null;
    }

    protected function row(string $id): array|null
    {
        return $this->reader->article((int) $id);
    }
}
