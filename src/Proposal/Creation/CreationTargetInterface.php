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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use WebExMachina\McpBundle\Tool\ToolException;

/**
 * A kind of record a creation proposal can insert under a parent.
 *
 * Every method acts for the user logged in by UserContext.
 */
#[AutoconfigureTag('contao_mcp.creation_target')]
interface CreationTargetInterface
{
    /**
     * Name used by the AI: "page", "article" or "content".
     */
    public function getType(): string;

    public function getTable(): string;

    /**
     * Type of the parent record, e.g. "page" for an article.
     */
    public function getParentType(): string;

    /**
     * @return list<string>
     */
    public function getAllowedFields(): array;

    /**
     * @return list<string>
     */
    public function getRequiredFields(): array;

    /**
     * Turns the fields sent by the AI into the values to store (cleaned, encoded).
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, string>
     *
     * @throws ToolException on an unknown field, a missing required one or an invalid value
     */
    public function normalize(array $fields): array;

    /**
     * The parent record if it exists, is readable and of the right kind.
     *
     * @return array<string, mixed>|null
     */
    public function parentRow(int $parentId): array|null;

    /**
     * Why an existing, readable parent cannot take this kind of record (e.g. an
     * article on a root page), null if it can or is missing or unreadable.
     */
    public function wrongParentKind(int $parentId): string|null;

    /**
     * Whether the record is a direct child of the parent, of this kind.
     */
    public function isSibling(int $parentId, int $siblingId): bool;

    /**
     * Whether the user could create this record in the back office.
     *
     * @param array<string, string> $fields normalized fields
     */
    public function canCreate(int $parentId, array $fields): bool;

    /**
     * Whether the user could create this record under a parent that is itself still a
     * proposal: the closest check possible before the parent exists, made against the
     * nearest existing page of the chain.
     *
     * @param array<string, string> $fields normalized fields
     */
    public function canCreateUnderProposal(int $anchorPageId, array $fields): bool;

    /**
     * Root page (site) the new record would belong to.
     */
    public function getRootPageId(int $parentId): int|null;

    /**
     * Inserts the record after the given sibling (last if null or gone) and returns
     * its ID. Only CreationService::approve() calls this.
     *
     * With $publish, a kind inserted hidden (a page) is inserted visible if the
     * logged in user may publish it; the other kinds ignore it.
     *
     * @param array<string, string> $fields normalized fields
     */
    public function insert(int $parentId, int|null $after, array $fields, int $authorId, bool $publish = false): int;
}
