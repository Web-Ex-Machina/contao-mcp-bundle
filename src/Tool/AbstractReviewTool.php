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

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalAction;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\McpAccess;
use WebExMachina\McpBundle\Security\UserContext;

/**
 * Approving or rejecting the token user's own proposals from the chat, as that user.
 */
abstract class AbstractReviewTool implements McpToolInterface
{
    public function __construct(
        protected readonly ProposalService $proposalService,
        protected readonly CreationService $creations,
        protected readonly UserContext $userContext,
        protected readonly ContaoFramework $framework,
        #[Autowire(service: 'monolog.logger.contao.general')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getScope(): string
    {
        return self::SCOPE_APPROVE;
    }

    /**
     * The token's user, if they still have the review right (it may have been removed
     * since the token was made).
     *
     * @throws ToolException
     */
    protected function reviewer(): BackendUser
    {
        $user = $this->userContext->user();

        if (! McpAccess::canReview($user)) {
            throw new ToolException('Your user may not review proposals.');
        }

        return $user;
    }

    /**
     * The listed IDs, each once, and the entries that are not IDs.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{0: list<int>, 1: list<array{id: mixed, message: string}>}
     *
     * @throws ToolException if there is no list
     */
    protected function ids(array $arguments): array
    {
        $list = $arguments['proposals'] ?? null;

        if (! \is_array($list) || ! array_is_list($list)) {
            throw new ToolException('Argument "proposals" must be a list of proposal IDs.');
        }

        $ids = [];
        $invalid = [];

        foreach ($list as $value) {
            if (\is_int($value) || (\is_string($value) && preg_match('/^\d+$/', $value))) {
                $ids[(int) $value] = (int) $value;
            } else {
                $invalid[] = ['id' => \is_scalar($value) ? $value : null,
                    'message' => 'Proposal IDs must be integers.'];
            }
        }

        return [array_values($ids), $invalid];
    }

    /**
     * One of the token user's pending or conflict proposals.
     *
     * @throws ToolException
     */
    protected function own(int $id): McpProposalModel
    {
        $proposal = $this->find($id);

        // The same message whether it does not exist or is another user's
        if (! $proposal instanceof McpProposalModel || (int) $proposal->user !== (int) $this->userContext->current()->pid) {
            throw new ToolException(\sprintf('Proposal %d not found.', $id));
        }

        if ($proposal->status === ProposalStatus::Withdrawn->value) {
            throw new ToolException(\sprintf('Proposal %d was withdrawn.', $id));
        }

        if (! \in_array($proposal->status, [ProposalStatus::Pending->value, ProposalStatus::Conflict->value], true)) {
            throw new ToolException(\sprintf('Proposal %d was already reviewed.', $id));
        }

        return $proposal;
    }

    protected function find(int $id): McpProposalModel|null
    {
        $proposal = $this->framework->getAdapter(McpProposalModel::class)->findById($id);

        return $proposal instanceof McpProposalModel ? $proposal : null;
    }

    protected static function isCreation(McpProposalModel $proposal): bool
    {
        return $proposal->action === ProposalAction::Create->value;
    }

    /**
     * One Contao system log entry per proposal approved or rejected from the chat.
     */
    protected function log(McpProposalModel $proposal, ProposalStatus $status, BackendUser $user): void
    {
        $token = $this->userContext->current();
        $message = \sprintf('MCP proposal %d %s by user %s with token %s…', $proposal->id, $status->value, $user->username, $token->token_prefix);

        if ($status === ProposalStatus::Approved && self::isCreation($proposal) && (int) $proposal->created_id > 0) {
            $message .= \sprintf(' (new %s %d)', $proposal->target_type, $proposal->created_id);
        }

        $this->logger->info($message, ['contao' => new ContaoContext(__METHOD__, ContaoContext::GENERAL)]);
    }
}
