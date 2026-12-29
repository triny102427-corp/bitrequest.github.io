<?php
ini_set("display_errors", "0");
include_once __DIR__ . "/../../config.php";

const SERVER_INFO = ["name" => "bitrequest-lightning", "version" => "0.1.0"];
const MODERN_VERSION = "2026-07-28";
const LEGACY_VERSIONS = ["2025-11-25", "2025-06-18", "2025-03-26"];
const INSTRUCTIONS = "Create Lightning invoices and check whether they are paid. Amounts are in sats. Keep payment_id and hash from a created invoice to check its status.";

const ALLOWED_ORIGINS = [];
const IMPLEMENTATIONS = ["lnd", "core-lightning", "lnbits", "nwc", "spark"];

$api_key = (string) ($lightning_setup["apikey"] ?? "");
$mcp_key = (string) ($lightning_setup["mcp_key"] ?? "");
$blocked = "";
$imp = "";
foreach (["lnd", "core-lightning", "lnbits", "nwc", "spark"] as $option) {
    $cred = $lightning_setup[$option] ?? [];
    if (!empty($cred["key"]) && (!isset($cred["host"]) || $cred["host"] !== "")) {
        $imp = $option;
        break;
    }
}
$imp = in_array($_GET["imp"] ?? "", ["lnd", "core-lightning", "lnbits", "nwc", "spark"], true) ? $_GET["imp"] : $imp;
$https = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off") || ($_SERVER["HTTP_X_FORWARDED_PROTO"] ?? "") === "https";
$proxy = ($https ? "https://" : "http://") . ($_SERVER["HTTP_HOST"] ?? "") . dirname($_SERVER["SCRIPT_NAME"] ?? "", 3);

const TOOLS = [
    [
        "name" => "create_lightning_invoice",
        "description" => "Create a Lightning invoice so someone can pay the merchant. Returns the bolt11 invoice to show the payer.",
        "inputSchema" => [
            "type" => "object",
            "properties" => [
                "amount_sats" => ["type" => "integer", "minimum" => 1, "description" => "Amount in satoshis"],
                "memo" => ["type" => "string", "description" => "Invoice description"],
                "implementation" => ["type" => "string", "enum" => IMPLEMENTATIONS, "description" => "Only when the user names a backend"],
                "expiry_seconds" => ["type" => "integer", "minimum" => 60, "description" => "Default 3600. Ignored by Spark"]
            ],
            "required" => ["amount_sats"]
        ]
    ],
    [
        "name" => "get_invoice_status",
        "description" => "Check whether an invoice made with create_lightning_invoice is paid.",
        "inputSchema" => [
            "type" => "object",
            "properties" => [
                "payment_id" => ["type" => "string"],
                "hash" => ["type" => "string"],
                "implementation" => ["type" => "string", "enum" => IMPLEMENTATIONS, "description" => "As returned when the invoice was created"]
            ],
            "required" => ["payment_id", "hash"]
        ],
        "annotations" => ["readOnlyHint" => true]
    ]
];

function proxy_call(array $params) {
    global $proxy, $imp, $api_key;
    $params["imp"] = $imp;
    if ($api_key !== "") {
        $params["x-api"] = substr(hash("sha256", $api_key), 0, 10);
    }
    $ch = curl_init(rtrim($proxy, "/") . "/v1/ln/api/");
    curl_setopt_array($ch, [
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        throw new RuntimeException("Proxy unreachable: " . curl_error($ch));
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException("Invalid proxy response, HTTP " . curl_getinfo($ch, CURLINFO_HTTP_CODE));
    }
    if (!empty($data["error"])) {
        $error = $data["error"];
        throw new RuntimeException(is_array($error) ? (string) ($error["message"] ?? "Unknown proxy error") : $error);
    }
    return $data;
}

function use_implementation(array $args) {
    global $imp, $lightning_setup;
    $wanted = $args["implementation"] ?? "";
    if ($wanted === "") {
        return;
    }
    if (!in_array($wanted, IMPLEMENTATIONS, true) || empty($lightning_setup[$wanted]["key"]) || ($lightning_setup[$wanted]["host"] ?? null) === "") {
        throw new RuntimeException("No credentials for this implementation in config.php");
    }
    $imp = $wanted;
}

function create_lightning_invoice(array $args) {
    global $imp;
    use_implementation($args);
    $sats = filter_var($args["amount_sats"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
    if ($sats === false) {
        throw new RuntimeException("amount_sats must be a positive integer");
    }
    $id = bin2hex(random_bytes(8));
    $put = proxy_call(["fn" => "put", "pl" => ["status" => $id], "rqtype" => "checkout"]);
    if (($put["stat"] ?? false) !== true) {
        throw new RuntimeException("Proxy could not register the payment id");
    }
    $invoice = proxy_call([
        "fn" => "ln-create-invoice",
        "id" => $id,
        "amount" => $sats * 1000,
        "memo" => (string) ($args["memo"] ?? ""),
        "expiry" => max(60, (int) ($args["expiry_seconds"] ?? 3600)),
        "b11" => "true"
    ]);
    if (empty($invoice["bolt11"])) {
        throw new RuntimeException("No invoice returned");
    }
    return [
        "payment_id" => $id,
        "hash" => $invoice["request_id"] ?? $invoice["hash"],
        "bolt11" => $invoice["bolt11"],
        "amount_sats" => $sats,
        "implementation" => $imp
    ];
}

function get_invoice_status(array $args) {
    use_implementation($args);
    $status = proxy_call([
        "fn" => "ln-invoice-status",
        "id" => (string) ($args["payment_id"] ?? ""),
        "hash" => (string) ($args["hash"] ?? ""),
        "type" => "checkout"
    ]);
    return [
        "status" => $status["status"] ?? "unknown",
        "amount_sats" => ($status["amount"] ?? 0) / 1000,
        "amount_paid_sats" => isset($status["amount_paid"]) ? $status["amount_paid"] / 1000 : null
    ];
}

function reply(array $message) {
    return ["jsonrpc" => "2.0"] + $message;
}

function fail($id, int $code, string $message, $data = null) {
    $error = ["code" => $code, "message" => $message];
    if ($data !== null) {
        $error["data"] = $data;
    }
    return reply(["id" => $id, "error" => $error]);
}

function handle(array $request) {
    global $blocked;
    if (!isset($request["id"], $request["method"])) {
        return null;
    }
    $id = $request["id"];
    $params = $request["params"] ?? [];
    $version = $params["_meta"]["io.modelcontextprotocol/protocolVersion"] ?? null;

    if ($version !== null && $version !== MODERN_VERSION) {
        return fail($id, -32022, "Unsupported protocol version", [
            "supported" => array_merge([MODERN_VERSION], LEGACY_VERSIONS),
            "requested" => $version
        ]);
    }

    $capabilities = ["tools" => new stdClass()];
    $cache = ["ttlMs" => 3600000, "cacheScope" => "private"];

    switch ($request["method"]) {
        case "initialize":
            $asked = $params["protocolVersion"] ?? "";
            $result = [
                "protocolVersion" => in_array($asked, LEGACY_VERSIONS, true) ? $asked : LEGACY_VERSIONS[0],
                "capabilities" => $capabilities,
                "serverInfo" => SERVER_INFO,
                "instructions" => INSTRUCTIONS
            ];
            break;
        case "server/discover":
            $result = [
                "supportedVersions" => [MODERN_VERSION],
                "capabilities" => $capabilities,
                "instructions" => INSTRUCTIONS
            ] + $cache;
            break;
        case "ping":
            $result = new stdClass();
            break;
        case "tools/list":
            $result = ["tools" => TOOLS] + ($version ? $cache : []);
            break;
        case "tools/call":
            $name = $params["name"] ?? "";
            if (!in_array($name, array_column(TOOLS, "name"), true)) {
                return fail($id, -32602, "Unknown tool");
            }
            try {
                if ($blocked !== "") {
                    throw new RuntimeException($blocked);
                }
                $output = $name((array) ($params["arguments"] ?? []));
                $result = [
                    "content" => [["type" => "text", "text" => json_encode($output)]],
                    "structuredContent" => $output,
                    "isError" => false
                ];
            } catch (RuntimeException $e) {
                $result = [
                    "content" => [["type" => "text", "text" => $e->getMessage()]],
                    "isError" => true
                ];
            }
            break;
        default:
            return fail($id, -32601, "Method not found");
    }

    if ($version !== null) {
        $result = [
            "resultType" => "complete",
            "_meta" => ["io.modelcontextprotocol/serverInfo" => SERVER_INFO]
        ] + (array) $result;
    }
    return reply(["id" => $id, "result" => $result]);
}

function http_exit(int $status, ?array $message = null) {
    http_response_code($status);
    if ($message !== null) {
        header("Content-Type: application/json");
        echo json_encode($message, JSON_UNESCAPED_SLASHES);
    }
    exit;
}

function serve_http() {
    global $imp, $api_key, $mcp_key, $https, $lightning_setup, $blocked;
    $request = json_decode((string) file_get_contents("php://input", false, null, 0, 16384), true);
    if (!$https) {
        http_exit(403);
    }
    if (isset($_SERVER["HTTP_ORIGIN"]) && !in_array($_SERVER["HTTP_ORIGIN"], ALLOWED_ORIGINS, true)) {
        http_exit(403);
    }
    $auth = $_SERVER["HTTP_AUTHORIZATION"] ?? $_SERVER["REDIRECT_HTTP_AUTHORIZATION"] ?? "";
    $header_key = $_SERVER["HTTP_X_API_KEY"] ?? "";
    if (($lightning_setup["mcp"] ?? "no") !== "yes") {
        $blocked = "Error, MCP is disabled in config.php";
    } elseif ($api_key === "") {
        $blocked = "Error, set API key in config.php";
    } elseif ($mcp_key === "" || $mcp_key === $api_key) {
        $blocked = "Error, set a separate MCP key in config.php";
    }
    if ($blocked === "" && !hash_equals("Bearer " . $mcp_key, $auth) && !hash_equals($mcp_key, $header_key)) {
        header("WWW-Authenticate: Bearer");
        http_exit(401);
    }
    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        header("Allow: POST");
        http_exit(405);
    }
    if ($blocked === "" && $imp === "") {
        $blocked = "Error, set Lightning credentials in config.php";
    }
    if (!is_array($request)) {
        http_exit(400, fail(null, -32700, "Parse error"));
    }
    $version = $request["params"]["_meta"]["io.modelcontextprotocol/protocolVersion"] ?? null;
    if ($version !== null) {
        $method = $request["method"] ?? "";
        $mismatch = ($_SERVER["HTTP_MCP_PROTOCOL_VERSION"] ?? "") !== $version
            || ($_SERVER["HTTP_MCP_METHOD"] ?? "") !== $method
            || ($method === "tools/call" && ($_SERVER["HTTP_MCP_NAME"] ?? "") !== ($request["params"]["name"] ?? ""));
        if ($mismatch) {
            http_exit(400, fail($request["id"] ?? null, -32020, "Header mismatch"));
        }
    }
    $response = handle($request);
    if ($response === null) {
        http_exit(202);
    }
    $code = $response["error"]["code"] ?? null;
    $status = $version !== null && $code === -32601 ? 404 : ($code === -32022 ? 400 : 200);
    http_exit($status, $response);
}

serve_http();