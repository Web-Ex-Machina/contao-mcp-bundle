# Contao MCP Bundle

Let any AI read your Contao site and suggest SEO and translation fixes, through the [Model Context Protocol](https://modelcontextprotocol.io). A human approves every change, in the back office or in the chat.

- Works with any MCP client: Claude Desktop, Claude Code, local models, cloud agents…
- No AI inside, no AI API key: you bring your own AI.
- The AI never writes content on its own. It makes **proposals**; you approve, edit or reject them, in the back office or, with an opt-in token scope, in the chat.
- The AI acts with **your** Contao rights: page mounts, file mounts and field permissions apply.

> [!WARNING]
> This bundle is experimental, any contributions are welcome!

## Requirements

- Contao 5.7, PHP 8.3+

## Installation

```bash
composer require webexmachina/contao-mcp-bundle
```

Then update the database (`contao:migrate` or the Contao Manager).

## Setup

1. **Rights.** In *Users* or *User groups*, section *MCP*: tick **Use MCP** (create tokens) and/or **Review MCP proposals**. Admins have both.
2. **Token.** In the back office menu *MCP (AI) → My MCP tokens*, create a token. Copy it: it is shown once.
   - *Read the site* is always on. Untick *Make proposals* for a read-only AI.
   - *Approve and publish* (off by default, only for users who may review): the AI applies the proposals you approve in the chat (see [Approving in the chat](#approving-in-the-chat)).
3. **Connect your AI**, locally or remotely (below).
4. **Review.** *MCP (AI) → AI proposals* lists the pending proposals.

### Local AI (stdio)

The AI runs the Contao console on the same machine.

Claude Code:

```bash
claude mcp add contao --env CONTAO_MCP_TOKEN=cmcp_… -- php /path/to/site/vendor/bin/contao-console contao:mcp:server
```

Claude Desktop (`claude_desktop_config.json`):

```json
{
    "mcpServers": {
        "contao": {
            "command": "php",
            "args": ["/path/to/site/vendor/bin/contao-console", "contao:mcp:server"],
            "env": { "CONTAO_MCP_TOKEN": "cmcp_…" }
        }
    }
}
```

### Remote AI (HTTP)

The HTTP endpoint is **off** after install. An admin turns it on in *System → Settings → MCP (AI access)*.

```bash
claude mcp add --transport http contao https://www.example.com/mcp --header "Authorization: Bearer cmcp_…"
```

- Answers only on the domains of your root pages (and `localhost`). Requests from a browser of another origin are refused.
- Rate limits: 120 requests per minute per IP, 60 per token.

## Tools

| Tool | Scope | What it does |
|---|---|---|
| `list_sites` | read | Root pages (one per domain / language) |
| `get_page_tree` | read | Sub pages at every depth (or `depth`) |
| `get_page` | read | Page name (`title`), SEO title (`pageTitle`), SEO description, URL, articles |
| `get_article` | read | Article and its content elements, text as HTML and plain text |
| `list_files` | read | Files and their meta data per language; `missingAlt` finds images without alt text |
| `list_proposals` | read | Your proposals and their status |
| `propose_change` | propose | Proposes a new value for one field |
| `propose_create` | propose | Proposes a new page, article or text element under a parent (or changes your pending one) |
| `withdraw_proposal` | propose | Withdraws one of your pending proposals (only when you ask) |
| `approve_proposals` | approve | Applies your own proposals you approved in the chat, and publishes new pages |
| `reject_proposals` | approve | Rejects your own proposals you turned down in the chat |

Fields that can be proposed:

| Target | Fields |
|---|---|
| `page` | `pageTitle`, `description` |
| `article` | `title`, `teaser` |
| `content` | `headline`, `text`; `alt`, `imageTitle`, `caption` if the element overwrites the file meta |
| `file` (id = UUID, needs `language`) | `title`, `alt`, `caption` |

For translations, the AI proposes on the matching item of the other language's site, or the file meta in that language.

Change the list in `config/config.yaml` (a type given here replaces its default list):

```yaml
contao_mcp:
    fields:
        page: [pageTitle, description, alias]
    create_fields:
        page: [title, alias, pageTitle]
```

`create_fields` is the same for new records (see below).

## Creating pages and content

`propose_create` proposes a new `page`, `article` or `content` (text element). Nothing is inserted until a reviewer approves it.

- `parent`: ID of an existing parent (a page for `page` and `article`, an article for `content`); `after`: sibling to insert after, default last.
- `parentProposal`: ID of your own pending creation, to propose a whole tree (page, its articles, their texts) before anything exists.
- `fields` (defaults): `page` = `title`, `alias`, `pageTitle`, `description`; `article` = `title`, `teaser`, `inColumn`; `content` = `text` (HTML), `headline`, `headlineUnit` (h1 to h6).
- New pages are created **unpublished**; articles and texts are published. The rights are those of the back office: the AI's user must be allowed to create the record when proposing (under a proposed parent, a page is checked against the nearest existing page, an article against the article module, and a text against the article module and the text element), the reviewer when approving.
- The reviewer can **Approve with children**: the proposal and everything placed under it are inserted, parents first. Rejecting or withdrawing a creation does the same to its pending children.
- The AI changes (`propose_create` with `proposal`) or withdraws (`withdraw_proposal`) its own pending proposals only when the user asks.

## Review

- **Approve** writes the value like a save in the back office: a new version (undo from the version history), `save_callback`s, cache invalidation.
- You can **edit** the proposed value before approving.
- If someone changed the field since the proposal, it becomes a **conflict**: nothing is written, the screen shows the value now in the database. *Apply anyway* overwrites it on purpose.
- A reviewer only sees and applies proposals they could edit themselves.
- HTML is cleaned with the allowed tags of the settings; scripts are removed.

## Approving in the chat

With the *Approve and publish* scope, you can say yes in the chat instead of opening the back office: the AI shows what will change, you agree, it calls `approve_proposals`.

- Only **your own** pending proposals (made with your tokens), as **you**: your review right and your edit and create rights apply, exactly as with the *Approve* button. The review right is checked again at every HTTP request, and each time the local server starts.
- `proposals`: the IDs; `withChildren` (default true): a creation's pending children are approved with it, parents first; `publish` (default true): new pages are inserted **published** if you may publish pages, unpublished otherwise (the result says which).
- A conflict is reported, never forced: *Apply anyway* and edited values stay in the back office. One bad ID fails alone; the others still run.
- The result gives, per proposal, its status, the ID of the created record and the public URL of the page concerned.
- `reject_proposals` records a "no", with an optional `reason`; a rejected creation takes its pending children along.
- Each approval and rejection is logged in the Contao system log, with your user and the token prefix; the record changes are in the version history.

> [!IMPORTANT]
> Contao cannot see the chat. It only sees your token calling `approve_proposals`. What stops an AI from approving without asking you is your AI client (Claude asks before each tool call unless you allowed the tool), helped by the tool's description and MCP annotations (`destructiveHint`). Nothing on the server can prove you said yes. Give this scope only to tokens used with a client you trust to ask you, and keep it off otherwise.

## For developers

Other bundles can add their own:

- **tools**: implement `WebExMachina\McpBundle\Tool\McpToolInterface` (autoconfigured, tag `contao_mcp.tool`);
- **proposal targets** (e.g. products): implement `WebExMachina\McpBundle\Proposal\ProposalTargetInterface` (tag `contao_mcp.proposal_target`), and add its fields to `contao_mcp.fields`.

The `mcp/sdk` classes are only used in `src/Mcp/` and the two entry points (`McpServerCommand`, `McpController`).

### Quality tools

| Command | What it does |
|---|---|
| `composer check-cs` / `composer fix-cs` | Coding standard (Contao Easy Coding Standard) |
| `composer rector-dry` / `composer rector` | Rector |
| `composer phpstan` | Static analysis (level 6) |
| `composer test` | PHPUnit |
| `composer ci` | All of the above, like the CI |

## License

[Apache 2.0](LICENSE)
