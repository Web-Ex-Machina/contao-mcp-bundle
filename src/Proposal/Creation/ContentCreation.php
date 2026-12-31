<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Proposal\Creation;

use WebExMachina\McpBundle\Tool\ToolException;

/**
 * A published text element (headline and HTML text) in an article.
 */
class ContentCreation extends AbstractCreationTarget
{
    private const array HEADLINE_UNITS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    public function getType(): string
    {
        return 'content';
    }

    public function getTable(): string
    {
        return 'tl_content';
    }

    public function getParentType(): string
    {
        return 'article';
    }

    public function getRequiredFields(): array
    {
        return ['text'];
    }

    public function parentRow(int $parentId): array|null
    {
        $article = $this->reader->article($parentId);

        return $article !== null && $this->permissions->canRead('tl_article', $article) ? $article : null;
    }

    /**
     * The article is not there to check: the article module and the text element type.
     */
    public function canCreateUnderProposal(int $anchorPageId, array $fields): bool
    {
        return $this->permissions->canAccessModule('article') && $this->permissions->canAccessElementType('text');
    }

    public function getRootPageId(int $parentId): int|null
    {
        $article = $this->reader->article($parentId);

        return $article === null ? null : $this->rootOfPage((int) $article['pid']);
    }

    protected function normalizeValue(string $field, string $value): string
    {
        if ($field === 'headlineUnit' && ! \in_array($value, self::HEADLINE_UNITS, true)) {
            throw new ToolException(\sprintf('Field "headlineUnit" must be one of h1–h6, "%s" given.', $value));
        }

        return match ($field) {
            'text' => $this->cleanHtml($value),
            'headlineUnit' => $value,
            default => $this->plain($value, $field),
        };
    }

    protected function newRow(int $parentId, array $fields): array
    {
        $headline = serialize(['unit' => $fields['headlineUnit'] ?? 'h2',
            'value' => $fields['headline'] ?? '']);
        unset($fields['headlineUnit']);

        return ['pid' => $parentId,
            'ptable' => 'tl_article',
            'type' => 'text',
            'invisible' => ''] + ['headline' => $headline] + $fields;
    }

    protected function siblingCriteria(int $parentId): array
    {
        return ['pid' => $parentId,
            'ptable' => 'tl_article'];
    }
}
