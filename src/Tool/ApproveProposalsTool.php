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
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Security\UserContext;

/**
 * Applies the token user's own proposals as that user, like the back office
 * "Approve" button without "Apply anyway" or edited values.
 */
class ApproveProposalsTool extends AbstractReviewTool
{
    public function __construct(
        ProposalService $proposalService,
        CreationService $creations,
        private readonly ContentReader $reader,
        UserContext $userContext,
        ContaoFramework $framework,
        #[Autowire(service: 'monolog.logger.contao.general')]
        LoggerInterface $logger,
    ) {
        parent::__construct($proposalService, $creations, $userContext, $framework, $logger);
    }

    public function getName(): string
    {
        return 'approve_proposals';
    }

    public function getDescription(): string
    {
        return 'Applies proposals the user approved in this chat, as the user: inserts approved creations, writes approved field changes, and publishes new pages unless publish is false. Show the user the full list of what will change first, and call this only after their explicit yes. Only your own pending proposals.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'proposals' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'integer',
                    ],
                    'description' => 'IDs of your pending proposals the user approved',
                ],
                'withChildren' => [
                    'type' => 'boolean',
                    'default' => true,
                    'description' => 'Also approve the pending proposals placed under an approved creation',
                ],
                'publish' => [
                    'type' => 'boolean',
                    'default' => true,
                    'description' => 'Insert new pages published (if the user may publish pages)',
                ],
            ],
            'required' => ['proposals'],
        ];
    }

    public function execute(array $arguments): array
    {
        $user = $this->reviewer();
        [$ids, $results] = $this->ids($arguments);
        $results = array_map(static fn (array $invalid): array => ['id' => $invalid['id'],
            'status' => 'failed',
            'message' => $invalid['message']], $results);
        $withChildren = self::boolean($arguments, 'withChildren');
        $publish = self::boolean($arguments, 'publish');
        $proposals = [];

        foreach ($ids as $id) {
            try {
                $proposals[] = $this->own($id);
            } catch (ToolException $e) {
                $results[] = ['id' => $id,
                    'status' => 'failed',
                    'message' => $e->getMessage()];
            }
        }

        $reported = [];

        foreach (ProposalService::parentsFirst($proposals) as $proposal) {
            $id = (int) $proposal->id;

            // Already approved (or left pending) as the child of a proposal before
            if (isset($reported[$id])) {
                continue;
            }

            $reported[$id] = true;
            $cascade = $withChildren && self::isCreation($proposal);

            // Before the approval: afterwards they are no longer pending
            $descendants = $cascade ? $this->creations->descendants($id) : [];

            try {
                $status = $this->proposalService->approve($proposal, $user, null, false, $cascade, [], $publish);
            } catch (\Exception $e) {
                $results[] = ['id' => $id,
                    'status' => 'failed',
                    'message' => $e->getMessage()];

                continue;
            }

            $results[] = $this->result($proposal, $status, $user, $publish);

            if ($status !== ProposalStatus::Approved) {
                continue;
            }

            foreach ($descendants as $descendant) {
                $descendantId = (int) $descendant->id;

                if (isset($reported[$descendantId])) {
                    continue;
                }

                $reported[$descendantId] = true;
                $descendant = $this->find($descendantId) ?? $descendant;
                $results[] = $this->result($descendant, ProposalStatus::tryFrom((string) $descendant->status) ?? ProposalStatus::Pending, $user, $publish);
            }
        }

        return ['results' => $results];
    }

    /**
     * @return array<string, mixed>
     */
    private function result(McpProposalModel $proposal, ProposalStatus $status, BackendUser $user, bool $publish): array
    {
        $result = ['id' => (int) $proposal->id,
            'status' => $status->value];

        if ($status === ProposalStatus::Conflict) {
            $result['message'] = self::isCreation($proposal) ? 'The parent record is gone: see the back office.' : 'The current value changed since the proposal: see the back office.';

            return $result;
        }

        if ($status !== ProposalStatus::Approved) {
            $result['message'] = 'Not approved: see the back office.';

            return $result;
        }

        $this->log($proposal, $status, $user);

        if (self::isCreation($proposal)) {
            $result['createdId'] = (int) $proposal->created_id;

            if (($published = $this->creations->isPublished($proposal)) !== null) {
                $result['published'] = $published;

                if ($publish && ! $published) {
                    $result['message'] = 'Inserted unpublished: you may not publish this page.';
                }
            }
        }

        if (($url = $this->url($proposal)) !== null) {
            $result['url'] = $url;
        }

        return $result;
    }

    /**
     * Public URL of the page concerned: the created record's page for a creation, the
     * target's page for a field proposal, none for files.
     */
    private function url(McpProposalModel $proposal): string|null
    {
        $id = self::isCreation($proposal) ? (int) $proposal->created_id : (int) $proposal->target_id;

        $pageId = match ($proposal->target_type) {
            'page' => $id,
            'article' => $this->articlePage($id),
            'content' => $this->contentPage($id),
            default => null,
        };

        return $pageId === null || $pageId <= 0 ? null : $this->reader->pageUrl($pageId);
    }

    private function articlePage(int $articleId): int|null
    {
        $article = $this->reader->article($articleId);

        return $article === null ? null : (int) $article['pid'];
    }

    /**
     * Nested elements: up to their article.
     */
    private function contentPage(int $contentId): int|null
    {
        for ($depth = 0; $depth < 10; ++$depth) {
            $content = $this->reader->content($contentId);

            if ($content === null) {
                return null;
            }

            if (($content['ptable'] ?? 'tl_article') !== 'tl_content') {
                return ($content['ptable'] ?? 'tl_article') === 'tl_article' ? $this->articlePage((int) $content['pid']) : null;
            }

            $contentId = (int) $content['pid'];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @throws ToolException
     */
    private static function boolean(array $arguments, string $name): bool
    {
        if (! isset($arguments[$name])) {
            return true;
        }

        $value = \is_bool($arguments[$name]) ? $arguments[$name] : filter_var($arguments[$name], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $value ?? throw new ToolException(\sprintf('Argument "%s" must be a boolean.', $name));
    }
}
