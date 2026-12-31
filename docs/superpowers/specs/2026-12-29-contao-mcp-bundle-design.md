# Contao MCP Bundle — design

Date: 2026-12-29 · Branch: `claude/evos` · Package: `webexmachina/contao-mcp-bundle`

## Intent

Let any AI (local, like Claude Desktop or an Ollama client, or cloud) read a Contao site and suggest
SEO and translation fixes, through the Model Context Protocol. The bundle brings no AI of its own and
calls no AI API. It replaces two abandoned repos:

- `api-ai-wrapper-bundle`: wrapper around the private Web ex Machina AI API. Not reused.
- `contao-webex-ai-bundle`: back office SEO screen. Only the idea of a **review screen** is kept.

Why: clients and agencies already use their own AI. Contao should expose its content safely to it,
and a human stays in charge of every change.

## Goals

1. An MCP server inside Contao, reachable two ways:
   - **stdio**: `bin/console contao:mcp:server` for a local AI on the same machine.
   - **HTTP**: `POST /mcp` (MCP Streamable HTTP transport) for a remote AI.
2. **Read tools** for sites, page trees (all depths), pages, articles and their content, files/images.
3. **Propose tools**: the AI never writes content. It creates **proposals** (target, field, language,
   old value, new value, reason).
4. **Review screen** in the back office: list proposals, see old vs new, edit the new value, approve,
   reject, bulk approve / reject.
5. **Per-user tokens**: each back office user creates their own tokens. The AI acts with that user's
   rights (page mounts, file mounts, table and field permissions).

## Non-goals

- No AI calls, no prompts, no model settings in Contao.
- No direct write mode, not even as an option.
  *Note (2026-12-31): replaced by the approve-in-chat design
  (`2026-12-31-approve-in-chat-design.md`): with the opt-in `approve` scope, the user approves their
  own proposals from the chat, as themselves, and every approval is logged.*
- No Isotope, no Go Live, no Content Reminder, no install schemas yet. Those bundles will add their
  own tools later (see "Extension point").
- No front end user access. Back office users only.

## Anti-goals (fails even if it works)

- AI changes live content without a human approving it.
- A token gives more than its user could do in the back office.
- A token is stored in clear, or shared between users.
- Approving a proposal overwrites a change a human made since the proposal was created.

## Constraints

- Contao 5.7, Symfony 7.4, PHP 8.3+. Built on `contao-skeleton-bundle` 1.0.0 (same tooling: ECS,
  Rector, PHPStan level 6, PHPUnit 11, GitHub CI on PHP 8.3 and 8.4).
- Namespace `WebExMachina\McpBundle`. Table prefix `tl_mcp_`.
- MCP library: **`mcp/sdk` used directly** (decided). No `symfony/mcp-bundle`. The SDK is 0.x: pin a
  minor version, and keep SDK types inside a thin adapter layer so an upgrade touches few files.
- Must work right after install through the Contao Manager: no yaml for the site owner to edit.
- Old bugs never to repeat (from `contao-webex-ai-bundle`):
  - the SEO title is `tl_page.pageTitle`, not `tl_page.title` (page name);
  - every root page / site is handled, not only the first;
  - no shared token; secrets are hashed, never "encrypted then never decrypted";
  - sub pages at every depth are listed;
  - an empty page (no article, no content) returns an empty result, never an error.

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| A | `symfony/mcp-bundle` + `mcp/sdk` | Route and stdio command for free, but beta, pins old SDK `^0.9`, needs app config the Contao Manager does not write, no auth. |
| **B** | **`mcp/sdk` direct, own controller, command and auth** | One dependency, works on install, auth fully ours. Two small classes more than A. **Picked.** |
| C | Hand written JSON-RPC | No dependency, but we would chase the protocol ourselves. Dropped. |

Picked B because install-and-run on Contao Manager sites matters most, and auth must be ours anyway.

## How it works (decided parts)

### Access and auth

- Table `tl_mcp_token`: `pid` (backend user), `name`, `token_hash` (SHA-256), `token_prefix` (first
  8 chars, to recognise it), `scopes` (`read`, `propose`), `expires_at` (optional), `last_used_at`,
  `tstamp`.
- Token format `cmcp_<random 40 chars>`. Shown **once** at creation, then only the prefix.
- A user manages only their own tokens; an admin sees all and can revoke any.
- HTTP: `Authorization: Bearer <token>`. A Symfony authenticator on the `/mcp` route loads the
  backend user, so Contao's own permission checks (`ContaoCorePermissions`, page mounts, file mounts,
  `alexf`) apply unchanged. Disabled, locked or expired users/tokens are refused.
- HTTP is **off after install** (decided). An admin turns it on with a checkbox in the back office
  settings (`tl_settings`). When off, `/mcp` answers 404. When on, the route is rate limited per
  token and per IP, and requests with a foreign `Origin` header are refused.
- stdio always works (local shell access only). The token comes from env var `CONTAO_MCP_TOKEN` (or `--token`). Same lookup, same user,
  set in the token storage before the server starts.
- Each user/group gets a permission checkbox "Use MCP" (needed to create tokens) and "Review MCP
  proposals" (needed for the review screen). Admins have both.

### Tools (MCP tools, JSON in / JSON out)

Read (scope `read`), always filtered by the user's rights:

- `list_sites`: root pages (id, title, dns, language, fallback, published).
- `get_page_tree`: children of a page or root, optional `depth` (default unlimited), with id, title,
  pageTitle, type, published, hidden.
- `get_page`: one page: title, pageTitle, description, alias, language, robots, published, front end
  URL, list of articles.
- `get_article`: one article and its content elements (type, headline, text as plain text, image
  references, published).
- `list_files`: files in a folder, filter `images_only`, `missing_alt` (for a given language), with
  path, uuid, size, and `meta` per language (title, alt, caption).
- `list_proposals`: proposals made with this token's user, filter by status.

Propose (scope `propose`):

- `propose_change`: `target` (`page`, `article`, `content`, `file`), `id` (uuid for files), `field`,
  `language` (required for `file` meta, ignored otherwise), `value`, `reason` (optional text).
- Allowed fields (whitelist, extendable by config):
  - `page`: `pageTitle`, `description`
  - `article`: `title`, `teaser`
  - `content`: `headline`, `text`, `alt`, `imageTitle`, `caption` (last three only if the element
    overwrites file meta)
  - `file`: meta `title`, `alt`, `caption` for one language
- "Translations" means: proposing values in another language, either file meta for that language, or
  fields of the matching page/article/content in the other language's site tree. The AI finds the
  matching item with the read tools.
- The tool checks the user could edit that field in the back office. If not, it returns an error, no
  proposal is stored.
- A new proposal for the same target/field/language while one is pending replaces the pending one.

### Proposals

- Table `tl_mcp_proposal`: `token` (id), `user` (id), `target_table`, `target_id` (or file uuid),
  `field`, `language`, `old_value`, `new_value`, `reason`, `status` (`pending`, `approved`,
  `rejected`, `conflict`), `reviewed_by`, `reviewed_at`, `tstamp`.
- On approve: if the live value is no longer `old_value`, the proposal becomes `conflict` and is not
  applied; the screen shows the three values and the reviewer can approve again on purpose.
- Writes go through Contao's `Versions` so every applied change can be undone from the normal
  back office version history.

### Rules settled after review (builder's calls, to check)

- **Rich text**: `get_article` returns each `text` as both `html` and `plain`. Proposals for `text`
  carry HTML, cleaned with Contao's input filter and the allowed tags from settings. `headline` is
  proposed as a plain string; its unit (h1–h6) is kept as is. Conflict check compares the stored raw
  value.
- **Reviewer rights**: the reviewer also needs edit rights on the target (page mounts, file mounts,
  field). The list shows only proposals the reviewer could apply. Admins see all.
- **Apply path**: model save + `Versions`, then the field's DCA `save_callback`s, then cache tag
  invalidation (`contao.db.<table>.<id>`). No `onsubmit_callback` (it expects a form).
- **Replace rule**: a new proposal replaces only a pending one from the **same user** for the same
  target/field/language. Proposals from other users stay side by side.
- **Targets are pluggable**: a `ProposalTarget` interface (read live value, check permission, apply).
  Page, article, content and file are the four built-in targets; other bundles (Isotope later) add
  theirs as tagged services.

### Review screen

- Back office menu entry "MCP" with two parts: **Proposals** and **My tokens**.
- Proposals: filter by site, status, type; each row shows target (with link to edit it), field,
  language, old value, new value (editable), reason, who/when. Buttons: approve, reject; checkboxes
  for bulk approve/reject. CSRF tokens on every action.
- Tokens: create (name, scopes, expiry), list with prefix and last use, revoke.

### Extension point

Tools are tagged services (`contao_mcp.tool`). Other bundles (Go Live, Content Reminder, install
schemas) add their own tools by implementing the bundle's tool interface. The core bundle only knows
the interface, not the SDK internals.

### Logging

Each tool call writes a line in the Contao system log (user, token prefix, tool, result ok/error).
`last_used_at` is updated on each request.

## Left to the builder

- Exact SDK classes, HTTP session storage choice (must survive between requests without extra setup).
- Plain text extraction from rich text, front end URL generation.
- JSON schema details for tool inputs and outputs.
- Back office screen markup (Twig, Contao back end styles, no jQuery, no Tailwind).
- Test layout. At least: token auth, permission filtering, field whitelist, conflict on approve,
  empty page.
