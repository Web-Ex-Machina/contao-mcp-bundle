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

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use WebExMachina\McpBundle\Content\ContentReader;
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

    public function readValue(string $id, string $field, string $language): string|null
    {
        $row = $this->row($id);

        return $row === null ? null : (string) ($row[$field] ?? '');
    }

    public function canEdit(string $id, string $field): bool
    {
        $row = $this->row($id);

        return $row !== null && $this->permissions->canEdit($this->getTable(), $row, $field);
    }

    public function normalize(string $id, string $field, string $value): string
    {
        return $this->plain($value);
    }

    /**
     * @return array<string, mixed>|null
     */
    abstract protected function row(string $id): array|null;

    protected function plain(string $value): string
    {
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
