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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Something a proposal can change. Other bundles add targets (e.g. products) by
 * implementing this interface.
 *
 * Every method acts for the user logged in by UserContext.
 */
#[AutoconfigureTag('contao_mcp.proposal_target')]
interface ProposalTargetInterface
{
    /**
     * Name used by the AI, e.g. "page".
     */
    public function getType(): string;

    public function getTable(): string;

    /**
     * @return list<string>
     */
    public function getAllowedFields(): array;

    /**
     * Whether proposals need a language (e.g. file meta data).
     */
    public function requiresLanguage(): bool;

    /**
     * The record's own ID for an ID sent by the AI, or null if the record does not exist.
     */
    public function canonicalId(string $id): string|null;

    /**
     * Current stored value, or null if the record does not exist.
     */
    public function readValue(string $id, string $field, string $language): string|null;

    /**
     * Whether the logged in user may edit the field; with $value (normalized),
     * whether they may change it to that value.
     */
    public function canEdit(string $id, string $field, string|null $value = null): bool;

    /**
     * Turns the value sent by the AI into the value to store (cleaned, serialized…).
     */
    public function normalize(string $id, string $field, string $value): string;

    /**
     * Root page (site) of the record, or null if it belongs to no site (files, news…).
     */
    public function getRootPageId(string $id): int|null;

    /**
     * Writes an approved value. Only ProposalService::approve() calls this.
     */
    public function apply(string $id, string $field, string $language, string $value): void;
}
