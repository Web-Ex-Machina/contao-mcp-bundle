<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

$GLOBALS['TL_LANG']['MCP'] = [
    'menu' => 'MCP (AI)',
    'proposals' => 'AI proposals',
    'proposals_title' => 'Review the changes proposed by AIs',
    'tokens' => 'My MCP tokens',
    'tokens_title' => 'Tokens that let an AI connect with your rights',
    'filter' => 'Filter',
    'all' => 'All',
    'site' => 'Site ID',
    'status' => 'Status',
    'type' => 'Type',
    'target' => 'Item',
    'field' => 'Field',
    'language' => 'Language',
    'old' => 'Value when proposed',
    'live' => 'Now in the database',
    'new' => 'Proposed value',
    'reason' => 'Reason',
    'by' => 'Proposed by',
    'date' => 'Date',
    'actions' => 'Actions',
    'approve' => 'Approve',
    'reject' => 'Reject',
    'force' => 'Apply anyway',
    'approve_selected' => 'Approve selected',
    'reject_selected' => 'Reject selected',
    'edit' => 'Edit',
    'empty' => 'No proposals.',
    'applied' => 'Proposal %d applied.',
    'rejected' => 'Proposal %d rejected.',
    'conflict' => 'Proposal %d: the value was changed since the proposal. Check it, then use "Apply anyway".',
    'failed' => 'Proposal %d: %s',
    'status_pending' => 'Pending',
    'status_approved' => 'Approved',
    'status_rejected' => 'Rejected',
    'status_conflict' => 'Conflict',
    'status_withdrawn' => 'Withdrawn',
    'new_token' => 'New token',
    'name' => 'Name',
    'name_placeholder' => 'e.g. Claude Desktop on my laptop',
    'scopes' => 'Access',
    'scope_read' => 'Read the site',
    'scope_propose' => 'Make proposals',
    'expires' => 'Expires on',
    'never' => 'Never',
    'create' => 'Create token',
    'token_once' => 'Your new token. Copy it now: it will not be shown again.',
    'token' => 'Token',
    'user' => 'User',
    'last_used' => 'Last used',
    'revoke' => 'Revoke',
    'revoke_confirm' => 'Revoke this token? The AI using it will lose access.',
    'no_tokens' => 'No tokens yet.',
    'token_not_found' => 'Token not found.',
    'token_revoked' => 'Token revoked.',
    'connect_help' => 'Local AI: run "vendor/bin/contao-console contao:mcp:server" with the environment variable CONTAO_MCP_TOKEN. Remote AI: once an admin enables HTTP in the settings, connect to /mcp with the header "Authorization: Bearer <token>".',
];
