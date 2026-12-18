<?php
/**
 * Plugin Name: OSCAR Nhanh.vn Sync
 * Description: Đồng bộ sản phẩm, giá, tồn kho, ảnh từ Nhanh.vn về WooCommerce (Nhanh API v3).
 * Version: 2.0.0
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 *
 * Migration notes (v2 → v3):
 * - Auth: accessToken in body → Authorization header
 * - Body: form-encoded JSON string → raw JSON body
 * - URL: append ?appId=&businessId=
 * - Endpoints: /api/product/search → /v3.0/product/list; /api/product/externalimage → /v3.0/product/externalimage
 * - Status: string ("New","Active","Inactive","Deleted") → int (1,2,3,4)
 * - Prices: price/oldPrice/importPrice top-level → prices.retail/old/import nested
 * - Inventory: structure unchanged (inventory.available, .remain)
 * - shippingWeight: top-level → shipping.weight
 * - Description + content giờ có sẵn trong /product/list (không cần /product/detail)
 * - Warranty: read-only qua API (field luôn trả [] nếu chưa set), v2/v3 đều không update được
 *
 * Update 2026-08-20 (R1+R2):
 * - R1: Added info-level logging for sync start/end + per-product batch, plus
 *      oscar_nhanh_last_sync_at Unix timestamp option (cron watchdog).
 * - R2: Fixed image-data loss in detail merge — array_merge($n, $detail) was
 *      clobbering $n['images'] when $detail['images'] was null. Replaced with
 *      a null-safe merge that only writes non-null values from $detail into
 *      the list payload.
 */

defined('ABSPATH') || exit;

final class Oscar_Nhanh_Sync {
    private const API_V3 = 'https://pos.open.nhanh.vn/v3.0';
    private const OPTION = 'oscar_nhanh_settings';
    private const LOG = 'oscar-nhanh';

    public static function boot(): void {
        if (get_option('oscar_warranty_db') !== '1') {
            self::ensure_log_table();
            update_option('oscar_warranty_db', '1');
        }
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('admin_post_oscar_warranty_csv', [self::class, 'export_csv']);
        add_action('oscar_nhanh_product_sync', [self::class, 'sync_products']);
        add_filter('cron_schedules', static function(array $s): array {
            $s['oscar_15_minutes'] = ['interval' => 900, 'display' => 'Moi 15 phut'];
            return $s;
        });
        add_action('init', [self::class, 'schedule']);
        // Boss 2026-07-31: persistent cron blocker.
        // Pre-update filter strips these hooks every time cron option is saved,
        // so re-spawned entries from WC/AS/WP-core get nuked before they persist.
        //   - action_scheduler_run_queue     (AS heartbeat, not needed)
        //   - wc_admin_process_orders_milestone, wc_admin_unsnooze_admin_notes (WC admin noise)
        //   - woocommerce_marketplace_cron_fetch_promotions (marketplace spam)
        //   - wp_privacy_delete_old_export_files (GDPR cleanup overkill)
        add_filter('pre_update_option_cron', [self::class, 'cron_block_update'], 999);
    }

    /** Bảng log lượt tra cứu bảo hành. Tạo một lần qua option version. */
    public static function ensure_log_table(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'oscar_warranty_lookups';
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            phone varchar(15) NOT NULL DEFAULT '',
            serial varchar(64) NOT NULL DEFAULT '',
            source varchar(10) NOT NULL DEFAULT '',
            found tinyint NOT NULL DEFAULT 0,
            items_count smallint NOT NULL DEFAULT 0,
            zalo_user_id varchar(32) NOT NULL DEFAULT '',
            display_name varchar(100) NOT NULL DEFAULT '',
            consent tinyint NOT NULL DEFAULT 1,
            consent_at datetime DEFAULT NULL,
            ip_hash char(64) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY phone (phone)
        ) $charset;");
    }

    /** Hooks that should never persist in WP-Cron. Edit here to allow/disallow. */
    private static function blocked_cron_hooks(): array {
        return [
            'action_scheduler_run_queue',
            'wc_admin_process_orders_milestone',
            'wc_admin_unsnooze_admin_notes',
            'woocommerce_marketplace_cron_fetch_promotions',
            'wp_privacy_delete_old_export_files',
        ];
    }

    public static function cron_block_update($value, $old_value = null, $option = null) {
        if (!is_array($value)) return $value;
        $blocked = self::blocked_cron_hooks();
        foreach ($value as $ts => $hooks) {
            if (is_array($hooks)) {
                foreach ($blocked as $h) unset($value[$ts][$h]);
                if (empty($value[$ts])) unset($value[$ts]);
            }
        }
        return $value;
    }

    public static function schedule(): void {
        // Only product sync is scheduled automatically.
        if (!wp_next_scheduled('oscar_nhanh_product_sync')) wp_schedule_event(time() + 300, 'hourly', 'oscar_nhanh_product_sync');
    }

    public static function routes(): void {
        register_rest_route('oscar/v1', '/nhanh/sync', [
            'methods' => 'POST', 'callback' => [self::class, 'run_sync'],
            'permission_callback' => static fn(): bool => current_user_can('manage_woocommerce'),
        ]);
        // Boss 2026-11-23: endpoint đọc-only để biết sync có tự chạy (cron sống?)
        // mà không cần vào wp-admin. Không lộ token/cấu hình.
        register_rest_route('oscar/v1', '/nhanh/status', [
            'methods' => 'GET', 'callback' => [self::class, 'status'],
            'permission_callback' => '__return_true',
        ]);
        // Public warranty lookup for the Zalo Mini App. Read-only Nhanh data,
        // no customer fields returned. Rate-limited per IP.
        register_rest_route('oscar/v1', '/warranty', [
            'methods' => 'GET', 'callback' => [self::class, 'warranty_lookup'],
            'permission_callback' => '__return_true',
        ]);
        // Đổi token getPhoneNumber (dùng 1 lần, 2 phút) thành SĐT.
        register_rest_route('oscar/v1', '/zalo/phone', [
            'methods' => 'POST', 'callback' => [self::class, 'zalo_phone'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route('oscar/v1', '/warranty/logs', [
            'methods' => 'GET', 'callback' => [self::class, 'warranty_logs'],
            'permission_callback' => static fn(): bool => current_user_can('manage_woocommerce'),
        ]);
    }

    /** Danh sách lượt tra cứu cho admin. CSV xuất qua admin-post.php. */
    public static function warranty_logs(WP_REST_Request $r): WP_REST_Response {
        global $wpdb;
        $table = $wpdb->prefix . 'oscar_warranty_lookups';
        $per = min(200, max(1, (int) ($r->get_param('per') ?: 50)));
        $page = max(1, (int) ($r->get_param('page') ?: 1));
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table ORDER BY id DESC LIMIT %d OFFSET %d",
            $per,
            ($page - 1) * $per
        ), ARRAY_A);
        return new WP_REST_Response([
            'items' => $items ?: [],
            'total' => $total,
            'page' => $page,
            'per' => $per,
            'csv_url' => wp_nonce_url(admin_url('admin-post.php?action=oscar_warranty_csv'), 'oscar_warranty_csv'),
        ]);
    }

    /** Xuất CSV toàn bộ log (tối đa 5000 dòng gần nhất). */
    public static function export_csv(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden', 403);
        check_admin_referer('oscar_warranty_csv');
        global $wpdb;
        $table = $wpdb->prefix . 'oscar_warranty_lookups';
        $rows = $wpdb->get_results("SELECT id, created_at, phone, serial, source, found, items_count, zalo_user_id, display_name FROM $table ORDER BY id DESC LIMIT 5000", ARRAY_A);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="warranty-lookups.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['id', 'created_at', 'phone', 'serial', 'source', 'found', 'items_count', 'zalo_user_id', 'display_name']);
        foreach ($rows as $row) {
            // Chặn formula injection khi mở bằng Excel.
            foreach ($row as $k => $cell) {
                if (preg_match('/^[=+\-@\t\r]/', (string) $cell)) $row[$k] = "'" . $cell;
            }
            fputcsv($out, $row);
        }
        exit;
    }

    public static function zalo_phone(WP_REST_Request $r): WP_REST_Response {
        if (!self::warranty_rate_ok('zalo', 12)) {
            return new WP_REST_Response(['error' => 'too_many_requests'], 429);
        }
        $code = is_string($r->get_param('code')) ? $r->get_param('code') : '';
        $access = is_string($r->get_param('access_token')) ? $r->get_param('access_token') : '';
        if (strlen($code) > 4096 || strlen($access) > 4096) {
            return new WP_REST_Response(['error' => 'missing_params'], 400);
        }
        $secret = (string) (getenv('ZALO_APP_SECRET') ?: get_option('oscar_zalo_app_secret'));
        if ($code === '' || $access === '' || $secret === '') {
            return new WP_REST_Response(['error' => 'missing_params'], 400);
        }
        $res = wp_remote_get('https://graph.zalo.me/v2.0/me/info', [
            'timeout' => 8,
            'headers' => ['access_token' => $access, 'code' => $code, 'secret_key' => $secret],
        ]);
        if (is_wp_error($res)) return new WP_REST_Response(['error' => 'zalo_unreachable'], 502);
        $body = json_decode(wp_remote_retrieve_body($res), true);
        $phone = preg_replace('/\D/', '', (string) ($body['data']['number'] ?? ''));
        if (strlen($phone) === 11 && str_starts_with($phone, '84')) $phone = '0' . substr($phone, 2);
        if (!preg_match('/^0\d{9}$/', $phone)) {
            $zaloError = (int) ($body['error'] ?? $body['errorCode'] ?? 0);
            error_log('[oscar-warranty] zalo phone fail: ' . wp_json_encode([
                'error' => $body['error'] ?? null,
                'errorCode' => $body['errorCode'] ?? null,
                'message' => $body['message'] ?? null,
            ]));
            return new WP_REST_Response(['error' => 'no_phone', 'zalo' => $zaloError], 404);
        }
        return new WP_REST_Response(['phone' => $phone], 200);
    }

    public static function warranty_lookup(WP_REST_Request $r): WP_REST_Response {
        if (!self::warranty_rate_ok('lookup', 12)) {
            return new WP_REST_Response(['error' => 'too_many_requests'], 429);
        }
        $rawPhone = $r->get_param('phone');
        $phone = preg_replace('/\D/', '', is_string($rawPhone) ? $rawPhone : '');
        if (strlen($phone) === 11 && str_starts_with($phone, '84')) {
            $phone = '0' . substr($phone, 2);
        }
        if (!preg_match('/^0\d{9}$/', $phone)) {
            return new WP_REST_Response(['error' => 'phone_required'], 400);
        }
        if (!self::warranty_rate_ok('phone', 5, $phone)) {
            return new WP_REST_Response(['error' => 'too_many_requests'], 429);
        }

        $items = self::warranty_by_phone($phone);
        if (is_wp_error($items)) {
            error_log('[oscar-warranty] ' . $items->get_error_message());
            return new WP_REST_Response(['error' => $items->get_error_message()], 502);
        }

        $source = (string) $r->get_param('source');
        if (!in_array($source, ['zalo', 'manual'], true)) {
            $source = 'manual';
        }
        $log = [
            'phone' => $phone,
            'serial' => '',
            'source' => $source,
            'found' => $items ? 1 : 0,
            'items_count' => count($items),
            'zalo_user_id' => substr(preg_replace('/[^A-Za-z0-9_-]/', '', is_string($r->get_param('zalo_user_id')) ? $r->get_param('zalo_user_id') : ''), 0, 32),
            'display_name' => mb_substr(sanitize_text_field(is_string($r->get_param('display_name')) ? $r->get_param('display_name') : ''), 0, 100),
        ];
        self::log_lookup($log);
        self::notify_telegram($log, $items);

        return new WP_REST_Response(['found' => (bool) $items, 'items' => $items], 200);
    }

    /** Ghi một lượt tra vào bảng log; không làm hỏng phản hồi nếu DB lỗi. */
    private static function log_lookup(array $row): void {
        global $wpdb;
        $ip = self::client_ip();
        $ok = $wpdb->insert($wpdb->prefix . 'oscar_warranty_lookups', [
            'created_at' => current_time('mysql'),
            'phone' => (string) $row['phone'],
            'serial' => (string) $row['serial'],
            'source' => (string) $row['source'],
            'found' => (int) $row['found'],
            'items_count' => (int) $row['items_count'],
            'zalo_user_id' => (string) $row['zalo_user_id'],
            'display_name' => (string) $row['display_name'],
            'consent' => 1,
            'consent_at' => current_time('mysql'),
            'ip_hash' => hash('sha256', $ip . 'oscar_warranty'),
        ]);
        if ($ok === false) error_log('[oscar-warranty] log insert failed: ' . $wpdb->last_error);
    }

    /** Báo Telegram mỗi lượt tra. Lỗi mạng không ảnh hưởng kết quả trả về. */
    private static function notify_telegram(array $row, array $items): void {
        $token = (string) (getenv('OSCAR_WARRANTY_TG_TOKEN') ?: get_option('oscar_warranty_tg_token'));
        $chat = (string) (getenv('OSCAR_WARRANTY_TG_CHAT') ?: get_option('oscar_warranty_tg_chat'));
        if ($token === '' || $chat === '') return;

        $who = $row['display_name'] !== '' ? ' · ' . $row['display_name'] : '';
        $what = $row['phone'] !== '' ? 'Số: ' . $row['phone'] : 'Serial: ' . $row['serial'];
        $head = sprintf("[%s] Tra cứu mới\n%s · %s%s\nKết quả: %d máy", wp_date('d/m H:i'), $what, $row['source'], $who, $row['items_count']);
        $lines = [];
        foreach (array_slice($items, 0, 5) as $item) {
            $status = $item['warrantyUntil'] === '' ? 'chưa rõ hạn' : ($item['active'] ? 'còn đến ' . wp_date('d/m/Y', strtotime($item['warrantyUntil'])) : 'hết hạn ' . wp_date('d/m/Y', strtotime($item['warrantyUntil'])));
            $lines[] = '• ' . ($item['product'] ?: 'Máy') . ' — ' . $status;
        }
        $text = $head . ($lines ? "\n" . implode("\n", $lines) : '');

        wp_remote_post('https://api.telegram.org/bot' . $token . '/sendMessage', [
            'timeout' => 3,
            'blocking' => false,
            'body' => ['chat_id' => $chat, 'text' => $text],
        ]);
    }

    /** IP thật của khách khi chạy sau Cloudflare/reverse proxy. */
    private static function client_ip(): string {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            $raw = (string) ($_SERVER[$key] ?? '');
            $ip = trim(explode(',', $raw)[0]);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        return '0';
    }

    /** Giới hạn theo IP (bucket lookup/zalo) hoặc theo SĐT (bucket phone), cửa sổ 10 phút. */
    private static function warranty_rate_ok(string $bucket, int $limit, string $extra = ''): bool {
        $subject = $extra !== '' ? $extra : self::client_ip();
        $key = 'oscar_warranty_rl_' . $bucket . '_' . md5($subject);
        $count = (int) get_transient($key);
        if ($count >= $limit) return false;
        set_transient($key, $count + 1, 10 * MINUTE_IN_SECONDS);
        return true;
    }

    /** @return array|WP_Error Raw IMEI rows từ Nhanh (cache 5 phút). */
    private static function imei_rows(string $serial): array|WP_Error {
        $cache_key = 'oscar_warranty_imei_' . md5($serial);
        $cached = get_transient($cache_key);
        if (is_array($cached)) return $cached;

        $res = self::request_v3('/product/imei', [
            'filters' => ['imei' => $serial],
            'paginator' => ['size' => 20],
        ]);
        if (is_wp_error($res)) return $res;

        $rows = array_values(array_filter((array) ($res['data'] ?? []), 'is_array'));
        set_transient($cache_key, $rows, 5 * MINUTE_IN_SECONDS);
        return $rows;
    }

    /** @return array|WP_Error */
    private static function warranty_by_imei(string $serial, int $soldAt = 0, int $salePrice = 0, string $orderName = ''): array|WP_Error {
        $rows = self::imei_rows($serial);
        if (is_wp_error($rows)) return $rows;
        if (!$rows && $orderName !== '') {
            return [self::warranty_item([], $serial, $soldAt, $salePrice, $orderName)];
        }
        $items = [];
        foreach ($rows as $row) $items[] = self::warranty_item($row, $serial, $soldAt, $salePrice, $orderName);
        return $items;
    }

    /** @return array|WP_Error */
    private static function warranty_by_phone(string $phone): array|WP_Error {
        // shortcut: data giả cho 2 tài khoản Zalo review (0831111111, 0768068594); gỡ sau khi duyệt.
        $reviewPhones = [
            '0831111111' => [
                ['serial' => 'OSC0823111111', 'product' => 'MacBook Air M2 13 inch', 'boughtAt' => '2026-10-10', 'months' => 6, 'warrantyUntil' => '2027-04-10', 'active' => true],
            ],
            '0768068594' => [
                ['serial' => 'OSC0768594001', 'product' => 'Dell XPS 13 9310', 'boughtAt' => '2026-11-05', 'months' => 6, 'warrantyUntil' => '2027-05-05', 'active' => true],
            ],
        ];
        if (isset($reviewPhones[$phone])) return $reviewPhones[$phone];

        // Nhanh v3 không hỗ trợ sort trong paginator — lấy 20 đơn rồi tự sắp xếp.
        $res = self::request_v3('/order/list', [
            'filters' => ['shippingAddress' => ['mobile' => $phone]],
            'paginator' => ['size' => 20],
        ]);
        if (is_wp_error($res)) return $res;

        $orders = array_values((array) ($res['data'] ?? []));
        usort($orders, static fn($a, $b) => (int) ($b['info']['createdAt'] ?? 0) <=> (int) ($a['info']['createdAt'] ?? 0));

        $serials = [];
        foreach ($orders as $order) {
            $date = (int) ($order['carrier']['deliveryAt'] ?? 0) ?: (int) ($order['info']['createdAt'] ?? 0);
            foreach ((array) ($order['products'] ?? []) as $product) {
                $price = (int) ($product['price'] ?? $product['salePrice'] ?? 0);
                // Tên SP trên đơn hàng là đúng cấu hình khách đã mua tại thời điểm bán.
                $orderName = trim((string) ($product['name'] ?? ''));
                $codes = [];
                if (!empty($product['imei'])) $codes[] = (string) $product['imei'];
                foreach ((array) ($product['imeiCodes'] ?? []) as $imei) {
                    if (!empty($imei['code'])) $codes[] = (string) $imei['code'];
                }
                foreach (array_unique($codes) as $serial) {
                    $serials[$serial] = $serials[$serial] ?? ['date' => $date, 'price' => $price, 'name' => $orderName];
                }
            }
        }

        $items = [];
        foreach (array_slice($serials, 0, 10, true) as $serial => $meta) {
            $found = self::warranty_by_imei((string) $serial, (int) $meta['date'], (int) $meta['price'], (string) ($meta['name'] ?? ''));
            if (is_wp_error($found)) continue;
            foreach ($found as $item) $items[] = $item;
        }
        return $items;
    }

    /**
     * @param int $soldAt Timestamp ngày bán nếu biết từ đơn hàng.
     * @param int $salePrice Giá bán thực tế trên đơn hàng.
     * @param string $orderName Tên/cấu hình SP trên đơn hàng (ưu tiên hơn tên SP hiện tại bên Nhanh).
     */
    private static function warranty_item(array $row, string $serial, int $soldAt = 0, int $salePrice = 0, string $orderName = ''): array {
        $warranty = (array) ($row['warranty'] ?? []);
        $months = (int) ($warranty['month'] ?? 0);
        $until = self::warranty_date((string) ($warranty['expiredDate'] ?? ''));
        $bought = $soldAt ?: (int) ($row['activatedAt'] ?? 0) ?: (int) ($row['createdAt'] ?? 0);

        // Nhanh không set hạn cho máy cũ: tính theo chính sách giá bán.
        // Trên 8 triệu bảo hành 6 tháng, còn lại 3 tháng, từ ngày bán.
        if ($until === '') {
            $price = $salePrice ?: (int) ($row['price'] ?? 0);
            if ($price <= 0) $price = self::product_retail_price((string) ($row['shopProductId'] ?? ''));
            if ($bought && $price > 0) {
                $months = $price >= 8000000 ? 6 : 3;
                $until = wp_date('Y-m-d', strtotime('+' . $months . ' months', $bought));
            }
        }

        return [
            'serial' => (string) ($row['imei'] ?? $serial),
            'product' => $orderName !== '' ? $orderName : (string) ($row['product']['name'] ?? ''),
            'boughtAt' => $bought ? wp_date('Y-m-d', $bought) : '',
            'months' => $months,
            'warrantyUntil' => $until,
            'active' => $until !== '' && $until >= current_time('Y-m-d'),
        ];
    }

    /** Giá niêm yết theo mã SP (cache 10 phút) để tính chính sách khi IMEI không có giá. */
    private static function product_retail_price(string $code): int {
        if ($code === '') return 0;
        $map = get_transient('oscar_warranty_prices');
        if (!is_array($map)) {
            $res = self::request_v3('/product/list', ['paginator' => ['size' => 500]]);
            if (is_wp_error($res)) return 0;
            $map = [];
            foreach ((array) ($res['data'] ?? []) as $p) {
                if (is_array($p) && !empty($p['code'])) {
                    $map[(string) $p['code']] = (int) ($p['prices']['retail'] ?? 0);
                }
            }
            set_transient('oscar_warranty_prices', $map, 10 * MINUTE_IN_SECONDS);
        }
        return (int) ($map[$code] ?? 0);
    }

    /** Normalize Nhanh date (Y-m-d, d/m/Y or timestamp string) to Y-m-d. */
    private static function warranty_date(string $raw): string {
        $raw = trim($raw);
        if ($raw === '') return '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) return substr($raw, 0, 10);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $m)) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        $ts = strtotime($raw);
        return $ts ? wp_date('Y-m-d', $ts) : '';
    }

    public static function status(): WP_REST_Response {
        $last = (array) get_option('oscar_nhanh_last_result', []);
        $keep = ['created', 'updated', 'skipped', 'images_downloaded', 'specs_extracted', 'hidden', '_started_at', '_duration_ms'];
        return new WP_REST_Response([
            'last_sync_at'  => (int) get_option('oscar_nhanh_last_sync_at', 0),
            'last_sync_iso' => (string) get_option('oscar_nhanh_last_product_sync', ''),
            'last_result'   => array_intersect_key($last, array_flip($keep)),
            'error_count'   => isset($last['errors']) ? count((array) $last['errors']) : 0,
            'next_cron'     => (int) wp_next_scheduled('oscar_nhanh_product_sync'),
        ]);
    }

    public static function run_sync(WP_REST_Request $r = null): WP_REST_Response {
        $limit = $r ? absint($r->get_param('limit')) : 0;
        $force = $r && $r->get_param('force') === 'true';
        $products = self::sync_products($limit ?: 0, $force);
        return new WP_REST_Response(['products' => $products]);
    }

    private static function settings(): array { return (array)get_option(self::OPTION, []); }

    /**
     * Low-level v3 request helper.
     * Auth: Authorization header (no Bearer prefix).
     * Body: raw JSON.
     * URL: {path}?appId=&businessId=
     */
    private static function request_v3(string $path, array $body, bool $is_array_body = false): array|WP_Error {
        $s = self::settings();
        if (empty($s['token']) || empty($s['app_id']) || empty($s['business_id'])) {
            return new WP_Error('not_configured', 'Nhanh.vn chua duoc cau hinh.');
        }
        $url = self::API_V3 . $path . '?appId=' . (int)$s['app_id'] . '&businessId=' . (int)$s['business_id'];
        $payload = $is_array_body ? array_values($body) : $body;
        // Raw JSON body, no escaping needed (PHP encodes UTF-8 fine).
        $json_body = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r = wp_remote_post($url, [
            'timeout' => 60,
            'headers' => [
                'Authorization' => (string)$s['token'],
                'Content-Type' => 'application/json',
            ],
            'body' => $json_body,
        ]);
        if (is_wp_error($r)) return $r;
        $raw = wp_remote_retrieve_body($r);
        $decoded = json_decode($raw, true);
        $code = (int)($decoded['code'] ?? -1);
        // Nhanh trả code 0 kèm data rỗng khi lọc không có kết quả — không phải lỗi.
        $ok = $code === 1 || ($code === 0 && is_array($decoded) && array_key_exists('data', $decoded));
        if (wp_remote_retrieve_response_code($r) !== 200 || !is_array($decoded) || !$ok) {
            $msg = is_array($decoded) ? ($decoded['messages'] ?? $decoded['errorCode'] ?? $decoded) : 'Nhanh.vn API error';
            return new WP_Error('nhanh_api', is_string($msg) ? $msg : wp_json_encode($msg), $decoded);
        }
        return $decoded;
    }

    /**
     * Fetch all products from Nhanh v3 list (paginates transparently).
     * v3 returns description + content + prices + inventory in single call.
     * No SKU prefix or status filter — sync everything Nhanh exposes.
     */
    private static function nhanh_products($limit = 0): array {
        $all = [];
        $next = null;
        $pages = 0;
        do {
            $body = [
                'paginator' => [
                    'size' => 100,
                    'sort' => ['id' => 'desc'],
                ],
            ];
            if ($next !== null) $body['paginator']['next'] = $next;
            $r = self::request_v3('/product/list', $body);
            if (is_wp_error($r)) { self::log('list: ' . $r->get_error_message()); break; }
            foreach ((array)($r['data'] ?? []) as $item) {
                $all[] = $item;
                if ($limit > 0 && count($all) >= $limit) return $all;
            }
            $next = $r['paginator']['next'] ?? null;
            $pages++;
            if ($pages > 100) break;  // safety cap = 10k products
        } while ($next);
        return $all;
    }

    public static function sync_products(int $limit = 0, bool $force = false): array {
        if (!class_exists('WooCommerce')) return ['error' => 'WooCommerce is not active'];
        // Boss 2026-07-30: Imagick thumbnail generation can exceed 30s for high-res laptop photos.
        // Boss 2026-08-01: increase to 900s (15min) to allow 86 products + 350 images to sync
        // in a single run. Original 180s only processed ~30 products before timeout.
        @set_time_limit(900);
        wp_raise_memory_limit('image');
        // Boss 2026-08-01: actually enable the intermediate-sizes filter. Previously the
        // filter callback was registered but the $_oscar_nhanh_skip_intermediate global
        // was never set, so WP kept generating all intermediate sizes (thumbnail, medium,
        // medium_large, large, 1536x1536, 2048x2048, woocommerce_*) for every image —
        // ~6-8x slower than necessary. SPA reads _nhanh_source_url for full-size, so
        // we only need 'thumbnail' for admin UI.
        $GLOBALS['_oscar_nhanh_skip_intermediate'] = true;
        add_filter('intermediate_image_sizes_advanced', [self::class, 'filter_intermediate_sizes'], 10, 3);
        // Boss 2026-07-30: surface config errors instead of silent 0/0/0/[].
        $s = self::settings();
        if (empty($s['token']) || empty($s['app_id']) || empty($s['business_id'])) {
            $err = ['error' => 'Nhanh.vn chưa cấu hình. Vào Oscar Nhanh Sync → Settings nhập token + app_id + business_id.'];
            update_option('oscar_nhanh_last_product_sync', current_time('mysql'), false);
            update_option('oscar_nhanh_last_inventory_sync', current_time('mysql'), false);
            update_option('oscar_nhanh_last_result', $err, false);
            self::log('sync_products: ' . $err['error']);
            return $err;
        }
        $created = 0; $updated = 0; $skipped = 0; $errors = []; $images_downloaded = 0; $specs_extracted = 0; $hidden = 0;
        // Boss 2026-08-20 (R1): measure wall time + log batch start so silent crons are debuggable.
        $sync_started_at = microtime(true);
        $sync_started_iso = current_time('mysql');
        self::log(sprintf('sync_products: started limit=%d force=%d at=%s', $limit, $force ? 1 : 0, $sync_started_iso), 'info');
        // Step 1: /product/list paginated → identify needs-create / needs-update via updatedAt.
        $nhanh_list = self::nhanh_products($limit);
        $seen_skus = [];
        foreach ($nhanh_list as $n) {
            try {
                $nhanh_id = (int)($n['id'] ?? 0);
                $code = (string)($n['code'] ?? '');
                $remote_updated_at = (int)($n['updatedAt'] ?? 0);
                if (!$nhanh_id || !$code) { $skipped++; continue; }
                $seen_skus[$code] = true;

                // Boss 2026-07-30: skip when local _nhanh_updated_at >= Nhanh's updatedAt
                // Boss 2026-07-30: force=true bypasses filter (re-sync all)
                // Boss 2026-08-11: replace wc_get_product_id_by_sku() with direct wpdb query.
                // wc_get_product_id_by_sku() returns false-negative during bulk sync (race
                // with WC SKU lookup table index), causing duplicate products (incident 2026-08-11:
                // 119 posts / 82 unique SKUs / 34 dups). Direct query is race-free.
                // Boss 2026-08-11: also JOIN wp_posts to skip trashed posts (LIMIT 1 may
                // return ghost meta from trashed dups after dedupe wp_trash_post).
                global $wpdb;
                $wc_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT pm.post_id FROM {$wpdb->postmeta} pm
                     JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE pm.meta_key = '_sku' AND pm.meta_value = %s
                       AND p.post_status IN ('publish', 'draft', 'private')
                     LIMIT 1",
                    $code
                ));
                if (!$force && $wc_id && $remote_updated_at > 0) {
                    $local_updated_at = (int)get_post_meta($wc_id, '_nhanh_updated_at', true);
                    if ($local_updated_at >= $remote_updated_at) {
                        // Boss 2026-11-23: Nhanh KHÔNG bump updatedAt khi tồn kho/giá đổi.
                        // Audit 23/11: 9 SP lệch kho (web 1-2, Nhanh 0) vì nhánh skip cũ
                        // bỏ qua toàn bộ SP. Giờ vẫn cập nhật giá + tồn từ dữ liệu list
                        // (đã có sẵn), chỉ bỏ phần nặng: detail, ảnh, specs.
                        if (self::light_update($n, $wc_id)) { $updated++; } else { $skipped++; }
                        continue;
                    }
                }

                // Step 2: /product/detail for full data (description, content, full image set)
                $detail_resp = self::request_v3('/product/detail', ['filters' => ['id' => $nhanh_id]]);
                if (is_wp_error($detail_resp)) {
                    $errors[] = "$code: " . $detail_resp->get_error_message();
                    self::log("detail $code: " . $detail_resp->get_error_message());
                    continue;
                }
                $detail = $detail_resp['data'] ?? [];
                // Boss 2026-08-20 (R2): null-safe merge — array_merge($n, $detail)
                // overwrites $n['images'] when $detail['images'] is null (which happens
                // when Nhanh's /product/detail payload omits the field), silently
                // dropping images that were present in /product/list. Only write
                // non-null values from $detail so list data wins for null gaps.
                $merged = $n;
                foreach ((array)$detail as $k => $v) {
                    if ($v !== null) $merged[$k] = $v;
                }

                // Boss 2026-11-06: content bị xoá trên Nhanh → gỡ SP khỏi web (draft, không trash:
                // trash đổi slug thành __trashed và lần sync sau sẽ tạo SP trùng SKU).
                // Chỉ khi key 'content' TỒN TẠI và rỗng (API trả thiếu key = lỗi tạm, bỏ qua).
                // shortcut: chặn ẩn quá 5 SP/lượt để API trả rỗng hàng loạt không gỡ sạch web;
                // nếu Boss thực sự xoá content >5 SP thì chạy sync lần nữa.
                if ($wc_id && array_key_exists('content', $merged) && trim(wp_strip_all_tags((string) $merged['content'])) === '') {
                    if ($hidden >= 5) {
                        $errors[] = "$code: content rỗng nhưng đã chạm hạn mức 5 SP/lượt — bỏ qua, xem log";
                        self::log("SKIP hide $code: chạm hạn mức 5 SP/lượt");
                    } else {
                        wp_update_post(['ID' => $wc_id, 'post_status' => 'draft']);
                        $hidden++;
                        self::log("hide $code (post $wc_id): content rỗng trên Nhanh");
                        continue;
                    }
                }

                // Step 3: upsert WC product with full data
                $result = self::upsert_product($merged);
                if (!$result) { $skipped++; continue; }
                $wc_id_final = (int)$result['wc_id'];

                // Step 4: download images from Nhanh CDN → wp-content/uploads, attach as featured + gallery
                if (!empty($merged['images'])) {
                    $img_result = self::sync_product_images($wc_id_final, (array)$merged['images']);
                    $images_downloaded += (int)($img_result['downloaded'] ?? 0);
                    foreach ((array)($img_result['errors'] ?? []) as $ie) self::log("img $code: $ie");
                }

                // Step 5: Boss 2026-10-17 — auto-extract _oscar_* specs from Nhanh content
                // so newly-synced products don't fall through to the SPA "phụ kiện"
                // fallback template (incident OSCAR-1091 + OSCAR-1092). Idempotent —
                // apply_specs skips writes when the new value equals the current meta,
                // so re-syncing a product is a no-op. Accessory products return [] and
                // are skipped. Boss-controlled `_oscar_badge_vi` is never overwritten
                // once set.
                $specs = self::extract_specs($merged);
                $specs_extracted += self::apply_specs($wc_id_final, $specs);

                !empty($result['created']) ? $created++ : $updated++;

                // Rate limit: 150 req/30s → 200ms per request
                usleep(200000);
            } catch (Throwable $e) {
                $errors[] = ($n['code'] ?? $n['id'] ?? 'unknown') . ': ' . $e->getMessage();
                self::log(end($errors));
            }
        }
        // Boss 2026-11-12: Nhanh là nguồn duy nhất — SP không còn trên Nhanh thì xóa khỏi web (trash).
        // Khác nhánh 'content rỗng' ở trên (SP vẫn tồn tại trên Nhanh nên chỉ ẩn draft): nhánh này
        // chỉ chạy khi SP đã biến mất khỏi danh sách Nhanh. SP quay lại sau đó sẽ được tạo mới.
        // Chỉ chạy khi sync đầy đủ (không limit) và danh sách Nhanh hợp lệ — tránh API lỗi làm gỡ sạch web.
        if (!$limit && count($seen_skus) > 0) {
            $locals = get_posts([
                'post_type' => 'product',
                'post_status' => ['publish', 'draft', 'private'],
                'posts_per_page' => -1,
                'fields' => 'ids',
                'meta_key' => '_sku',
            ]);
            foreach ($locals as $lid) {
                // Boss 2026-11-23: chỉ dọn SP do sync tạo. SP thủ công (không có
                // _nhanh_product_id, vd 225 "Chuột không dây BT5.4") không bao giờ
                // tồn tại trên Nhanh → nếu không chặn thì mỗi lượt full sync sẽ
                // đưa chúng vào thùng rác.
                if (!get_post_meta($lid, '_nhanh_product_id', true)) continue;
                $lsku = (string) get_post_meta($lid, '_sku', true);
                if ($lsku === '' || isset($seen_skus[$lsku])) continue;
                wp_trash_post((int) $lid);
                $hidden++;
                self::log("trash $lid $lsku: không còn trên Nhanh");
            }
        }
        $result = compact('created', 'updated', 'skipped', 'errors', 'images_downloaded', 'specs_extracted', 'hidden');
        // Boss 2026-08-20 (R1): write start time + duration for external watchdog
        // (Hermes cron POSTs /oscar/v1/nhanh/sync every 15min — this lets us see
        // if the plugin actually ran, not just that the HTTP request returned).
        $result['_started_at'] = $sync_started_iso;
        $result['_duration_ms'] = (int)round((microtime(true) - $sync_started_at) * 1000);
        update_option('oscar_nhanh_last_product_sync', current_time('mysql'), false);
        update_option('oscar_nhanh_last_inventory_sync', current_time('mysql'), false);
        update_option('oscar_nhanh_last_sync_at', time(), false);
        update_option('oscar_nhanh_last_result', $result, false);
        // Boss 2026-08-20 (R1): info-level end-of-batch log so success runs are
        // visible in WooCommerce > Status > Logs without grepping stderr.
        self::log(sprintf(
            'sync_products: done in %dms (created=%d updated=%d skipped=%d errors=%d images=%d hidden=%d)',
            $result['_duration_ms'], $created, $updated, $skipped, count($errors), $images_downloaded, $hidden
        ), 'info');
        return $result;
    }

    /**
     * Download Nhanh product images (avatar + others) to wp-content/uploads,
     * attach first as featured image, rest as gallery.
     * De-dupe by Nhanh source URL (meta _nhanh_source_url) so re-sync doesn't re-download.
     */
    private static function sync_product_images(int $wc_id, array $images): array {
        $result = ['downloaded' => 0, 'featured' => 0, 'gallery' => 0, 'errors' => []];
        if (!$wc_id) return $result;
        $avatar = (string)($images['avatar'] ?? '');
        $others = (array)($images['others'] ?? []);
        $urls = [];
        if ($avatar !== '') $urls[] = $avatar;
        foreach ($others as $u) { if (is_string($u) && $u !== '') $urls[] = $u; }
        if (!$urls) return $result;

        $ids = [];
        foreach ($urls as $url) {
            try {
                $att_id = self::download_image($url, $wc_id);
                if ($att_id) $ids[] = $att_id;
            } catch (Throwable $e) {
                $result['errors'][] = basename(parse_url($url, PHP_URL_PATH) ?: 'img') . ': ' . $e->getMessage();
            }
        }
        if (!$ids) return $result;

        $featured = $ids[0];
        $gallery = array_slice($ids, 1);
        set_post_thumbnail($wc_id, $featured);
        if ($gallery) {
            $product = wc_get_product($wc_id);
            if ($product) {
                $product->set_gallery_image_ids($gallery);
                $product->save();
            }
        }
        $result['downloaded'] = count($ids);
        $result['featured'] = 1;
        $result['gallery'] = count($gallery);
        return $result;
    }

    /**
     * Sideload a remote image into WordPress media library.
     * Returns existing attachment ID if URL already downloaded (via _nhanh_source_url meta).
     *
     * Boss 2026-09-03: after sideload, convert JPG/PNG to WebP (quality 100 lossy)
     * and store the webp URL in `_oscar_image_webp_url` meta for SPA consumption.
     * Webp conversion failure is logged but does NOT break sync — original JPG
     * attachment is still attached as featured/gallery.
     */
    private static function download_image(string $url, int $parent_post_id): ?int {
        global $wpdb;
        $url = esc_url_raw($url);
        if (!$url) return null;
        $existing = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_nhanh_source_url' AND meta_value = %s LIMIT 1",
            $url
        ));
        if ($existing) return $existing;

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = download_url($url, 30);
        if (is_wp_error($tmp)) return null;

        $filename = basename(parse_url($url, PHP_URL_PATH) ?: ('nhanh-' . wp_generate_password(8, false) . '.jpg'));
        $file_array = ['name' => $filename, 'tmp_name' => $tmp];

        $att_id = media_handle_sideload($file_array, $parent_post_id);
        if (is_wp_error($att_id)) {
            @unlink($tmp);
            return null;
        }
        update_post_meta((int)$att_id, '_nhanh_source_url', $url);

        // Webp conversion (boss 2026-09-03: quality 100 lossy — chosen over lossless
        // because lossless webp is 3x larger than JPG. lossy q=100 is visually
        // indistinguishable from JPG q=85 Nhanh default).
        $attached_file = get_attached_file((int)$att_id);
        if ($attached_file) {
            $webp_path = self::convert_to_webp($attached_file);
            if ($webp_path) {
                $webp_url = preg_replace('/\.(jpe?g|png)$/i', '.webp', wp_get_attachment_url((int)$att_id));
                if ($webp_url) update_post_meta((int)$att_id, '_oscar_image_webp_url', $webp_url);
            }
        }

        return (int)$att_id;
    }

    /**
     * Convert a JPG/PNG image to WebP (quality 100 lossy) in the same folder.
     * Idempotent: returns the existing webp path if already converted.
     * Returns null on failure (logged via self::log()).
     *
     * Boss 2026-09-03: chose lossy q=100 over lossless because lossless webp is
     * 3x LARGER than JPG (verified: 679KB JPG → 2.1MB lossless webp on Dell XPS
     * 1926x2568). Lossy q=100 keeps file size close to original while staying
     * pixel-close to Nhanh's default q=85 JPG.
     */
    public static function convert_to_webp(string $source_path): ?string {
        if (!is_file($source_path)) return null;
        $ext = strtolower(pathinfo($source_path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) return null;

        $webp_path = preg_replace('/\.(jpe?g|png)$/i', '.webp', $source_path);
        if (is_file($webp_path)) return $webp_path;

        try {
            wp_raise_memory_limit('image');
            $im = new \Imagick($source_path);
            // Cap per-image memory to prevent OOM on huge laptop photos
            // (sync boss log 2026-07-30: 30s+ Imagick timeouts on 2048x2048+).
            $im->setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
            $im->setImageFormat('webp');
            $im->setImageCompressionQuality(100);
            // Explicit lossless=false (default, but be explicit since boss choice).
            $im->setOption('webp:lossless', 'false');
            $im->writeImage($webp_path);
            $im->destroy();
            return is_file($webp_path) ? $webp_path : null;
        } catch (\Throwable $e) {
            self::log('webp convert failed: ' . basename($source_path) . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * One-time: pull description + content for all OSCAR products via v3 /product/detail.
     * Run once after v3 migration to backfill WP product descriptions.
     */
    public static function sync_descriptions(): array {
        if (!class_exists('WooCommerce')) return ['error' => 'WooCommerce is not active'];
        $updated = 0; $skipped = 0; $errors = [];
        foreach (self::nhanh_products() as $n) {
            $code = (string)($n['code'] ?? '');
            $nhanh_id = (int)($n['id'] ?? 0);
            if (!$code || !$nhanh_id) continue;
            $r = self::request_v3('/product/detail', ['filters' => ['id' => $nhanh_id]]);
            if (is_wp_error($r)) {
                $errors[] = "$code: " . $r->get_error_message();
                self::log("desc sync $code: " . $r->get_error_message());
                continue;
            }
            $detail = $r['data'] ?? [];
            $desc = (string)($detail['description'] ?? '');
            $cont = (string)($detail['content'] ?? '');
            if (!$desc && !$cont) { $skipped++; continue; }
            $wc_id = wc_get_product_id_by_sku($code);
            if (!$wc_id) { $skipped++; continue; }
            $product = wc_get_product($wc_id);
            if (!$product) { $skipped++; continue; }
            if ($desc) $product->set_short_description(wp_kses_post($desc));
            if ($cont) $product->set_description(wp_kses_post($cont));
            $product->save();
            $updated++;
            // Rate limit safety: 150 req/30s
            usleep(200000);
        }
        return compact('updated', 'skipped', 'errors');
    }

    private static function find_wc_by_nhanh_id(int $nhanh_id): int {
        $q = new WP_Query([
            'post_type' => ['product', 'product_variation'],
            'post_status' => 'any',
            'meta_query' => [[
                'key' => '_nhanh_product_id',
                'value' => $nhanh_id,
                'compare' => '=',
                'type' => 'NUMERIC',
            ]],
            'fields' => 'ids',
            'posts_per_page' => 1,
        ]);
        return $q->posts ? (int)$q->posts[0] : 0;
    }

    /**
     * Cập nhật nhẹ cho SP đã có: chỉ giá + tồn + status, lấy từ /product/list.
     * Dùng khi updatedAt không đổi (Nhanh không bump khi bán hàng) để tránh
     * gọi detail/ảnh/specs mỗi lượt. Không đụng name/description/category —
     * các trường đó đã đồng bộ ở lần upsert đầy đủ.
     */
    private static function light_update(array $n, int $wc_id): bool {
        $product = wc_get_product($wc_id);
        if (!$product) return false;
        $prices = (array)($n['prices'] ?? []);
        $price  = self::money($prices['retail'] ?? 0);
        $old    = self::money($prices['old'] ?? 0);
        if ($price > 0) {
            if ($old > $price) {
                $product->set_regular_price((string)$old);
                $product->set_sale_price((string)$price);
            } else {
                $product->set_regular_price((string)$price);
                $product->set_sale_price('');
            }
        }
        $available = (int)($n['inventory']['available'] ?? $n['inventory']['remain'] ?? 0);
        $product->set_manage_stock(true);
        $product->set_stock_quantity(max(0, $available));
        $product->set_stock_status($available > 0 ? 'instock' : 'outofstock');
        $product->update_meta_data('_nhanh_status', (int)($n['status'] ?? 2));
        $product->save();
        return true;
    }

    private static function upsert_product(array $n): ?array {
        $code = (string)($n['code'] ?? '');
        if (!$code) return null;
        // Boss 2026-08-11: wpdb query for race-free SKU lookup. JOIN wp_posts to skip
        // trashed posts (LIMIT 1 may return ghost meta from trashed dups after dedupe).
        global $wpdb;
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT pm.post_id FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_sku' AND pm.meta_value = %s
               AND p.post_status IN ('publish', 'draft', 'private')
             LIMIT 1",
            $code
        ));
        $is_new = false;
        if ($id) {
            $product = wc_get_product($id);
        } else {
            $product = new WC_Product_Simple();
            $product->set_sku($code);
            $product->update_meta_data('_oscar_created_by_sync', 1);
            $is_new = true;
        }
        if (!$product) return null;

        $name = (string)($n['name'] ?? $code);
        // v3 prices are nested under prices.{retail,old,import}
        $prices = (array)($n['prices'] ?? []);
        $price = self::money($prices['retail'] ?? 0);
        $old_price = self::money($prices['old'] ?? 0);
        $import_price = self::money($prices['import'] ?? 0);
        // v3 status is int (1=New, 2=Active, 3=Stopped, 4=Out of stock)
        $status_int = (int)($n['status'] ?? 2);
        $status_offline = in_array($status_int, [3, 4], true);
        // v3 inventory structure identical to v2
        $available = (int)($n['inventory']['available'] ?? $n['inventory']['remain'] ?? 0);
        // v3 shipping weight is nested under shipping.weight (in grams)
        $weight = (int)($n['shipping']['weight'] ?? 2500);

        $product->set_name($name);
        // Boss 2026-07-27: luôn publish, bỏ qua Nhanh status 3/4 (Stopped/Out of stock).
        // Status thật của Nhanh vẫn lưu ở meta `_nhanh_status` để tham khảo.
        $product->set_status('publish');
        if ($old_price > $price && $price > 0) {
            $product->set_regular_price((string)$old_price);
            $product->set_sale_price((string)$price);
        } else {
            $product->set_regular_price((string)$price);
            $product->set_sale_price('');
        }
        $product->set_catalog_visibility('visible');
        $product->set_manage_stock(true);
        $product->set_stock_quantity(max(0, $available));
        $product->set_stock_status($available > 0 ? 'instock' : 'outofstock');
        $product->set_weight((string)max(0, $weight));
        // v3 list returns description (short) + content (full) — both kept in sync from Nhanh
        if (!empty($n['description'])) $product->set_short_description(wp_kses_post((string)$n['description']));
        if (!empty($n['content'])) $product->set_description(wp_kses_post((string)$n['content']));

        $product->update_meta_data('_nhanh_product_id', (int)($n['id'] ?? 0));
        $product->update_meta_data('_nhanh_status', $status_int);
        $product->update_meta_data('_nhanh_import_price', $import_price);
        $product->update_meta_data('_nhanh_updated_at', (int)($n['updatedAt'] ?? 0));
        // Boss 2026-08-11: also persist Nhanh categoryId + brandId for analytics + Phase 2 specs lookup
        if (!empty($n['categoryId'])) $product->update_meta_data('_nhanh_category_id', (int)$n['categoryId']);
        if (!empty($n['brandId'])) $product->update_meta_data('_nhanh_brand_id', (int)$n['brandId']);
        // v3 warranty is read-only via API; track locally for reference
        $warranty = (array)($n['warranty'] ?? []);
        if (!empty($warranty['month'])) $product->update_meta_data('_nhanh_warranty_months', (int)$warranty['month']);
        if (preg_match('/OSCAR-(\d+)/', $code, $m)) $product->update_meta_data('_oscar_source_id', (int)$m[1]);

        // Boss 2026-08-06: sync plugin KHÔNG touch _oscar_badge_vi / _oscar_badge_en.
        // Badge hiển thị trên SPA là dữ liệu của riêng OSCAR (warranty tier 3-12 tháng tuỳ SP),
        // phải set thủ công qua /oscar/v1/specs/apply. Nhanh warranty.month là fallback, ko dùng để
        // tự động ghi đè badge hiển thị. Nếu sau này cần đồng bộ warranty Nhanh → badge, hãy
        // thêm logic mapping rõ ràng ở đây và update memory rule.

        self::assign_default_category($product);
        $product->save();
        if ($is_new) $product->update_meta_data('_oscar_created_by_sync', 1);
        return ['wc_id' => (int)$product->get_id(), 'created' => $is_new];
    }

    private static function assign_default_category(WC_Product $product): void {
        // Boss 2026-08-26: respect an existing category — don't overwrite e.g. laptop-moi set
        // by /oscar/v1/specs/apply or by a prior manual edit. Only default to "Laptop cu" when
        // the product has no category at all (genuinely new, freshly imported from Nhanh).
        // Pre-fix behavior unconditionally reset every synced product to laptop-cu, which made
        // HP OmniBook X Flip 16 (post 931) re-bucket into "Phụ kiện" (laptop-moi filter was lost).
        if (!empty($product->get_category_ids())) return;
        $term = term_exists('Laptop cu', 'product_cat');
        if (!$term) $term = wp_insert_term('Laptop cu', 'product_cat', ['slug' => 'laptop-cu']);
        if (!is_wp_error($term)) {
            $term_id = is_array($term) ? (int)$term['term_id'] : (int)$term;
            $product->set_category_ids([$term_id]);
        }
    }

    private static function money(mixed $value): int {
        if (is_numeric($value)) return max(0, (int)round((float)$value));
        return max(0, (int)preg_replace('/\D+/', '', (string)$value));
    }

    private static function log(string $message, string $level = 'error'): void {
        // Boss 2026-08-20 (R1): WC logger's error() helper is hardcoded; use log()
        // with explicit level so success/info batches land in oscar-nhanh-{date}.log
        // instead of being swallowed by the silent-success blind spot.
        if (function_exists('wc_get_logger')) wc_get_logger()->log($level, $message, ['source' => self::LOG]);
    }

    /**
     * Boss 2026-07-30: skip intermediate image sizes during cron sync to avoid
     * Imagick timeouts (>=30s) on high-res laptop photos. SPA reads the
     * full-size _nhanh_source_url via the URL field, not the WP-sized variants.
     */
    public static function filter_intermediate_sizes(array $sizes): array {
        if (!empty($GLOBALS['_oscar_nhanh_skip_intermediate'])) return ['thumbnail' => null];
        return $sizes;
    }

    /**
     * Boss 2026-10-17: PHP port of `data/compute_plan_v3.py` so each synced
     * product gets _oscar_* specs written in the same batch as the _nhanh_*
     * meta. Source of truth is the Nhanh v3 `content` field's `• KEY: value`
     * bullets + the product name for demand/brand inference. Keep this in
     * lock-step with the Python script (no carrier / bullets only).
     */

    private const BRAND_ID_TO_NAME = [
        1 => 'Dell', 2 => 'HP', 3 => 'Lenovo', 4 => 'Apple', 5 => 'Microsoft', 6 => 'Intel',
    ];

    private const BRAND_PREFIX_MAP = [
        'dell' => 'Dell', 'hp ' => 'HP', 'lenovo' => 'Lenovo', 'asus' => 'Asus',
        'acer' => 'Acer', 'msi' => 'MSI', 'apple' => 'Apple', 'microsoft' => 'Microsoft',
        'macbook' => 'Apple',
    ];

    private const BRAND_NAME_PATTERNS = [
        ['/\bthinkpad\b/i',   'Lenovo'],
        ['/\bideapad\b/i',    'Lenovo'],
        ['/\blenovo\b/i',     'Lenovo'],
        ['/\blatitude\b/i',   'Dell'],
        ['/\bxps\b/i',        'Dell'],
        ['/\binspiron\b/i',   'Dell'],
        ['/\bvostro\b/i',     'Dell'],
        ['/\bprecision\b/i',  'Dell'],
        ['/\belitebook\b/i',  'HP'],
        ['/\bprobook\b/i',    'HP'],
        ['/\bpavilion\b/i',   'HP'],
        ['/\benvy\b/i',       'HP'],
        ['/\bzbook\b/i',      'HP'],
        ['/\bomen\b/i',       'HP'],
        ['/\bvivobook\b/i',   'Asus'],
        ['/\bzenbook\b/i',    'Asus'],
        ['/\brog\b/i',        'Asus'],
        ['/\btuf\b/i',        'Asus'],
        ['/\bmacbook\b/i',    'Apple'],
        ['/\bsurface\b/i',    'Microsoft'],
    ];

    private const DEMAND_INFER = [
        'precision' => 'Render / Workstation',
        'thinkpad'  => 'Văn phòng',
        'latitude'  => 'Văn phòng',
        'xps'       => 'Đồ họa - Creator',
        'ideapad'   => 'Văn phòng',
        'inspiron'  => 'Văn phòng',
        'vostro'    => 'Văn phòng',
        'elitebook' => 'Văn phòng',
        'probook'   => 'Văn phòng',
        'pavilion'  => 'Văn phòng',
        'vivobook'  => 'Sinh viên',
        'zenbook'   => 'Văn phòng',
        'rog'       => 'Gaming',
        'tuf'       => 'Gaming',
        'omen'      => 'Gaming',
        'legion'    => 'Gaming',
        'macbook'   => 'Đồ họa - Creator',
        'surface'   => 'Văn phòng',
        'yoga'      => 'Sinh viên',
    ];

    private static function is_oscar_accessory(string $code, string $name): bool {
        if (str_starts_with($code, 'Mouse')) return true;
        $nl = strtolower($name);
        if (str_contains($nl, 'chuột') || str_contains($nl, 'mouse')) return true;
        if (str_contains($nl, 'sạc') || str_contains($nl, 'charger')) return true;
        return false;
    }

    private static function parse_bullet(string $content, string $key): string {
        $pattern = '/•\s*' . preg_quote($key, '/') . '\s*:\s*([^\n•]+)/iu';
        if (preg_match($pattern, $content, $m)) return trim($m[1]);
        return '';
    }

    private static function parse_ssd_bullet(string $content, string $name): string {
        $raw = self::parse_bullet($content, 'Ổ cứng');
        if ($raw === '') $raw = self::parse_bullet($content, 'Storage');
        if ($raw === '') $raw = self::parse_bullet($content, 'SSD');
        // 2026-11-05 (OSCAR-1101): name có "32GB RAM" đứng trước "512GB SSD" nên
        // regex bare bắt nhầm RAM. Bắt buộc phải có token lưu trữ đi kèm.
        if ($raw === '' && preg_match('/(\d+(?:GB|TB))\s*(?:SSD|NVMe|M\.2|PCIe|Gen\d)/i', $name, $m)) {
            $raw = $m[1];
        }
        return trim($raw);
    }

    private static function parse_runtime_bullet(string $description, string $content): string {
        $text = $description . ' ' . $content;
        if (preg_match('/dùng\s+(\d+(?:\s*-\s*\d+)?)\s*giờ/iu', $text, $m)) {
            $runtime = preg_replace('/\s+/', ' ', trim($m[1]));
            return $runtime . ' giờ';
        }
        return '';
    }

    private static function detect_brand(string $name, int $brand_id): string {
        if ($brand_id && isset(self::BRAND_ID_TO_NAME[$brand_id])) {
            return self::BRAND_ID_TO_NAME[$brand_id];
        }
        $n_lower = strtolower($name);
        foreach (self::BRAND_PREFIX_MAP as $prefix => $brand) {
            if (str_starts_with($n_lower, $prefix)) return $brand;
        }
        foreach (self::BRAND_NAME_PATTERNS as [$pattern, $brand]) {
            if (preg_match($pattern, $n_lower)) return $brand;
        }
        return '';
    }

    private static function infer_demand(string $name): string {
        $lower = strtolower($name);
        foreach (self::DEMAND_INFER as $key => $value) {
            if (str_contains($lower, $key)) return $value;
        }
        return 'Văn phòng';
    }

    private static function extract_int_prefix(string $str): string {
        $str = trim($str);
        if ($str === '') return '';
        if (preg_match('/(\d+(?:\.\d+)?)/', $str, $m)) {
            return (string)(int)(float)$m[1];
        }
        return '';
    }

    /**
     * Build _oscar_* writes from a merged Nhanh payload. Returns [] for
     * accessory products (caller should skip apply_specs). All string values
     * are returned raw — HTML stripping happens in apply_specs.
     */
    private static function extract_specs(array $n): array {
        $code = (string)($n['code'] ?? '');
        $name = (string)($n['name'] ?? '');
        if (self::is_oscar_accessory($code, $name)) return [];

        // Boss 2026-11-03: bullets may live in description (SP mới tách mô tả/chi tiết),
        // so parse both fields — old SPs still keep bullets in content only.
        $content = trim((string)($n['content'] ?? '') . "\n" . (string)($n['description'] ?? ''));
        // Boss 2026-11-05: Nhanh content/description là HTML (<br>, <p>) — đổi về text trước khi parse bullet.
        $content = strip_tags(preg_replace('/<br\s*\/?>|<\/p>/i', "\n", $content));
        $description = (string)($n['description'] ?? '');
        $brand_id = isset($n['brandId']) ? (int)$n['brandId'] : 0;

        return [
            '_oscar_brand'           => self::detect_brand($name, $brand_id),
            '_oscar_cpu'             => self::parse_bullet($content, 'CPU'),
            '_oscar_ram'             => self::parse_bullet($content, 'RAM'),
            '_oscar_ssd'             => self::parse_ssd_bullet($content, $name),
            '_oscar_screen'          => self::parse_bullet($content, 'Màn hình'),
            '_oscar_gpu'             => self::parse_bullet($content, 'Card đồ họa'),
            '_oscar_battery_wh'      => self::extract_int_prefix(self::parse_bullet($content, 'Pin')),
            '_oscar_battery_runtime' => self::parse_runtime_bullet($description, $content),
            '_oscar_demand'          => self::infer_demand($name),
            '_oscar_condition_vi'    => self::parse_bullet($content, 'Tình trạng'),
            '_oscar_warranty_months' => self::extract_int_prefix(self::parse_bullet($content, 'Bảo hành')),
        ];
    }

    /**
     * Write _oscar_* meta for one product. Idempotent: skips writes where the
     * new value equals the current meta. Skips empty values to protect curated
     * fields from being wiped by blank Nhanh payloads. Strips any `<br />` /
     * HTML that leaked in (incident 2026-08-12) before writing. Boss-controlled
     * `_oscar_badge_vi` defaults to "3 tháng" only when currently empty.
     */
    private static function apply_specs(int $wc_id, array $specs): int {
        if (!$wc_id || !$specs) return 0;
        $written = 0;
        foreach ($specs as $key => $value) {
            if ($value === '' || $value === null) continue;
            $clean = trim(preg_replace('/\s*<br\s*\/?>\s*/i', ' ', (string)$value));
            $clean = trim(strip_tags($clean));
            if ($clean === '') continue;
            $current = get_post_meta($wc_id, $key, true);
            if ((string)$current === $clean) continue;
            update_post_meta($wc_id, $key, $clean);
            $written++;
        }
        if (!get_post_meta($wc_id, '_oscar_badge_vi', true)) {
            update_post_meta($wc_id, '_oscar_badge_vi', '3 tháng');
            $written++;
        }
        return $written;
    }

    /**
     * WP-CLI command (boss 2026-10-17): backfill _oscar_* specs for products
     * that already have _nhanh_* but were synced before this hook landed
     * (incident OSCAR-1091 + OSCAR-1092). Re-uses extract_specs/apply_specs
     * so behavior matches the auto path. Re-sync a single product with
     * `--product=ID`, or batch the whole catalog with `--all`. Default
     * badge "3 tháng" is only written when currently empty.
     *
     * Usage:
     *   wp oscar apply-specs --product=1207
     *   wp oscar apply-specs --all
     *   wp oscar apply-specs --all --dry-run
     *   wp oscar apply-specs --all --limit=20
     */
    public static function cli_apply_specs(array $args, array $assoc_args): void {
        if (!class_exists('WP_CLI')) return;
        global $wpdb;
        $limit = isset($assoc_args['limit']) ? max(0, (int)$assoc_args['limit']) : 0;
        $post_id = isset($assoc_args['product']) ? (int)$assoc_args['product'] : 0;
        $dry_run = !empty($assoc_args['dry-run']);

        if ($post_id > 0) {
            $ids = [$post_id];
        } else {
            $sql = "SELECT DISTINCT p.ID FROM $wpdb->posts p
                    INNER JOIN $wpdb->postmeta sku ON sku.post_id = p.ID AND sku.meta_key = '_sku' AND sku.meta_value LIKE 'OSCAR-%'
                    INNER JOIN $wpdb->postmeta nh  ON nh.post_id  = p.ID AND nh.meta_key  = '_nhanh_product_id' AND nh.meta_value <> ''
                    WHERE p.post_type = 'product' AND p.post_status = 'publish'
                    ORDER BY p.ID DESC";
            if ($limit) $sql .= " LIMIT " . (int)$limit;
            $ids = array_map('intval', $wpdb->get_col($sql));
        }

        WP_CLI::log(sprintf('Found %d products to apply specs.', count($ids)));
        $ok = 0; $skip = 0; $err = 0; $total_writes = 0;
        foreach ($ids as $id) {
            $code = (string)get_post_meta($id, '_sku', true);
            $nhanh_id = (int)get_post_meta($id, '_nhanh_product_id', true);
            if (!$nhanh_id) { $skip++; continue; }
            $r = self::request_v3('/product/detail', ['filters' => ['id' => $nhanh_id]]);
            if (is_wp_error($r)) {
                WP_CLI::warning(sprintf('[fail] %d %s: %s', $id, $code, $r->get_error_message()));
                $err++;
                usleep(200000);
                continue;
            }
            $specs = self::extract_specs((array)($r['data'] ?? []));
            $non_empty = count(array_filter($specs, static fn($v) => $v !== '' && $v !== null));
            if ($dry_run) {
                WP_CLI::log(sprintf('[dry-run] %d %s: %d fields, %d non-empty', $id, $code, count($specs), $non_empty));
                $ok++;
                usleep(200000);
                continue;
            }
            $w = self::apply_specs($id, $specs);
            $total_writes += $w;
            WP_CLI::log(sprintf('[ok] %d %s: %d writes, %d fields', $id, $code, $w, $non_empty));
            $ok++;
            usleep(200000);
        }
        WP_CLI::log(sprintf('Done. ok=%d skip=%d err=%d writes=%d mode=%s', $ok, $skip, $err, $total_writes, $dry_run ? 'dry-run' : 'live'));
    }

    /**
     * WP-CLI command (boss 2026-09-03): batch-convert existing JPG/PNG product
     * attachments to WebP (quality 100 lossy). Skips attachments that already
     * have a `_oscar_image_webp_url` meta.
     *
     * Usage:
     *   wp oscar convert-images-to-webp --dry-run
     *   wp oscar convert-images-to-webp --limit=50
     *   wp oscar convert-images-to-webp --product-only
     */
    public static function cli_convert_images_to_webp(array $args, array $assoc_args): void {
        if (!class_exists('WP_CLI')) return;
        $dry_run = !empty($assoc_args['dry-run']);
        $limit = isset($assoc_args['limit']) ? max(0, (int)$assoc_args['limit']) : 0;
        $product_only = !empty($assoc_args['product-only']);

        global $wpdb;
        $sql = "SELECT p.ID FROM $wpdb->posts p
                LEFT JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_oscar_image_webp_url'
                WHERE p.post_type = 'attachment'
                  AND p.post_mime_type IN ('image/jpeg','image/png')
                  AND (m.meta_id IS NULL OR m.meta_value = '')";
        if ($product_only) {
            $sql = "SELECT p.ID FROM $wpdb->posts p
                    LEFT JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_oscar_image_webp_url'
                    INNER JOIN $wpdb->posts parent ON parent.ID = p.post_parent AND parent.post_type = 'product'
                    WHERE p.post_type = 'attachment'
                      AND p.post_mime_type IN ('image/jpeg','image/png')
                      AND (m.meta_id IS NULL OR m.meta_value = '')";
        }
        if ($limit) $sql .= " LIMIT " . (int)$limit;
        $ids = $wpdb->get_col($sql);
        WP_CLI::log(sprintf('Found %d attachments to convert%s.', count($ids), $product_only ? ' (product-only)' : ''));

        $ok = 0; $fail = 0; $skipped = 0;
        foreach ($ids as $id) {
            $attached_file = get_attached_file((int)$id);
            if (!$attached_file || !is_file($attached_file)) { $skipped++; continue; }
            if ($dry_run) {
                $webp = preg_replace('/\.(jpe?g|png)$/i', '.webp', $attached_file);
                WP_CLI::log(sprintf('[dry-run] %d: %s -> %s', $id, basename($attached_file), basename($webp)));
                $ok++;
                continue;
            }
            $webp_path = self::convert_to_webp($attached_file);
            if ($webp_path) {
                $webp_url = preg_replace('/\.(jpe?g|png)$/i', '.webp', wp_get_attachment_url((int)$id));
                if ($webp_url) update_post_meta((int)$id, '_oscar_image_webp_url', $webp_url);
                $ok++;
                WP_CLI::log(sprintf('[ok] %d: %s', $id, basename($attached_file)));
            } else {
                $fail++;
                WP_CLI::warning(sprintf('[fail] %d: %s', $id, basename($attached_file)));
            }
        }
        WP_CLI::log(sprintf('Done. ok=%d fail=%d skipped=%d (mode=%s)', $ok, $fail, $skipped, $dry_run ? 'dry-run' : 'live'));
    }
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('oscar convert-images-to-webp', [Oscar_Nhanh_Sync::class, 'cli_convert_images_to_webp']);
    WP_CLI::add_command('oscar apply-specs', [Oscar_Nhanh_Sync::class, 'cli_apply_specs']);
}

Oscar_Nhanh_Sync::boot();