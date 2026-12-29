<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Proposal;

use Contao\DataContainer;

/**
 * Minimal data container handed to save_callbacks when an approved proposal is applied.
 *
 * @internal
 */
class ApplyDataContainer extends DataContainer
{
    /**
     * @param array<string, mixed> $record
     */
    public function __construct(
        string $table,
        int $id,
        string $field,
        mixed $value,
        private readonly array $record
    ) {
        // No parent constructor: it would boot the back end user and the request
        $this->strTable = $table;
        $this->intId = $id;
        $this->strField = $field;
        $this->varValue = $value;
        $this->objActiveRecord = (object) $record;
    }

    public function getCurrentRecord(int|string|null $id = null, string|null $table = null): array|null
    {
        return $id === null || (int) $id === $this->intId ? $this->record : parent::getCurrentRecord($id, $table);
    }

    public function getPalette(): string
    {
        return '';
    }

    protected function save($varValue): void
    {
    }
}
