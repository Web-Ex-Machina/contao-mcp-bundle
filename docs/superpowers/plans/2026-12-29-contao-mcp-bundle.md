# Contao MCP Bundle Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Contao 5.7 bundle that exposes the site to any AI through MCP (stdio + HTTP), lets it read pages/articles/files and file **proposals**, and gives humans a back office screen to approve or reject them.

**Architecture:** Our own tool interface (`McpToolInterface`) and proposal target interface (`ProposalTargetInterface`) are the only things other code knows. One adapter (`ServerFactory`) turns tagged tools into `mcp/sdk` `Tool` + `ToolHandlerInterface` pairs. A shared `UserContext` logs the token's backend user into Symfony's token storage, so Contao's own voters filter everything, for stdio and HTTP alike.

**Tech Stack:** PHP 8.3, Contao 5.7, Symfony 7.4, `mcp/sdk` `~0.10.0`, `nyholm/psr7`, `symfony/psr-http-message-bridge`, `symfony/rate-limiter`, PHPUnit 11 + `contao/test-case`.

**Spec:** `docs/superpowers/specs/2026-12-29-contao-mcp-bundle-design.md`

## Global Constraints

- Base: `Web-Ex-Machina/contao-skeleton-bundle` release 1.0.0 (tag/`origin/main`), renamed with its `bin/rename-bundle.php`.
- Namespace `WebExMachina\McpBundle`; package `webexmachina/contao-mcp-bundle`; tables `tl_mcp_token`, `tl_mcp_proposal`.
- PHP `^8.3`, `contao/core-bundle ^5.7`, Symfony `^7.4`. `mcp/sdk` pinned `~0.10.0`. SDK classes are used **only** in `src/Mcp/` (adapter layer).
- Token format `cmcp_` + 40 random chars `[A-Za-z0-9]`; store SHA-256 hex of the full token + first 8 chars after `cmcp_` as prefix. Shown once.
- HTTP `/mcp` is **off after install**: `tl_settings.mcpHttpEnabled` (checkbox, default off). Off → 404.
- No direct writes from any MCP tool. Only `ProposalService::apply()` (called from the review screen) writes content.
- Field whitelist: `page`: `pageTitle`, `description` · `article`: `title`, `teaser` · `content`: `headline`, `text`, `alt`, `imageTitle`, `caption` (last three only when `overwriteMeta` is set) · `file`: meta `title`, `alt`, `caption` per language. Extendable via bundle config `contao_mcp.fields`.
- Old bugs never again: SEO title = `pageTitle`; all roots; all depths; empty page → empty arrays.
- Back office UI: Twig + Contao back end styles. No jQuery, no Tailwind. CSRF on every POST.
- CI must pass: `composer ci` (ECS, Rector dry, PHPStan 6, PHPUnit).

## Review Focus

1. **Token of a disabled/locked/expired user or expired token** → refused (401 on HTTP, exit 1 on stdio). Test in Task 2 (`TokenManagerTest::testRejectsDisabledUserAndExpiredToken`).
2. **Live value changed between proposal and approve** → status `conflict`, nothing written. Test in Task 8 (`ProposalServiceApplyTest::testConflictWhenLiveValueChanged`).
3. **Proposed HTML with `<script>` or `onclick`** → stripped before storing. Test in Task 7 (`ProposalServiceCreateTest::testTextIsSanitized`).
4. **File meta for a language not yet present / meta blob empty** → treated as empty string, proposal stored, apply adds that language without touching others. Test in Task 7 (`FileTargetTest::testMissingLanguageMeta`) and Task 8 (`FileTargetTest::testApplyKeepsOtherLanguages`).
5. **Reviewer without rights on a target** → proposal hidden from their list and `apply()` refuses. Test in Task 8 (`ProposalServiceApplyTest::testReviewerWithoutRightsIsRefused`).

---

### Task 1: Scaffold from skeleton

**Files:**
- Create: whole tree from skeleton 1.0.0 (`git -C ../contao-skeleton-bundle archive origin/main | tar -x`)
- Modify: `composer.json`, `README.md`, `CHANGELOG.md`, `ecs.php` header, `.github/workflows/ci.yml`
- Delete: skeleton examples (`SkeletonController`, `SkeletonModel`, `tl_skeleton`, backend skeleton controller/listener/template, their tests) after rename.

**Interfaces:**
- Produces: `WebExMachina\McpBundle\McpBundle`, `WebExMachina\McpBundle\ContaoManager\Plugin`, `config/services.yaml` with `autowire/autoconfigure`, resource `../src/` excluding `src/Model`.

- [ ] **Step 1:** Extract skeleton into repo root (keep `docs/`). Run `php bin/rename-bundle.php --vendor=WebExMachina --name=Mcp --package=webexmachina/contao-mcp-bundle`.
- [ ] **Step 2:** Delete the example files listed above. Set description "MCP server for Contao: let any AI read your site and propose SEO and translation fixes, reviewed in the back office."
- [ ] **Step 3:** Require `mcp/sdk:~0.10.0 nyholm/psr7:^1.8 symfony/psr-http-message-bridge:^7.4 symfony/rate-limiter:^7.4 symfony/console:^7.4 symfony/security-bundle:^7.4`; require-dev `contao/test-case:^5.3`. Keep `php-http/discovery` allowed.
- [ ] **Step 4:** Add `tests/McpBundleTest.php::testBundleIsInstantiable` (asserts `new McpBundle()` path ends with repo root).
- [ ] **Step 5:** Run `composer update && composer ci`. Expected: all green.
- [ ] **Step 6:** Commit "Scaffold bundle from skeleton 1.0.0".

### Task 2: Tokens and permissions

**Files:**
- Create: `contao/dca/tl_mcp_token.php`, `src/Model/McpTokenModel.php`, `src/Security/TokenManager.php`, `src/Security/IssuedToken.php`, `contao/dca/tl_user.php`, `contao/dca/tl_user_group.php`, `contao/config/config.php`, `contao/languages/{en,fr}/{tl_mcp_token,tl_user,default}.php`
- Test: `tests/Security/TokenManagerTest.php`

**Interfaces:**
- Produces:
  - `McpTokenModel` (`$strTable = 'tl_mcp_token'`), fields `pid` (tl_user.id), `name`, `token_hash` char(64), `token_prefix` char(8), `scopes` blob (serialized list of `read`/`propose`), `expires_at` int nullable, `last_used_at` int, `tstamp`.
  - `final readonly class IssuedToken { string $plain; McpTokenModel $model; }`
  - `TokenManager::issue(int $userId, string $name, list<string> $scopes, ?int $expiresAt): IssuedToken`
  - `TokenManager::authenticate(string $plain): ?McpTokenModel` — null if unknown, expired, or user `disable`/`locked`/`start`/`stop` invalid; on success updates `last_used_at`.
  - `TokenManager::hasScope(McpTokenModel $token, string $scope): bool`
  - `TokenManager::revoke(McpTokenModel $token): void`
  - `tl_user.mcp` / `tl_user_group.mcp`: checkbox multiple, options `use`, `review`, added to the `admin`/`default`/`group`/`extend`/`custom` palettes after `alexf`. Read with `$user->hasAccess('review', 'mcp')`; admins pass always.

- [ ] **Step 1:** Write tests: `testIssueReturnsPlainOnceAndStoresHash` (plain matches `/^cmcp_[A-Za-z0-9]{40}$/`, model hash = `hash('sha256', $plain)`, prefix = `substr($plain, 5, 8)`), `testAuthenticateFindsByHash`, `testRejectsDisabledUserAndExpiredToken`, `testUnknownTokenReturnsNull`, `testHasScope`. Mock adapters with `contao/test-case`.
- [ ] **Step 2:** Run `vendor/bin/phpunit tests/Security` → FAIL (class missing).
- [ ] **Step 3:** Implement. Lookup by `token_hash` with `hash_equals` after fetch. Random via `random_int` over the 62-char alphabet.
- [ ] **Step 4:** Run tests → PASS. `composer ci` green.
- [ ] **Step 5:** Commit "Add MCP tokens and user permissions".

### Task 3: Tool interface and SDK adapter

**Files:**
- Create: `src/Tool/McpToolInterface.php`, `src/Tool/ToolException.php`, `src/Mcp/ServerFactory.php`, `src/Mcp/ToolHandler.php`
- Modify: `src/McpBundle.php` or `config/services.yaml` (autoconfigure `McpToolInterface` with tag `contao_mcp.tool`)
- Test: `tests/Mcp/ServerFactoryTest.php`

**Interfaces:**
- Produces:
  - `interface McpToolInterface { getName(): string; getDescription(): string; getInputSchema(): array; getScope(): string /* 'read'|'propose' */; execute(array $arguments): array; }`
  - `class ToolException extends \RuntimeException` — message is shown to the AI.
  - `ServerFactory::__construct(iterable $tools /* tagged contao_mcp.tool */, LoggerInterface $logger, string $version)`
  - `ServerFactory::create(McpTokenModel $token): Mcp\Server\Builder` — adds only tools whose scope the token has; server info `('Contao MCP', $version)`; instructions text: "Read tools show this Contao site. Changes are proposals: a human approves them in the back office."
  - `ToolHandler implements Mcp\Server\Handler\ToolHandlerInterface` — wraps a tool, returns `CallToolResult::success([new TextContent(json_encode(..., JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))])`, maps `ToolException` to `CallToolResult::error(...)`, logs each call (`contao.mcp` channel: user, token prefix, tool, ok/error) through Contao's `ContaoContext`.

- [ ] **Step 1:** Tests: `testOnlyToolsMatchingTokenScopesAreRegistered` (read-only token → `propose_change` absent; drive through `InMemoryTransport` or `Builder::build()` + `tools/list`), `testToolExceptionBecomesErrorResult`, `testResultIsJsonText`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement with `Builder::add(new Tool($name, null, $schema, $desc, null), new ToolHandler(...))`.
- [ ] **Step 4:** Run → PASS. Commit "Add tool interface and MCP server factory".

### Task 4: User context and stdio command

**Files:**
- Create: `src/Security/UserContext.php`, `src/Command/McpServerCommand.php`
- Test: `tests/Command/McpServerCommandTest.php`, `tests/Security/UserContextTest.php`

**Interfaces:**
- Consumes: `TokenManager::authenticate`, `ServerFactory::create`.
- Produces:
  - `UserContext::login(McpTokenModel $token): BackendUser` — loads `BackendUser` by `pid`, puts a `UsernamePasswordToken($user, 'contao_backend', $user->getRoles())` in `TokenStorageInterface`; `UserContext::current(): McpTokenModel` (throws if none).
  - Command `contao:mcp:server`, option `--token`, fallback env `CONTAO_MCP_TOKEN`. Bad/missing token → stderr "Invalid or missing MCP token." exit 1. Else `->build()->run(new StdioTransport())`.

- [ ] **Step 1:** Tests: `testMissingTokenFails`, `testInvalidTokenFails` (CommandTester, exit 1, message), `testLoginSetsBackendUserToken`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit "Add stdio MCP server command".

### Task 5: HTTP endpoint

**Files:**
- Create: `src/Controller/McpController.php`, `contao/dca/tl_settings.php`, `config/rate_limiter.yaml` (prepended from `Plugin` via `ExtensionPluginInterface` on `framework`), `src/Mcp/AllowedHosts.php`
- Modify: `src/ContaoManager/Plugin.php` (routes + framework rate limiter config), `contao/languages/{en,fr}/tl_settings.php`
- Test: `tests/Controller/McpControllerTest.php`

**Interfaces:**
- Consumes: `TokenManager`, `UserContext`, `ServerFactory`.
- Produces:
  - Route `/mcp`, name `contao_mcp`, methods `POST|GET|DELETE|OPTIONS`, no Contao `_scope` (so neither the back end nor the front end firewall redirects to a login page), `_stateless: true`. Auth is done in the controller, not by a firewall.
  - Order in `__invoke(Request $request): Response`: `mcpHttpEnabled` off → 404 · rate limiter `contao_mcp_ip` (sliding window, 120/min) on client IP → 429 · Bearer missing/invalid → 401 with `WWW-Authenticate: Bearer` · limiter `contao_mcp_token` (60/min) on token id → 429 · login via `UserContext` · convert with `PsrHttpFactory`, run `StreamableHttpTransport` with middleware `[new CorsMiddleware(), new DnsRebindingProtectionMiddleware(AllowedHosts::list())]`, convert back with `HttpFoundationFactory`. No `setSession()` (sessionless).
  - `AllowedHosts::list(): list<string>` — every distinct non-empty `tl_page.dns` of root pages, plus `localhost`, `127.0.0.1`, `[::1]`, plus the request host only when no root page has a DNS set.

- [ ] **Step 1:** Tests: `testDisabledReturns404`, `testMissingBearerReturns401`, `testRateLimitReturns429`, `testValidTokenListsTools` (POST `initialize` then `tools/list` JSON-RPC body, assert 200 and tool names), `testForeignOriginRefused` (Origin `https://evil.example` → 403).
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit "Add HTTP MCP endpoint behind admin switch".

### Task 6: Read tools

**Files:**
- Create: `src/Tool/ListSitesTool.php`, `src/Tool/GetPageTreeTool.php`, `src/Tool/GetPageTool.php`, `src/Tool/GetArticleTool.php`, `src/Tool/ListFilesTool.php`, `src/Content/PlainText.php`
- Test: `tests/Tool/*Test.php`

**Interfaces:**
- Consumes: `McpToolInterface`, `Security` (`isGranted`).
- Produces (names = tool names, scope `read`):
  - `list_sites {}` → `{sites: [{id, title, dns, language, fallback, published}]}` — every root the user can access (`ContaoCorePermissions::USER_CAN_ACCESS_PAGE`, or DC voter `contao_dc.tl_page` with `ReadAction`).
  - `get_page_tree {id: int, depth?: int}` → `{pages: [{id, pid, title, pageTitle, type, published, hidden, children: [...]}]}`; unlimited depth when `depth` absent; pages the user cannot access are skipped with their subtree.
  - `get_page {id: int}` → `{id, title, pageTitle, description, alias, language, robots, published, url, articles: [{id, title, inColumn, published}]}`; `url` via `ContentUrlGenerator` absolute, `null` if it throws.
  - `get_article {id: int}` → `{id, pid, title, teaser, published, contents: [{id, type, headline: {unit, value}, html, plain, singleSRC, overwriteMeta, alt, imageTitle, caption, published}]}`.
  - `list_files {path?: string, imagesOnly?: bool, missingAlt?: string /* language */}` → `{files: [{uuid, path, extension, size, meta: {<lang>: {title, alt, caption}}}]}`; restricted to user file mounts (`USER_CAN_ACCESS_PATH`); default path = `files`.
  - `PlainText::fromHtml(?string $html): string` — `strip_tags` + entity decode + collapse whitespace.
  - Unknown id or no access → `ToolException("Page 12 not found or not accessible.")` (same text for both, no leak).

- [ ] **Step 1:** Tests per tool: `testListsAllRoots` (two roots → two sites), `testTreeReturnsAllDepths` (3 levels), `testTreeSkipsInaccessibleSubtree`, `testGetPageReturnsPageTitleNotTitle`, `testEmptyPageReturnsEmptyArticles`, `testEmptyArticleReturnsEmptyContents`, `testUnknownIdThrowsToolException`, `testListFilesMissingAlt`, `PlainTextTest::testStripsTagsAndEntities`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit "Add read tools".

### Task 7: Proposals: targets, storage, propose tools

**Files:**
- Create: `contao/dca/tl_mcp_proposal.php`, `src/Model/McpProposalModel.php`, `src/Proposal/ProposalTargetInterface.php`, `src/Proposal/Target/{PageTarget,ArticleTarget,ContentTarget,FileTarget}.php`, `src/Proposal/ProposalService.php`, `src/Proposal/ProposalStatus.php` (backed enum `pending|approved|rejected|conflict`), `src/Tool/ProposeChangeTool.php`, `src/Tool/ListProposalsTool.php`, `src/DependencyInjection/{Configuration,McpExtension}.php`
- Test: `tests/Proposal/*Test.php`, `tests/Tool/ProposeChangeToolTest.php`

**Interfaces:**
- Produces:
  - `McpProposalModel` fields: `token`, `user`, `target_type` (page|article|content|file|…), `target_table`, `target_id` (varchar 36: id or file uuid string), `field`, `language` varchar(5), `old_value` mediumtext, `new_value` mediumtext, `reason` text, `status`, `reviewed_by`, `reviewed_at`, `tstamp`.
  - `interface ProposalTargetInterface { getType(): string; getTable(): string; getAllowedFields(): list<string>; readValue(string $id, string $field, ?string $language): ?string /* null = target missing */; canEdit(string $id, string $field): bool; normalize(string $field, string $value): string; apply(string $id, string $field, ?string $language, string $value): void; }` — tag `contao_mcp.proposal_target`.
  - `ProposalService::propose(McpTokenModel $token, string $type, string $id, string $field, ?string $language, string $value, ?string $reason): McpProposalModel` — unknown type/field/target, or `canEdit` false → `ToolException`; `file` without language → `ToolException`; replaces only a pending proposal of the **same user** with same type/id/field/language.
  - `ContentTarget::normalize('text', …)` → `Input::stripTags($v, Config::get('allowedTags'), Config::get('allowedAttributes'))`; `headline` → keeps current unit, serializes `['unit' => $unit, 'value' => $v]`; alt/imageTitle/caption allowed only when the element has `overwriteMeta`.
  - `FileTarget` reads/writes `tl_files.meta` (deserialized, per language); missing language → `''`.
  - Bundle config `contao_mcp.fields: {page: [...], article: [...], content: [...], file: [...]}` with the whitelist above as defaults; targets receive their list.
  - Tools: `propose_change {target, id, field, language?, value, reason?}` (scope `propose`) → `{proposalId, status: 'pending', oldValue, newValue}`; `list_proposals {status?}` (scope `read`) → own user's proposals.

- [ ] **Step 1:** Tests: `testRejectsFieldOutsideWhitelist` (`tl_page.title` refused), `testRejectsWithoutEditRight`, `testReplacesOwnPendingOnly` (user B proposal stays), `testTextIsSanitized` (`<p onclick="x">a</p><script>b</script>` → `<p>a</p>`), `testHeadlineKeepsUnit`, `FileTargetTest::testMissingLanguageMeta`, `testFileRequiresLanguage`, `ProposeChangeToolTest::testReturnsPendingProposal`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit "Add proposals and propose tools".

### Task 8: Approve, reject, conflict

**Files:**
- Modify: `src/Proposal/ProposalService.php`, targets' `apply()`
- Create: `src/Proposal/ApplyDataContainer.php` (minimal `DataContainer` subclass carrying `table`, `id`, `field`, `activeRecord` for `save_callback`s)
- Test: `tests/Proposal/ProposalServiceApplyTest.php`, `tests/Proposal/FileTargetTest.php`

**Interfaces:**
- Produces:
  - `ProposalService::approve(McpProposalModel $p, BackendUser $reviewer, ?string $editedValue = null, bool $force = false): ProposalStatus` — reviewer must `canEdit` (else `AccessDeniedException`); if `readValue() !== old_value` and not `$force` → `conflict`; else normalize (edited value wins), `Versions` initialize → `apply()` → run field `save_callback`s → save → `Versions::create()` → `EntityCacheTags::invalidateTagsFor()` → `approved`, `reviewed_by`, `reviewed_at`.
  - `ProposalService::reject(McpProposalModel $p, BackendUser $reviewer): void`.
  - `ProposalService::findReviewable(BackendUser $reviewer, array $filters): list<McpProposalModel>` — filters `status`, `type`, `root` (site id); keeps only those the reviewer `canEdit`; admins all.

- [ ] **Step 1:** Tests: `testApproveWritesAndCreatesVersion`, `testConflictWhenLiveValueChanged`, `testForceApproveAfterConflict`, `testEditedValueWins`, `testReviewerWithoutRightsIsRefused`, `testRejectWritesNothing`, `FileTargetTest::testApplyKeepsOtherLanguages`, `testFindReviewableHidesForeignMounts`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit "Add proposal review logic".

### Task 9: Back office screens

**Files:**
- Create: `src/Controller/Backend/ProposalsController.php`, `src/Controller/Backend/TokensController.php`, `src/EventListener/BackendMenuListener.php`, `contao/templates/mcp/proposals.html.twig`, `contao/templates/mcp/tokens.html.twig`, `public/backend.css`, `contao/languages/{en,fr}/mcp.php`
- Test: `tests/Controller/Backend/*Test.php`

**Interfaces:**
- Consumes: `ProposalService::{findReviewable,approve,reject}`, `TokenManager::{issue,revoke}`.
- Produces:
  - Menu group `mcp` "MCP" with items "Proposals" (needs `review`) and "My tokens" (needs `use`).
  - `/contao/mcp/proposals` (`_scope: backend`, `#[IsGranted('ROLE_USER')]` + `hasAccess('review','mcp')`): filters site/status/type; row = target link (edit URL of the record), field, language, old, new (textarea, editable), reason, user, date; POST actions `approve`, `reject`, `force`, bulk `ids[]` + `bulk_action`; CSRF via `contao.csrf.token_manager` token id `contao_csrf_token`. Flash messages per result (approved / conflict / refused).
  - `/contao/mcp/tokens` (`hasAccess('use','mcp')`): create (name, scopes, expiry date) → shows plain token once in a copy box; list own tokens (admins: all, with user name); revoke (POST + CSRF).
  - All strings translated EN + FR (domain `contao_mcp`).

- [ ] **Step 1:** Tests: `testProposalsDeniedWithoutReview`, `testApproveRequiresCsrf`, `testBulkApprove`, `testTokenShownOnceAfterCreate`, `testUserSeesOnlyOwnTokens`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit "Add back office review and token screens".

### Task 10: Docs and final check

**Files:**
- Modify: `README.md` (what it does, install, enable HTTP, create token, connect Claude Desktop / Claude Code via stdio and via HTTP with JSON snippets, tool list, proposal flow, extension point for other bundles), `CHANGELOG.md` (`## [Unreleased]` → features list).

- [ ] **Step 1:** Write docs.
- [ ] **Step 2:** Run `composer ci`. Expected: green.
- [ ] **Step 3:** Smoke test in a Contao 5.7 project if one is at hand (path repo): `contao:migrate`, create token, `bin/console contao:mcp:server --token=…` with `tools/list` piped in. Report result or say skipped.
- [ ] **Step 4:** Commit "Document the MCP bundle".
