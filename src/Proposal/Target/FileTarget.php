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

use Contao\StringUtil;

/**
 * Meta data (title, alt, caption) of a file, per language. The ID is the file UUID.
 */
class FileTarget extends AbstractTarget
{
    public function getType(): string
    {
        return 'file';
    }

    public function getTable(): string
    {
        return 'tl_files';
    }

    public function requiresLanguage(): bool
    {
        return true;
    }

    public function canonicalId(string $id): string|null
    {
        $row = $this->row($id);

        return $row === null ? null : (string) $row['uuid'];
    }

    public function readValue(string $id, string $field, string $language): string|null
    {
        $row = $this->row($id);

        if ($row === null) {
            return null;
        }

        return (string) (StringUtil::deserialize($row['meta'] ?? null, true)[$language][$field] ?? '');
    }

    /**
     * The file rights do not depend on the value.
     */
    public function canEdit(string $id, string $field, string|null $value = null): bool
    {
        $row = $this->row($id);

        return $row !== null && $this->permissions->canEditFile((string) $row['path']);
    }

    protected function column(string $field): string
    {
        return 'meta';
    }

    /**
     * Changes one language of the meta data and keeps the others.
     */
    protected function storedValue(array $row, string $field, string $language, string $value): string
    {
        $meta = StringUtil::deserialize($row['meta'] ?? null, true);
        $meta[$language][$field] = $value;

        return serialize($meta);
    }

    protected function row(string $id): array|null
    {
        return $this->reader->file($id);
    }
}
