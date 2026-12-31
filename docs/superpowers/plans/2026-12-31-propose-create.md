# Creation Proposals Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the AI propose new pages, articles and text elements (and edit or withdraw its own proposals); a reviewer approves them and only then are records inserted under the given parent.

**Architecture:** Creation proposals are rows of `tl_mcp_proposal` with `action = create`, the fields as JSON in `new_value`, and either an existing parent (`target_id`) or a pending parent proposal (`parent_proposal`). Three *creation targets* (page, article, content), tagged `contao_mcp.creation_target`, validate, normalize and insert. A new `CreationService` holds propose / edit / approve / reject-cascade for creations; `ProposalService` delegates to it when `action = create` and gains `withdraw()` for both kinds.

**Tech Stack:** PHP 8.3, Contao 5.7, Symfony 7.4, Doctrine DBAL, PHPUnit 11 (`ContaoTestCase`), Twig.

**Spec:** `docs/superpowers/specs/2026-12-31-propose-create-design.md`

## Global Constraints

- Contao 5.7, PHP 8.3+; ECS, Rector, PHPStan level 6 and PHPUnit must pass (`composer ci`).
- Namespace `WebExMachina\McpBundle`, table prefix `tl_mcp_`. `mcp/sdk` types only in `src/Mcp/` and the two entry points.
- A record is inserted **only** in `CreationService::approve()`. No tool writes to `tl_page`, `tl_article` or `tl_content`.
- New pages: `type = regular`, `published = ''`. Articles: `published = 1`, `author` = reviewer. Text elements: `type = text`, `ptable = tl_article`, published.
- Rights: Contao's `CreateAction` voter through `Permissions` (priority strategy), at proposal time (against an existing parent) and again at approval.
- HTML fields cleaned with `ContentTarget::cleanHtml()`, plain fields like `AbstractTarget::plain()`.
- Existing field proposals behave exactly as today (all current tests stay green).
- Labels in `en` and `fr`.
- Setup: the worktree has no `vendor/`; run `composer install` in the worktree before Task 1.

## Review Focus

1. **Duplicate or numeric alias on approval** (Contao's `PageUrlListener::generateAlias` throws): nothing must stay inserted, the proposal stays pending, the reviewer sees the error. → Task 2 test `testPageInsertRollsBackWhenAliasCallbackThrows`.
2. **Bulk approve with a child ticked but not its parent**, or child ticked before parent: the child is skipped with a message, never inserted as an orphan; with both ticked the parent goes first. → Task 6 test `testBulkApproveOrdersParentsFirstAndSkipsOrphans`.
3. **Parent proposal rejected or withdrawn while children are pending**: children follow (rejected / withdrawn), never left approvable. → Task 4 tests `testRejectCascadesToPendingChildren`, `testWithdrawCascadesToPendingChildren`.
4. **`parentProposal` of another user, of the wrong kind, or not pending**: refused with a clear error. → Task 3 test `testParentProposalMustBeOwnPendingCreationOfRightKind`.
5. **Script / tags in plain fields (`title`, `alias`, `pageTitle`) and `headlineUnit` outside h1–h6**: tags stripped, unit refused. → Task 2 test `testNormalizeStripsTagsAndRefusesBadUnit`.

---

### Task 1: Storage, status, rights and config

**Files:**
- Modify: `contao/dca/tl_mcp_proposal.php` (columns `action` string(8) default `update`; `parent_proposal` int unsigned default 0, indexed; `created_id` int unsigned default 0). Existing rows get `update` from the column default on `contao:migrate`: no migration class.
- Modify: `src/Proposal/ProposalStatus.php` (add `case Withdrawn = 'withdrawn';`)
- Create: `src/Proposal/ProposalAction.php` (`enum ProposalAction: string { case Update = 'update'; case Create = 'create'; }`)
- Modify: `src/Security/Permissions.php`
- Modify: `src/McpBundle.php`
- Modify: `contao/languages/{en,fr}/mcp.php` (`status_withdrawn` => `Withdrawn` / `Retirée`)
- Test: `tests/Security/PermissionsTest.php`, `tests/McpBundleTest.php`

**Interfaces:**
- Produces: `Permissions::canCreate(string $table, array $row): bool`; container parameter `contao_mcp.create_fields` (`array<string, list<string>>`); `McpBundle::DEFAULT_CREATE_FIELDS = ['page' => ['title', 'alias', 'pageTitle', 'description'], 'article' => ['title', 'teaser', 'inColumn'], 'content' => ['headline', 'headlineUnit', 'text']]`; config node `contao_mcp.create_fields` (same shape and replace rule as `fields`); `ProposalAction`; `ProposalStatus::Withdrawn`.

- [ ] **Step 1: Write the failing tests**

```php
// PermissionsTest
public function testCanCreateAsksCreateActionWithPriority(): void
{
    // first voter denies DC_PREFIX.'tl_page' with a CreateAction subject, second grants
    $this->assertFalse($permissions->canCreate('tl_page', ['pid' => 2, 'type' => 'regular']));
}
public function testCanCreatePassesTableAndRow(): void
{
    // voter callback captures the subject: instanceof CreateAction, getDataSource() === 'tl_article', getNew() === ['pid' => 10]
}

// McpBundleTest
public function testCreateFieldsDefaultsAndReplacePerType(): void
{
    // config ['create_fields' => ['page' => ['title']]] → parameter ['page' => ['title'], 'article' => [...defaults], 'content' => [...defaults]]
}
```

- [ ] **Step 2: Run them, expect failures** — `vendor/bin/phpunit tests/Security/PermissionsTest.php tests/McpBundleTest.php` → FAIL (`canCreate` undefined, parameter missing).
- [ ] **Step 3: Implement** — `canCreate()` = `isGranted(ContaoCorePermissions::DC_PREFIX . $table, new CreateAction($table, $row))`. Config node and parameter mirror `fields` (`array_replace(self::DEFAULT_CREATE_FIELDS, $config['create_fields'] ?? [])`). DCA columns, enums, labels.
- [ ] **Step 4: Run** `vendor/bin/phpunit` → all PASS.
- [ ] **Step 5: Commit** `git commit -m "Store creation proposals and check create rights"` (with the files above).

### Task 2: Creation targets

**Files:**
- Create: `src/Proposal/Creation/CreationTargetInterface.php`
- Create: `src/Proposal/Creation/AbstractCreationTarget.php`
- Create: `src/Proposal/Creation/PageCreation.php`, `ArticleCreation.php`, `ContentCreation.php`
- Test: `tests/Proposal/Creation/CreationTargetTest.php` (reuse `ProposalTestTrait`'s in-memory rows; stub `Connection` capturing `insert`/`update`/`delete`/transactions and `lastInsertId`)

**Interfaces:**
- Consumes: `Permissions::canCreate`, `contao_mcp.create_fields`, `ContentReader`, `ContentTarget::cleanHtml`, `ApplyDataContainer`.
- Produces (interface, `#[AutoconfigureTag('contao_mcp.creation_target')]`, every method acts for the user logged in by `UserContext`):
  - `getType(): string` — `page` | `article` | `content`
  - `getTable(): string`
  - `getParentType(): string` — page → `page`, article → `page`, content → `article`
  - `getAllowedFields(): array` (from `contao_mcp.create_fields`), `getRequiredFields(): array` — page `['title']`, article `['title']`, content `['text']`
  - `normalize(array $fields): array<string, string>` — throws `ToolException` on unknown field (message lists allowed ones), missing required field, `headlineUnit` not in h1–h6
  - `parentRow(int $parentId): array|null` — the parent if it exists, is readable and of the right kind (page parent: any `tl_page`, root included; article parent: a `tl_page` that is not a root; content parent: a `tl_article`). Readable = `Permissions::canRead()`.
  - `isSibling(int $parentId, int $siblingId): bool`
  - `canCreate(int $parentId, array $fields): bool` — `Permissions::canCreate($table, $this->newRow($parentId, $fields))`
  - `getRootPageId(int $parentId): int|null`
  - `insert(int $parentId, int|null $after, array $fields, int $authorId): int` — returns the new ID
  - protected `newRow(int $parentId, array $fields): array<string, mixed>` — the row to insert (without sorting / tstamp)

- [ ] **Step 1: Write the failing tests**

```php
public function testNormalizeStripsTagsAndRefusesBadUnit(): void
{
    // page: ['title' => '<b>Coffrage</b><script>x</script>'] → ['title' => 'Coffragex'] (plain(): tags removed, encoded)
    // content: ['text' => '<p>A</p><script>x</script>', 'headlineUnit' => 'h7'] → ToolException mentioning h1–h6
}
public function testNormalizeRefusesUnknownAndMissingFields(): void
{
    // page ['title' => 'A', 'cssClass' => 'x'] → ToolException listing "title, alias, pageTitle, description"
    // article [] → ToolException 'Field "title" is required.'
}
public function testParentKinds(): void
{
    // article under root page 1 → null; article under page 10 → row; content under article 100 → row; content under page 10 → null
}
public function testInsertPageIsUnpublishedRegularAfterSibling(): void
{
    // siblings under pid 1 at sorting 128, 256; insert after the first →
    // inserted row: pid 1, type 'regular', published '', title, sorting between them (or siblings renumbered like the back office), tstamp > 0
    // a version is created, tag 'contao.db.tl_page.1' invalidated
}
public function testInsertAppendsLastWhenAfterIsGone(): void { /* after = 999 → sorting = max + 128 */ }
public function testPageAliasRunsSaveCallbacksAfterInsert(): void
{
    // save_callback on tl_page.alias receives '' (no alias given) and a DataContainer whose id is the new ID; its return is written with update()
}
public function testPageInsertRollsBackWhenAliasCallbackThrows(): void
{
    // callback throws RuntimeException('alias exists') → rollBack() called, exception rethrown, no commit
}
public function testInsertArticleAndText(): void
{
    // article: published 1, author = $authorId, inColumn default 'main'
    // content: type 'text', ptable 'tl_article', headline = serialize(['unit' => 'h2', 'value' => 'Hi']) unless headlineUnit given
}
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Proposal/Creation` → FAIL (classes missing).
- [ ] **Step 3: Implement.** `AbstractCreationTarget::insert()` runs inside `$connection->transactional()` (or begin/commit/rollBack): compute sorting (after sibling: halfway to the next one, renumber siblings by 128 steps when there is no gap; no/missing sibling: max + 128), `insert`, `lastInsertId`, then `afterInsert($id, $fields)` hook (page: alias `save_callback`s through `ApplyDataContainer` like `AbstractTarget::apply()`, then `update`), then `Versions` `initialize()` + `create()` and invalidate `contao.db.<parentTable>.<parentId>`. Page and article `title` and `alias`, `pageTitle`, `description`, `inColumn` are plain; `teaser` and `text` are `cleanHtml`.
- [ ] **Step 4: Run** `vendor/bin/phpunit tests/Proposal/Creation` → PASS.
- [ ] **Step 5: Commit** `git commit -m "Add page, article and text creation targets"`.

### Task 3: Proposing and editing creations

**Files:**
- Create: `src/Proposal/CreationService.php`
- Test: `tests/Proposal/CreationServiceProposeTest.php`

**Interfaces:**
- Consumes: `CreationTargetInterface` (iterable tagged `contao_mcp.creation_target`), `McpProposalModel` adapter, `ProposalAction`, `ProposalStatus`.
- Produces:
  - `getTypes(): list<string>`, `getTarget(string $type): CreationTargetInterface|null`
  - `propose(McpTokenModel $token, string $type, int|null $parent, int|null $parentProposal, int|null $after, array $fields, string|null $reason): McpProposalModel`
  - `edit(McpTokenModel $token, int $proposalId, array $fields, int|null $after, string|null $reason): McpProposalModel`
  - `anchor(McpProposalModel $proposal): array{type: string, id: int}|null` — nearest existing record up the `parent_proposal` chain (its kind and ID), null if the chain is broken
  - `fields(McpProposalModel $proposal): array<string, string>` and `after(McpProposalModel $proposal): int|null` — decoded from `new_value` (`{"fields": {...}, "after": 12}`)

Stored row for a creation: `action = create`, `target_type`, `target_table`, `target_id` = parent ID as string or `''`, `parent_proposal`, `field = ''`, `language = ''`, `old_value = ''`, `new_value = json_encode(['fields' => …, 'after' => …|null])`, `status = pending`.

- [ ] **Step 1: Write the failing tests**

```php
public function testStoresPendingCreationUnderExistingParent(): void
{
    // propose(token, 'page', 1, null, null, ['title' => 'Coffrage'], 'Section') →
    // action 'create', target_type 'page', target_table 'tl_page', target_id '1', parent_proposal 0, field '',
    // new_value JSON {"fields":{"title":"Coffrage"},"after":null}, status pending, user 3, token 7
}
public function testExactlyOneOfParentAndParentProposal(): void { /* both or none → ToolException */ }
public function testRefusesMissingParentOrWrongKind(): void { /* page 999 → 'Page 999 not found or not accessible.'; article under root 1 → error */ }
public function testRefusesWithoutCreateRight(): void { /* canCreate false → 'You may not create a page under page 1.' */ }
public function testAfterMustBeSiblingAndNeedsParent(): void { /* after 10 under parent 2 → error; after with parentProposal → error */ }
public function testParentProposalMustBeOwnPendingCreationOfRightKind(): void
{
    // other user's proposal, an update proposal, an approved one, and a 'content' proposal used as an article's parent → each a ToolException
    // own pending page creation as an article's parent → stored with target_id '' and parent_proposal = its id
}
public function testEditMergesFieldsAndRemovesEmptyOptional(): void
{
    // stored {"title":"A","pageTitle":"T"}; edit(['title' => 'B', 'pageTitle' => '']) → {"title":"B"}; reason replaced; tstamp updated; same proposal id
}
public function testEditRefusesRequiredRemovalForeignOrReviewed(): void
{
    // ['title' => ''] → error; another user's → 'Proposal 5 not found.'; approved → 'Proposal 5 was already reviewed.'; update proposal → 'Proposal 5 is not a creation.'
}
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Proposal/CreationServiceProposeTest.php` → FAIL.
- [ ] **Step 3: Implement** `propose()` and `edit()` with the checks of the spec ("Checks at proposal time", "Editing a pending creation"); for a `parentProposal` the create right is checked on the chain's anchor with that anchor's own creation target (`anchor()`), the full check waits for approval.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `git commit -m "Propose and edit creations"`.

### Task 4: Approving, rejecting and withdrawing

**Files:**
- Modify: `src/Proposal/CreationService.php`
- Modify: `src/Proposal/ProposalService.php`
- Test: `tests/Proposal/CreationServiceApproveTest.php`, `tests/Proposal/ProposalServiceApplyTest.php` (withdraw, delegation)

**Interfaces:**
- Consumes: Task 2 targets, Task 3 service.
- Produces:
  - `CreationService::approve(McpProposalModel $proposal, BackendUser $reviewer, array|null $editedFields = null, bool $withChildren = false): ProposalStatus` — returns `Approved` or `Conflict`; throws `AccessDeniedException` without the create right, `\LogicException` if already reviewed or its parent is a proposal not approved yet. Sets `created_id`; with `$withChildren`, approves pending children (by `parent_proposal`) depth first, setting each child's `target_id` to the new ID.
  - `CreationService::canReview(McpProposalModel $proposal): bool` — create right on the anchor (pending parent) or on the parent (existing)
  - `CreationService::children(int $proposalId): list<McpProposalModel>` — pending/conflict children
  - `ProposalService::approve()` / `reject()` / `findReviewable()` / `findReviewableByIds()` delegate to `CreationService` when `action = create` (reject cascades to pending children)
  - `ProposalService::withdraw(McpTokenModel $token, int $proposalId): list<int>` — own pending or conflict proposals only; cascades to pending children; status `withdrawn`; returns every withdrawn ID
  - `ProposalService::propose()` keeps replacing only `action = update` pending proposals (add `action=?` to its `findOneBy`)

- [ ] **Step 1: Write the failing tests**

```php
public function testApproveInsertsUnderParentAndStoresCreatedId(): void { /* target insert() called with (1, null, fields, reviewerId); status approved; created_id set; reviewed_by */ }
public function testEditedFieldsAreNormalizedAndWin(): void {}
public function testDeletedParentBecomesConflictAndCannotBeForced(): void { /* parent 1 gone → Conflict, insert never called */ }
public function testChildOfPendingProposalCannotBeApprovedAlone(): void { /* LogicException */ }
public function testApproveWithChildrenInsertsTreeInOrder(): void
{
    // page P (parent 1) → article A (parentProposal P) → text T (parentProposal A):
    // inserts page, then article under new page id, then text under new article id; all three approved
}
public function testReviewerWithoutCreateRightIsRefused(): void {}
public function testRejectCascadesToPendingChildren(): void {}
public function testWithdrawCascadesToPendingChildren(): void { /* returns [P, A, T]; statuses withdrawn */ }
public function testWithdrawRefusesReviewedOrForeign(): void {}
public function testWithdrawWorksForFieldProposals(): void {}
public function testFindReviewableIncludesCreationsTheReviewerCouldCreate(): void {}
public function testFieldProposalDoesNotReplacePendingCreation(): void {}
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Proposal` → new tests FAIL, old ones PASS.
- [ ] **Step 3: Implement.** A failing insert (e.g. alias exception) propagates as `\RuntimeException`, the proposal stays pending. `findReviewable` filter `root` uses `getRootPageId()` of the anchor.
- [ ] **Step 4: Run** `vendor/bin/phpunit` → all PASS.
- [ ] **Step 5: Commit** `git commit -m "Approve, reject and withdraw creations"`.

### Task 5: MCP tools and README

**Files:**
- Create: `src/Tool/ProposeCreateTool.php`, `src/Tool/WithdrawProposalTool.php`
- Modify: `src/Tool/ListProposalsTool.php`
- Modify: `README.md` (Tools table, new "Creating pages and content" section), `CHANGELOG.md` (Unreleased: Added)
- Test: `tests/Tool/ProposeCreateToolTest.php`, `tests/Tool/WithdrawProposalToolTest.php`, `tests/Tool/ProposeChangeToolTest.php` (list output)

**Interfaces:**
- Consumes: `CreationService::propose/edit/fields`, `ProposalService::withdraw`, `UserContext::current()`.
- Produces:
  - `propose_create` (scope propose). Schema properties: `target` (string, "page, article or content"), `parent` (integer), `parentProposal` (integer), `after` (integer), `proposal` (integer, "ID of your pending creation to change, only when the user asks"), `fields` (object), `reason` (string); required `fields`. With `proposal`: `target`, `parent`, `parentProposal` refused. Returns `{proposalId, status, fields, parent, parentProposal}`. Description names the fields per target, that pages are created unpublished, and that nothing changes until a human approves.
  - `withdraw_proposal` (scope propose). Properties `proposal` (integer, required), `reason` (string). Description: "Only when the user asks." Returns `{withdrawn: list<int>}`.
  - `list_proposals` items gain `action`, `parentProposal` (int), `createdId` (int); status enum gains `withdrawn`.

- [ ] **Step 1: Write the failing tests** — `testProposeCreateReturnsPendingProposal`, `testProposeCreateWithProposalEdits` (calls `edit`, refuses `parent` alongside), `testProposeCreateNeedsFieldsObject`, `testWithdrawReturnsIds`, `testListShowsCreationColumns`; tool scopes are `SCOPE_PROPOSE`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Tool` → FAIL.
- [ ] **Step 3: Implement** tools; update README and CHANGELOG.
- [ ] **Step 4: Run** `vendor/bin/phpunit tests/Tool tests/Mcp` → PASS (ServerFactory lists the new tools for a propose token, hides them for a read-only one).
- [ ] **Step 5: Commit** `git commit -m "Add propose_create and withdraw_proposal tools"`.

### Task 6: Review screen

**Files:**
- Modify: `src/Controller/Backend/ProposalsController.php`
- Modify: `contao/templates/mcp/proposals.html.twig`
- Modify: `contao/languages/{en,fr}/mcp.php`
- Test: `tests/Controller/Backend/ProposalsControllerTest.php`

**Interfaces:**
- Consumes: `CreationService::fields/children/approve`, `ProposalService::approve/reject/findReviewable`.
- Produces: row keys `action`, `fields` (display values, decoded like `display()`), `parentLabel` (parent page/article title, or `#<id>` of the parent proposal), `depth` (0 for a root of the tree), `createdId`, `canApprove` (false while the parent is a pending proposal); POST `fields[<id>][<name>]` for edited creation fields; row action `approve_tree|<id>`.
- Labels (en / fr): `new_page` "New page" / "Nouvelle page", `new_article` "New article" / "Nouvel article", `new_content` "New text" / "Nouveau texte", `under` "under %s" / "sous %s", `approve_tree` "Approve with children" / "Approuver avec les enfants", `waits_parent` "Approve the parent first." / "Approuvez d'abord le parent.", `parent_gone` "Proposal %d: the parent no longer exists." / "Proposition %d : le parent n'existe plus.", `created` "Proposal %d applied: new %s %d." / "Proposition %d appliquée : %s %d créé(e).".

- [ ] **Step 1: Write the failing tests**

```php
public function testCreationRowsShowFieldsUnderTheirParent(): void { /* P then A (depth 1) then T (depth 2); field textareas named fields[<id>][title] */ }
public function testApproveTreeApprovesChildren(): void {}
public function testEditedCreationFieldsArePassed(): void {}
public function testBulkApproveOrdersParentsFirstAndSkipsOrphans(): void
{
    // ids [T, P] with A not ticked → P approved, T skipped with 'waits_parent' message, nothing inserted for T
    // ids [A, P] → P approved before A
}
public function testConflictOnCreationOffersNoApplyAnyway(): void {}
public function testWithdrawnIsAStatusFilter(): void {}
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Controller` → FAIL.
- [ ] **Step 3: Implement.** Order rows: field proposals as today; creations grouped as a tree (parent then its children, depth first) within the filtered list, orphans of the list (parent filtered out) at depth 0. Withdrawn rows are greyed (`style="opacity:.6"`) with no buttons. Bulk approve sorts the ticked IDs by tree depth. Edit link after approval: `page` → `do=page&act=edit&id=createdId`, `article` → `do=article&act=edit`, `content` → `do=article&table=tl_content&act=edit`.
- [ ] **Step 4: Run** `composer ci` → all PASS.
- [ ] **Step 5: Commit** `git commit -m "Review creation proposals in the back office"`.

### Task 7: Try it in the sandbox

- [ ] **Step 1:** In the ddev site using this bundle (`contao-mcp.ddev.site`), point the bundle at this branch, run `vendor/bin/contao-console contao:migrate --no-interaction` and confirm the three new columns exist.
- [ ] **Step 2:** Through the `contao-sandbox` MCP server: `propose_create` a page under root 1, an article with `parentProposal`, a text with `parentProposal`; edit the text; withdraw a test page.
- [ ] **Step 3:** In the back office, "Approve with children" on the page; check the page tree (new page unpublished, article and text inside) and `list_proposals` (`createdId`).
