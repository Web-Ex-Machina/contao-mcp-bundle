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

use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DcaLoader;
use Contao\PageModel;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Proposal\Target\AbstractTarget;
use WebExMachina\McpBundle\Proposal\Target\ContentTarget;
use WebExMachina\McpBundle\Security\Permissions;
use WebExMachina\McpBundle\Tool\ToolException;

abstract class AbstractCreationTarget implements CreationTargetInterface
{
    /**
     * Sorting step between siblings, as in the back office.
     */
    private const int SORTING_STEP = 128;

    /**
     * @param array<string, list<string>> $fields Allowed fields per target type (bundle config contao_mcp.create_fields)
     */
    public function __construct(
        protected readonly ContentReader $reader,
        protected readonly Permissions $permissions,
        protected readonly ContaoFramework $framework,
        protected readonly Connection $connection,
        #[Autowire(service: 'contao.cache.tag_manager')]
        private readonly CacheTagManager $cacheTagManager,
        #[Autowire(param: 'contao_mcp.create_fields')]
        private readonly array $fields,
    ) {
    }

    public function getAllowedFields(): array
    {
        return $this->fields[$this->getType()] ?? [];
    }

    public function normalize(array $fields): array
    {
        $allowed = $this->getAllowedFields();
        $normalized = [];

        foreach ($fields as $field => $value) {
            if (! \in_array($field, $allowed, true)) {
                throw new ToolException(\sprintf('Unknown field "%s". Allowed fields: %s.', $field, implode(', ', $allowed)));
            }

            if (! \is_scalar($value)) {
                throw new ToolException(\sprintf('Field "%s" must be a string.', $field));
            }

            $normalized[$field] = $this->normalizeValue($field, (string) $value);
        }

        foreach ($this->getRequiredFields() as $field) {
            if (($normalized[$field] ?? '') === '') {
                throw new ToolException(\sprintf('Field "%s" is required.', $field));
            }
        }

        return $normalized;
    }

    public function wrongParentKind(int $parentId): string|null
    {
        return null;
    }

    public function isSibling(int $parentId, int $siblingId): bool
    {
        return \in_array($siblingId, array_column($this->siblings($parentId), 'id'), false);
    }

    /**
     * The row carries a sorting, as DC_Table's does: Contao's PagePermissionVoter
     * takes a CreateAction without one for a copy and checks other rights.
     */
    public function canCreate(int $parentId, array $fields): bool
    {
        return $this->permissions->canCreate($this->getTable(), ['sorting' => $this->lastSorting($parentId)] + $this->newRow($parentId, $fields));
    }

    /**
     * A page or an article: as if created under the anchor page.
     */
    public function canCreateUnderProposal(int $anchorPageId, array $fields): bool
    {
        return $this->canCreate($anchorPageId, $fields);
    }

    /**
     * Sorting, insert, alias, new version and cache invalidation in one transaction:
     * like a new record saved in the back office.
     */
    public function insert(int $parentId, int|null $after, array $fields, int $authorId, bool $publish = false): int
    {
        $table = $this->getTable();

        $this->framework->createInstance(DcaLoader::class, [$table])->load();
        $this->connection->beginTransaction();

        try {
            $row = $this->insertedRow($parentId, $fields, $authorId) + $this->dcaDefaults($table);
            $row['sorting'] = $this->sortingAfter($parentId, $after);
            $row['tstamp'] = time();

            if ($publish) {
                $row = $this->publishedRow($row);
            }

            $this->connection->insert($table, $row);
            $id = (int) $this->connection->lastInsertId();
            $this->afterInsert($id, ['id' => $id] + $row, $fields);

            $versions = $this->framework->createInstance(Versions::class, [$table, $id]);
            $versions->initialize();
            $versions->create();

            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }

        $this->cacheTagManager->invalidateTags([\sprintf('contao.db.%s.%d', $this->parentTable(), $parentId)]);

        return $id;
    }

    /**
     * The row to insert, without sorting and tstamp.
     *
     * @param array<string, string> $fields normalized fields
     *
     * @return array<string, mixed>
     */
    abstract protected function newRow(int $parentId, array $fields): array;

    /**
     * Value to store for a field sent by the AI.
     */
    protected function normalizeValue(string $field, string $value): string
    {
        return $this->plain($value, $field);
    }

    /**
     * The row to insert for the reviewer who approves.
     *
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    protected function insertedRow(int $parentId, array $fields, int $authorId): array
    {
        return $this->newRow($parentId, $fields);
    }

    /**
     * The row to insert when asked to publish: unchanged unless the kind is
     * inserted hidden.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    protected function publishedRow(array $row): array
    {
        return $row;
    }

    /**
     * Runs inside the insert transaction, once the record exists.
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $fields
     */
    protected function afterInsert(int $id, array $row, array $fields): void
    {
    }

    /**
     * Columns shared by the siblings of a new record (besides the type's table).
     *
     * @return array<string, int|string>
     */
    protected function siblingCriteria(int $parentId): array
    {
        return ['pid' => $parentId];
    }

    protected function parentTable(): string
    {
        return 'tl_' . $this->getParentType();
    }

    protected function plain(string $value, string $field): string
    {
        return AbstractTarget::plainText($this->framework, $this->getTable(), $field, $value);
    }

    protected function cleanHtml(string $value): string
    {
        return ContentTarget::cleanHtml($this->framework, $value);
    }

    protected function rootOfPage(int $pageId): int|null
    {
        $page = $this->framework->getAdapter(PageModel::class)->findWithDetails($pageId);

        return $page instanceof PageModel ? (int) $page->rootId : null;
    }

    /**
     * The DCA defaults of the database fields, as DC_Table::create() applies them. A
     * closure needs the DataContainer of the back office form: skipped.
     *
     * @return array<string, mixed>
     */
    private function dcaDefaults(string $table): array
    {
        $defaults = [];

        foreach ($GLOBALS['TL_DCA'][$table]['fields'] ?? [] as $name => $config) {
            if (! \is_array($config) || ! \array_key_exists('default', $config) || ! isset($config['sql']) || $config['default'] instanceof \Closure) {
                continue;
            }

            $default = $config['default'];
            $defaults[$name] = match (true) {
                \is_array($default) => serialize($default),
                \is_bool($default) => (int) $default,
                default => $default,
            };
        }

        return $defaults;
    }

    /**
     * @return list<array{id: int|string, sorting: int|string}>
     */
    private function siblings(int $parentId): array
    {
        $criteria = $this->siblingCriteria($parentId);
        $where = implode(' AND ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($criteria)));

        /** @var list<array{id: int|string, sorting: int|string}> */
        return $this->connection->fetchAllAssociative(
            \sprintf('SELECT id, sorting FROM %s WHERE %s ORDER BY sorting, id', $this->getTable(), $where),
            array_values($criteria),
        );
    }

    /**
     * Sorting of a record added last, without writing anything.
     */
    private function lastSorting(int $parentId): int
    {
        return self::nextSorting(array_map(static fn (array $sibling): int => (int) $sibling['sorting'], $this->siblings($parentId)));
    }

    /**
     * @param list<int> $sortings
     */
    private static function nextSorting(array $sortings): int
    {
        return ($sortings === [] ? 0 : max($sortings)) + self::SORTING_STEP;
    }

    /**
     * Halfway between the sibling and the next one; siblings renumbered first when
     * there is no gap. Last when there is no such sibling.
     */
    private function sortingAfter(int $parentId, int|null $after): int
    {
        $siblings = $this->siblings($parentId);
        $sortings = array_map(static fn (array $sibling): int => (int) $sibling['sorting'], $siblings);
        $position = $after === null ? false : array_search($after, array_map(static fn (array $sibling): int => (int) $sibling['id'], $siblings), true);

        if ($position === false || ! isset($sortings[$position + 1])) {
            return self::nextSorting($sortings);
        }

        if ($sortings[$position + 1] - $sortings[$position] > 1) {
            return intdiv($sortings[$position] + $sortings[$position + 1], 2);
        }

        foreach ($siblings as $index => $sibling) {
            $sorting = ($index + 1) * self::SORTING_STEP;

            if ($sorting !== $sortings[$index]) {
                $this->connection->update($this->getTable(), ['sorting' => $sorting], ['id' => (int) $sibling['id']]);
            }
        }

        return ($position + 1) * self::SORTING_STEP + intdiv(self::SORTING_STEP, 2);
    }
}
