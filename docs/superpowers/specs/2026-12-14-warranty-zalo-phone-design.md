# Thiết kế: tra bảo hành bằng SĐT Zalo + lưu DB + báo Telegram

Ngày: 2026-12-14
Trạng thái: chờ duyệt

## Mục tiêu

Khách quét QR mở Mini App → app xin SĐT Zalo một chạm → tra ngay bảo hành các máy của số đó. Không có kết quả thì mời nhập tay số khác. Mọi lượt tra được lưu vào bảng riêng trong WordPress và báo về Telegram, kể cả khách không có trong Nhanh.

Lý do báo mọi lượt: khách chưa từng mua hoặc mua trước khi có hệ thống vẫn tra → đó là lead cần tư vấn.

## Không làm (non-goals)

- Không gửi ZNS tự động, không nhắn tin marketing trong đợt này.
- Không tạo/sửa khách bên Nhanh.vn.
- Không lấy tên/ảnh Zalo nếu chưa cần; chỉ lấy `user_id` khi người dùng đã chia sẻ SĐT.

## Cách đã chọn

Đã cân nhắc: (A) bảng riêng trong WordPress, (B) đẩy khách sang Nhanh.vn, (C) chỉ ghi ra Google Sheet/webhook.
Chọn **A + Telegram**, vì dữ liệu thuộc cửa hàng, dễ xoá/export, không rủi ro rác dữ liệu POS, và giữ được vết đồng ý.

## Các phần

### 1. Bảng `wp_oscar_warranty_lookups`

| Cột | Kiểu | Ghi chú |
|---|---|---|
| id | bigint PK auto | |
| created_at | datetime | giờ VN |
| phone | varchar(15) | SĐT dùng để tra, chuẩn hoá 10 số |
| serial | varchar(64) | nếu tra theo serial |
| source | varchar(10) | `zalo` / `manual` / `serial` |
| found | tinyint | 1/0 |
| items_count | smallint | số máy trả về |
| zalo_user_id | varchar(32) | chỉ khi user chia sẻ SĐT |
| display_name | varchar(100) | tên Zalo nếu lấy được |
| consent | tinyint | luôn 1; lưu tự động, kèm thông báo trên màn hình |
| consent_at | datetime | thời điểm ghi nhận |
| ip_hash | char(64) | sha256 IP + salt, chống lạm dụng; không lưu IP thô |

Tạo bằng `dbDelta` lúc plugin khởi động. Không xoá khi gỡ plugin.

### 2. REST

- `GET /wp-json/oscar/v1/warranty` (giữ nguyên): thêm tham số tuỳ chọn `zalo_user_id`, `consent`, `source`; ghi log mỗi lượt; gửi Telegram bất đồng bộ (không chặn phản hồi).
- `POST /wp-json/oscar/v1/zalo/phone`: nhận `{code, access_token}`, đổi lấy SĐT qua `graph.zalo.me/v2.0/me/info` với App Secret. Trả `{phone}` hoặc lỗi. Không log token.
- `GET /wp-json/oscar/v1/warranty/logs`: chỉ admin (`manage_woocommerce`), phân trang + xuất CSV.

### 3. Mini App

Luồng khi mở:

1. Tab SĐT là mặc định. Tự gọi `getPhoneNumber()` ngay khi app sẵn sàng (Zalo hiện hộp xin quyền).
2. Đồng ý → `getAccessToken` + token → `POST /zalo/phone` → có SĐT → tra luôn.
3. 0 kết quả → hiện: "Không thấy máy nào cho số 0xx…" + ô nhập số khác.
4. Từ chối / lỗi (`-1403`, user huỷ) → hiện ô nhập tay như hiện tại.
5. Lưu tự động, không hỏi. Hiện dòng thông báo cố định ở chân form: "Số điện thoại được lưu để OSCAR hỗ trợ bảo hành và chăm sóc khách hàng", kèm link chính sách bảo mật.
6. Lấy thêm tên Zalo: gọi `getUserInfo` sau khi có SĐT. Nếu Zalo không cấp quyền tên thì lưu `zalo_user_id`, tên để trống.
7. Tab serial vẫn giữ nguyên, cũng ghi log (không có SĐT).

### 4. Telegram

- Gửi tin cho mỗi lượt tra: giờ, nguồn, SĐT hoặc serial, kết quả, số máy, Zalo user ID (nếu có), consent.
- Dùng bot có sẵn; token + chat id lưu trong WP option, nạp từ Passbolt, không vào repo.
- Gửi bằng `wp_remote_post` fire-and-forget; lỗi Telegram không ảnh hưởng kết quả tra cứu.

### 5. Chính sách

Cập nhật trang `#policy` mục 7 (Dữ liệu): thêm mô tả dữ liệu tra cứu, mục đích chăm sóc, thời hạn lưu, cách yêu cầu xoá.

## Rủi ro

- `getPhoneNumber` cần bật quyền trên cổng Zalo; chưa bật → `-1403`, fallback nhập tay vẫn chạy.
- SĐT Zalo khác SĐT mua → fallback nhập tay là bắt buộc.
- Báo Telegram mọi lượt có thể bị spam; rate limit 10/10 phút/IP đã có, thêm gộp tin nếu vượt 30 lượt/giờ trong đợt sau.
- Lưu SĐT + tên là dữ liệu cá nhân. Không hỏi đồng ý (theo yêu cầu Boss) → bắt buộc có dòng thông báo trên màn hình + chính sách bảo mật ghi rõ mục đích, thời hạn lưu và cách yêu cầu xoá. Thiếu hai thứ này Zalo có thể từ chối duyệt.
- `getUserInfo` cũng cần quyền trên cổng Zalo và người dùng đồng ý chia sẻ; bị từ chối thì chỉ có SĐT + user ID.
