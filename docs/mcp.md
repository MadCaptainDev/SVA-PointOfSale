# Connect an AI app to SVA POS (MCP)

The POS has a read-only MCP endpoint, so an AI app such as Claude can answer
questions like "today's GST and Non-GST sales", "who owes us money" or
"which sarees are low on stock".

- URL: `https://<your POS domain>/api/mcp`
- Sign-in: `Authorization: Bearer <MCP token>` header
- Read only: no tool can create, change or delete anything.
- Each token acts as one POS user and sees only what that user's role allows.
- GST and Non-GST are always reported separately.

## 1. Make a token (on the server, over SSH)

```
php artisan mcp:token you@example.com --name="Claude on my laptop"
```

It prints the URL and the token once. Tokens expire after 90 days
(`--days=30` to change, `--days=0` for never).

Use a staff user with fewer permissions if the AI app should see less.

List or remove tokens:

```
php artisan mcp:token you@example.com --list
php artisan mcp:token you@example.com --revoke=5      # one token by id
php artisan mcp:token you@example.com --revoke=all
```

Normal POS login tokens do not work here, and MCP tokens do not work in the POS app.

## 2. Add it to your AI app

**Claude Code**

```
claude mcp add --transport http sva-pos https://<your POS domain>/api/mcp \
  --header "Authorization: Bearer <token>"
```

**Claude (claude.ai / Desktop), custom connector**: Settings > Connectors >
Add custom connector, URL above, and the token as an `Authorization` request
header (`Bearer <token>`). Request headers are only offered to some
organizations right now; OAuth sign-in is not built yet.

Any other MCP client that supports Streamable HTTP and custom headers works too.

## Tools

| Tool | What it answers | POS permission needed |
| - | - | - |
| `sales_summary` | Bills, sales, tax, payments received, returns for a date range | Reports or Dashboard |
| `list_sales` | Sale bills with customer, paid and due; filter by customer, payment status | Sale or POS screen |
| `get_sale` | One bill by number, with items and payments | Sale or POS screen |
| `purchases_summary` | Purchase bills, amount and tax for a date range | Purchase |
| `list_purchases` | Purchase bills with supplier; filter by supplier | Purchase |
| `search_products` | Price, cost and stock per warehouse | Products |
| `low_stock` | Products at or below their stock alert level | Products |
| `customer_dues` | Customers who still owe money, biggest first | Customers or Reports |
| `top_products` | Best sellers for a date range | Reports |

Dates are `YYYY-MM-DD` in India time; with no date the tools use today.

## Technical notes

- Plain Laravel, no extra Composer package (the server has no `composer install` step on deploy).
- Stateless JSON-RPC over Streamable HTTP, JSON responses, no sessions.
  Protocol versions 2025-03-26, 2025-06-18 and 2025-11-25 via `initialize`.
  Newer stateless clients get a 400 and fall back to `initialize`.
- Code: `app/Mcp/McpServer.php` (protocol), `app/Mcp/PosTools.php` (tools),
  `app/Http/Controllers/McpController.php` (HTTP + sign-in),
  `app/Console/Commands/McpTokenCommand.php` (tokens). Tests: `tests/Feature/McpServerTest.php`.
- Uses the existing `personal_access_tokens` table; no migration.
