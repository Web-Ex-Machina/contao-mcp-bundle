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

use Contao\System;
use WebExMachina\McpBundle\Proposal\ApplyDataContainer;

/**
 * A regular page, unpublished unless approved with publish by a user who may
 * publish it, under a page or a root page.
 */
class PageCreation extends AbstractCreationTarget
{
    public function getType(): string
    {
        return 'page';
    }

    public function getTable(): string
    {
        return 'tl_page';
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

        return $page !== null && $this->permissions->canRead('tl_page', $page) ? $page : null;
    }

    public function getRootPageId(int $parentId): int|null
    {
        return $this->rootOfPage($parentId);
    }

    protected function newRow(int $parentId, array $fields): array
    {
        return ['pid' => $parentId,
            'type' => 'regular',
            'published' => 0] + $fields;
    }

    /**
     * Published in the insert itself, if the user may edit "published" of this row.
     */
    protected function publishedRow(array $row): array
    {
        return ['published' => $this->permissions->canEdit('tl_page', $row, 'published') ? 1 : 0] + $row;
    }

    /**
     * The alias save_callbacks (Contao's PageUrlListener among them) need the page in
     * the database: they generate or check the alias with its details.
     */
    protected function afterInsert(int $id, array $row, array $fields): void
    {
        $alias = $fields['alias'] ?? '';
        $dc = new ApplyDataContainer('tl_page', $id, 'alias', $alias, $row);
        $system = $this->framework->getAdapter(System::class);

        foreach ($GLOBALS['TL_DCA']['tl_page']['fields']['alias']['save_callback'] ?? [] as $callback) {
            $alias = \is_array($callback) ? $system->importStatic($callback[0])->{$callback[1]}($alias, $dc) : $callback($alias, $dc);
        }

        $this->connection->update('tl_page', ['alias' => $alias], ['id' => $id]);
    }
}
