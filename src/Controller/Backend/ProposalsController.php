<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Controller\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Message;
use Contao\StringUtil;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalAction;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\McpAccess;

#[Route('%contao.backend.route_prefix%/mcp/proposals', name: self::ROUTE, defaults: ['_scope' => 'backend'])]
class ProposalsController extends AbstractMcpController
{
    public const ROUTE = 'contao_mcp_proposals';

    public function __construct(
        private readonly ProposalService $proposalService,
        private readonly CreationService $creations,
        private readonly ContentReader $reader,
        ContaoFramework $framework,
        #[Autowire(service: 'contao.csrf.token_manager')]
        CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire(param: 'contao.csrf_token_name')]
        string $csrfTokenName,
    ) {
        parent::__construct($framework, $csrfTokenManager, $csrfTokenName);
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->backendUser(McpAccess::canReview(...));

        if ($request->isMethod('POST')) {
            $this->checkRequestToken($request);
            $this->handleActions($request, $user);

            return new RedirectResponse($request->getUri(), Response::HTTP_SEE_OTHER);
        }

        $filters = array_filter([
            'status' => (string) $request->query->get('status', ProposalStatus::Pending->value),
            'type' => (string) $request->query->get('type'),
            'root' => (int) $request->query->get('root'),
        ]);

        return $this->render('@Contao/mcp/proposals.html.twig', [
            'title' => $this->trans('proposals'),
            'headline' => $this->trans('proposals'),
            'proposals' => array_map(fn (array $node): array => $this->row(...$node), self::tree($this->proposalService->findReviewable($filters))),
            'filters' => $filters,
            'statuses' => array_column(ProposalStatus::cases(), 'value'),
            'types' => $this->proposalService->getTargetTypes(),
            'requestToken' => $this->requestToken(),
            'messages' => $this->messages(),
        ]);
    }

    private function handleActions(Request $request, BackendUser $user): void
    {
        // Row buttons send "approve|12", the bulk form sends an action and the checked IDs
        [$action, $id] = explode('|', (string) $request->request->get('row_action'), 2) + [null, null];
        $action = (string) ($request->request->get('bulk_action') ?: $action ?: $request->request->get('action'));
        $ids = $request->request->get('bulk_action') ? $request->request->all('ids') : [$id ?? $request->request->get('id')];
        $ids = array_map(intval(...), $ids);
        $edited = $request->request->all('value');
        $editedFields = $request->request->all('fields');
        $message = $this->framework->getAdapter(Message::class);
        $approved = [];

        // Only proposals this reviewer may apply can be acted on
        $proposals = array_values(array_filter(
            $this->proposalService->findReviewableByIds(array_values(array_filter($ids))),
            static fn (McpProposalModel $proposal): bool => \in_array((int) $proposal->id, $ids, true),
        ));

        foreach (self::parentsFirst($proposals) as $proposal) {
            $creation = self::isCreation($proposal);

            try {
                if ($action === 'reject') {
                    // Already rejected along with a parent ticked before
                    if ($creation && ! \in_array($proposal->status, [ProposalStatus::Pending->value, ProposalStatus::Conflict->value], true)) {
                        continue;
                    }

                    $this->proposalService->reject($proposal, $user);
                    $message->addConfirmation($this->trans('rejected', (int) $proposal->id));
                    continue;
                }

                if (! $creation) {
                    $value = isset($edited[$proposal->id]) && (string) $edited[$proposal->id] !== self::display((string) $proposal->new_value, (string) $proposal->field) ? (string) $edited[$proposal->id] : null;
                    $status = $this->proposalService->approve($proposal, $user, $value, $action === 'force');

                    if ($status === ProposalStatus::Conflict) {
                        $message->addError($this->trans('conflict', (int) $proposal->id));
                    } else {
                        $message->addConfirmation($this->trans('applied', (int) $proposal->id));
                    }

                    continue;
                }

                // A child whose parent is neither approved nor approved just before
                if (! self::parentExists($proposal) && ! \in_array((int) $proposal->parent_proposal, $approved, true)) {
                    $message->addError($this->trans('failed', (int) $proposal->id, $this->trans('waits_parent')));
                    continue;
                }

                $fields = $this->changedFields($proposal, $editedFields);
                $descendantFields = [];

                // The children approved with it keep their own edits
                if ($action === 'approve_tree') {
                    foreach ($this->creations->descendants((int) $proposal->id) as $descendant) {
                        if (($changed = $this->changedFields($descendant, $editedFields)) !== []) {
                            $descendantFields[(int) $descendant->id] = $changed;
                        }
                    }
                }

                $status = $this->proposalService->approve($proposal, $user, $fields === [] ? null : $fields, false, $action === 'approve_tree', $descendantFields);

                if ($status === ProposalStatus::Conflict) {
                    $message->addError($this->trans('parent_gone', (int) $proposal->id));
                } else {
                    $approved[] = (int) $proposal->id;
                    $message->addConfirmation($this->trans('created_' . $proposal->target_type, (int) $proposal->id, (int) $proposal->created_id));
                }
            } catch (AccessDeniedException|\InvalidArgumentException|\LogicException|\RuntimeException $e) {
                $message->addError($this->trans('failed', (int) $proposal->id, $e->getMessage()));
            }
        }
    }

    /**
     * The edited creation fields that differ from the stored ones.
     *
     * @param array<mixed> $editedFields the posted fields of every row, by proposal ID
     *
     * @return array<string, string>
     */
    private function changedFields(McpProposalModel $proposal, array $editedFields): array
    {
        $posted = $editedFields[$proposal->id] ?? null;
        $changed = [];

        if (! \is_array($posted)) {
            return [];
        }

        foreach ($this->creations->fields($proposal) as $name => $value) {
            if (isset($posted[$name]) && \is_scalar($posted[$name]) && (string) $posted[$name] !== self::display($value, $name)) {
                $changed[$name] = (string) $posted[$name];
            }
        }

        return $changed;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(McpProposalModel $proposal, int $depth = 0): array
    {
        $creation = self::isCreation($proposal);
        $status = (string) $proposal->status;
        $canApprove = $status === ProposalStatus::Pending->value && (! $creation || self::parentExists($proposal));

        return [
            'id' => (int) $proposal->id,
            'action' => $creation ? ProposalAction::Create->value : ProposalAction::Update->value,
            'type' => (string) $proposal->target_type,
            'table' => (string) $proposal->target_table,
            'targetId' => (string) $proposal->target_id,
            'field' => (string) $proposal->field,
            'language' => (string) $proposal->language,
            'old' => self::display((string) $proposal->old_value, (string) $proposal->field),
            'new' => self::display((string) $proposal->new_value, (string) $proposal->field),
            'live' => $creation ? null : $this->liveValue($proposal),
            'fields' => $creation ? $this->displayFields($proposal) : [],
            'parentLabel' => $creation ? $this->parentLabel($proposal) : '',
            'depth' => $depth,
            'createdId' => (int) $proposal->created_id,
            'canApprove' => $canApprove,
            'hasChildren' => $creation && $canApprove && $this->creations->children((int) $proposal->id) !== [],
            'reason' => (string) $proposal->reason,
            'status' => $status,
            'user' => $this->userName((int) $proposal->user),
            'date' => (int) $proposal->tstamp,
            'html' => self::isHtml((string) $proposal->field),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function displayFields(McpProposalModel $proposal): array
    {
        $fields = [];

        foreach ($this->creations->fields($proposal) as $name => $value) {
            $fields[$name] = self::display($value, $name);
        }

        return $fields;
    }

    /**
     * Title of the parent page or article, "proposal #ID" for a parent proposal, or
     * "#ID" for a parent that no longer exists.
     */
    private function parentLabel(McpProposalModel $proposal): string
    {
        if (! self::parentExists($proposal)) {
            return $this->trans('parent_proposal', (int) $proposal->parent_proposal);
        }

        $id = (int) $proposal->target_id;
        $parent = match ($this->creations->getTarget((string) $proposal->target_type)?->getParentType()) {
            'page' => $this->reader->page($id),
            'article' => $this->reader->article($id),
            default => null,
        };

        return isset($parent['title']) && (string) $parent['title'] !== '' ? (string) $parent['title'] : '#' . $proposal->target_id;
    }

    /**
     * Field proposals in their order; each creation followed by its children (depth
     * first). A creation whose parent proposal is not in the list is a root.
     *
     * @param list<McpProposalModel> $proposals
     *
     * @return list<array{0: McpProposalModel, 1: int}>
     */
    private static function tree(array $proposals): array
    {
        $byId = [];
        $children = [];

        foreach ($proposals as $proposal) {
            $byId[(int) $proposal->id] = $proposal;
        }

        foreach ($proposals as $proposal) {
            $parent = (int) $proposal->parent_proposal;

            if (self::isCreation($proposal) && $parent > 0 && isset($byId[$parent])) {
                $children[$parent][(int) $proposal->id] = $proposal;
            }
        }

        $result = [];
        $seen = [];

        $add = static function (McpProposalModel $proposal, int $depth) use (&$add, &$result, &$seen, $children): void {
            $id = (int) $proposal->id;

            if (isset($seen[$id])) {
                return;
            }

            $seen[$id] = true;
            $result[] = [$proposal, $depth];
            $kids = $children[$id] ?? [];
            ksort($kids);

            foreach ($kids as $child) {
                $add($child, $depth + 1);
            }
        };

        foreach ($proposals as $proposal) {
            $parent = (int) $proposal->parent_proposal;

            if (! self::isCreation($proposal) || $parent === 0 || ! isset($byId[$parent])) {
                $add($proposal, 0);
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
    private static function parentsFirst(array $proposals): array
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

    private static function isCreation(McpProposalModel $proposal): bool
    {
        return $proposal->action === ProposalAction::Create->value;
    }

    /**
     * Whether a creation has its parent record: a root, or a child whose parent
     * proposal was approved.
     */
    private static function parentExists(McpProposalModel $proposal): bool
    {
        return (int) $proposal->parent_proposal === 0 || (string) $proposal->target_id !== '';
    }

    /**
     * The value now in the database, shown next to a conflict so the reviewer sees
     * what changed.
     */
    private function liveValue(McpProposalModel $proposal): string|null
    {
        if (ProposalStatus::Conflict->value !== $proposal->status) {
            return null;
        }

        $live = $this->proposalService->getTarget((string) $proposal->target_type)?->readValue((string) $proposal->target_id, (string) $proposal->field, (string) $proposal->language);

        return $live === null ? null : self::display($live, (string) $proposal->field);
    }

    /**
     * Headlines are stored with their unit: show and edit only the text.
     */
    private static function display(string $value, string $field): string
    {
        $data = StringUtil::deserialize($value);
        $text = \is_array($data) && isset($data['value']) ? (string) $data['value'] : $value;

        // Plain fields are stored encoded (&#34;…): show and edit the text itself, it
        // is encoded again on approve
        return self::isHtml($field) ? $text : html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function isHtml(string $field): bool
    {
        return \in_array($field, ['text', 'teaser'], true);
    }
}
