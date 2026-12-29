# Bitrequest Lightning MCP Server

Lets an AI app create Lightning invoices through your self-hosted Bitrequest proxy and check whether they are paid.

This is an early mock-up.

## Requirements

* A working Bitrequest proxy with PHP and the curl extension
* HTTPS. Plain HTTP requests are refused
* A receive-only Lightning credential (see the proxy README)

## Setup

1. Save the server as `proxy/v1/mcp/index.php`.
2. In `proxy/config.php`, enter your Lightning credentials as usual.
3. In the same file, set `apikey` and these two entries in `$lightning_setup`:

```php
"mcp" => "yes",
"mcp_key" => "a-long-random-key",
```

The MCP server is off unless `mcp` is `"yes"`. `mcp_key` is the key your AI app uses, and it must differ from `apikey`. Generate one with `openssl rand -hex 32`.

If several implementations have credentials, the first one is used: LND, core-lightning, LNbits, NWC, Spark. To change the default, add `?imp=spark` (or another name) to the endpoint URL. You can also name one when you ask, for example "create an invoice with LNbits".

The endpoint is:

```
https://your-proxy.example/proxy/v1/mcp/
```

Keep the trailing slash.

## Test

```bash
curl https://your-proxy.example/proxy/v1/mcp/ \
  -H "Authorization: Bearer your-mcp-key" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

The response lists two tools.

## Connect a client

### Claude Code

Add to `.mcp.json` in your project folder:

```json
{
  "mcpServers": {
    "bitrequest": {
      "type": "http",
      "url": "https://your-proxy.example/proxy/v1/mcp/",
      "headers": { "Authorization": "Bearer your-mcp-key" }
    }
  }
}
```

Do not commit this file with your key in it.

### Claude app

Add a custom connector with the endpoint URL and put `Bearer your-mcp-key` in an `Authorization` header under "Request headers". This option is in beta and not available on every account. OAuth is not supported by this server.

## Usage

Ask for example:

* "Make a Lightning invoice for 2100 sats for a coffee"
* "Is it paid?"

| Tool | Description |
|---|---|
| `create_lightning_invoice` | `amount_sats` (required), `memo`, `expiry_seconds` (default 3600, ignored by Spark), `implementation` |
| `get_invoice_status` | `payment_id`, `hash` and `implementation` of a created invoice |

Amounts are in **sats**. The server converts them to the millisatoshis the proxy expects.

There is no notification when an invoice is paid. The status is checked when you ask.

## Errors

Configuration errors (`Error, ...`) are returned as the result of a tool call, so the AI app can show them to you. While one applies, no key is needed to connect and no tool does anything.

| Response | Cause |
|---|---|
| `Error, MCP is disabled in config.php` | `mcp` is not `"yes"` |
| `Error, set API key in config.php` | `apikey` is empty |
| `Error, set a separate MCP key in config.php` | `mcp_key` is empty or equals `apikey` |
| `Error, set Lightning credentials in config.php` | No implementation has a key (and host, where needed) |
| `401` | Wrong or missing MCP key in the client |
| `403` | Plain HTTP, or the client sends an `Origin` header. Add it to `ALLOWED_ORIGINS` in `index.php` |
| `405` | Not a POST request. Opening the URL in a browser gives this or `401` |
| `Proxy unreachable` | The server can't reach its own public address |

## Server notes

* **Apache:** if a correct key gives `401`, the `Authorization` header is probably stripped. Send `X-API-Key: your-mcp-key` instead.
* **Nginx:** `index.php` must be an index file for the folder. Make sure the cache folders are blocked, as described in the proxy README.
* **Behind a TLS terminating proxy:** forward `X-Forwarded-Proto`.
* The cache folder in `ln/api` must be writable, as for the Lightning proxy itself.

## Security

Anyone with the MCP key can create invoices on your node. With receive-only credentials they can't spend funds.

The MCP server only accepts `mcp_key`, so `apikey`, and the hash of it carried in Bitrequest payment links, don't give access to it.

`apikey` still protects the Lightning proxy API itself. Anyone holding its hash can use that API, including listing invoices.
