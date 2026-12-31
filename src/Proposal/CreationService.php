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
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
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
        private readonly Connection $connection,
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

        match ($proposal->status) {
            ProposalStatus::Pending->value => null,
            ProposalStatus::Withdrawn->value => throw new ToolException(\sprintf('Proposal %d was withdrawn.', $proposalId)),
            ProposalStatus::Conflict->value => throw new ToolException(\sprintf('Proposal %d is in conflict and cannot be edited.', $proposalId)),
            default => throw new ToolException(\sprintf('Proposal %d was already reviewed.', $proposalId)),
        };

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
     * Inserts the record for the logged in reviewer: the only place a creation is
     * written. Returns Conflict without inserting if the parent record is gone (no
     * force for creations). Children waiting for this proposal get the new record as
     * their parent; with $withChildren they are approved too, depth first, and one
     * that fails stays pending without undoing this one. With $publish a new page is
     * inserted published if the reviewer may publish it (children too).
     *
     * @param array<string, mixed>|null        $editedFields     merged over the stored fields
     * @param array<int, array<string, mixed>> $descendantFields the same for the children approved with it, by proposal ID
     *
     * @throws AccessDeniedException if the reviewer may not create the record
     * @throws \LogicException       if already reviewed or the parent is a proposal not approved yet
     * @throws ToolException         if the edited fields are invalid
     * @throws \RuntimeException     if the insert fails (nothing stays inserted)
     */
    public function approve(McpProposalModel $proposal, BackendUser $reviewer, array|null $editedFields = null, bool $withChildren = false, array $descendantFields = [], bool $publish = false): ProposalStatus
    {
        if ($proposal->action !== ProposalAction::Create->value) {
            throw new \LogicException(\sprintf('Proposal %d is not a creation.', $proposal->id));
        }

        $this->assertReviewable($proposal);

        $target = $this->targets[$proposal->target_type] ?? throw new \RuntimeException(\sprintf('Unknown type "%s".', $proposal->target_type));

        if ((string) $proposal->target_id === '') {
            throw new \LogicException('Approve the parent first.');
        }

        $parent = (int) $proposal->target_id;

        if ($target->parentRow($parent) === null) {
            return $this->review($proposal, $reviewer, ProposalStatus::Conflict);
        }

        $fields = $this->fields($proposal);
        $after = $this
            ->after($proposal)
        ;

        if ($editedFields !== null) {
            $fields = $target->normalize($this->withoutRemoved($target, array_replace($fields, $editedFields)));
        }

        if (! $target->canCreate($parent, $fields)) {
            throw new AccessDeniedException(\sprintf('You may not create %s under %s %d.', self::withArticle($target->getType()), $target->getParentType(), $parent));
        }

        // Before the claim: a failure here must not leave a row claimed without a record
        $stored = (string) $proposal->new_value;
        $encoded = $this->encode($fields, $after);

        $previousStatus = $this->claim($proposal);
        $proposal->new_value = $encoded;

        try {
            // A sibling deleted since the proposal: insert last
            $proposal->created_id = $target->insert($parent, $after !== null && $target->isSibling($parent, $after) ? $after : null, $fields, (int) $reviewer->id, $publish);
        } catch (\Throwable $exception) {
            $proposal->new_value = $stored;
            $this->connection->executeStatement('UPDATE tl_mcp_proposal SET status = ? WHERE id = ?', [$previousStatus, (int) $proposal->id]);

            // A save_callback or the database may throw anything: callers get a RuntimeException
            throw $exception instanceof \RuntimeException ? $exception : new \RuntimeException($exception->getMessage(), 0, $exception);
        }

        $status = $this->review($proposal, $reviewer, ProposalStatus::Approved);

        // All children first: one that fails below must not leave its siblings
        // without a parent
        $children = $this->children((int) $proposal->id);

        foreach ($children as $child) {
            $child->target_id = (string) $proposal->created_id;
            $child->save();
        }

        if ($withChildren) {
            foreach ($children as $child) {
                try {
                    $this->approve($child, $reviewer, $descendantFields[(int) $child->id] ?? null, true, $descendantFields, $publish);
                } catch (AccessDeniedException|\RuntimeException|\LogicException) {
                    // Stays pending under the new record, approvable on its own
                }
            }
        }

        return $status;
    }

    /**
     * Whether the page an approved page creation inserted is published. Null for the
     * other kinds, before the insert (no created_id), and once the created page has
     * been deleted (neither published nor unpublished).
     */
    public function isPublished(McpProposalModel $proposal): bool|null
    {
        if ($proposal->action !== ProposalAction::Create->value || $proposal->target_type !== 'page' || (int) $proposal->created_id === 0) {
            return null;
        }

        $published = $this->connection->fetchOne('SELECT published FROM tl_page WHERE id = ?', [(int) $proposal->created_id]);

        return $published === false ? null : (bool) $published;
    }

    /**
     * Rejects the creation and every pending descendant: they could never be approved.
     *
     * @throws \LogicException if already reviewed
     */
    public function reject(McpProposalModel $proposal, BackendUser $reviewer): void
    {
        $this->assertReviewable($proposal);
        $this->review($proposal, $reviewer, ProposalStatus::Rejected);

        foreach ($this->descendants((int) $proposal->id) as $descendant) {
            $this->review($descendant, $reviewer, ProposalStatus::Rejected);
        }
    }

    /**
     * Whether the logged in reviewer may create the record under its anchor (the
     * parent record, or the nearest existing one for a chain of proposals).
     */
    public function canReview(McpProposalModel $proposal): bool
    {
        $root = $this->root($proposal);

        return $root !== null && $root[1]->canCreate((int) $root[0]->target_id, $this->fields($root[0]));
    }

    /**
     * Root page (site) of the anchor.
     */
    public function getRootPageId(McpProposalModel $proposal): int|null
    {
        $root = $this->root($proposal);

        return $root === null ? null : $root[1]->getRootPageId((int) $root[0]->target_id);
    }

    /**
     * Pending or conflict creations directly under the proposal, oldest first.
     *
     * @return list<McpProposalModel>
     */
    public function children(int $proposalId): array
    {
        $found = $this->framework->getAdapter(McpProposalModel::class)->findBy(
            ['parent_proposal=?', 'action=?', 'status IN (?,?)'],
            [$proposalId, ProposalAction::Create->value, ProposalStatus::Pending->value, ProposalStatus::Conflict->value],
            ['order' => 'id'],
        );

        return $found === null ? [] : array_values(iterator_to_array($found));
    }

    /**
     * Pending or conflict creations anywhere under the proposal, depth first.
     *
     * @return list<McpProposalModel>
     */
    public function descendants(int $proposalId): array
    {
        $result = [];
        $this->collect($proposalId, [$proposalId => true], $result);

        return $result;
    }

    /**
     * Nearest existing record up the parent_proposal chain, null if the chain is broken.
     *
     * @return array{type: string, id: int}|null
     */
    public function anchor(McpProposalModel $proposal): array|null
    {
        $root = $this->root($proposal);

        return $root === null ? null : ['type' => $root[1]->getParentType(),
            'id' => (int) $root[0]->target_id];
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
            throw new ToolException(\sprintf('Proposal %d creates %s; %s goes under %s.', $parentProposal, self::withArticle((string) $parentModel->target_type), self::withArticle($target->getType()), self::withArticle($target->getParentType())));
        }

        // Only the nearest existing record can be checked now; the full check runs on approval
        [$root, $rootTarget] = $this->root($parentModel) ?? throw new ToolException(\sprintf('Proposal %d is not under an existing record.', $parentProposal));

        $this->checkParent($rootTarget, (int) $root->target_id, $this->fields($root));

        // The chain is anchored on a page: pages and articles go under pages
        if (! $target->canCreateUnderProposal((int) $root->target_id, $fields)) {
            throw new ToolException(\sprintf('You may not create %s under proposal %d.', self::withArticle($target->getType()), $parentProposal));
        }
    }

    /**
     * @param array<string, string> $fields normalized fields
     *
     * @throws ToolException
     */
    private function checkParent(CreationTargetInterface $target, int $parent, array $fields): void
    {
        if ($target->parentRow($parent) === null) {
            throw new ToolException($target->wrongParentKind($parent) ?? \sprintf('%s %d not found or not accessible.', ucfirst($target->getParentType()), $parent));
        }

        if (! $target->canCreate($parent, $fields)) {
            throw new ToolException(\sprintf('You may not create %s under %s %d.', self::withArticle($target->getType()), $target->getParentType(), $parent));
        }
    }

    /**
     * "a page", "an article", "a content element".
     */
    private static function withArticle(string $type): string
    {
        return match ($type) {
            'article' => 'an article',
            'content' => 'a content element',
            default => 'a ' . $type,
        };
    }

    /**
     * The first proposal up the chain whose parent is an existing record, with its target.
     *
     * @return array{0: McpProposalModel, 1: CreationTargetInterface}|null
     */
    private function root(McpProposalModel $proposal): array|null
    {
        $root = $this->rootProposal($proposal);
        $target = $root instanceof McpProposalModel ? $this->targets[$root->target_type] ?? null : null;

        return $root instanceof McpProposalModel && $target instanceof CreationTargetInterface ? [$root, $target] : null;
    }

    /**
     * @param array<int, true>       $seen   guards against a cycle of proposals
     * @param list<McpProposalModel> $result
     */
    private function collect(int $proposalId, array $seen, array &$result): void
    {
        foreach ($this->children($proposalId) as $child) {
            $id = (int) $child->id;

            if (isset($seen[$id])) {
                continue;
            }

            $result[] = $child;
            $seen[$id] = true;
            $this->collect($id, $seen, $result);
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
        $proposal->new_value = $this->encode($fields, $after);
        $proposal->status = ProposalStatus::Pending->value;
        $proposal->save();

        return $proposal;
    }

    /**
     * @param array<string, string> $fields normalized fields
     */
    private function encode(array $fields, int|null $after): string
    {
        return json_encode(['fields' => $fields,
            'after' => $after], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Marks the proposal approved in the database before the insert, if no one
     * reviewed it meanwhile (a double submit, another reviewer). Returns the status
     * to put back if the insert fails.
     *
     * @throws \LogicException if already reviewed
     */
    private function claim(McpProposalModel $proposal): string
    {
        $claimed = $this->connection->executeStatement(
            'UPDATE tl_mcp_proposal SET status = ? WHERE id = ? AND status IN (?, ?)',
            [ProposalStatus::Approved->value, (int) $proposal->id, ProposalStatus::Pending->value, ProposalStatus::Conflict->value],
        );

        if ($claimed !== 1) {
            throw new \LogicException(\sprintf('Proposal %d was already reviewed.', $proposal->id));
        }

        return (string) $proposal->status;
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

    /**
     * @return array<mixed>
     */
    private function decode(McpProposalModel $proposal): array
    {
        $data = json_decode((string) $proposal->new_value, true);

        return \is_array($data) ? $data : [];
    }
}
