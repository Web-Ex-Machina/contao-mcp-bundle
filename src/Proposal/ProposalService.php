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

use Contao\CoreBundle\Framework\ContaoFramework;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Tool\ToolException;

class ProposalService
{
    /**
     * @var array<string, ProposalTargetInterface>
     */
    private array $targets = [];

    /**
     * @param iterable<ProposalTargetInterface> $targets
     */
    public function __construct(
        #[AutowireIterator('contao_mcp.proposal_target')]
        iterable $targets,
        private readonly ContaoFramework $framework,
    ) {
        foreach ($targets as $target) {
            $this->targets[$target->getType()] = $target;
        }
    }

    /**
     * @return list<string>
     */
    public function getTargetTypes(): array
    {
        return array_keys($this->targets);
    }

    public function getTarget(string $type): ProposalTargetInterface|null
    {
        return $this->targets[$type] ?? null;
    }

    /**
     * Stores a pending proposal for the token's user. Never changes the content itself.
     *
     * @throws ToolException
     */
    public function propose(McpTokenModel $token, string $type, string $id, string $field, string|null $language, string $value, string|null $reason): McpProposalModel
    {
        $target = $this->targets[$type] ?? throw new ToolException(\sprintf('Unknown target "%s". Use one of: %s.', $type, implode(', ', $this->getTargetTypes())));

        if (! \in_array($field, $target->getAllowedFields(), true)) {
            throw new ToolException(\sprintf('Field "%s" cannot be changed on a %s. Allowed: %s.', $field, $type, implode(', ', $target->getAllowedFields())));
        }

        if ($target->requiresLanguage() && ! $language) {
            throw new ToolException(\sprintf('A language is required for %s meta data.', $type));
        }

        $language = $target->requiresLanguage() ? (string) $language : '';
        $old = $target->readValue($id, $field, $language);

        if ($old === null) {
            throw new ToolException(\sprintf('%s %s not found or not accessible.', $type, $id));
        }

        if (! $target->canEdit($id, $field)) {
            throw new ToolException(\sprintf('You may not change "%s" of %s %s.', $field, $type, $id));
        }

        $new = $target->normalize($id, $field, $value);

        if ($new === $old) {
            throw new ToolException('The proposed value is the current value.');
        }

        // A new proposal replaces the same user's pending one; proposals of other users stay
        $proposal = $this->framework->getAdapter(McpProposalModel::class)->findOneBy(
            ['user=?', 'target_type=?', 'target_id=?', 'field=?', 'language=?', 'status=?'],
            [(int) $token->pid, $type, $id, $field, $language, ProposalStatus::Pending->value],
        ) ?? $this->framework->createInstance(McpProposalModel::class);

        $proposal->tstamp = time();
        $proposal->token = (int) $token->id;
        $proposal->user = (int) $token->pid;
        $proposal->target_type = $type;
        $proposal->target_table = $target->getTable();
        $proposal->target_id = $id;
        $proposal->field = $field;
        $proposal->language = $language;
        $proposal->old_value = $old;
        $proposal->new_value = $new;
        $proposal->reason = $reason;
        $proposal->status = ProposalStatus::Pending->value;
        $proposal->save();

        return $proposal;
    }
}
