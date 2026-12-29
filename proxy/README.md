# API / Lightning Proxy README

## Update

Replace the 'v1' folder, making sure to leave the config.php file intact.

## API Proxy

* Control your own keys and request limits.
* Host this folder on your webserver as your personal API proxy.
* Enter your API keys in the config.php file.
* In the Bitrequest app, go to Settings -> Advanced -> API Proxy and connect to your webserver.

## URL Shortener

* Use your webserver for your personal shortlinks.
* In the Bitrequest app, go to Settings -> Advanced -> URL Shortener and connect to your proxy server.

## Lightning RPC Proxy

* Connect your Lightning node to the Bitrequest app securely.
* Host this folder on your webserver as your personal Lightning RPC proxy.
* Enter your Lightning host and keys in the config.php file.
* In the Bitrequest app, go to Currencies -> Bitcoin -> Settings -> Lightning Network and connect to your webserver.
* Select your Lightning implementation.
* Spark requires only an identity key — no node or host needed.
* NWC requires only a connection URI — no node or host needed.

## Shared files

Team invites, shared backups and CSV exports are stored encrypted on the proxy and deleted after one week (cache folder "1w"). Anyone holding the share link can decrypt the file it points to.

## Folder permissions

(For Nginx) you might have to chmod the following api folders to 755 (or 775 if the web server group needs write access) in order to cache files: "v1" (or pre-create "v1/cache"), "ln/api" and "inv/api".

(For Nginx) the cache folders hold Lightning node credentials and must not be served. Apache is covered by `v1/.htaccess`; Nginx ignores that file, so add this to your server block:

```nginx
location ~ /cache/ {
    deny all;
    return 403;
}
```

## Lightning Setup:

### Connect:

* **LND:** host: {REST host}, key: {Invoice Macaroon (hex)}
* **core-lightning:** host: {API host}, key: 'Invoice Rune'
* **LNbits:** host: {API host}, key: 'Invoice/read key'
* **Spark:** key: {Identity public key (66 hex, compressed)} — no host required. The app takes your Spark address (spark1...) and converts it.
* **NWC:** key: {NWC connection URI} — no host required

### Receive-only keys:

The proxy refuses to cache keys that can spend (LND, core-lightning, LNbits, NWC). Use a key that can only create and look up invoices:

* **LND:** use the invoice macaroon, not `admin.macaroon`. It is in the LND data folder under `data/chain/bitcoin/mainnet/invoice.macaroon`. Convert it to hex:
  ```
  xxd -p -c 1000 invoice.macaroon
  ```
  To bake a fresh one with the same permissions:
  ```
  lncli bakemacaroon invoices:read invoices:write address:read address:write onchain:read --save_to=invoice.macaroon
  ```
* **core-lightning:** create a rune that is restricted to the methods Bitrequest uses (run on the node, `commando-rune` on older versions):
  ```
  lightning-cli createrune restrictions='[["method=invoice","method=listinvoices","method=waitinvoice","method=waitanyinvoice","method=getinfo","method=decode","method=decodepay"]]'
  ```
  Use the `rune` value from the output. The built-in `readonly` preset and the admin rune shown in node dashboards are rejected, because they allow more than invoice calls.
* **LNbits:** use the 'Invoice/read key' from the wallet's API info panel, not the 'Admin key'.
* **NWC:** create a connection that only has these permissions: read node info, create invoices, lookup status of invoices and read transaction history. Do not enable any payment permissions.

### Settings:

* **API key:**  Secure your Lightning proxy calls with your personal key. (optional)  
* **successAction:**  Display a personal message in your client's wallet after a successful payment. (optional)  
* **callback:**  Set callback URL to receive status updates. [Documentation and sample templates](https://github.com/bitrequest/webshop-integration/). (optional)  
* **local_tracking:**  Receive callbacks for point-of-sale requests.
* **remote_tracking:** Receive callbacks for shared requests.  
* **logo:** Display your logo on LNURL-enabled Lightning wallets. (512x512px / base64-encoded) 

## Lightning API:

**Endpoint:** {API proxy}/proxy/v1/ln/api/

**Method:** POST, form-encoded (`application/x-www-form-urlencoded`). JSON request bodies are not read. All responses are JSON.

```bash
curl {API proxy}/proxy/v1/ln/api/ \
  -d fn=ln-create-invoice -d imp=lnd -d amount=10000 \
  -d memo=Coffee -d id=abc123 -d expiry=3600 -d x-api={$api-key}
```

Available endpoints:
* put
* ln-create-invoice
* ln-invoice-status
* ln-request-status
* ln-invoice-decode
* ln-list-invoices

### Common parameters:

| Field | Description |
|---|---|
| `fn` | Endpoint name |
| `imp` | "lnd" / "core-lightning" / "lnbits" / "spark" / "nwc". Not needed for `put` and `ln-request-status` |
| `id` | Payment id, chosen by you. Allowed characters: `a-z A-Z 0-9 _ -` |
| `x-api` | Required if an API key is set in config.php. The key itself, or the first 10 characters of its SHA-256 hash |

### Amounts:

All amounts, in requests and responses, are in **millisatoshis** (1 sat = 1000).

LNbits and Spark only support whole satoshis: the remainder is dropped (10999 becomes 10 sats).

### Tracking an invoice:

`ln-invoice-status` only answers for invoices that are bound to a payment id:

1. `put` to register the payment id.
2. `ln-create-invoice` with the same `id` and `b11=true`.
3. `ln-invoice-status` with that `id` and the returned `hash` (Spark: `request_id`).

Creating an invoice without these steps works, but its status can't be queried through the proxy.

### put:

| Field | Required | Description |
|---|---|---|
| `pl[status]` | yes | Payment id |
| `rqtype` | no | "local" / "checkout" / "outgoing" / "incoming" |

Response:

```jsonc
{
  "creds": false,
  "cred_error": null,
  "stat": true, // payment id registered
  "content": { "pid": "abc123", "rqtype": "checkout", "proxy": "app.bitrequest.io", "status": "waiting", "version": "0.057" },
  "version": "0.057"
}
```

### ln-create-invoice:

| Field | Required | Description |
|---|---|---|
| `imp` | yes | Implementation |
| `amount` | yes | Millisatoshis |
| `id` | core-lightning, tracking | Used as the core-lightning label, so it must be unique there |
| `memo` | no | Invoice description. " (LNURL)" is appended when the host comes from config.php |
| `expiry` | no | Seconds, default 60. Spark ignores it and uses 3000 |
| `b11` | no | "true": store the invoice under `id` for tracking. Sets `rqtype` to "outgoing" |

Response:

```jsonc
{
  "bolt11": "lnbc100n1...",
  "hash": "298c817479b66ef6a1e0ed2fcaf43537c32fc64df32a4b9b580029ad1d8c3e0e",
  "invoice": {}, // raw node response, preimage removed
  "proxy": "app.bitrequest.io",
  "type": "lnurl", // where the host came from
  "error": null,
  "tor": false,
  "request_id": "019c7179-2125-..." // Spark only
}
```

### ln-invoice-status:

| Field | Required | Description |
|---|---|---|
| `imp` | yes | Implementation |
| `id` | yes | Payment id the invoice was created with |
| `hash` | yes | Payment hash (Spark: `request_id`) |
| `type` | no | Echoed back as `rqtype` |
| `callback` | no | "yes": call `callback_url` on paid or canceled. Requires `type` |

Response:

```jsonc
{
  "pid": "abc123",
  "rqtype": "checkout", // false if type is not sent
  "proxy": "app.bitrequest.io",
  "status": "paid", // "pending" | "paid" | "canceled" | "accepted" (LND) | "unknown"
  "bolt11": "lnbc3u1...",
  "hash": "4a63df415f5f79a22a22dc7fe362f62d2c53b8cfc929f8c88da35a211785f6e0",
  "amount": 300000,
  "amount_paid": 300000, // null until paid
  "timestamp": 1647712620000, // milliseconds
  "txtime": 1647712620000,
  "conf": 1,
  "request_id": "019c7179-2125-...", // Spark only
  "transfer_id": "019c7179-7892-..." // Spark only (sparkscan.io tx link)
}
```

### ln-request-status:

Returns the stored record for a payment id. It does not query the node.

| Field | Required | Description |
|---|---|---|
| `id` | yes | Payment id |

Response: `{"status": "not found"}` for unknown ids. After `put`:

```json
{
  "pid": "abc123",
  "rqtype": "checkout",
  "proxy": "app.bitrequest.io",
  "status": "waiting",
  "version": "0.057"
}
```

Once an invoice is stored, the record has `status` "pending" plus `bolt11`, `hash`, `amount`, `timestamp` and `expiry`.

### ln-invoice-decode:

| Field | Required | Description |
|---|---|---|
| `imp` | yes | Implementation |
| `hash` | yes | Payment hash (Spark: `request_id`) |

Response: the node's invoice object, preimage removed. The format differs per implementation.

### ln-list-invoices:

| Field | Required | Description |
|---|---|---|
| `imp` | yes | Implementation |

Response: the node's own response plus connection info. The format differs per implementation (LNbits returns wallet info, Spark only the connection state).

```jsonc
{
  "invoices": [],
  "mdat": { "connected": true, "type": "lnurl" }
}
```

### Errors:

```json
{ "error": { "message": "Wrong API key for lightning Proxy", "code": 2 } }
```

`code` is 2 for a wrong or missing API key and null for most other errors. Node errors on invoice creation can also arrive as a string in `error`.
