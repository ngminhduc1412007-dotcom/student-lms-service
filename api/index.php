<?php

/**
 * API Entry Point (api/index.php)
 * Xử lý mọi request gửi tới /api/v1/*
 */

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/app/Core/Response.php';
require_once dirname(__DIR__) . '/app/Core/Auth.php';
require_once dirname(__DIR__) . '/app/Core/Csrf.php';
require_once dirname(__DIR__) . '/app/Controllers/AuthController.php';
require_once dirname(__DIR__) . '/app/Controllers/ProfileController.php';
require_once dirname(__DIR__) . '/app/Controllers/CourseCatalogController.php';
require_once dirname(__DIR__) . '/app/Controllers/CouponController.php';
require_once dirname(__DIR__) . '/app/Controllers/OrderController.php';
require_once dirname(__DIR__) . '/app/Controllers/LearningController.php';
require_once dirname(__DIR__) . '/app/Controllers/QuizController.php';
require_once dirname(__DIR__) . '/app/Controllers/CertificateController.php';
require_once dirname(__DIR__) . '/app/Controllers/CommentController.php';
require_once dirname(__DIR__) . '/app/Controllers/ReviewController.php';
require_once dirname(__DIR__) . '/app/Controllers/InstructorController.php';
require_once dirname(__DIR__) . '/app/Controllers/AdminController.php';

// Thiết lập múi giờ từ .env
date_default_timezone_set((string) env('APP_TIMEZONE', 'Asia/Ho_Chi_Minh'));

// ============================================================================
// CẤU HÌNH BẢO MẬT LỖI: Tắt display_errors, không bao giờ lộ stack trace ra JSON
// Mọi lỗi PHP/Exception đều được ghi vào file log riêng: storage/logs/php_errors.log
// ============================================================================
$logDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
$errorLogFile = $logDir . '/php_errors.log';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $errorLogFile);

set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($errorLogFile): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    $entry = sprintf("[%s] PHP Error (%d): %s in %s:%d\n", date('Y-m-d H:i:s'), $severity, $message, $file, $line);
    @file_put_contents($errorLogFile, $entry, FILE_APPEND);
    return true;
});

register_shutdown_function(static function () use ($errorLogFile): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $entry = sprintf(
            "[%s] PHP Fatal (%d): %s in %s:%d\n",
            date('Y-m-d H:i:s'),
            $error['type'],
            $error['message'],
            $error['file'],
            $error['line']
        );
        @file_put_contents($errorLogFile, $entry, FILE_APPEND);

        if (!headers_sent()) {
            http_response_code(Response::HTTP_INTERNAL_SERVER_ERROR);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success' => false,
            'data'    => null,
            'message' => 'Lỗi hệ thống máy chủ. Vui lòng thử lại sau.',
            'errors'  => null,
        ], JSON_UNESCAPED_UNICODE);
    }
});

// Khởi tạo Session an toàn
Auth::initSession();

// Xử lý Preflight CORS (OPTIONS) nếu có
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(Response::HTTP_OK);
    exit;
}

// Bắt buộc kiểm tra X-CSRF-Token cho mọi request POST, PUT, PATCH, DELETE
Csrf::verify();

// Trích xuất đường dẫn endpoint sau /api/v1/
$endpoint = '';
if (!empty($_GET['url'])) {
    $endpoint = trim((string) $_GET['url'], '/');
} else {
    $requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (preg_match('#/api/v1/?(.*)$#i', $requestUri, $matches)) {
        $endpoint = trim($matches[1], '/');
    }
}

try {
    // Định tuyến các endpoint /api/v1/*
    switch (true) {
        // GET /api/v1/auth/me
        case $method === 'GET' && $endpoint === 'auth/me':
            (new AuthController())->me();
            break;

        // POST /api/v1/auth/register
        case $method === 'POST' && $endpoint === 'auth/register':
            (new AuthController())->register();
            break;

        // GET /api/v1/auth/verify-email?token=...
        case $method === 'GET' && in_array($endpoint, ['auth/verify-email', 'auth/verify'], true):
            (new AuthController())->verifyEmail();
            break;

        // POST /api/v1/auth/login
        case $method === 'POST' && $endpoint === 'auth/login':
            (new AuthController())->login();
            break;

        // POST /api/v1/auth/logout
        case $method === 'POST' && $endpoint === 'auth/logout':
            (new AuthController())->logout();
            break;

        // POST /api/v1/auth/forgot-password
        case $method === 'POST' && $endpoint === 'auth/forgot-password':
            (new AuthController())->forgotPassword();
            break;

        // POST /api/v1/auth/reset-password
        case $method === 'POST' && $endpoint === 'auth/reset-password':
            (new AuthController())->resetPassword();
            break;

        // PUT /api/v1/profile
        case $method === 'PUT' && $endpoint === 'profile':
            (new ProfileController())->updateProfile();
            break;

        // PUT /api/v1/profile/password
        case $method === 'PUT' && $endpoint === 'profile/password':
            (new ProfileController())->updatePassword();
            break;

        // POST /api/v1/profile/avatar
        case $method === 'POST' && $endpoint === 'profile/avatar':
            (new ProfileController())->uploadAvatar();
            break;

        // GET /api/v1/categories
        case $method === 'GET' && $endpoint === 'categories':
            (new CourseCatalogController())->categories();
            break;

        // GET /api/v1/courses
        case $method === 'GET' && $endpoint === 'courses':
            (new CourseCatalogController())->index();
            break;

        // GET /api/v1/courses/{slug}
        case $method === 'GET' && preg_match('#^courses/([a-zA-Z0-9\-_]+)$#', $endpoint, $matches) === 1:
            (new CourseCatalogController())->show($matches[1]);
            break;

        // POST /api/v1/coupons/validate
        case $method === 'POST' && $endpoint === 'coupons/validate':
            (new CouponController())->validate();
            break;

        // POST /api/v1/orders
        case $method === 'POST' && $endpoint === 'orders':
            (new OrderController())->create();
            break;

        // GET /api/v1/orders/my
        case $method === 'GET' && $endpoint === 'orders/my':
            (new OrderController())->myOrders();
            break;

        // POST /api/v1/payments/vnpay/create
        case $method === 'POST' && $endpoint === 'payments/vnpay/create':
            (new OrderController())->createVnpayPayment();
            break;

        // GET /api/v1/payments/vnpay/return
        case $method === 'GET' && $endpoint === 'payments/vnpay/return':
            (new OrderController())->vnpayReturn();
            break;

        // POST /api/v1/payments/vietqr/create
        case $method === 'POST' && $endpoint === 'payments/vietqr/create':
            (new OrderController())->createVietqrPayment();
            break;

        // GET /api/v1/my-courses
        case $method === 'GET' && $endpoint === 'my-courses':
            (new LearningController())->myCourses();
            break;

        // GET /api/v1/learn/{course_id}
        case $method === 'GET' && preg_match('#^learn/(\d+)$#', $endpoint, $matches) === 1:
            (new LearningController())->learn((int) $matches[1]);
            break;

        // POST /api/v1/learn/progress
        case $method === 'POST' && $endpoint === 'learn/progress':
            (new LearningController())->updateProgress();
            break;

        // GET /api/v1/quizzes/{lesson_id}
        case $method === 'GET' && preg_match('#^quizzes/(\d+)$#', $endpoint, $matches) === 1:
            (new QuizController())->showByLesson((int) $matches[1]);
            break;

        // POST /api/v1/quizzes/{quiz_id}/submit
        case $method === 'POST' && preg_match('#^quizzes/(\d+)/submit$#', $endpoint, $matches) === 1:
            (new QuizController())->submit((int) $matches[1]);
            break;

        // POST /api/v1/certificates/issue/{course_id}
        case $method === 'POST' && preg_match('#^certificates/issue/(\d+)$#', $endpoint, $matches) === 1:
            (new CertificateController())->issue((int) $matches[1]);
            break;

        // GET /api/v1/certificates/{code} (tra cứu công khai theo mã chứng chỉ)
        case $method === 'GET' && preg_match('#^certificates/([a-zA-Z0-9\-_]+)$#', $endpoint, $matches) === 1:
            (new CertificateController())->verify($matches[1]);
            break;

        // GET /api/v1/lessons/{lesson_id}/comments
        case $method === 'GET' && preg_match('#^lessons/(\d+)/comments$#', $endpoint, $matches) === 1:
            (new CommentController())->index((int) $matches[1]);
            break;

        // POST /api/v1/lessons/{lesson_id}/comments
        case $method === 'POST' && preg_match('#^lessons/(\d+)/comments$#', $endpoint, $matches) === 1:
            (new CommentController())->store((int) $matches[1]);
            break;

        // POST /api/v1/courses/{course_id}/reviews
        case $method === 'POST' && preg_match('#^courses/(\d+)/reviews$#', $endpoint, $matches) === 1:
            (new ReviewController())->upsert((int) $matches[1]);
            break;

        // ====================================================================
        // INSTRUCTOR STUDIO (/api/v1/instructor/*)
        // ====================================================================

        // GET /api/v1/instructor/courses
        case $method === 'GET' && $endpoint === 'instructor/courses':
            (new InstructorController())->listCourses();
            break;

        // POST /api/v1/instructor/courses
        case $method === 'POST' && $endpoint === 'instructor/courses':
            (new InstructorController())->createCourse();
            break;

        // PUT (hoặc POST multipart) /api/v1/instructor/courses/{id}
        case in_array($method, ['PUT', 'POST'], true) && preg_match('#^instructor/courses/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->updateCourse((int) $matches[1]);
            break;

        // DELETE /api/v1/instructor/courses/{id}
        case $method === 'DELETE' && preg_match('#^instructor/courses/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->deleteCourse((int) $matches[1]);
            break;

        // PATCH /api/v1/instructor/courses/{id}/submit
        case $method === 'PATCH' && preg_match('#^instructor/courses/(\d+)/submit$#', $endpoint, $matches) === 1:
            (new InstructorController())->submitCourse((int) $matches[1]);
            break;

        // GET /api/v1/instructor/courses/{id}/students
        case $method === 'GET' && preg_match('#^instructor/courses/(\d+)/students$#', $endpoint, $matches) === 1:
            (new InstructorController())->courseStudents((int) $matches[1]);
            break;

        // GET /api/v1/instructor/revenue
        case $method === 'GET' && $endpoint === 'instructor/revenue':
            (new InstructorController())->revenue();
            break;

        // POST /api/v1/instructor/courses/{course_id}/sections hoặc POST /api/v1/instructor/sections
        case $method === 'POST' && preg_match('#^instructor/courses/(\d+)/sections$#', $endpoint, $matches) === 1:
            (new InstructorController())->createSection((int) $matches[1]);
            break;

        case $method === 'POST' && $endpoint === 'instructor/sections':
            (new InstructorController())->createSection(null);
            break;

        // PUT /api/v1/instructor/sections/{id}
        case $method === 'PUT' && preg_match('#^instructor/sections/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->updateSection((int) $matches[1]);
            break;

        // DELETE /api/v1/instructor/sections/{id}
        case $method === 'DELETE' && preg_match('#^instructor/sections/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->deleteSection((int) $matches[1]);
            break;

        // PATCH /api/v1/instructor/lessons/reorder
        case $method === 'PATCH' && $endpoint === 'instructor/lessons/reorder':
            (new InstructorController())->reorderLessons();
            break;

        // POST /api/v1/instructor/sections/{section_id}/lessons hoặc POST /api/v1/instructor/lessons
        case $method === 'POST' && preg_match('#^instructor/sections/(\d+)/lessons$#', $endpoint, $matches) === 1:
            (new InstructorController())->createLesson((int) $matches[1]);
            break;

        case $method === 'POST' && $endpoint === 'instructor/lessons':
            (new InstructorController())->createLesson(null);
            break;

        // PUT (hoặc POST multipart) /api/v1/instructor/lessons/{id}
        case in_array($method, ['PUT', 'POST'], true) && preg_match('#^instructor/lessons/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->updateLesson((int) $matches[1]);
            break;

        // DELETE /api/v1/instructor/lessons/{id}
        case $method === 'DELETE' && preg_match('#^instructor/lessons/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->deleteLesson((int) $matches[1]);
            break;

        // POST /api/v1/instructor/quizzes
        case $method === 'POST' && $endpoint === 'instructor/quizzes':
            (new InstructorController())->createQuiz();
            break;

        // PUT /api/v1/instructor/quizzes/{id}
        case $method === 'PUT' && preg_match('#^instructor/quizzes/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->updateQuiz((int) $matches[1]);
            break;

        // DELETE /api/v1/instructor/quizzes/{id}
        case $method === 'DELETE' && preg_match('#^instructor/quizzes/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->deleteQuiz((int) $matches[1]);
            break;

        // POST /api/v1/instructor/quizzes/{quiz_id}/questions hoặc POST /api/v1/instructor/quiz-questions
        case $method === 'POST' && preg_match('#^instructor/quizzes/(\d+)/questions$#', $endpoint, $matches) === 1:
            (new InstructorController())->createQuizQuestion((int) $matches[1]);
            break;

        case $method === 'POST' && $endpoint === 'instructor/quiz-questions':
            (new InstructorController())->createQuizQuestion(null);
            break;

        // PUT /api/v1/instructor/quiz-questions/{id}
        case $method === 'PUT' && preg_match('#^instructor/quiz-questions/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->updateQuizQuestion((int) $matches[1]);
            break;

        // DELETE /api/v1/instructor/quiz-questions/{id}
        case $method === 'DELETE' && preg_match('#^instructor/quiz-questions/(\d+)$#', $endpoint, $matches) === 1:
            (new InstructorController())->deleteQuizQuestion((int) $matches[1]);
            break;

        // ====================================================================
        // ADMIN DASHBOARD (/api/v1/admin/*) - Bắt buộc requireRole(['admin'])
        // ====================================================================

        // GET /api/v1/admin/stats
        case $method === 'GET' && $endpoint === 'admin/stats':
            (new AdminController())->stats();
            break;

        // GET /api/v1/admin/courses
        case $method === 'GET' && $endpoint === 'admin/courses':
            (new AdminController())->listCourses();
            break;

        // PATCH /api/v1/admin/courses/{id}/status
        case $method === 'PATCH' && preg_match('#^admin/courses/(\d+)/status$#', $endpoint, $matches) === 1:
            (new AdminController())->updateCourseStatus((int) $matches[1]);
            break;

        // GET /api/v1/admin/users
        case $method === 'GET' && $endpoint === 'admin/users':
            (new AdminController())->listUsers();
            break;

        // PATCH /api/v1/admin/users/{id}
        case $method === 'PATCH' && preg_match('#^admin/users/(\d+)$#', $endpoint, $matches) === 1:
            (new AdminController())->updateUser((int) $matches[1]);
            break;

        // CRUD /api/v1/admin/categories
        case $method === 'GET' && $endpoint === 'admin/categories':
            (new AdminController())->listCategories();
            break;

        case $method === 'POST' && $endpoint === 'admin/categories':
            (new AdminController())->createCategory();
            break;

        case $method === 'PUT' && preg_match('#^admin/categories/(\d+)$#', $endpoint, $matches) === 1:
            (new AdminController())->updateCategory((int) $matches[1]);
            break;

        case $method === 'DELETE' && preg_match('#^admin/categories/(\d+)$#', $endpoint, $matches) === 1:
            (new AdminController())->deleteCategory((int) $matches[1]);
            break;

        // CRUD /api/v1/admin/coupons
        case $method === 'GET' && $endpoint === 'admin/coupons':
            (new AdminController())->listCoupons();
            break;

        case $method === 'POST' && $endpoint === 'admin/coupons':
            (new AdminController())->createCoupon();
            break;

        case $method === 'PUT' && preg_match('#^admin/coupons/(\d+)$#', $endpoint, $matches) === 1:
            (new AdminController())->updateCoupon((int) $matches[1]);
            break;

        case $method === 'DELETE' && preg_match('#^admin/coupons/(\d+)$#', $endpoint, $matches) === 1:
            (new AdminController())->deleteCoupon((int) $matches[1]);
            break;

        // GET /api/v1/admin/orders & PATCH /api/v1/admin/orders/{id}/approve
        case $method === 'GET' && $endpoint === 'admin/orders':
            (new AdminController())->listOrders();
            break;

        case $method === 'PATCH' && preg_match('#^admin/orders/(\d+)/approve$#', $endpoint, $matches) === 1:
            (new AdminController())->approveOrder((int) $matches[1]);
            break;

        default:
            Response::notFound("Không tìm thấy API endpoint: [{$method}] /api/v1/{$endpoint}");
    }
} catch (InvalidArgumentException $e) {
    Response::badRequest($e->getMessage());
} catch (Throwable $e) {
    // Ghi đầy đủ chi tiết lỗi & stack trace vào storage/logs/php_errors.log, tuyệt đối không trả stack trace ra JSON
    $entry = sprintf(
        "[%s] Uncaught %s: %s in %s:%d\nStack trace:\n%s\n%s\n",
        date('Y-m-d H:i:s'),
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString(),
        str_repeat('-', 80)
    );
    @file_put_contents($errorLogFile, $entry, FILE_APPEND);

    Response::serverError('Lỗi hệ thống máy chủ. Vui lòng thử lại sau.');
}
