<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tool;

use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Security\UserContext;

class ProposeCreateTool implements McpToolInterface
{
    public function __construct(
        private readonly CreationService $creationService,
        private readonly UserContext $userContext,
    ) {
    }

    public function getName(): string
    {
        return 'propose_create';
    }

    public function getDescription(): string
    {
        return 'Proposes a new page, article or text element. Nothing changes on the site: a human approves or rejects the proposal in the Contao back office (or, if the user allows it, in the chat), and only then is the record created. '
            . 'Give "parent" (ID of an existing page, or article for content) or "parentProposal" (ID of your own pending creation, to propose a whole tree); "after" = ID of the sibling to insert after (default last, only with "parent"). '
            . 'Targets and fields: page (title = page name, alias, pageTitle, description; created unpublished, the reviewer publishes), article (title, teaser, inColumn, default main), '
            . 'content (text as HTML, headline, headlineUnit h1-h6; parent is an article). '
            . 'To change one of your pending creations, send "proposal" with the fields to change (only when the user asks).';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'target' => [
                    'type' => 'string',
                    'description' => 'page, article or content',
                ],
                'parent' => [
                    'type' => 'integer',
                    'description' => 'ID of the existing parent: a page (for page and article), an article (for content)',
                ],
                'parentProposal' => [
                    'type' => 'integer',
                    'description' => 'ID of your pending creation proposal to place this one under',
                ],
                'after' => [
                    'type' => 'integer',
                    'description' => 'ID of the existing sibling to insert after, default last',
                ],
                'proposal' => [
                    'type' => 'integer',
                    'description' => 'ID of your pending creation to change, only when the user asks',
                ],
                'fields' => [
                    'type' => 'object',
                    'description' => 'Field values, e.g. {"title": "About us"}',
                ],
                'reason' => [
                    'type' => 'string',
                    'description' => 'Short explanation shown to the reviewer',
                ],
            ],
            'required' => ['fields'],
        ];
    }

    public function getScope(): string
    {
        return self::SCOPE_PROPOSE;
    }

    public function execute(array $arguments): array
    {
        $fields = $arguments['fields'] ?? null;

        // The MCP SDK decodes nested JSON objects as \stdClass
        if ($fields instanceof \stdClass) {
            $fields = (array) $fields;
        }

        if (! \is_array($fields) || $fields === [] || array_is_list($fields)) {
            throw new ToolException('Argument "fields" must be an object with at least one field.');
        }

        $parent = IntegerArgument::optional($arguments, 'parent');
        $parentProposal = IntegerArgument::optional($arguments, 'parentProposal');
        $after = IntegerArgument::optional($arguments, 'after');
        $proposalId = IntegerArgument::optional($arguments, 'proposal');
        $reason = isset($arguments['reason']) && \is_scalar($arguments['reason']) ? (string) $arguments['reason'] : null;
        $token = $this->userContext->current();

        if ($proposalId !== null) {
            foreach (['target', 'parent', 'parentProposal'] as $name) {
                if (isset($arguments[$name])) {
                    throw new ToolException(\sprintf('Argument "%s" cannot be combined with "proposal": withdraw the proposal and propose again to move it.', $name));
                }
            }

            $proposal = $this->creationService->edit($token, $proposalId, $fields, $after, $reason);
        } else {
            if (! isset($arguments['target']) || ! \is_string($arguments['target'])) {
                throw new ToolException('Argument "target" is required: page, article or content.');
            }

            $proposal = $this->creationService->propose($token, $arguments['target'], $parent, $parentProposal, $after, $fields, $reason);
        }

        return [
            'proposalId' => (int) $proposal->id,
            'status' => (string) $proposal->status,
            'fields' => $this->creationService->fields($proposal),
            'parent' => (string) $proposal->target_id === '' ? null : (int) $proposal->target_id,
            'parentProposal' => (int) $proposal->parent_proposal > 0 ? (int) $proposal->parent_proposal : null,
        ];
    }
}
