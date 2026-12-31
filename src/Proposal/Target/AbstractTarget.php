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

use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DcaLoader;
use Contao\Input;
use Contao\InputEncodingMode;
use Contao\PageModel;
use Contao\System;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Proposal\ApplyDataContainer;
use WebExMachina\McpBundle\Proposal\ProposalTargetInterface;
use WebExMachina\McpBundle\Security\Permissions;

abstract class AbstractTarget implements ProposalTargetInterface
{
    /**
     * @param array<string, list<string>> $fields Allowed fields per target type (bundle config contao_mcp.fields)
     */
    public function __construct(
        protected readonly ContentReader $reader,
        protected readonly Permissions $permissions,
        protected readonly ContaoFramework $framework,
        protected readonly Connection $connection,
        #[Autowire(service: 'contao.cache.tag_manager')]
        private readonly CacheTagManager $cacheTagManager,
        #[Autowire(param: 'contao_mcp.fields')]
        private readonly array $fields,
    ) {
    }

    public function getAllowedFields(): array
    {
        return $this->fields[$this->getType()] ?? [];
    }

    public function requiresLanguage(): bool
    {
        return false;
    }

    public function canonicalId(string $id): string|null
    {
        $row = $this->row($id);

        return $row === null ? null : (string) $row['id'];
    }

    public function readValue(string $id, string $field, string $language): string|null
    {
        $row = $this->row($id);

        return $row === null ? null : (string) ($row[$field] ?? '');
    }

    public function canEdit(string $id, string $field, string|null $value = null): bool
    {
        $row = $this->row($id);

        if ($row === null) {
            return false;
        }

        return $this->permissions->canEdit($this->getTable(), $row, $field, $value);
    }

    public function normalize(string $id, string $field, string $value): string
    {
        return $this->plain($value, $field);
    }

    public function getRootPageId(string $id): int|null
    {
        return null;
    }

    /**
     * Versions, save_callbacks, update, new version, cache invalidation: like a save
     * in the back office.
     */
    public function apply(string $id, string $field, string $language, string $value): void
    {
        $row = $this->row($id) ?? throw new \RuntimeException(\sprintf('%s %s no longer exists.', $this->getType(), $id));
        $table = $this->getTable();
        $recordId = (int) $row['id'];
        $column = $this->column($field);

        $this->framework->createInstance(DcaLoader::class, [$table])->load();

        $versions = $this->framework->createInstance(Versions::class, [$table, $recordId]);
        $versions->initialize();

        $stored = $this->storedValue($row, $field, $language, $value);
        $dc = new ApplyDataContainer($table, $recordId, $column, $stored, $row);
        $system = $this->framework->getAdapter(System::class);

        foreach ($GLOBALS['TL_DCA'][$table]['fields'][$column]['save_callback'] ?? [] as $callback) {
            $stored = \is_array($callback) ? $system->importStatic($callback[0])->{$callback[1]}($stored, $dc) : $callback($stored, $dc);
        }

        // The value and its version together: a value written without its proposal
        // marked approved would be a conflict on the next try
        $this->connection->beginTransaction();

        try {
            $this->connection->update($table, [$column => $stored,
                'tstamp' => time()], ['id' => $recordId]);
            $versions->create();
            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }

        $this->cacheTagManager->invalidateTags([\sprintf('contao.db.%s.%d', $table, $recordId)]);
    }

    /**
     * Plain text stored like the back office does: entities decoded first (so
     * "&lt;b&gt;" cannot turn into a tag after strip_tags), tags removed, then
     * encoded with the field's input encoding mode.
     */
    public static function plainText(ContaoFramework $framework, string $table, string $field, string $value): string
    {
        $text = trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $framework->createInstance(DcaLoader::class, [$table])->load();
        $decodeEntities = (bool) ($GLOBALS['TL_DCA'][$table]['fields'][$field]['eval']['decodeEntities'] ?? false);

        return $framework->getAdapter(Input::class)->encodeInput($text, $decodeEntities ? InputEncodingMode::encodeLessThanSign : InputEncodingMode::encodeAll, false);
    }

    /**
     * @return array<string, mixed>|null
     */
    abstract protected function row(string $id): array|null;

    /**
     * Database column that holds the field.
     */
    protected function column(string $field): string
    {
        return $field;
    }

    /**
     * Value to write in the column.
     *
     * @param array<string, mixed> $row
     */
    protected function storedValue(array $row, string $field, string $language, string $value): string
    {
        return $value;
    }

    protected function rootOfPage(int $pageId): int|null
    {
        $page = $this->framework->getAdapter(PageModel::class)->findWithDetails($pageId);

        return $page instanceof PageModel ? (int) $page->rootId : null;
    }

    protected function plain(string $value, string $field): string
    {
        return self::plainText($this->framework, $this->getTable(), $field, $value);
    }
}
