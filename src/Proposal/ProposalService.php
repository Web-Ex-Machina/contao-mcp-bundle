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

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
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
        private readonly CreationService $creations,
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

        // The stored ID is the record's own ("05" and "5" are the same page)
        $id = $target->canonicalId($id) ?? throw new ToolException(\sprintf('%s not found or not accessible.', ucfirst($type)));
        $old = (string) $target->readValue($id, $field, $language);

        $new = $target->normalize($id, $field, $value);

        // With the value: Contao's voters check the edit rights only for a change
        if (! $target->canEdit($id, $field, $new)) {
            throw new ToolException(\sprintf('You may not change "%s" of %s %s.', $field, $type, $id));
        }

        if ($new === $old) {
            throw new ToolException('The proposed value is the current value.');
        }

        // A new proposal replaces the same user's pending one; proposals of other users
        // and creations stay
        $proposal = $this->framework->getAdapter(McpProposalModel::class)->findOneBy(
            ['user=?', 'action=?', 'target_type=?', 'target_id=?', 'field=?', 'language=?', 'status=?'],
            [(int) $token->pid, ProposalAction::Update->value, $type, $id, $field, $language, ProposalStatus::Pending->value],
        ) ?? $this->framework->createInstance(McpProposalModel::class);

        $proposal->tstamp = time();
        $proposal->action = ProposalAction::Update->value;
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

    /**
     * Applies a proposal for the logged in reviewer. Returns Conflict without writing
     * if the live value changed since the proposal was made, unless $force is set.
     *
     * A creation is handed to CreationService::approve() ($editedValue: the edited
     * fields; $force ignored; $withChildren approves its pending children too, each
     * with its edited fields from $descendantFields; $publish inserts a new page
     * published if the reviewer may publish it).
     *
     * @param array<string, mixed>|string|null $editedValue
     * @param array<int, array<string, mixed>> $descendantFields edited fields by proposal ID
     *
     * @throws AccessDeniedException     if the reviewer may not edit the target
     * @throws \LogicException           if already reviewed or the parent is a proposal not approved yet
     * @throws \InvalidArgumentException if the edited value has the wrong kind
     * @throws \RuntimeException         if the target is unknown or the insert fails
     */
    public function approve(McpProposalModel $proposal, BackendUser $reviewer, array|string|null $editedValue = null, bool $force = false, bool $withChildren = false, array $descendantFields = [], bool $publish = false): ProposalStatus
    {
        if ($this->isCreation($proposal)) {
            if (\is_string($editedValue)) {
                throw new \InvalidArgumentException('The edited fields of a creation must be an array.');
            }

            return $this->creations->approve($proposal, $reviewer, $editedValue, $withChildren, $descendantFields, $publish);
        }

        if (\is_array($editedValue)) {
            throw new \InvalidArgumentException('The edited value of a field proposal must be a string.');
        }

        $this->assertReviewable($proposal);

        $target = $this->targets[$proposal->target_type] ?? throw new \RuntimeException(\sprintf('Unknown target "%s".', $proposal->target_type));
        $id = (string) $proposal->target_id;
        $field = (string) $proposal->field;
        $language = (string) $proposal->language;

        $new = $editedValue === null ? (string) $proposal->new_value : $target->normalize($id, $field, $editedValue);

        // With the value written: Contao's voters check the edit rights only for a change
        if (! $target->canEdit($id, $field, $new)) {
            throw new AccessDeniedException(\sprintf('You may not change "%s" of %s %s.', $field, $proposal->target_type, $id));
        }

        $live = $target->readValue($id, $field, $language);

        // A deleted record cannot be forced
        if ($live === null || ($live !== (string) $proposal->old_value && ! $force)) {
            return $this->review($proposal, $reviewer, ProposalStatus::Conflict);
        }

        $proposal->new_value = $new;
        $target->apply($id, $field, $language, $new);

        return $this->review($proposal, $reviewer, ProposalStatus::Approved);
    }

    /**
     * Rejecting a creation rejects its pending descendants too.
     */
    public function reject(McpProposalModel $proposal, BackendUser $reviewer): void
    {
        if ($this->isCreation($proposal)) {
            $this->creations->reject($proposal, $reviewer);

            return;
        }

        $this->assertReviewable($proposal);
        $this->review($proposal, $reviewer, ProposalStatus::Rejected);
    }

    /**
     * Withdraws one of the token user's pending or conflict proposals, field or
     * creation; a creation takes its pending descendants along. Returns every
     * withdrawn ID.
     *
     * @return list<int>
     *
     * @throws ToolException
     */
    public function withdraw(McpTokenModel $token, int $proposalId, string|null $reason = null): array
    {
        $proposal = $this->framework->getAdapter(McpProposalModel::class)->findById($proposalId);

        if (! $proposal instanceof McpProposalModel || (int) $proposal->user !== (int) $token->pid) {
            throw new ToolException(\sprintf('Proposal %d not found.', $proposalId));
        }

        if ($proposal->status === ProposalStatus::Withdrawn->value) {
            throw new ToolException(\sprintf('Proposal %d was already withdrawn.', $proposalId));
        }

        if (! \in_array($proposal->status, [ProposalStatus::Pending->value, ProposalStatus::Conflict->value], true)) {
            throw new ToolException(\sprintf('Proposal %d was already reviewed.', $proposalId));
        }

        $withdrawn = $this->isCreation($proposal) ? [$proposal, ...$this->creations->descendants((int) $proposal->id)] : [$proposal];

        foreach ($withdrawn as $model) {
            $model->status = ProposalStatus::Withdrawn->value;

            if ($reason !== null && $reason !== '') {
                $stored = (string) $model->reason;
                $model->reason = ($stored === '' ? '' : $stored . "\n") . 'Withdrawn: ' . $reason;
            }

            $model->save();
        }

        return array_map(static fn (McpProposalModel $model): int => (int) $model->id, $withdrawn);
    }

    /**
     * Proposals the logged in reviewer could apply.
     *
     * @param array{status?: string, type?: string, root?: int} $filters
     *
     * @return list<McpProposalModel>
     */
    public function findReviewable(array $filters = []): array
    {
        $columns = [];
        $values = [];

        if (! empty($filters['status'])) {
            $columns[] = 'status=?';
            $values[] = $filters['status'];
        }

        if (! empty($filters['type'])) {
            $columns[] = 'target_type=?';
            $values[] = $filters['type'];
        }

        $adapter = $this->framework->getAdapter(McpProposalModel::class);
        $options = ['order' => 'tstamp DESC',
            'limit' => 500];

        // findBy() needs at least one column
        $found = $columns === [] ? $adapter->findAll($options) : $adapter->findBy($columns, $values, $options);
        $result = [];

        foreach ($found ?? [] as $proposal) {
            if (! $this->canReview($proposal)) {
                continue;
            }

            if (! empty($filters['root']) && $this->getRootPageId($proposal) !== (int) $filters['root']) {
                continue;
            }

            $result[] = $proposal;
        }

        return $result;
    }

    /**
     * The given proposals, if the logged in reviewer could apply them.
     *
     * @param list<int> $ids
     *
     * @return list<McpProposalModel>
     */
    public function findReviewableByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $result = [];

        foreach ($this->framework->getAdapter(McpProposalModel::class)->findMultipleByIds($ids) ?? [] as $proposal) {
            if ($this->canReview($proposal)) {
                $result[] = $proposal;
            }
        }

        return $result;
    }

    /**
     * The proposals sorted so a creation comes after its parent proposal when both
     * are in the list (stable otherwise).
     *
     * @param list<McpProposalModel> $proposals
     *
     * @return list<McpProposalModel>
     */
    public static function parentsFirst(array $proposals): array
    {
        $byId = [];

        foreach ($proposals as $proposal) {
            $byId[(int) $proposal->id] = $proposal;
        }

        $depth = static function (McpProposalModel $proposal) use ($byId): int {
            $depth = 0;
            $seen = [(int) $proposal->id => true];

            while (isset($byId[$parent = (int) $proposal->parent_proposal]) && ! isset($seen[$parent])) {
                $seen[$parent] = true;
                $proposal = $byId[$parent];
                ++$depth;
            }

            return $depth;
        };

        $depths = [];

        foreach ($proposals as $proposal) {
            $depths[(int) $proposal->id] = $depth($proposal);
        }

        // usort() is stable: same depth keeps the given order
        usort($proposals, static fn (McpProposalModel $a, McpProposalModel $b): int => $depths[(int) $a->id] <=> $depths[(int) $b->id]);

        return $proposals;
    }

    private function isCreation(McpProposalModel $proposal): bool
    {
        return $proposal->action === ProposalAction::Create->value;
    }

    /**
     * Whether the logged in reviewer could apply the proposal.
     */
    private function canReview(McpProposalModel $proposal): bool
    {
        if ($this->isCreation($proposal)) {
            return $this->creations->canReview($proposal);
        }

        $target = $this->targets[$proposal->target_type] ?? null;

        return $target instanceof ProposalTargetInterface && $target->canEdit((string) $proposal->target_id, (string) $proposal->field);
    }

    private function getRootPageId(McpProposalModel $proposal): int|null
    {
        if ($this->isCreation($proposal)) {
            return $this->creations->getRootPageId($proposal);
        }

        return ($this->targets[$proposal->target_type] ?? null)?->getRootPageId((string) $proposal->target_id);
    }

    private function assertReviewable(McpProposalModel $proposal): void
    {
        if (! \in_array($proposal->status, [ProposalStatus::Pending->value, ProposalStatus::Conflict->value], true)) {
            throw new \LogicException(\sprintf('Proposal %d was already reviewed.', $proposal->id));
        }
    }

    private function review(McpProposalModel $proposal, BackendUser $reviewer, ProposalStatus $status): ProposalStatus
    {
        $proposal->status = $status->value;
        $proposal->reviewed_by = (int) $reviewer->id;
        $proposal->reviewed_at = time();
        $proposal->save();

        return $status;
    }
}
