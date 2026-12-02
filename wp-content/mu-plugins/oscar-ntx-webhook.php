<?php
/**
 * OSCAR Nhat Tin Express (NTX) webhook receiver → Telegram.
 *
 * NTX pushes a JSON body to the partner callback URL on every bill status
 * change (GET/POST/PUT). Config on NTX web portal: URL, method, and header
 * `Authorization: <token>`. Docs:
 * https://docs.ntlogistics.vn/vi/docs/api-reference/bill/webhook
 *
 * Env required in the WordPress container:
 *   OSCAR_NTX_WEBHOOK_TOKEN  shared secret, must equal NTX portal header value
 *   OSCAR_TG_TOKEN           Telegram bot token
 *   OSCAR_TG_CHAT            Telegram chat id
 *
 * URLs (same handler):
 *   https://ntx.maytinhthuduc.com/            (short URL for the NTX portal)
 *   https://maytinhthuduc.com/wp-json/oscar/v1/ntx-webhook
 * No HMAC from NTX, so the token is the only guard. Payload is logged raw
 * before parsing; dedupe on bill_no + status_time because NTX retry policy
 * is undocumented.
 */

defined('ABSPATH') || exit;

const OSCAR_NTX_HOSTS = ['ntx.maytinhthuduc.com'];

add_action('rest_api_init', static function (): void {
    register_rest_route('oscar/v1', '/ntx-webhook', [
        'methods'             => 'GET,POST,PUT',
        'permission_callback' => '__return_true', // token checked in handler
        'callback'            => 'oscar_ntx_rest_handle',
    ]);
});

/**
 * Short URL on the dedicated host. Runs before WordPress routing so the
 * request does not depend on the siteurl/canonical redirect.
 */
add_action('init', static function (): void {
    $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    if (!in_array($host, OSCAR_NTX_HOSTS, true)) {
        return;
    }
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
    if ($path !== '' && $path !== '/ntx') {
        return;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST', 'PUT'], true)) {
        return;
    }

    $raw  = (string) file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = $_POST ?: $_GET;
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $auth = (string) $v;
            }
        }
    }
    [$status, $body] = oscar_ntx_core((array) $data, $raw, $auth, (string) ($_GET['token'] ?? ''));
    status_header($status);
    header('Content-Type: application/json; charset=utf-8');
    echo wp_json_encode($body);
    exit;
}, 1);

function oscar_ntx_rest_handle(WP_REST_Request $r) {
    $data = $r->get_json_params();
    if (!is_array($data) || !$data) {
        $data = $r->get_body_params();
    }
    if (!is_array($data) || !$data) {
        $data = $r->get_query_params();
    }
    [$status, $body] = oscar_ntx_core(
        (array) $data,
        (string) $r->get_body(),
        (string) $r->get_header('authorization'),
        (string) $r->get_param('token')
    );
    return new WP_REST_Response($body, $status);
}

/** Shared logic. Returns [http_status, body]. */
function oscar_ntx_core(array $data, string $raw, string $header_token, string $query_token): array {
    $expected = (string) getenv('OSCAR_NTX_WEBHOOK_TOKEN');
    $got      = $header_token !== '' ? $header_token : $query_token; // NTX URL config has no header field
    if ($expected === '' || !hash_equals($expected, $got)) {
        return [401, ['success' => false, 'message' => 'unauthorized']];
    }

    oscar_ntx_log_event($raw, $data);

    $bill = (string) ($data['bill_no'] ?? '');
    $time = (string) ($data['status_time'] ?? '');

    // Dedupe: same bill + same status_time already notified.
    if ($bill !== '' && $time !== '') {
        $key = 'oscar_ntx_evt_' . md5($bill . '|' . $time);
        if (get_transient($key)) {
            return [200, ['success' => true, 'message' => 'ACK (dup)', 'data' => new stdClass()]];
        }
        set_transient($key, 1, 7 * DAY_IN_SECONDS);
    }

    // Always ACK 2xx: NTX retry policy is undocumented, and a slow Telegram
    // call must not turn into a duplicate delivery.
    oscar_ntx_notify_telegram($data);

    return [200, ['success' => true, 'message' => 'ACK', 'data' => new stdClass()]];
}

/** Raw log ring buffer (last 100), autoload off. Never throws. */
function oscar_ntx_log_event(string $raw, array $data): void {
    $log   = (array) get_option('oscar_ntx_events', []);
    $log[] = [
        'at'      => time(),
        'ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
        'bill_no' => $data['bill_no'] ?? null,
        'status'  => $data['status_id'] ?? null,
        'raw'     => mb_substr($raw, 0, 2000),
    ];
    update_option('oscar_ntx_events', array_slice($log, -100), false);
}

function oscar_ntx_notify_telegram(array $d): void {
    $token = (string) getenv('OSCAR_TG_TOKEN');
    $chat  = (string) getenv('OSCAR_TG_CHAT');
    if ($token === '' || $chat === '') {
        return;
    }

    $icons = [
        3 => '📦', 13 => '🚚', 4 => '✅', 6 => '❌', 7 => '⚠️',
        9 => '↩️', 10 => '↩️', 11 => '⚠️', 16 => '↩️', 17 => '⚠️',
    ];
    $sid  = (int) ($d['status_id'] ?? 0);
    $line = [
        sprintf('%s NTX %s — %s', $icons[$sid] ?? '🔔', $d['bill_no'] ?? '?', $d['status_name'] ?? "status $sid"),
        'Đơn: ' . ($d['ref_code'] ?? '—'),
    ];
    if (isset($d['shipping_fee'])) {
        $line[] = 'Phí: ' . number_format((float) $d['shipping_fee'], 0, ',', '.') . 'đ';
    }
    if (!empty($d['expected_at'])) {
        $line[] = 'Dự kiến giao: ' . $d['expected_at'];
    }
    if (!empty($d['reason'])) {
        $line[] = 'Lý do: ' . $d['reason'];
    }

    wp_remote_post("https://api.telegram.org/bot{$token}/sendMessage", [
        'timeout' => 15,
        'body'    => [
            'chat_id'                  => $chat,
            'text'                     => implode("\n", $line),
            'disable_web_page_preview' => true,
        ],
    ]);
}
