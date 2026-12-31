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
use WebExMachina\McpBundle\Proposal\Creation\CreationTargetInterface;
use WebExMachina\McpBundle\Tool\ToolException;

/**
 * Creation proposals: a new page, article or text element under an existing record or
 * under another pending creation proposal. Nothing is inserted before approval.
 */
class CreationService
{
    /**
     * @var array<string, CreationTargetInterface>
     */
    private array $targets = [];

    /**
     * @param iterable<CreationTargetInterface> $targets
     */
    public function __construct(
        #[AutowireIterator('contao_mcp.creation_target')]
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
    public function getTypes(): array
    {
        return array_keys($this->targets);
    }

    public function getTarget(string $type): CreationTargetInterface|null
    {
        return $this->targets[$type] ?? null;
    }

    /**
     * Stores a pending creation proposal for the token's user, under an existing record
     * ($parent) or under one of the user's pending creations ($parentProposal).
     *
     * @param array<string, mixed> $fields
     *
     * @throws ToolException
     */
    public function propose(McpTokenModel $token, string $type, int|null $parent, int|null $parentProposal, int|null $after, array $fields, string|null $reason): McpProposalModel
    {
        $target = $this->targets[$type] ?? throw new ToolException(\sprintf('Unknown type "%s". Use one of: %s.', $type, implode(', ', $this->getTypes())));

        if (($parent === null) === ($parentProposal === null)) {
            throw new ToolException('Give exactly one of parent (an existing record) and parentProposal (one of your pending creations).');
        }

        $normalized = $target->normalize($this->withoutRemoved($target, $fields));
        $this->check($token, $target, $parent, $parentProposal, $after, $normalized);

        $proposal = $this->framework->createInstance(McpProposalModel::class);
        $proposal->token = (int) $token->id;
        $proposal->user = (int) $token->pid;
        $proposal->action = ProposalAction::Create->value;
        $proposal->target_type = $type;
        $proposal->target_table = $target->getTable();
        $proposal->target_id = $parent === null ? '' : (string) $parent;
        $proposal->parent_proposal = (int) $parentProposal;
        $proposal->field = '';
        $proposal->language = '';
        $proposal->old_value = '';
        $proposal->reason = $reason;

        return $this->store($proposal, $normalized, $after);
    }

    /**
     * Changes one of the user's pending creation proposals: the fields are merged
     * into the stored ones (an optional field sent as "" is removed), $after and
     * $reason replace the stored ones when given. The same checks as a new proposal
     * run again.
     *
     * @param array<string, mixed> $fields
     *
     * @throws ToolException
     */
    public function edit(McpTokenModel $token, int $proposalId, array $fields, int|null $after, string|null $reason): McpProposalModel
    {
        $proposal = $this->framework->getAdapter(McpProposalModel::class)->findById($proposalId);

        if (! $proposal instanceof McpProposalModel || (int) $proposal->user !== (int) $token->pid) {
            throw new ToolException(\sprintf('Proposal %d not found.', $proposalId));
        }

        if ($proposal->action !== ProposalAction::Create->value) {
            throw new ToolException(\sprintf('Proposal %d is not a creation.', $proposalId));
        }

        if ($proposal->status !== ProposalStatus::Pending->value) {
            throw new ToolException(\sprintf('Proposal %d was already reviewed.', $proposalId));
        }

        $target = $this->targets[$proposal->target_type] ?? throw new ToolException(\sprintf('Proposal %d is not a creation.', $proposalId));
        $after ??= $this
            ->after($proposal)
        ;

        $normalized = $target->normalize($this->withoutRemoved($target, array_replace($this->fields($proposal), $fields)));

        // An existing parent wins over the parent proposal it was created from
        $parent = (string) $proposal->target_id === '' ? null : (int) $proposal->target_id;
        $parentProposal = $parent === null ? (int) $proposal->parent_proposal : null;
        $this->check($token, $target, $parent, $parentProposal, $after, $normalized);

        $proposal->token = (int) $token->id;

        if ($reason !== null) {
            $proposal->reason = $reason;
        }

        return $this->store($proposal, $normalized, $after);
    }

    /**
     * Nearest existing record up the parent_proposal chain, null if the chain is broken.
     *
     * @return array{type: string, id: int}|null
     */
    public function anchor(McpProposalModel $proposal): array|null
    {
        $root = $this->rootProposal($proposal);
        $target = $root instanceof McpProposalModel ? $this->targets[$root->target_type] ?? null : null;

        if (! $root instanceof McpProposalModel || ! $target instanceof CreationTargetInterface) {
            return null;
        }

        return ['type' => $target->getParentType(),
            'id' => (int) $root->target_id];
    }

    /**
     * @return array<string, string>
     */
    public function fields(McpProposalModel $proposal): array
    {
        $fields = $this->decode($proposal)['fields'] ?? [];

        return \is_array($fields) ? array_map(strval(...), array_filter($fields, is_scalar(...))) : [];
    }

    public function after(McpProposalModel $proposal): int|null
    {
        $after = $this->decode($proposal)['after'] ?? null;

        return is_numeric($after) ? (int) $after : null;
    }

    /**
     * The checks made when a creation is proposed or edited.
     *
     * @param array<string, string> $fields normalized fields
     *
     * @throws ToolException
     */
    private function check(McpTokenModel $token, CreationTargetInterface $target, int|null $parent, int|null $parentProposal, int|null $after, array $fields): void
    {
        if ($parent !== null) {
            $this->checkParent($target, $parent, $fields);

            if ($after !== null && ! $target->isSibling($parent, $after)) {
                throw new ToolException(\sprintf('%s %d is not directly under %s %d.', ucfirst($target->getType()), $after, $target->getParentType(), $parent));
            }

            return;
        }

        if ($after !== null) {
            throw new ToolException('"after" needs an existing parent: a proposed parent has no children yet.');
        }

        $parentModel = $this->framework->getAdapter(McpProposalModel::class)->findById((int) $parentProposal);

        if (! $parentModel instanceof McpProposalModel || (int) $parentModel->user !== (int) $token->pid) {
            throw new ToolException(\sprintf('Proposal %d not found.', $parentProposal));
        }

        if ($parentModel->action !== ProposalAction::Create->value) {
            throw new ToolException(\sprintf('Proposal %d is not a creation.', $parentProposal));
        }

        if ($parentModel->status !== ProposalStatus::Pending->value) {
            throw new ToolException(\sprintf('Proposal %d is not pending.', $parentProposal));
        }

        if ($parentModel->target_type !== $target->getParentType()) {
            throw new ToolException(\sprintf('Proposal %d creates a %s; a %s goes under a %s.', $parentProposal, $parentModel->target_type, $target->getType(), $target->getParentType()));
        }

        // Only the nearest existing record can be checked now; the full check runs on approval
        $root = $this->rootProposal($parentModel);
        $rootTarget = $root instanceof McpProposalModel ? $this->targets[$root->target_type] ?? null : null;

        if (! $root instanceof McpProposalModel || ! $rootTarget instanceof CreationTargetInterface) {
            throw new ToolException(\sprintf('Proposal %d is not under an existing record.', $parentProposal));
        }

        $this->checkParent($rootTarget, (int) $root->target_id, $this->fields($root));
    }

    /**
     * @param array<string, string> $fields normalized fields
     *
     * @throws ToolException
     */
    private function checkParent(CreationTargetInterface $target, int $parent, array $fields): void
    {
        if ($target->parentRow($parent) === null) {
            throw new ToolException(\sprintf('%s %d not found or not accessible.', ucfirst($target->getParentType()), $parent));
        }

        if (! $target->canCreate($parent, $fields)) {
            throw new ToolException(\sprintf('You may not create a %s under %s %d.', $target->getType(), $target->getParentType(), $parent));
        }
    }

    /**
     * The first proposal up the chain whose parent is an existing record.
     */
    private function rootProposal(McpProposalModel $proposal): McpProposalModel|null
    {
        $adapter = $this->framework->getAdapter(McpProposalModel::class);
        $seen = [];

        while ((string) $proposal->target_id === '') {
            $seen[(int) $proposal->id] = true;
            $parentId = (int) $proposal->parent_proposal;

            if ($parentId <= 0 || isset($seen[$parentId])) {
                return null;
            }

            $parent = $adapter->findById($parentId);

            if (! $parent instanceof McpProposalModel) {
                return null;
            }

            $proposal = $parent;
        }

        return $proposal;
    }

    /**
     * Drops optional fields sent as "": they are removed. A required one stays, for
     * normalize() to refuse.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function withoutRemoved(CreationTargetInterface $target, array $fields): array
    {
        $required = $target->getRequiredFields();

        return array_filter(
            $fields,
            static fn (mixed $value, int|string $field): bool => $value !== '' || \in_array($field, $required, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param array<string, string> $fields normalized fields
     */
    private function store(McpProposalModel $proposal, array $fields, int|null $after): McpProposalModel
    {
        $proposal->tstamp = time();
        $proposal->new_value = json_encode(['fields' => $fields,
            'after' => $after], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $proposal->status = ProposalStatus::Pending->value;
        $proposal->save();

        return $proposal;
    }

    /**
     * @return array<mixed>
     */
    private function decode(McpProposalModel $proposal): array
    {
        $data = json_decode((string) $proposal->new_value, true);

        return \is_array($data) ? $data : [];
    }
}
