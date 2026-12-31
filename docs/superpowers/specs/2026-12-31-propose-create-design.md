# Propose new pages, articles and text elements — design

## Intent

Today the AI can only propose a new value for one field of a record that already exists. It cannot
add anything, so it cannot draft a new site or a new section (first real test: lay out a site like
Altrad Coffrage Etaiement in the sandbox).

This adds **creation proposals**: the AI proposes a new page, article or text element, says where it
lives (its parent), and a human approves it in the back office. Only on approval is the record
inserted under that parent. The bundle's rule stays: the AI never writes content.

## Goals

1. A `propose_create` tool for three kinds of records:
   - `page` (regular page) under a page or root page;
   - `article` on a page;
   - `content` (text element: headline + HTML text) in an article.
2. The AI says where the record lives: `parent` is the ID of an existing record, **or**
   `parentProposal` is the ID of a pending creation proposal. So the AI can propose a whole tree
   (page → article → text) in one session, before anything is approved.
3. Optional position among siblings: `after` = ID of an existing sibling. Default: last.
4. On approval the record is inserted under the parent, like a "new" in the back office (versions,
   cache invalidation, alias generated for pages).
5. Review screen: creation proposals are shown with their fields, grouped under their parent
   proposal. Approving a parent can approve its pending children with it ("Approve with children").
6. `list_proposals` shows creation proposals, and once approved, the ID of the created record.
7. When the user asks, the AI can **edit** its own pending creation proposal (fields, position,
   reason) and **withdraw** any of its own pending proposals.

## Non-goals

- No other page types (forward, redirect, root…) and no other element types (images, galleries,
  modules…) yet. The target list is open for later, like the field targets.
- No moving, copying or deleting records.
- The AI cannot edit or withdraw a proposal that was already reviewed (approved or rejected), nor
  another user's proposals. It cannot move a pending creation to another parent: it withdraws it and
  proposes again.
- No preview of a proposed page in the front end.
- No automatic article when a page is created (Contao only does it in a back office session). The
  AI proposes the article explicitly.

## Anti-goals (fails even if it works)

- A record is inserted before a human approves it.
- A new page goes live on approval. New pages are inserted **unpublished**: the reviewer publishes
  them in the page tree when ready.
- A proposal lets the AI create where its user could not create in the back office (page mounts,
  `tl_page` / `tl_article` / `tl_content` create rights, allowed element types).
- A child is inserted without its parent (orphan record), or under a parent that was deleted since.

## Constraints

- Same as the bundle: Contao 5.7, PHP 8.3+, ECS, Rector, PHPStan level 6, PHPUnit; `mcp/sdk` types
  only in `src/Mcp/` and the entry points.
- Reuse `tl_mcp_proposal`; existing field proposals keep working unchanged.
- HTML text is cleaned like field proposals (`ContentTarget::cleanHtml`), plain fields like
  `AbstractTarget::plain`.

## Approaches

- **A. Proposals only (chosen).** Nothing exists in the page tree until approval; approval inserts
  under the given parent. Keeps "no direct write mode, not even as an option". Trade-off: the
  reviewer judges a draft site from the proposal list, not from the page tree.
- **B. Unpublished drafts in the tree.** Records are inserted at once, flagged as AI drafts; the
  reviewer publishes or deletes them. Better review (real tree, back office preview), but breaks the
  "no direct write" rule and leaves junk records when drafts are abandoned. Rejected.
- **C. One "site plan" proposal** holding a whole tree as JSON. Simple to approve in one go, but all
  or nothing: the reviewer cannot keep half of it, and editing one text means editing a big JSON.
  Rejected.

## Design

### Tool: `propose_create` (scope: propose)

Arguments:

| Name | Required | Meaning |
|---|---|---|
| `target` | yes | `page`, `article` or `content` |
| `parent` | one of | ID of an existing parent: a page (for `page` and `article`), an article (for `content`) |
| `parentProposal` | one of | ID of a pending creation proposal of the right parent kind |
| `after` | no | ID of an existing sibling to insert after; default last. Only with `parent` |
| `fields` | yes | Object of field values (below) |
| `reason` | no | Shown to the reviewer |

Fields per target (default list; overridable with `contao_mcp.create_fields`, like
`contao_mcp.fields`):

| Target | Required | Optional |
|---|---|---|
| `page` | `title` (page name) | `alias`, `pageTitle`, `description` |
| `article` | `title` | `teaser`, `inColumn` (default `main`) |
| `content` | `text` (HTML) | `headline` (text; unit `h2` unless `headlineUnit` given: h1–h6) |

Unknown fields are an error that lists the allowed ones. Returns `proposalId`, `status`, and the
normalized `fields`.

Checks at proposal time (errors go back to the AI as `ToolException`):

- the parent exists, is readable by the user and is the right kind (an article's parent is a page,
  not a root page… a page's parent may be a root page or a page);
- `parentProposal` belongs to the same user, is pending and is a creation of the right kind;
- the user could create this record in the back office: Contao's `CreateAction` voter on the table
  with the row that would be inserted (pid, type, …), through `Permissions` (priority strategy,
  like `canEdit`). For a `parentProposal`, the check runs against the parent proposal's own parent
  (the nearest existing record), and again on approval;
- `after` is a sibling under `parent`.

### Editing a pending creation

`propose_create` also takes `proposal`: the ID of one of the user's own **pending** creation
proposals. Instead of a new proposal, it updates that one: the given `fields` are merged into the
stored ones (a field sent as `""` is removed, a required one cannot be), and `after` and `reason`
replace the stored ones when given. `target`, `parent` and `parentProposal` must not be sent with
`proposal` (moving = withdraw and propose again). The same checks as a new proposal run again. The
tool description says to use it only when the user asks for a change.

(Field proposals already work this way: a new proposal on the same field replaces the user's
pending one.)

### Tool: `withdraw_proposal` (scope: propose)

Arguments: `proposal` (ID), `reason` (optional). Withdraws one of the user's own proposals that is
**pending** or in **conflict**, field or creation. Withdrawing a creation also withdraws its pending
children, and the result lists every withdrawn ID. New status `withdrawn`: kept in the history,
shown greyed on the review screen and in the status filter, never applied. The tool description says
to use it only when the user asks. A reviewed proposal cannot be withdrawn (error).

### Storage

`tl_mcp_proposal` gets:

- `action`: `update` (default, all existing rows) or `create`;
- `parent_proposal`: proposal ID, 0 if none;
- `created_id`: ID of the inserted record once approved, 0 otherwise.

For a creation: `target_type` = kind created, `target_table` = its table, `target_id` = parent
record ID (empty while the parent is a proposal), `field` = `''`, `old_value` = `''`, `new_value` =
JSON of the normalized fields plus `after` when given.

### Approval

- Only a creation whose parent exists can be approved. If its parent is a proposal that is not
  approved yet, the Approve button is not offered; "Approve with children" on the parent approves the
  parent first, then its pending children in tree order (each child's `target_id` is set to the
  parent's `created_id`).
- If the parent record was deleted since the proposal, the proposal becomes a **conflict**: nothing
  is inserted, the screen says the parent is gone. No "Apply anyway" for creations.
- If `after` points to a sibling that no longer exists, insert last (not a conflict).
- The insert, for the reviewer (same `CreateAction` check):
  - sorting: after the `after` sibling, otherwise last, like the back office does;
  - pages: `type` = `regular`, `published` = '', alias from `alias` or generated from `title`,
    unique, through the alias field's `save_callback`s; everything else inherited (language, layout…);
  - articles: `published` = 1, `author` = reviewer (visible only once the page is published, for a
    new page);
  - text elements: `type` = `text`, `ptable` = `tl_article`, published;
  - a new version for the record, cache tags invalidated for the parent.
- Rejecting a creation rejects its pending children too (they could never be approved).

### Review screen

- Creation rows show "New page / article / text under …" (parent title, or "proposal #12"), and
  each field with its own editable textarea (text as HTML, like today).
- Children are listed right under their parent proposal, indented.
- Approve, Approve with children, Reject. Bulk actions keep working; a bulk approve processes parents
  before children.
- After approval, a link to edit the created record.

### `list_proposals`

Each item gains `action`, `parentProposal` and, when approved, `createdId`. The `status` filter
accepts `withdrawn`. For creations
`newValue` is the JSON of the fields.

## Left to the builder

- Splitting the work between `ProposalService` and new creation targets (e.g. a
  `CreationTargetInterface` next to `ProposalTargetInterface`, so other bundles can add kinds).
- Migration for the new columns (existing rows become `action` = `update`).
- Exact wording of tool description and back office labels (en + fr).
- How the review screen orders the tree on a filtered or paginated list.
