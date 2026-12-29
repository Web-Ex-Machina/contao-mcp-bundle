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
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\McpAccess;

#[Route('%contao.backend.route_prefix%/mcp/proposals', name: self::ROUTE, defaults: ['_scope' => 'backend'])]
class ProposalsController extends AbstractMcpController
{
    public const ROUTE = 'contao_mcp_proposals';

    public function __construct(
        private readonly ProposalService $proposalService,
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
            'proposals' => array_map($this->row(...), $this->proposalService->findReviewable($filters)),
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
        $message = $this->framework->getAdapter(Message::class);

        // Only proposals this reviewer may apply can be acted on
        foreach ($this->proposalService->findReviewableByIds(array_values(array_filter($ids))) as $proposal) {
            if (! \in_array((int) $proposal->id, $ids, true)) {
                continue;
            }

            try {
                if ($action === 'reject') {
                    $this->proposalService->reject($proposal, $user);
                    $message->addConfirmation($this->trans('rejected', (int) $proposal->id));
                    continue;
                }

                $value = isset($edited[$proposal->id]) && (string) $edited[$proposal->id] !== self::display((string) $proposal->new_value, (string) $proposal->field) ? (string) $edited[$proposal->id] : null;
                $status = $this->proposalService->approve($proposal, $user, $value, $action === 'force');

                if ($status === ProposalStatus::Conflict) {
                    $message->addError($this->trans('conflict', (int) $proposal->id));
                } else {
                    $message->addConfirmation($this->trans('applied', (int) $proposal->id));
                }
            } catch (AccessDeniedException|\LogicException|\RuntimeException $e) {
                $message->addError($this->trans('failed', (int) $proposal->id, $e->getMessage()));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(McpProposalModel $proposal): array
    {
        return [
            'id' => (int) $proposal->id,
            'type' => (string) $proposal->target_type,
            'table' => (string) $proposal->target_table,
            'targetId' => (string) $proposal->target_id,
            'field' => (string) $proposal->field,
            'language' => (string) $proposal->language,
            'old' => self::display((string) $proposal->old_value, (string) $proposal->field),
            'new' => self::display((string) $proposal->new_value, (string) $proposal->field),
            'live' => $this->liveValue($proposal),
            'reason' => (string) $proposal->reason,
            'status' => (string) $proposal->status,
            'user' => $this->userName((int) $proposal->user),
            'date' => (int) $proposal->tstamp,
            'html' => self::isHtml((string) $proposal->field),
        ];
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
