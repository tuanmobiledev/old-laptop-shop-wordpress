# OSCAR Bảo Hành — Zalo Mini App

Một màn hình tra cứu bảo hành, gọi API WordPress `GET /wp-json/oscar/v1/warranty`.

## Chạy local

```bash
cp .env.example .env
npm install
npm run dev
```

Mở bằng Zalo Mini App Studio hoặc trình duyệt để xem giao diện. `openChat` chỉ hoạt động khi chạy trong Zalo.

## Cấu hình

| Biến | Ý nghĩa |
| --- | --- |
| `VITE_API_BASE` | Domain WordPress, mặc định `https://maytinhthuduc.com` |
| `VITE_ZALO_OA_ID` | ID OA maytinhthuduc. Trống thì ẩn nút "Nhắn Zalo OA" |

File `app-config.json` trỏ tới `assets/style.css` và `assets/index.module.js`. Vite được cấu hình tên file cố định để khớp hai đường dẫn này.

## Build và deploy

```bash
npm run build
npm i -g zmp-cli
zmp init      # lần đầu: nhập Mini App ID, chọn "Using ZMP to deploy only"
zmp deploy    # chọn "Deploy your existing project", build folder: dist
```

Server WordPress phải trả `Access-Control-Allow-Origin` cho domain Mini App. WP REST mặc định đã gửi header CORS cho request GET.

## Luồng dữ liệu

`serial` hoặc `phone` → WP REST → Nhanh.vn v3 (`/product/imei`, `/order/list`) → tên máy, ngày mua, hạn bảo hành.

## Giới hạn

- API giới hạn 12 request / 10 phút / IP, 12 request / 10 phút / IP cho đổi SĐT Zalo và 5 lượt / 10 phút / SĐT; không trả thông tin khách. Ưu tiên lấy SĐT Zalo, ẩn nhập tay tới khi thất bại hoặc khách chọn nhập số khác.
- Nhanh phải có `warranty.month` hoặc `warranty.expiredDate` cho IMEI; thiếu thì app hiện "Chưa có hạn bảo hành".
