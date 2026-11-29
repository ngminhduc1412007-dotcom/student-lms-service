-- ============================================================================
-- LMS PROJECT - SAMPLE DATA SEEDER (database/seed.sql)
-- Gồm: 3 Users (Admin, Instructor, Student), 5 Categories, 7 Courses,
--      Sections & Lessons đầy đủ, 1 bộ Quiz (5 câu hỏi), 2 Coupons,
--      cùng dữ liệu mẫu Enrollments, Progress, Reviews, Comments, Orders.
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

USE `lms_project`;

-- Làm sạch dữ liệu cũ trước khi seed (dùng DELETE + RESET AUTO_INCREMENT để tương thích 100% phpMyAdmin, tránh lỗi #1701)
DELETE FROM `order_items`;
DELETE FROM `orders`;
DELETE FROM `coupons`;
DELETE FROM `certificates`;
DELETE FROM `quiz_attempts`;
DELETE FROM `quiz_questions`;
DELETE FROM `quizzes`;
DELETE FROM `lesson_comments`;
DELETE FROM `reviews`;
DELETE FROM `lesson_progress`;
DELETE FROM `enrollments`;
DELETE FROM `lessons`;
DELETE FROM `sections`;
DELETE FROM `courses`;
DELETE FROM `categories`;
DELETE FROM `users`;

ALTER TABLE `order_items` AUTO_INCREMENT = 1;
ALTER TABLE `orders` AUTO_INCREMENT = 1;
ALTER TABLE `coupons` AUTO_INCREMENT = 1;
ALTER TABLE `certificates` AUTO_INCREMENT = 1;
ALTER TABLE `quiz_attempts` AUTO_INCREMENT = 1;
ALTER TABLE `quiz_questions` AUTO_INCREMENT = 1;
ALTER TABLE `quizzes` AUTO_INCREMENT = 1;
ALTER TABLE `lesson_comments` AUTO_INCREMENT = 1;
ALTER TABLE `reviews` AUTO_INCREMENT = 1;
ALTER TABLE `lesson_progress` AUTO_INCREMENT = 1;
ALTER TABLE `enrollments` AUTO_INCREMENT = 1;
ALTER TABLE `lessons` AUTO_INCREMENT = 1;
ALTER TABLE `sections` AUTO_INCREMENT = 1;
ALTER TABLE `courses` AUTO_INCREMENT = 1;
ALTER TABLE `categories` AUTO_INCREMENT = 1;
ALTER TABLE `users` AUTO_INCREMENT = 1;

-- ----------------------------------------------------------------------------
-- 1. SEED USERS (3 tài khoản: Admin, Instructor, Student)
-- Mật khẩu chung cho cả 3 tài khoản là: password
-- Hash bcrypt: $2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi
-- ----------------------------------------------------------------------------
INSERT INTO `users` (`id`, `full_name`, `email`, `password_hash`, `phone`, `avatar`, `bio`, `role`, `status`, `is_active`, `verified_at`) VALUES
(1, 'Quản Trị Viên Hệ Thống', 'admin@lms.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '0901000001', '/assets/img/avatars/admin.png', 'Quản trị viên hệ thống LMS PTIT.', 'admin', 'active', 1, NOW()),
(2, 'ThS. Nguyễn Văn Giảng', 'instructor@lms.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '0902000002', '/assets/img/avatars/instructor.png', 'Giảng viên CNTT với hơn 8 năm kinh nghiệm phát triển Full-stack Web và Kiến trúc phần mềm.', 'instructor', 'active', 1, NOW()),
(3, 'Trần Minh Học Viên', 'student@lms.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '0903000003', '/assets/img/avatars/student.png', 'Sinh viên ngành Công nghệ thông tin yêu thích lập trình Web và AI.', 'student', 'active', 1, NOW());

-- ----------------------------------------------------------------------------
-- 2. SEED CATEGORIES (6 danh mục)
-- ----------------------------------------------------------------------------
INSERT INTO `categories` (`id`, `parent_id`, `name`, `slug`, `description`, `icon`, `status`) VALUES
(1, NULL, 'Lập trình Web', 'lap-trinh-web', 'Các khóa học phát triển Web Front-end, Back-end và Full-stack thực chiến.', 'fa-code', 'active'),
(2, NULL, 'Khoa học Dữ liệu & AI', 'khoa-hoc-du-lieu-ai', 'Phân tích dữ liệu, Machine Learning và Trí tuệ nhân tạo với Python.', 'fa-brain', 'active'),
(3, NULL, 'Phát triển Di động', 'phat-trien-di-dong', 'Xây dựng ứng dụng iOS và Android đa nền tảng với Flutter và React Native.', 'fa-mobile-screen', 'active'),
(4, NULL, 'Thiết kế UI/UX', 'thiet-ke-ui-ux', 'Tư duy thiết kế sản phẩm số, Wireframe, Prototype với Figma.', 'fa-pen-nib', 'active'),
(5, NULL, 'DevOps & Cloud', 'devops-cloud', 'Triển khai hệ thống, Docker, CI/CD, Linux Server và Điện toán đám mây.', 'fa-cloud', 'active'),
(6, NULL, 'Kiến thức nền tảng', 'kien-thuc-nen-tang', 'Cấu trúc dữ liệu & giải thuật, Cơ sở dữ liệu, Mạng máy tính và Hệ điều hành.', 'fa-book', 'active');

-- ----------------------------------------------------------------------------
-- 3. SEED COURSES (7 khóa học)
-- ----------------------------------------------------------------------------
INSERT INTO `courses` (
    `id`, `instructor_id`, `category_id`, `title`, `slug`,
    `short_description`, `description`, `thumbnail`, `preview_video_url`,
    `price`, `discount_price`, `level`, `language`, `duration_minutes`, `status`
) VALUES
(1, 2, 1, 'Lập trình PHP & MySQL theo mô hình MVC từ A-Z', 'lap-trinh-php-mysql-mvc-tu-a-z',
 'Nắm vững nền tảng PHP 8, PDO, bảo mật CSRF/Auth và tự tay xây dựng hệ thống LMS hoàn chỉnh theo kiến trúc MVC thuần.',
 '<p>Khóa học hướng dẫn chi tiết cách tổ chức mã nguồn PHP thuần theo mô hình MVC chuẩn, kết nối MySQL qua PDO chống SQL Injection, quản lý Session, phân quyền và thanh toán.</p>',
 '/assets/img/courses/php-mvc.jpg', 'https://www.youtube.com/embed/OK_JCtrrv-c',
 599000.00, 399000.00, 'intermediate', 'Tiếng Việt', 420, 'published'),

(2, 2, 1, 'Làm chủ JavaScript Modern ES6+ & DOM thực chiến', 'lam-chu-javascript-modern-es6-dom',
 'Hiểu sâu về bất đồng bộ (Async/Await, Promise), Fetch API, thao tác DOM và xây dựng ứng dụng Web tương tác mượt mà.',
 '<p>Khóa học dành cho sinh viên và lập trình viên muốn nắm chắc cốt lõi JavaScript trước khi học lên các framework hiện đại như React, Vue hoặc Node.js.</p>',
 '/assets/img/courses/js-es6.jpg', 'https://www.youtube.com/embed/W6NZfCO5SIk',
 450000.00, 299000.00, 'beginner', 'Tiếng Việt', 360, 'published'),

(3, 2, 1, 'Xây dựng RESTful API & SPA với ReactJS 18', 'xay-dung-restful-api-spa-voi-reactjs',
 'Phát triển giao diện Single Page Application hiện đại với React Hooks, Context API, Router và kết nối Backend REST API.',
 '<p>Thực hành xây dựng ứng dụng Web SPA hoàn chỉnh từ khâu phân tách Component, quản lý State đến tối ưu hiệu năng.</p>',
 '/assets/img/courses/reactjs-spa.jpg', 'https://www.youtube.com/embed/bMknfKXIFA8',
 699000.00, 499000.00, 'intermediate', 'Tiếng Việt', 540, 'published'),

(4, 2, 2, 'Phân tích dữ liệu & Machine Learning cơ bản với Python', 'phan-tich-du-lieu-machine-learning-python',
 'Làm chủ NumPy, Pandas, Matplotlib và các thuật toán học máy kinh điển với thư viện Scikit-Learn.',
 '<p>Khóa học cung cấp nền tảng toán ứng dụng và thực hành xử lý bộ dữ liệu thực tế cho sinh viên CNTT & Khoa học dữ liệu.</p>',
 '/assets/img/courses/python-ml.jpg', 'https://www.youtube.com/embed/7eh4d6sabA0',
 799000.00, 549000.00, 'beginner', 'Tiếng Việt', 600, 'published'),

(5, 2, 3, 'Lập trình ứng dụng đa nền tảng iOS/Android với Flutter', 'lap-trinh-ung-dung-da-nen-tang-flutter',
 'Sử dụng ngôn ngữ Dart và Flutter SDK để xây dựng ứng dụng di động hiệu năng cao chỉ với một codebase duy nhất.',
 '<p>Từ cài đặt môi trường, dựng layout Widget, quản lý trạng thái với Provider/Bloc cho tới tích hợp RESTful API.</p>',
 '/assets/img/courses/flutter-mobile.jpg', 'https://www.youtube.com/embed/VPvVD8t02U8',
 650000.00, 449000.00, 'intermediate', 'Tiếng Việt', 480, 'published'),

(6, 2, 4, 'Thiết kế giao diện UI/UX chuyên nghiệp với Figma', 'thiet-ke-giao-dien-ui-ux-voi-figma',
 'Từ nghiên cứu người dùng, vẽ Wireframe, xây dựng Design System, Auto Layout đến tạo Prototype tương tác.',
 '<p>Giúp lập trình viên và designer nắm vững quy trình thiết kế sản phẩm số chuẩn công nghiệp trên công cụ Figma.</p>',
 '/assets/img/courses/figma-uiux.jpg', 'https://www.youtube.com/embed/FTFaQWZBqQ8',
 399000.00, 249000.00, 'all', 'Tiếng Việt', 300, 'published'),

(7, 2, 5, 'Docker, CI/CD & Triển khai hệ thống Linux Server', 'docker-cicd-trien-khai-linux-server',
 'Đóng gói ứng dụng Web với Docker Compose, cấu hình Nginx Reverse Proxy, SSL và tự động hóa triển khai với GitHub Actions.',
 '<p>Kiến thức thiết yếu để đưa đồ án và sản phẩm thực tế lên môi trường Production an toàn, ổn định.</p>',
 '/assets/img/courses/docker-devops.jpg', 'https://www.youtube.com/embed/3c-iBn73dDE',
 750000.00, 499000.00, 'advanced', 'Tiếng Việt', 450, 'published');

-- ----------------------------------------------------------------------------
-- 4. SEED SECTIONS (Các chương học cho cả 7 khóa học)
-- ----------------------------------------------------------------------------
INSERT INTO `sections` (`id`, `course_id`, `title`, `description`, `sort_order`) VALUES
-- Khóa 1: PHP & MySQL MVC
(1, 1, 'Chương 1: Kiến trúc MVC & Khởi tạo Bộ định tuyến (Router)', 'Thiết lập cấu trúc thư mục, .htaccess, bộ đọc .env và Router điều hướng.', 1),
(2, 1, 'Chương 2: Kết nối PDO, Bảo mật Auth & CSRF', 'Xây dựng lớp Database Singleton với PDO, xác thực người dùng và chống tấn công CSRF.', 2),
(3, 1, 'Chương 3: Xây dựng Module Khóa học & Kiểm tra cuối khóa', 'Hoàn thiện CRUD khóa học, tiến độ bài giảng và bài kiểm tra tổng kết.', 3),

-- Khóa 2: JavaScript ES6+
(4, 2, 'Chương 1: Cú pháp ES6+ cốt lõi', 'Let/Const, Arrow Function, Destructuring, Spread/Rest và Modules.', 1),
(5, 2, 'Chương 2: DOM, Sự kiện & Bất đồng bộ (Async/Await)', 'Thao tác DOM, Event Delegation, Promise và gọi API với Fetch.', 2),

-- Khóa 3: ReactJS 18
(6, 3, 'Chương 1: Nền tảng JSX, Component & Props/State', 'Tư duy hướng Component và quản lý trạng thái với useState, useEffect.', 1),
(7, 3, 'Chương 2: React Router & Tích hợp RESTful API', 'Điều hướng trang SPA và xác thực JWT với Backend.', 2),

-- Khóa 4: Python & Machine Learning
(8, 4, 'Chương 1: Xử lý dữ liệu với NumPy & Pandas', 'Làm sạch, biến đổi và trực quan hóa dữ liệu.', 1),
(9, 4, 'Chương 2: Các thuật toán Học máy có giám sát', 'Hồi quy tuyến tính, Cây quyết định và đánh giá mô hình.', 2),

-- Khóa 5: Flutter Mobile
(10, 5, 'Chương 1: Ngôn ngữ Dart & Hệ thống Widget cơ bản', 'Làm quen với StatelessWidget, StatefulWidget và bố cục Flex.', 1),
(11, 5, 'Chương 2: Điều hướng, State Management & Gọi API', 'Xây dựng ứng dụng đa màn hình hoàn chỉnh.', 2),

-- Khóa 6: Figma UI/UX
(12, 6, 'Chương 1: Tư duy UI/UX & Công cụ Figma cơ bản', 'Grid, Typography, Color Palette và Auto Layout.', 1),
(13, 6, 'Chương 2: Component, Design System & Prototyping', 'Tạo bộ thư viện giao diện tái sử dụng và mô phỏng tương tác.', 2),

-- Khóa 7: Docker & DevOps
(14, 7, 'Chương 1: Quản trị Linux Server & Nginx', 'SSH, phân quyền, cấu hình Virtual Host và chứng chỉ SSL Let''s Encrypt.', 1),
(15, 7, 'Chương 2: Docker, Docker Compose & CI/CD Pipeline', 'Đóng gói PHP/MySQL/Nginx vào Container và tự động deploy.', 2);

-- ----------------------------------------------------------------------------
-- 5. SEED LESSONS (Bài giảng cho các chương)
-- ----------------------------------------------------------------------------
INSERT INTO `lessons` (
    `id`, `section_id`, `course_id`, `title`, `slug`,
    `lesson_type`, `video_url`, `attachment_path`, `content`,
    `duration_seconds`, `is_preview`, `sort_order`
) VALUES
-- Bài học Khóa 1 (PHP & MySQL MVC)
(1, 1, 1, 'Bài 1: Tổng quan mô hình MVC và cấu trúc thư mục dự án', 'tong-quan-mo-hinh-mvc-va-cau-truc-thu-muc',
 'video', 'https://www.youtube.com/embed/OK_JCtrrv-c', NULL,
 '<p>Giới thiệu luồng đi của một HTTP Request từ <code>public/index.php</code> qua Controller, Model và trả về View.</p>',
 900, 1, 1),
(2, 1, 1, 'Bài 2: Cấu hình .htaccess Rewrite URL sạch và đọc file .env', 'cau-hinh-htaccess-rewrite-url-va-doc-env',
 'document', NULL, '/storage/uploads/php-mvc-routing-guide.pdf',
 '<p>Tài liệu hướng dẫn cấu hình Apache <code>mod_rewrite</code> và bảo mật thông tin nhạy cảm trong file <code>.env</code>.</p>',
 600, 1, 2),
(3, 2, 1, 'Bài 3: Xây dựng lớp Database PDO, Auth và Csrf Token', 'xay-dung-lop-database-pdo-auth-va-csrf',
 'video', 'https://www.youtube.com/embed/OK_JCtrrv-c', NULL,
 '<p>Sử dụng Prepared Statements trong PDO để ngăn chặn hoàn toàn lỗi bảo mật SQL Injection.</p>',
 1500, 0, 1),
(4, 3, 1, 'Bài 4: Bài kiểm tra trắc nghiệm kiến trúc PHP MVC & Bảo mật', 'bai-kiem-tra-trac-nghiem-php-mvc-bao-mat',
 'quiz', NULL, NULL,
 '<p>Hoàn thành bài kiểm tra 5 câu hỏi để đánh giá mức độ nắm vững kiến thức PHP MVC và bảo mật Web.</p>',
 900, 0, 1),

-- Bài học Khóa 2 (JavaScript ES6+)
(5, 4, 2, 'Bài 1: Khai báo biến let/const, Arrow Function và Template Literals', 'khai-bao-bien-let-const-arrow-function',
 'video', 'https://www.youtube.com/embed/W6NZfCO5SIk', NULL,
 '<p>Sự khác biệt về phạm vi (Scope) và Hoisting giữa <code>var</code>, <code>let</code> và <code>const</code>.</p>',
 1080, 1, 1),
(6, 5, 2, 'Bài 2: Xử lý bất đồng bộ với Promise, Async/Await và Fetch API', 'xu-ly-bat-dong-bo-promise-async-await-fetch',
 'video', 'https://www.youtube.com/embed/W6NZfCO5SIk', NULL,
 '<p>Thực hành gọi dữ liệu JSON từ Server mà không cần tải lại trang.</p>',
 1420, 0, 1),

-- Bài học Khóa 3 (ReactJS 18)
(7, 6, 3, 'Bài 1: Khởi tạo dự án React với Vite và cấu trúc Component', 'khoi-tao-du-an-react-voi-vite',
 'video', 'https://www.youtube.com/embed/bMknfKXIFA8', NULL,
 '<p>Tạo dự án React tốc độ cao với Vite và cách chia nhỏ giao diện thành các Component tái sử dụng.</p>',
 1200, 1, 1),
(8, 7, 3, 'Bài 2: Quản lý định tuyến với React Router v6', 'quan-ly-dinh-tuyen-react-router-v6',
 'article', NULL, NULL,
 '<p>Hướng dẫn sử dụng <code>BrowserRouter</code>, <code>Routes</code>, <code>Route</code> và <code>ProtectedRoute</code>.</p>',
 840, 0, 1),

-- Bài học Khóa 4 (Python & ML)
(9, 8, 4, 'Bài 1: Phân tích và làm sạch bảng dữ liệu với Pandas DataFrame', 'phan-tich-va-lam-sach-du-lieu-pandas',
 'video', 'https://www.youtube.com/embed/7eh4d6sabA0', NULL,
 '<p>Đọc file CSV, xử lý giá trị khuyết thiếu (NaN) và thống kê mô tả với Pandas.</p>',
 1600, 1, 1),
(10, 9, 4, 'Bài 2: Huấn luyện mô hình Linear Regression với Scikit-Learn', 'huan-luyen-mo-hinh-linear-regression',
 'video', 'https://www.youtube.com/embed/7eh4d6sabA0', NULL,
 '<p>Chia tập Train/Test và đánh giá sai số RMSE, R2 Score.</p>',
 1800, 0, 1),

-- Bài học Khóa 5 (Flutter Mobile)
(11, 10, 5, 'Bài 1: Làm chủ Row, Column, Stack và Auto-Responsive trong Flutter', 'lam-chu-row-column-stack-flutter',
 'video', 'https://www.youtube.com/embed/VPvVD8t02U8', NULL,
 '<p>Xây dựng giao diện di động thích ứng trên nhiều kích thước màn hình.</p>',
 1350, 1, 1),
(12, 11, 5, 'Bài 2: Kết nối REST API và hiển thị danh sách với FutureBuilder', 'ket-noi-rest-api-futurebuilder-flutter',
 'video', 'https://www.youtube.com/embed/VPvVD8t02U8', NULL,
 '<p>Parse dữ liệu JSON sang Dart Model và xử lý trạng thái Loading/Error.</p>',
 1500, 0, 1),

-- Bài học Khóa 6 (Figma UI/UX)
(13, 12, 6, 'Bài 1: Thiết lập hệ thống lưới 12 cột và Auto Layout chuẩn', 'thiet-lap-he-thong-luoi-va-auto-layout-figma',
 'video', 'https://www.youtube.com/embed/FTFaQWZBqQ8', NULL,
 '<p>Tự động co giãn khoảng cách và căn chỉnh phần tử linh hoạt trong Figma.</p>',
 1100, 1, 1),
(14, 13, 6, 'Bài 2: Xây dựng Variants Component và Interactive Prototype', 'xay-dung-variants-component-prototype',
 'video', 'https://www.youtube.com/embed/FTFaQWZBqQ8', NULL,
 '<p>Tạo nút bấm đa trạng thái (Default, Hover, Disabled) và liên kết luồng màn hình.</p>',
 1250, 0, 1),

-- Bài học Khóa 7 (Docker & DevOps)
(15, 14, 7, 'Bài 1: Cấu hình Nginx Virtual Host và PHP-FPM trên Ubuntu Server', 'cau-hinh-nginx-virtual-host-php-fpm',
 'video', 'https://www.youtube.com/embed/3c-iBn73dDE', NULL,
 '<p>Tối ưu Nginx phục vụ ứng dụng PHP MVC an toàn, tốc độ cao.</p>',
 1400, 1, 1),
(16, 15, 7, 'Bài 2: Viết docker-compose.yml cho ngăn xếp Nginx + PHP 8 + MySQL 8', 'viet-docker-compose-nginx-php-mysql',
 'document', NULL, '/storage/uploads/docker-compose-cheatsheet.pdf',
 '<p>Mẫu cấu hình Docker Compose hoàn chỉnh kèm Volume lưu trữ bền vững cho MySQL.</p>',
 1600, 0, 1);

-- ----------------------------------------------------------------------------
-- 6. SEED QUIZZES & QUIZ_QUESTIONS (1 bộ Quiz gồm 5 câu hỏi cho Khóa 1 - Bài 4)
-- ----------------------------------------------------------------------------
INSERT INTO `quizzes` (`id`, `course_id`, `lesson_id`, `title`, `description`, `time_limit_minutes`, `pass_percentage`, `max_attempts`) VALUES
(1, 1, 4, 'Kiểm tra tổng kết: Kiến trúc PHP MVC, PDO & Bảo mật Web',
 'Bài kiểm tra đánh giá kiến thức về định tuyến MVC, kết nối MySQL bằng PDO, chống SQL Injection, XSS và CSRF.',
 15, 70.00, 3);

INSERT INTO `quiz_questions` (
    `id`, `quiz_id`, `question_text`, `question_type`,
    `options_json`, `correct_answer`, `explanation`, `points`, `sort_order`
) VALUES
(1, 1, 'Trong kiến trúc MVC của dự án, thành phần nào chịu trách nhiệm tiếp nhận HTTP Request từ Router, điều phối xử lý nghiệp vụ và gọi View?',
 'single_choice',
 '{"A": "Model", "B": "View", "C": "Controller", "D": "Migration"}',
 'C', 'Controller đóng vai trò trung gian điều phối giữa Model (dữ liệu) và View (giao diện).', 2.00, 1),

(2, 1, 'Cơ chế nào của PDO giúp ngăn chặn hiệu quả tấn công SQL Injection khi truy vấn cơ sở dữ liệu?',
 'single_choice',
 '{"A": "Nối chuỗi trực tiếp biến $_POST vào câu lệnh SQL", "B": "Sử dụng Prepared Statements với tham số bind (prepare & execute)", "C": "Đổi tên bảng trong cơ sở dữ liệu", "D": "Tắt chế độ báo lỗi của MySQL"}',
 'B', 'Prepared Statements tách biệt hoàn toàn cấu trúc câu lệnh SQL và dữ liệu đầu vào của người dùng.', 2.00, 2),

(3, 1, 'Để bảo vệ biểu mẫu (Form) khỏi tấn công CSRF (Cross-Site Request Forgery), ứng dụng cần thực hiện biện pháp nào?',
 'single_choice',
 '{"A": "Sinh một CSRF Token ngẫu nhiên lưu trong Session, đính kèm vào Form và kiểm tra khớp khi xử lý POST request", "B": "Chỉ kiểm tra dữ liệu bằng JavaScript ở phía trình duyệt", "C": "Sử dụng phương thức GET cho mọi thao tác xóa dữ liệu", "D": "Mã hóa tên file CSS và JS"}',
 'A', 'CSRF Token bí mật gắn với phiên làm việc giúp Server xác minh yêu cầu xuất phát từ chính biểu mẫu hợp lệ của hệ thống.', 2.00, 3),

(4, 1, 'Hàm PHP chuẩn nào được khuyến nghị để băm (hash) mật khẩu người dùng một cách an toàn trước khi lưu vào bảng users?',
 'single_choice',
 '{"A": "md5()", "B": "sha1()", "C": "base64_encode()", "D": "password_hash()"}',
 'D', 'Hàm password_hash() sử dụng thuật toán bcrypt/Argon2 kèm salt tự động, an toàn hơn rất nhiều so với md5 hay sha1.', 2.00, 4),

(5, 1, 'Trong cấu hình triển khai thực tế, việc đặt Document Root trỏ vào thư mục public/ giúp ngăn người dùng truy cập trực tiếp qua trình duyệt vào thư mục app/, config/ và file .env.',
 'true_false',
 '{"A": "Đúng", "B": "Sai"}',
 'A', 'Đặt Document Root tại public/ đảm bảo mọi mã nguồn lõi và file .env nằm ngoài phạm vi truy cập HTTP trực tiếp.', 2.00, 5);

-- ----------------------------------------------------------------------------
-- 7. SEED COUPONS (2 mã giảm giá để test thanh toán)
-- ----------------------------------------------------------------------------
INSERT INTO `coupons` (
    `id`, `code`, `description`, `discount_type`, `discount_value`,
    `min_order_amount`, `max_discount_amount`, `usage_limit`, `used_count`,
    `starts_at`, `expires_at`, `is_active`
) VALUES
(1, 'WELCOME20', 'Giảm 20% (tối đa 150.000đ) cho đơn hàng từ 200.000đ trở lên',
 'percent', 20.00, 200000.00, 150000.00, 100, 1,
 '2026-01-01 00:00:00', '2027-12-31 23:59:59', 1),

(2, 'PTIT50K', 'Giảm trực tiếp 50.000đ cho đơn hàng từ 300.000đ trở lên',
 'fixed', 50000.00, 300000.00, NULL, 50, 0,
 '2026-01-01 00:00:00', '2027-12-31 23:59:59', 1);

-- ----------------------------------------------------------------------------
-- 8. DỮ LIỆU MẪU BỔ TRỢ: ORDERS, ENROLLMENTS, PROGRESS, QUIZ_ATTEMPTS, REVIEWS, COMMENTS
-- Giúp test ngay trang Học viên, Đơn hàng, Tiến độ học và Bình luận
-- ----------------------------------------------------------------------------

-- Đơn hàng mẫu: Học viên (user_id = 3) mua Khóa 1 và Khóa 2, áp mã WELCOME20
INSERT INTO `orders` (
    `id`, `order_code`, `user_id`, `coupon_id`,
    `total_amount`, `discount_amount`, `final_amount`,
    `payment_method`, `payment_status`, `transaction_ref`, `paid_at`
) VALUES
(1, 'ORD-20261127-0001', 3, 1, 698000.00, 139600.00, 558400.00, 'vnpay', 'paid', 'VNP14253698', NOW());

INSERT INTO `order_items` (`id`, `order_id`, `course_id`, `price_at_purchase`) VALUES
(1, 1, 1, 399000.00),
(2, 1, 2, 299000.00);

-- Ghi danh học viên (user_id = 3) vào Khóa 1 (đã hoàn thành 100%) và Khóa 2 (đang học 50%)
INSERT INTO `enrollments` (`id`, `user_id`, `course_id`, `progress_percent`, `status`, `enrolled_at`, `completed_at`) VALUES
(1, 3, 1, 100.00, 'completed', DATE_SUB(NOW(), INTERVAL 7 DAY), NOW()),
(2, 3, 2, 50.00, 'active', DATE_SUB(NOW(), INTERVAL 3 DAY), NULL);

-- Tiến độ học tập chi tiết của học viên (user_id = 3)
INSERT INTO `lesson_progress` (`id`, `user_id`, `course_id`, `lesson_id`, `is_completed`, `watched_seconds`, `completed_at`) VALUES
(1, 3, 1, 1, 1, 900, DATE_SUB(NOW(), INTERVAL 6 DAY)),
(2, 3, 1, 2, 1, 600, DATE_SUB(NOW(), INTERVAL 5 DAY)),
(3, 3, 1, 3, 1, 1500, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(4, 3, 1, 4, 1, 480, NOW()),
(5, 3, 2, 5, 1, 1080, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(6, 3, 2, 6, 0, 450, NULL);

-- Lịch sử làm bài Quiz của học viên (user_id = 3) đạt 10/10 điểm (100%)
INSERT INTO `quiz_attempts` (
    `id`, `quiz_id`, `user_id`, `score`, `total_points`, `percentage`,
    `is_passed`, `answers_json`, `started_at`, `submitted_at`
) VALUES
(1, 1, 3, 10.00, 10.00, 100.00, 1,
 '{"1": "C", "2": "B", "3": "A", "4": "D", "5": "A"}',
 DATE_SUB(NOW(), INTERVAL 10 MINUTE), NOW());

-- Chứng chỉ hoàn thành Khóa 1 cho học viên (user_id = 3)
INSERT INTO `certificates` (`id`, `user_id`, `course_id`, `certificate_code`, `pdf_path`, `issued_at`) VALUES
(1, 3, 1, 'CERT-LMS-2026-0001', '/storage/uploads/cert-lms-2026-0001.pdf', NOW());

-- Đánh giá khóa học của học viên
INSERT INTO `reviews` (`id`, `course_id`, `user_id`, `rating`, `comment`, `status`) VALUES
(1, 1, 3, 5, 'Khóa học giải thích mô hình MVC và cách dùng PDO rất dễ hiểu, áp dụng làm đồ án lập trình Web cực kỳ sát thực tế!', 'approved');

-- Bình luận hỏi đáp dưới bài học (gồm câu hỏi của học viên và câu trả lời của giảng viên)
INSERT INTO `lesson_comments` (`id`, `lesson_id`, `user_id`, `parent_id`, `content`) VALUES
(1, 3, 3, NULL, 'Thầy ơi, mình nên khởi tạo kết nối PDO theo mẫu Singleton hay tạo mới mỗi khi gọi Model ạ?'),
(2, 3, 2, 1, 'Chào em, em nên dùng mẫu Singleton trong lớp Database::getInstance() để tái sử dụng một kết nối PDO duy nhất trong suốt vòng đời của một HTTP Request nhé!');

SET FOREIGN_KEY_CHECKS = 1;

