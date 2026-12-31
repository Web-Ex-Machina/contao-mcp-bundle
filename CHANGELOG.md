# CHANGELOG

## Unreleased

### Added
- `propose_create`: the AI proposes new pages, articles and text elements under an existing parent or under another pending proposal; the record is inserted only when a reviewer approves. Fields configurable with `contao_mcp.create_fields`.
- `withdraw_proposal`: the AI withdraws its own pending proposals (a creation takes its pending children along).
- Approve in the chat: a new token scope *Approve and publish* (`approve`, off by default, only for users with the review right) and the tools `approve_proposals` (applies the user's own proposals as the user, children included, and publishes new pages if the user may) and `reject_proposals`. Each approval and rejection is logged in the system log with the user and the token.
- `list_proposals` shows `action`, `parentProposal`, `createdId` and the `withdrawn` status.

## [1.0.0] - 2026-12-29

### Added
- MCP server for Contao 5.7, built on the official `mcp/sdk`.
- Two ways in: `contao:mcp:server` (stdio, for an AI on the same machine) and `/mcp` (HTTP, for a remote AI). HTTP is off until an admin enables it in the settings; it is rate limited and refuses foreign `Origin` headers.
- Per-user tokens (`cmcp_…`), stored hashed, shown once, with scopes (`read`, `propose`) and an optional expiry. The AI acts with the user's own Contao rights.
- Read tools: `list_sites`, `get_page_tree`, `get_page`, `get_article`, `list_files`, `list_proposals`.
- `propose_change`: the AI never writes content, it files proposals (SEO title and description, article title and teaser, content headline/text/meta, file meta per language).
- Back office: "AI proposals" review screen (approve, edit then approve, reject, bulk, conflict detection with "Apply anyway") and "My MCP tokens".
- Applied proposals go through Contao versions (undo from the version history), `save_callback`s and cache invalidation.
- User and group permissions "Use MCP" and "Review MCP proposals".
- Extension points: tagged tools (`contao_mcp.tool`) and proposal targets (`contao_mcp.proposal_target`); field list configurable with `contao_mcp.fields`.
- EN / FR translations.

Replaces `api-ai-wrapper-bundle` and `contao-webex-ai-bundle`.
