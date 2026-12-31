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

use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Security\UserContext;

class ProposeChangeTool implements McpToolInterface
{
    public function __construct(
        private readonly ProposalService $proposalService,
        private readonly UserContext $userContext,
    ) {
    }

    public function getName(): string
    {
        return 'propose_change';
    }

    public function getDescription(): string
    {
        return 'Proposes a new value for one field. Nothing changes on the site: a human approves or rejects the proposal in the Contao back office (or, if the user allows it, in the chat). '
            . 'Targets and fields: page (pageTitle = SEO title, description = SEO description), article (title, teaser), '
            . 'content (headline, text as HTML, alt/imageTitle/caption only if overwriteMeta), file (title, alt, caption; needs "language", id = file UUID). '
            . "For a translation, propose on the matching item of the other language's site, or file meta in that language.";
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'target' => [
                    'type' => 'string',
                    'description' => 'page, article, content or file',
                ],
                'id' => [
                    'type' => ['integer', 'string'],
                    'description' => 'Record ID, or file UUID',
                ],
                'field' => ['type' => 'string'],
                'language' => ['type' => 'string',
                    'description' => 'Language code, required for file meta data'],
                'value' => ['type' => 'string'],
                'reason' => ['type' => 'string',
                    'description' => 'Short explanation shown to the reviewer'],
            ],
            'required' => ['target', 'id', 'field', 'value'],
        ];
    }

    public function getScope(): string
    {
        return self::SCOPE_PROPOSE;
    }

    public function execute(array $arguments): array
    {
        foreach (['target', 'id', 'field', 'value'] as $name) {
            if (! isset($arguments[$name]) || ! \is_scalar($arguments[$name])) {
                throw new ToolException('Arguments "target", "id", "field" and "value" are required.');
            }
        }

        $proposal = $this->proposalService->propose(
            $this->userContext->current(),
            (string) $arguments['target'],
            (string) $arguments['id'],
            (string) $arguments['field'],
            isset($arguments['language']) ? (string) $arguments['language'] : null,
            (string) $arguments['value'],
            isset($arguments['reason']) ? (string) $arguments['reason'] : null,
        );

        return [
            'proposalId' => (int) $proposal->id,
            'status' => (string) $proposal->status,
            'oldValue' => (string) $proposal->old_value,
            'newValue' => (string) $proposal->new_value,
        ];
    }
}
