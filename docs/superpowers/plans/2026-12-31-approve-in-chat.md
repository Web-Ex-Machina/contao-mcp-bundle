# Approve in Chat Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a user approve (and publish) or reject their own proposals from their AI chat, through an opt-in token scope, with every decision logged.

**Architecture:** A new token scope `approve` gates two new MCP tools, `approve_proposals` and `reject_proposals`, that call the existing `ProposalService::approve()/reject()` as the token's user (UserContext already logs that user in). Creation approval gains a `publish` flag so a new page can be inserted published when the user may publish. `ServerFactory` derives MCP tool annotations from each tool's scope.

**Tech Stack:** PHP 8.3, Contao 5.7, Symfony 7.4, `mcp/sdk` (ToolAnnotations), PHPUnit 11, Twig.

**Spec:** `docs/superpowers/specs/2026-12-31-approve-in-chat-design.md`

## Global Constraints

- Contao 5.7, PHP 8.3+; `composer ci` (ECS, Rector, PHPStan level 6, PHPUnit) must pass. Run PHP in the ddev container: `docker exec -u 1000 -w /var/www/contao-mcp-bundle/.claude/worktrees/mcp-contao-pages-98b334 ddev-contao-mcp-web bash -lc '<cmd>'`.
- `mcp/sdk` types only in `src/Mcp/` and the two entry points.
- Scope name `approve`, constant `McpToolInterface::SCOPE_APPROVE`; unchecked by default on the token form; only offered to and kept for users with `McpAccess::canReview()`; re-checked at every approve/reject call.
- The approve tools act only on the token user's own proposals (`user = token.pid`); no force on conflicts; no edited values.
- Field proposals and back-office behaviour stay exactly as today (all current tests green).
- Labels in `en` and `fr`. Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **A token user whose review right was removed after the token was made** calls `approve_proposals` → refused for the whole call. → Task 3 test `testRefusedWithoutReviewRight`.
2. **An ID of another user's proposal, a reviewed one, or a non-integer in the list** → that ID fails with a message, the others still run; non-list → argument error. → Task 3 test `testForeignAndReviewedIdsFailAlone`.
3. **A child listed before its parent, or a child whose parent is not listed** → parents first; the orphan fails with "Approve the parent first." → Task 3 test `testParentsFirstAndOrphans`.
4. **`publish` true for a user who may not edit `tl_page.published`** → page inserted unpublished, result `published: false`. → Task 2 test `testPublishNeedsThePublishRight`.
5. **A forged `scopes[]=approve` POST for a user without the review right** → token issued without `approve`. → Task 1 test `testApproveScopeNeedsReviewRight`.

---

### Task 1: Approve scope and tool annotations

**Files:**
- Modify: `src/Tool/McpToolInterface.php` (const `SCOPE_APPROVE = 'approve'`; update the getScope() docblock)
- Modify: `src/Controller/Backend/TokensController.php`, `contao/templates/mcp/tokens.html.twig`, `contao/languages/{en,fr}/mcp.php`
- Modify: `src/Mcp/ServerFactory.php`
- Test: `tests/Controller/Backend/TokensControllerTest.php`, `tests/Mcp/ServerFactoryTest.php`

**Interfaces:**
- Produces: `McpToolInterface::SCOPE_APPROVE`; tokens for review users may carry `approve`; tools are registered with `ToolAnnotations` by scope: read → `readOnlyHint: true`; propose → `readOnlyHint: false, destructiveHint: false`; approve → `readOnlyHint: false, destructiveHint: true`.
- Labels (en / fr): `scope_approve` "Approve and publish" / "Approuver et publier"; `scope_approve_help` "The AI applies the proposals you approve in the chat, as you." / "L'IA applique les propositions que vous approuvez dans la conversation, en votre nom."

- [ ] **Step 1: Failing tests** — `testApproveScopeIsOfferedOnlyToReviewers` (form lists `approve` unchecked for a reviewer, absent for a non-reviewer), `testApproveScopeNeedsReviewRight` (POST `scopes[]=approve` by a non-reviewer → issued scopes `['read', 'propose']` or `['read']`), `testToolAnnotationsFollowScope` in ServerFactoryTest.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Controller/Backend/TokensControllerTest.php tests/Mcp/ServerFactoryTest.php` → FAIL.
- [ ] **Step 3: Implement.** Template: `checked` only for read/propose; the help line under the approve checkbox.
- [ ] **Step 4: Run** → PASS; `composer ci`.
- [ ] **Step 5: Commit** `Add the approve token scope and tool annotations`.

### Task 2: Publish on approval, shared ordering

**Files:**
- Modify: `src/Proposal/CreationService.php`, `src/Proposal/ProposalService.php`, `src/Proposal/Creation/CreationTargetInterface.php`, `AbstractCreationTarget.php`, `PageCreation.php`
- Modify: `src/Controller/Backend/ProposalsController.php` (use the shared ordering)
- Test: `tests/Proposal/CreationServiceApproveTest.php`, `tests/Proposal/Creation/CreationTargetTest.php`, `tests/Controller/Backend/ProposalsControllerTest.php` (still green)

**Interfaces:**
- Produces:
  - `CreationService::approve(..., array $descendantFields = [], bool $publish = false)` and `ProposalService::approve(..., array $descendantFields = [], bool $publish = false)` — new last parameter; children approved with the same `$publish`.
  - `CreationTargetInterface::insert(int $parentId, int|null $after, array $fields, int $authorId, bool $publish = false): int`. Only `PageCreation` uses `$publish`: inserts `published = 1` when `Permissions::canEdit('tl_page', <new row>, 'published')`, else `0`. Article and content ignore it.
  - `CreationService::isPublished(McpProposalModel $proposal): bool|null` — for an approved page creation, whether its created page is published (read `tl_page.published` of `created_id`); null for other kinds.
  - `ProposalService::parentsFirst(list<McpProposalModel> $proposals): list<McpProposalModel>` — moved from the controller unchanged in behaviour (depth within the given set, stable).

- [ ] **Step 1: Failing tests** — `testPublishInsertsThePagePublished`, `testPublishNeedsThePublishRight`, `testPublishReachesChildren` (a sub-page created under an approved page with `publish` is published too), `testArticlesAndTextsIgnorePublish`; ProposalService test `testParentsFirstOrdersByDepth`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement**; the controller calls `ProposalService::parentsFirst()` and keeps `publish = false`.
- [ ] **Step 4: Run** `vendor/bin/phpunit` → all PASS; `composer ci`.
- [ ] **Step 5: Commit** `Publish new pages on approval when asked`.

### Task 3: approve_proposals and reject_proposals

**Files:**
- Create: `src/Tool/ApproveProposalsTool.php`, `src/Tool/RejectProposalsTool.php`
- Modify: `src/Security/UserContext.php` (expose the logged-in `BackendUser`: `user(): BackendUser`)
- Modify: `README.md` (scope, tools, honest limit), `CHANGELOG.md` (Unreleased: Added), `docs/superpowers/specs/2026-12-29-contao-mcp-bundle-design.md` (one note under Non-goals: replaced by the approve-in-chat design)
- Test: `tests/Tool/ApproveProposalsToolTest.php`, `tests/Tool/RejectProposalsToolTest.php`, `tests/Security/UserContextTest.php`

**Interfaces:**
- Consumes: `ProposalService::approve/reject/parentsFirst`, `CreationService::descendants/isPublished`, `ContentReader::pageUrl/article/content`, `McpAccess::canReview`, `IntegerArgument`, logger `monolog.logger.contao.general` with `ContaoContext::GENERAL` (as in `ToolHandler`).
- Produces:
  - `approve_proposals` (scope approve). Schema: `proposals` (array of integer, required), `withChildren` (boolean, default true), `publish` (boolean, default true). Description: "Applies proposals the user approved in this chat, as the user: inserts approved creations, writes approved field changes, and publishes new pages unless publish is false. Show the user the full list of what will change first, and call this only after their explicit yes. Only your own pending proposals." Returns `{results: list<{id, status, message?, createdId?, published?, url?}>}` covering each listed proposal and, with `withChildren`, its descendants (status read back after the run: `approved`, `conflict`, `pending` with message "Not approved: see the back office." for a child that failed, or `failed` with the exception message for a listed one).
  - `reject_proposals` (scope approve). Schema: `proposals` (array of integer, required), `reason` (string). Own pending/conflict proposals; reason appended to each rejected proposal's `reason` as `"\nRejected: <reason>"` (or `"Rejected: <reason>"` when empty). Returns `{rejected: list<int>}` (cascaded children included) and `{failed: list<{id, message}>}`.
  - Log, per approved / rejected proposal: `MCP proposal %d %s by user %s with token %s…` (`approved` / `rejected`; for creations append ` (new %s %d)` with type and created ID).
  - Both refuse the whole call with a ToolException when `McpAccess::canReview(user)` is false: "Your user may not review proposals."

- [ ] **Step 1: Failing tests** — `testApprovesOwnProposalsAndReturnsUrls`, `testRefusedWithoutReviewRight`, `testForeignAndReviewedIdsFailAlone`, `testParentsFirstAndOrphans`, `testWithChildrenReportsDescendants`, `testPublishFalseKeepsPagesUnpublished`, `testEachApprovalIsLogged`; reject: `testRejectsAndAppendsReason`, `testRejectCascadesAndLogs`; scopes are `SCOPE_APPROVE`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Tool` → FAIL.
- [ ] **Step 3: Implement**; README and doc notes.
- [ ] **Step 4: Run** `composer ci` → PASS.
- [ ] **Step 5: Commit** `Approve and reject proposals from the AI chat`.

### Task 4: Try it in the sandbox

- [ ] **Step 1:** The sandbox already links this worktree; clear the cache. Give the `admin` token the `approve` scope (a new token from the back office, or the existing token's `scopes` set by SQL after the user agrees).
- [ ] **Step 2:** Over MCP: propose a field change and a page with an article and text, `approve_proposals` them, check the page tree (page published, URL returned) and the system log entries; `reject_proposals` one more proposal.
