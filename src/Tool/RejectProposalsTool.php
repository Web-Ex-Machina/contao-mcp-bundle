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

use WebExMachina\McpBundle\Proposal\ProposalStatus;

/**
 * Records a "no" from the chat on the token user's own proposals, as that user.
 */
class RejectProposalsTool extends AbstractReviewTool
{
    public function getName(): string
    {
        return 'reject_proposals';
    }

    public function getDescription(): string
    {
        return 'Rejects proposals the user turned down in this chat, as the user (a rejected creation also rejects the proposals placed under it). Only your own pending proposals, and only after the user said no.';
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
                    'description' => 'IDs of your pending proposals the user rejected',
                ],
                'reason' => [
                    'type' => 'string',
                    'description' => "Why, in the user's words; added to each proposal",
                ],
            ],
            'required' => ['proposals'],
        ];
    }

    public function execute(array $arguments): array
    {
        $user = $this->reviewer();
        [$ids, $invalid] = $this->ids($arguments);
        $reason = isset($arguments['reason']) && \is_scalar($arguments['reason']) ? trim((string) $arguments['reason']) : '';
        $rejected = [];
        $failed = array_map(static fn (array $entry): array => ['id' => $entry['id'],
            'message' => $entry['message']], $invalid);

        foreach ($ids as $id) {
            // Rejected along with a creation listed before
            if (isset($rejected[$id])) {
                continue;
            }

            try {
                $proposal = $this->own($id);

                // Before the rejection: afterwards they are no longer pending
                $models = self::isCreation($proposal) ? [$proposal, ...$this->creations->descendants($id)] : [$proposal];
                $this->proposalService->reject($proposal, $user);
            } catch (ToolException|\LogicException|\RuntimeException $e) {
                $failed[] = ['id' => $id,
                    'message' => $e->getMessage()];

                continue;
            }

            foreach ($models as $model) {
                if ($model->status !== ProposalStatus::Rejected->value || isset($rejected[(int) $model->id])) {
                    continue;
                }

                if ($reason !== '') {
                    $stored = (string) $model->reason;
                    $model->reason = ($stored === '' ? '' : $stored . "\n") . 'Rejected: ' . $reason;
                    $model->save();
                }

                $rejected[(int) $model->id] = (int) $model->id;
                $this->log($model, ProposalStatus::Rejected, $user);
            }
        }

        return ['rejected' => array_values($rejected),
            'failed' => $failed];
    }
}
