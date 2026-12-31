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

/**
 * A published article in a regular page (not a root page), authored by the reviewer.
 */
class ArticleCreation extends AbstractCreationTarget
{
    public function getType(): string
    {
        return 'article';
    }

    public function getTable(): string
    {
        return 'tl_article';
    }

    public function getParentType(): string
    {
        return 'page';
    }

    public function getRequiredFields(): array
    {
        return ['title'];
    }

    public function parentRow(int $parentId): array|null
    {
        $page = $this->reader->page($parentId);

        return $page !== null && ($page['type'] ?? '') !== 'root' && $this->permissions->canRead('tl_page', $page) ? $page : null;
    }

    public function wrongParentKind(int $parentId): string|null
    {
        $page = $this->reader->page($parentId);

        return $page !== null && ($page['type'] ?? '') === 'root' && $this->permissions->canRead('tl_page', $page)
            ? \sprintf('Page %d is a root page: an article goes on a regular page.', $parentId)
            : null;
    }

    /**
     * The page is not there to check, and an anchor that is a root (or a redirect)
     * page refuses any article in Contao's own check: the article module. The full
     * check runs at approval, against the real page.
     */
    public function canCreateUnderProposal(int $anchorPageId, array $fields): bool
    {
        return $this->permissions->canAccessModule('article');
    }

    public function getRootPageId(int $parentId): int|null
    {
        return $this->rootOfPage($parentId);
    }

    protected function normalizeValue(string $field, string $value): string
    {
        return $field === 'teaser' ? $this->cleanHtml($value) : $this->plain($value, $field);
    }

    protected function newRow(int $parentId, array $fields): array
    {
        return ['pid' => $parentId,
            'published' => '1'] + $fields + ['inColumn' => 'main'];
    }

    protected function insertedRow(int $parentId, array $fields, int $authorId): array
    {
        return ['author' => $authorId] + $this->newRow($parentId, $fields);
    }
}
