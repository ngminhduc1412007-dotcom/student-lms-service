# LearnSpace Frontend — Hướng dẫn chạy

Frontend được bổ sung trực tiếp vào `public/` của dự án PHP LMS, sử dụng HTML/CSS/JavaScript thuần nên **không cần npm, Node.js hoặc build**.

## 1. Chức năng đã kết nối

- Trang chủ, danh sách khóa học, tìm kiếm, lọc danh mục/mức giá, sắp xếp và phân trang.
- Xem chi tiết khóa học, chương và danh sách bài học.
- Đăng ký, đăng nhập, đăng xuất, xác thực email qua token, quên mật khẩu.
- Quản lý hồ sơ, đổi mật khẩu, tải ảnh đại diện.
- Tạo đơn hàng và hiển thị thông tin chuyển khoản VietQR.
- Danh sách khóa học đã ghi danh, phòng học, cập nhật tiến độ, làm quiz và xem kết quả.
- Instructor Studio: xem khóa học, doanh thu, tạo khóa học và gửi duyệt.
- Admin: thống kê, quản lý người dùng, duyệt khóa học và duyệt đơn hàng.

## 2. Cấu trúc file mới

```text
student-lms-service/
├── FRONTEND_SETUP.md
└── public/
    ├── index.html
    └── assets/
        ├── app.js
        ├── config.js
        └── styles.css
```

## 3. Cấu hình API

Mở `public/assets/config.js`:

```js
window.LMS_CONFIG = {
  API_BASE: './api/v1'
};
```

Mặc định frontend gọi API cùng host theo đường dẫn tương đối. Nếu frontend và backend đặt ở hai host khác nhau, thay `API_BASE` bằng URL API thực tế, ví dụ `https://example.com/api/v1`. Khi chạy khác domain cần cấu hình CORS và cookie session `SameSite`/`Secure` phù hợp ở backend.

Frontend gửi cookie session bằng `credentials: 'include'`. Khi khởi động, frontend gọi `GET auth/me` để lấy `csrf_token`; mọi request POST/PUT/PATCH/DELETE tự động gửi header `X-CSRF-Token` theo yêu cầu bảo mật của backend.

## 4. Chạy trên XAMPP

1. Giải nén/copy toàn bộ thư mục `student-lms-service` vào `C:\xampp\htdocs\`.
2. Bật Apache và MySQL trong XAMPP.
3. Tạo database, import `database/schema.sql`, sau đó import `database/seed.sql` nếu cần dữ liệu mẫu.
4. Tạo file `.env` ở thư mục gốc dự án từ `.env.example`, điền thông tin MySQL và cấu hình SMTP/payment nếu sử dụng.
5. Mở trình duyệt tại:

   `http://localhost/student-lms-service/public/`

6. Kiểm tra API khởi tạo phiên tại:

   `http://localhost/student-lms-service/public/api/v1/auth/me`

Nếu dự án đang được đặt trong thư mục khác, thay `student-lms-service` bằng tên thư mục tương ứng.

## 5. Chạy với PHP built-in server

Từ thư mục gốc dự án, chạy:

```bash
php -S 127.0.0.1:8000 -t public
```

Mở `http://127.0.0.1:8000/`.

Lưu ý: cấu hình rewrite trong `.htaccess` chỉ hoạt động trên Apache. Với PHP built-in server, nếu API route không được rewrite, hãy chạy qua XAMPP/Apache theo mục 4 hoặc cấu hình router script riêng.

## 6. Lưu ý khi kiểm thử

- Tài khoản đăng ký mới cần xác thực email trước khi đăng nhập. Nếu SMTP chưa cấu hình, xem log backend hoặc cấu hình SMTP theo `.env.example`.
- Trang Instructor chỉ mở với role `instructor` hoặc `admin`; trang Admin chỉ mở với role `admin`. Phân quyền vẫn do backend kiểm tra, không dựa vào việc ẩn/hiện menu.
- Khóa học trả phí tạo đơn hàng ở trạng thái chờ thanh toán. Với VietQR, chuyển khoản đúng số tiền và nội dung đơn hàng; Admin cần duyệt đơn theo quy trình backend.
- Video bài học phụ thuộc `video_url` được backend trả về. Backend chủ động ẩn video của bài chưa được xem trước nếu người dùng chưa ghi danh.
- Backend lưu file upload trong `storage/uploads/`. Nếu cấu hình Apache với DocumentRoot là `public/`, cần cấu hình web server để phục vụ an toàn đường dẫn `/storage/uploads/` từ thư mục storage bên ngoài `public/`; nếu dùng DocumentRoot ở thư mục dự án, kiểm tra lại rule bảo vệ và quyền truy cập file upload.
- Đường dẫn ảnh khóa học/avatar lấy nguyên từ backend. Nếu ảnh không hiện, kiểm tra URL ảnh trả về và cấu hình phục vụ `storage/uploads/` trên Apache.

## 7. API chính được sử dụng

`auth/me`, `auth/register`, `auth/login`, `auth/logout`, `auth/verify-email`, `auth/forgot-password`, `profile`, `profile/password`, `profile/avatar`, `categories`, `courses`, `courses/{slug}`, `orders`, `my-courses`, `learn/{course_id}`, `learn/progress`, `quizzes/{lesson_id}`, `quizzes/{quiz_id}/submit`, `instructor/courses`, `instructor/revenue`, `instructor/courses/{id}/submit`, `admin/stats`, `admin/users`, `admin/courses`, `admin/courses/{id}/status`, `admin/orders`, `admin/orders/{id}/approve`.
