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

use Contao\CoreBundle\Framework\ContaoFramework;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\UserContext;

class ListProposalsTool implements McpToolInterface
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly UserContext $userContext,
    ) {
    }

    public function getName(): string
    {
        return 'list_proposals';
    }

    public function getDescription(): string
    {
        return 'Lists the proposals made with this account and their review status (pending, approved, rejected, conflict, withdrawn). Creation proposals have action "create", the proposal they are placed under (parentProposal) and, once approved, the ID of the created record (createdId).';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => [
                    'type' => 'string',
                    'enum' => array_column(ProposalStatus::cases(), 'value'),
                ],
            ],
        ];
    }

    public function getScope(): string
    {
        return self::SCOPE_READ;
    }

    public function execute(array $arguments): array
    {
        $columns = ['user=?'];
        $values = [(int) $this->userContext->current()->pid];

        if (isset($arguments['status'])) {
            $status = ProposalStatus::tryFrom((string) $arguments['status']) ?? throw new ToolException('Unknown status.');
            $columns[] = 'status=?';
            $values[] = $status->value;
        }

        $proposals = [];

        foreach ($this->framework->getAdapter(McpProposalModel::class)->findBy($columns, $values, ['order' => 'tstamp DESC',
            'limit' => 200]) ?? [] as $proposal) {
            $proposals[] = [
                'id' => (int) $proposal->id,
                'action' => (string) $proposal->action,
                'parentProposal' => (int) $proposal->parent_proposal,
                'createdId' => (int) $proposal->created_id,
                'target' => (string) $proposal->target_type,
                'targetId' => (string) $proposal->target_id,
                'field' => (string) $proposal->field,
                'language' => (string) $proposal->language,
                'oldValue' => (string) $proposal->old_value,
                'newValue' => (string) $proposal->new_value,
                'reason' => $proposal->reason,
                'status' => (string) $proposal->status,
                'date' => date(DATE_ATOM, (int) $proposal->tstamp),
            ];
        }

        return ['proposals' => $proposals];
    }
}
