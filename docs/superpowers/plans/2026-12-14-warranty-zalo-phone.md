# Zalo Phone Warranty Lookup Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mini App lấy SĐT Zalo khi mở, tra bảo hành ngay, lưu mọi lượt tra vào DB WordPress và báo Telegram.

**Architecture:** Xử lý toàn bộ phía plugin `oscar-nhanh-sync` (bảng riêng, REST, Telegram). Mini App gọi thêm `getPhoneNumber` + `getUserInfo`, đổi token qua endpoint server, fallback nhập tay.

**Tech Stack:** WordPress REST, `$wpdb`/dbDelta, `wp_remote_post`, `zmp-sdk` (React).

**Spec:** `docs/superpowers/specs/2026-12-14-warranty-zalo-phone-design.md`

## Global Constraints

- Không commit secret. Bot token nằm trong Passbolt resource `075e3fd1-1c67-4ff2-892a-89bba3a12cb4`; trên prod đọc từ env `TG_BOT_TOKEN`, chat id env `TG_CHAT_ID` (hiện `1386545665`).
- Endpoint public giữ rate limit 10 request / 10 phút / IP.
- Không trả thông tin khách trong `/warranty`.
- Telegram lỗi không được làm hỏng phản hồi tra cứu.
- Deploy: tag `v*` → CI → PATCH Coolify tag `v47.xx` → restart.

## Review Focus

- SĐT Zalo khác SĐT mua → app phải hiện nhập tay, không báo "không có bảo hành" chết.
- `getPhoneNumber` lỗi `-1403` (chưa bật quyền) → app vẫn dùng được bằng nhập tay.
- Khách từ chối chia sẻ tên → vẫn lưu SĐT, tên rỗng.
- Tra serial cũng ghi log, `phone` rỗng; Telegram không vỡ.
- Telegram/API Zalo chậm → tra cứu vẫn trả trong vài giây.

---

### Task 1: Bảng lưu lượt tra cứu

**Files:**
- Modify: `wp-content/plugins/oscar-nhanh-sync/oscar-nhanh-sync.php`

**Interfaces:**
- Produces: `Oscar_Nhanh_Sync::ensure_log_table(): void` → bảng `{$wpdb->prefix}oscar_warranty_lookups`.

- [ ] **Step 1:** Thêm `ensure_log_table()` dùng `dbDelta` với cột: `id bigint unsigned auto_increment primary key`, `created_at datetime not null`, `phone varchar(15) not null default ''`, `serial varchar(64) not null default ''`, `source varchar(10) not null default ''`, `found tinyint not null default 0`, `items_count smallint not null default 0`, `zalo_user_id varchar(32) not null default ''`, `display_name varchar(100) not null default ''`, `consent tinyint not null default 1`, `consent_at datetime null`, `ip_hash char(64) not null default ''`, index trên `created_at`, `phone`.
- [ ] **Step 2:** Gọi `ensure_log_table()` khi `get_option('oscar_warranty_db') !== '1'`, rồi `update_option('oscar_warranty_db', '1')`; đăng ký trong `boot()`.
- [ ] **Step 3:** Kiểm: `docker run --rm -v "$PWD/wp-content/plugins/oscar-nhanh-sync:/src" php:8.3-cli php -l /src/oscar-nhanh-sync.php` → `No syntax errors detected`.
- [ ] **Step 4:** Commit.

### Task 2: Ghi log + báo Telegram trong `/warranty`

**Files:**
- Modify: `wp-content/plugins/oscar-nhanh-sync/oscar-nhanh-sync.php`

**Interfaces:**
- Consumes: bảng Task 1.
- Produces: `log_lookup(array $row): void`, `notify_telegram(array $row, array $items): void`; `warranty_lookup` nhận thêm param `zalo_user_id`, `display_name`, `source`.

- [ ] **Step 1:** Trong `warranty_lookup`, đọc `zalo_user_id` (`[A-Za-z0-9_-]{1,32}`), `display_name` (sanitize_text_field, cắt 100), `source` ∈ `zalo|manual|serial`.
- [ ] **Step 2:** Ghi log sau mỗi lượt (kể cả 0 kết quả): `phone`, `serial`, `source`, `found`, `items_count`, `zalo_user_id`, `display_name`, `consent=1`, `consent_at=now`, `ip_hash=hash('sha256', $ip . 'oscar_warranty')`.
- [ ] **Step 3:** `notify_telegram()` gửi `wp_remote_post("https://api.telegram.org/bot{$token}/sendMessage", ...)` với `chat_id` env `TG_CHAT_ID`, text 4 dòng: giờ, nguồn, SĐT/serial, kết quả + số máy + tên. Bỏ qua nếu thiếu token. `timeout => 3`.
- [ ] **Step 4:** Gọi `notify_telegram` sau khi có `$items`, trước `return`.
- [ ] **Step 5:** Lint như Task 1.
- [ ] **Step 6:** Commit.

### Task 3: Endpoint đổi token Zalo lấy SĐT

**Files:**
- Modify: `wp-content/plugins/oscar-nhanh-sync/oscar-nhanh-sync.php`

**Interfaces:**
- Produces: `POST /wp-json/oscar/v1/zalo/phone` body `{code, access_token}` → `{phone: "0xxxxxxxxx"}` hoặc `{error}` 400/502.

- [ ] **Step 1:** Đăng ký route `POST` với `permission_callback => '__return_true'`.
- [ ] **Step 2:** Callback: bắt buộc `code` và `access_token`; gọi `GET https://graph.zalo.me/v2.0/me/info` với header `access_token`, query `code`, `secret_key` = env `ZALO_APP_SECRET`; lấy `data.number`, chuẩn hoá `+84` → `0`; trả lỗi nếu không có số.
- [ ] **Step 3:** Lint.
- [ ] **Step 4:** Commit.

### Task 4: Mini App tự lấy SĐT + fallback

**Files:**
- Modify: `miniapp/src/App.jsx`
- Create: `miniapp/src/zalo.js`
- Test: `miniapp/src/zalo.test.js`

**Interfaces:**
- Consumes: `POST ${API_BASE}/wp-json/oscar/v1/zalo/phone`, `/warranty` với `source`, `zalo_user_id`, `display_name`.
- Produces: `exchangePhone(code, accessToken)` trong `zalo.js`; `normalizeZaloPhone(raw)` pure function (test được).

- [ ] **Step 1:** Test `normalizeZaloPhone("+84984...") === "0984..."`; chạy `npm test` → FAIL.
- [ ] **Step 2:** Implement `normalizeZaloPhone` trong `zalo.js`; `npm test` → PASS.
- [ ] **Step 3:** Trong `App.jsx`, khi mount và `window.ZaloJavaScriptInterface`/SDK sẵn sàng: gọi `getPhoneNumber`, rồi `getAccessToken`, gọi `exchangePhone`, tự tra. Lỗi → hiện form nhập tay.
- [ ] **Step 4:** Gọi `getUserInfo` lấy `id`, `name`; lỗi → chuỗi rỗng, không chặn.
- [ ] **Step 5:** Kết quả 0 máy → giữ nguyên form nhập tay với thông báo "Không thấy máy nào cho số 0xx…".
- [ ] **Step 6:** Thêm dòng thông báo lưu dữ liệu + link `POLICY_URL`.
- [ ] **Step 7:** `npm run build` → PASS, `app-config.json` khớp `dist`.
- [ ] **Step 8:** Commit.

### Task 5: Trang quản trị log + CSV

**Files:**
- Modify: `wp-content/plugins/oscar-nhanh-sync/oscar-nhanh-sync.php`

**Interfaces:**
- Produces: `GET /wp-json/oscar/v1/warranty/logs?page=1&per=50&format=csv`, chỉ `manage_woocommerce`.

- [ ] **Step 1:** Route admin, trả JSON `{items, total}` hoặc CSV khi `format=csv` (header `text/csv`, filename `warranty-lookups.csv`).
- [ ] **Step 2:** Lint.
- [ ] **Step 3:** Commit.

### Task 6: Env prod + deploy

**Files:** none (Coolify config).

- [ ] **Step 1:** PATCH `docker_compose_raw`: thêm `TG_BOT_TOKEN`, `TG_CHAT_ID`, `ZALO_APP_SECRET` vào service `wordpress` (token lấy từ Passbolt lúc chạy, không lưu file).
- [ ] **Step 2:** Commit code, tag `v47.45-...`, push; đợi CI success.
- [ ] **Step 3:** PATCH tag mới + restart; chờ `nhanh/status` 200.
- [ ] **Step 4:** Verify: `GET /warranty?phone=...` → 200; DB có row; Telegram nhận tin.
- [ ] **Step 5:** Commit cập nhật `docs/chinh-sach-bao-hanh-v2.md` mục dữ liệu.
