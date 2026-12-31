# Approve and publish from the AI chat — design

## Intent

A site owner tells their AI, under their own Contao account and token, what they want on the site.
The AI turns it into proposals and shows a clear summary. The user says yes in the chat, and the MCP
server applies the proposals — and publishes new pages — as that user, and logs it. The user is the
approver and the publisher, exactly as if they had clicked in the back office. The back-office review
screen stays for those who prefer it.

## Change to the bundle's rule

The first design said "No direct write mode, not even as an option" and "the AI never writes
content". It becomes: **a human approves every change**, either in the back office or in their own AI
chat. Approval from the chat needs a token scope the user ticks on purpose. The AI still never writes
anything the user did not approve.

Honest limit: Contao cannot see the chat. It sees the user's token calling `approve_proposals`. What
stops an AI from approving without asking is the AI client (Claude asks before each tool call unless
the user allowed the tool), helped by the tool's MCP annotations and description. Nothing on the server
can prove the user said yes; a confirmation code would pass through the AI anyway.

## Goals

1. A new token scope **Approve and publish** (`approve`), off by default, next to *Make proposals*.
   Only offered to — and only accepted for — users with the *Review MCP proposals* right.
2. `approve_proposals` (scope approve): approves the user's own proposals by ID, with the same checks as
   the back-office button, and publishes new pages by default.
3. `reject_proposals` (scope approve): records a "no" from the chat.
4. Every applied or rejected proposal is logged in the Contao system log with the user and the token.
5. MCP tool annotations so clients know what each tool does: read tools `readOnlyHint`, propose tools
   not destructive, approve tools `destructiveHint`.

## Non-goals

- Approving proposals made by other users (their own AI or another token user). Those go through the
  back office.
- "Apply anyway" on a conflict from the chat. A conflict is reported; the user decides in the back
  office.
- Editing proposed values in the approve call. The AI edits its pending creation (`propose_create` with
  `proposal`) or re-proposes the field first, then approves.
- Publishing or unpublishing existing content outside an approval.

## Anti-goals (fails even if it works)

- A token without the approve scope can approve or reject anything.
- A user approves from the chat what they could not approve in the back office (review right, edit /
  create rights, publish right on pages).
- An approval from the chat leaves no trace of who approved it and with which token.
- A new page goes live although the user may not publish pages.

## Design

### Scope

- `McpToolInterface::SCOPE_APPROVE = 'approve'`.
- Tokens screen: the *Approve and publish* checkbox is shown only if the user can review
  (`McpAccess::canReview`), and is **unchecked** by default (read and propose stay checked). Issuing a
  token with `approve` for a user without the review right drops the scope.
- At every call, the approve tools also check `McpAccess::canReview($user)` (the right may have been
  removed since the token was made) → ToolException.
- Labels: `scope_approve` "Approve and publish" / "Approuver et publier", with a one-line hint on the
  form: the AI applies proposals you approve in the chat.

### `approve_proposals`

Arguments: `proposals` (list of IDs, required), `withChildren` (bool, default true), `publish` (bool,
default true).

- Each ID must be one of the token user's own proposals, pending (or conflict, which is re-checked like
  a back-office approve without force). Others → error for that ID.
- IDs are processed parents first (same depth ordering as the back-office bulk approve). A child whose
  parent proposal is neither approved nor in the list fails with "Approve the parent first." With
  `withChildren`, a creation's pending children are approved with it.
- Field proposals: approved like the back-office button (conflict check, no force).
- Page creations with `publish`: the page is inserted **published** if the user may edit
  `tl_page.published` (Permissions::canEdit on the new row); otherwise it is inserted unpublished and
  the result says so. Articles and texts are published as today. Without `publish`, pages are
  unpublished as in the back office.
- Result: one item per processed proposal (children included): `id`, `status` (approved, conflict,
  failed), `message` on failure, `createdId` for creations, `published` for pages, and the public `url`
  of the page concerned when there is one (ContentReader::pageUrl).
- Never throws for one bad ID: the others still run; only argument errors (no list, not integers,
  missing scope or review right) fail the whole call.
- Description: "Applies proposals the user approved in this chat. Show the user the full list of what
  will change first, and call this only after their explicit yes."

### `reject_proposals`

Arguments: `proposals` (list of IDs), `reason` (optional). Own pending or conflict proposals only;
creations cascade to pending children as in the back office. The reason is appended like withdraw's
("Rejected: <reason>"). Result: the rejected IDs.

### Logging

For each proposal approved or rejected through these tools, one Contao system log entry (general
context): `MCP proposal %d %s by user %s with token %s…` (approved / rejected), plus the created record
for creations. `reviewed_by` / `reviewed_at` are set as for the back office; Contao's version history
records the record changes.

### Annotations

`ServerFactory` sets `ToolAnnotations` from the tool's scope: read → `readOnlyHint: true`; propose →
`readOnlyHint: false, destructiveHint: false`; approve → `readOnlyHint: false, destructiveHint: true`.
No change to `McpToolInterface` (other bundles' tools keep working).

### Docs

README: the new scope, the two tools, the honest limit above. The first design doc gets a note that
its "no direct write mode" non-goal is replaced by this design.

## Approaches

- **A. Scope + approve tools acting as the token's user (chosen).** Reuses the review logic as-is (it
  already acts for the logged-in user), the user is the recorded reviewer, and the scope makes it opt-in
  per token.
- **B. Publish-only tool** (approve stays in the back office, the chat only publishes approved items).
  Narrower, but does not meet the intent: the user wants to approve in the chat.
- **C. Out-of-band confirmation** (the server emails or shows a code the user types in the chat). Adds
  friction and still passes through the AI. Rejected.

## Calls made by the designer

- Own proposals only; conflicts are not forced from the chat; `publish` and `withChildren` default to
  true; the approve scope is unchecked by default and needs the review right.

## Left to the builder

- Where the shared "parents first" ordering lives (controller today; move it to a service both use).
- How `publish` reaches the page insert (a flag through `CreationService::approve`, or a publish step
  after the insert inside the same transaction).
