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

use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Security\UserContext;

class WithdrawProposalTool implements McpToolInterface
{
    public function __construct(
        private readonly ProposalService $proposalService,
        private readonly UserContext $userContext,
    ) {
    }

    public function getName(): string
    {
        return 'withdraw_proposal';
    }

    public function getDescription(): string
    {
        return 'Withdraws one of your pending proposals (a withdrawn creation also withdraws the proposals placed under it). Only when the user asks.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'proposal' => [
                    'type' => 'integer',
                    'description' => 'ID of your pending proposal',
                ],
                'reason' => [
                    'type' => 'string',
                    'description' => 'Short explanation shown to the reviewer',
                ],
            ],
            'required' => ['proposal'],
        ];
    }

    public function getScope(): string
    {
        return self::SCOPE_PROPOSE;
    }

    public function execute(array $arguments): array
    {
        $proposalId = IntegerArgument::optional($arguments, 'proposal') ?? throw new ToolException('Argument "proposal" is required.');
        $reason = isset($arguments['reason']) && \is_scalar($arguments['reason']) ? (string) $arguments['reason'] : null;

        return ['withdrawn' => $this->proposalService->withdraw($this->userContext->current(), $proposalId, $reason)];
    }
}
