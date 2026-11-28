# Hướng dẫn Kiểm thử Bảo mật & Triển khai Production (Tuần 5–6)

## 1. Kiểm thử API trên Postman / Thunder Client
- Import file `docs/lms_api_postman_collection.json` trực tiếp vào **Postman** hoặc **Thunder Client (VS Code)**.
- Chỉnh biến `base_url` tương ứng với môi trường của bạn (`http://localhost/lms-project` hoặc `https://tenmiencuaban.id.vn`).
- Chạy **01. GET /auth/me** đầu tiên để Collection tự động lưu `csrf_token` vào biến môi trường, sau đó chạy lần lượt các nhóm test:
  - **Ca lỗi bảo mật bắt buộc kiểm chứng**:
    1. Gửi `POST /api/v1/auth/login` **không có header `X-CSRF-Token`** → trả **`403 Forbidden`**.
    2. Đăng nhập **sai mật khẩu** → trả **`401 Unauthorized`**.
    3. Đăng nhập tài khoản **Student** rồi gọi `GET /api/v1/admin/stats` → trả **`403 Forbidden`**.
    4. Đăng nhập tài khoản **Instructor B** rồi gọi `PUT/DELETE /api/v1/instructor/courses/{id_cua_A}` → trả **`403 Forbidden`** (Anti-IDOR).
    5. Khách chưa ghi danh gọi `GET /api/v1/courses/{slug}` → bài học `is_preview = 0` có `video_url = null`; gọi `GET /api/v1/learn/{course_id}` → trả **`403 Forbidden`**.
    6. Gọi `GET /api/v1/quizzes/{lesson_id}` → không có trường `correct_answer` / `correct_option`.

---

## 2. Checklist Rà soát Bảo mật trước khi lên Internet
- [x] **100% truy vấn có tham số dùng PDO Prepared Statements** với `PDO::ATTR_EMULATE_PREPARES => false` và `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION` (`app/Core/Database.php`).
- [x] **Không lộ Stack Trace PHP ra JSON**: Đã bật `display_errors = 0`, `log_errors = 1` tại `api/index.php`, ghi mọi lỗi & ngoại lệ vào `storage/logs/php_errors.log` và chặn truy cập web vào thư mục log bằng `storage/logs/.htaccess`.
- [x] **Chặn truy cập các file/thư mục nhạy cảm**: `.htaccess` chặn trực tiếp `.env`, `/api/Core`, `/app/Core`, `/database`, `/config` và cấm thực thi `.php` trong `storage/uploads/.htaccess`.
- [x] **Không đẩy `.env` lên GitHub**: Đã khai báo `.env` trong `.gitignore`. Kiểm tra trước khi push bằng lệnh:
  ```bash
  git status --ignored
  git ls-files .env
  ```
  *(Lệnh `git ls-files .env` phải trả về rỗng).*

---

## 3. Triển khai lên Hosting PHP 8.x + MySQL & Tên miền `.id.vn`
1. **Chuẩn bị Hosting (cPanel / DirectAdmin / VPS)**:
   - Chọn phiên bản **PHP 8.1+** (bật các extension: `pdo_mysql`, `fileinfo`, `mbstring`, `openssl`, `json`).
   - Tạo Database MySQL và User MySQL (cấp toàn quyền `ALL PRIVILEGES` trên Database vừa tạo).
2. **Import Cơ sở dữ liệu**:
   - Mở **phpMyAdmin** → chọn Database vừa tạo → tab **Import** → chọn `database/schema.sql` (chạy trước) → sau đó import `database/seed.sql` (nếu muốn nạp dữ liệu mẫu).
3. **Upload mã nguồn & Cấu hình `.env` thật**:
   - Upload mã nguồn lên `public_html/` (hoặc trỏ Document Root về `public_html/public` tùy cấu trúc Hosting).
   - Tạo file `.env` trên Hosting từ `.env.example` và điền thông số thật:
     ```dotenv
     APP_ENV=production
     APP_DEBUG=false
     APP_URL=https://lms-ptit.id.vn
     SESSION_SECURE=true

     DB_HOST=127.0.0.1
     DB_PORT=3306
     DB_DATABASE=ten_db_hosting
     DB_USERNAME=ten_user_hosting
     DB_PASSWORD=mat_khau_db_manh

     SMTP_HOST=smtp.gmail.com
     SMTP_PORT=587
     SMTP_USERNAME=email_cua_ban@gmail.com
     SMTP_PASSWORD=gmail_app_password_16_ky_tu
     SMTP_ENCRYPTION=tls

     VNPAY_TMN_CODE=ma_tmn_sandbox
     VNPAY_HASH_SECRET=chuoi_secret_sandbox
     VNPAY_RETURN_URL=https://lms-ptit.id.vn/api/v1/payments/vnpay/return
     ```
   - Phân quyền ghi (`755` hoặc `775`) cho `storage/uploads/` và `storage/logs/`.
4. **Gắn tên miền `.id.vn` & Bật SSL HTTPS**:
   - Trỏ bản ghi DNS `A` của tên miền `.id.vn` về địa chỉ IP của Hosting.
   - Bật **AutoSSL / Let's Encrypt** trên cPanel/DirectAdmin.
   - Bổ sung đoạn ép chuyển hướng HTTPS lên đầu file `.htaccess` sau khi SSL hoạt động:
     ```apache
     RewriteCond %{HTTPS} off
     RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
     ```

---

## 4. Sao lưu Cơ sở dữ liệu (`.sql`) trước ngày bảo vệ
- **Cách 1 (Chạy script tự động trên Windows)**:
  ```powershell
  powershell -ExecutionPolicy Bypass -File .\scripts\backup_db.ps1
  ```
  File sao lưu sẽ được xuất vào `database/backups/lms_project_YYYYMMDD_HHMMSS.sql`.
- **Cách 2 (Xuất trực tiếp trên Hosting phpMyAdmin)**:
  - Mở phpMyAdmin → chọn Database → tab **Export** → chọn định dạng **SQL** → bấm **Export** và lưu kèm vào USB / Google Drive dự phòng cho buổi bảo vệ đồ án.

