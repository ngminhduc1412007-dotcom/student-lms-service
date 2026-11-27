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

// Thiết lập múi giờ từ .env
date_default_timezone_set((string) env('APP_TIMEZONE', 'Asia/Ho_Chi_Minh'));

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

        default:
            Response::notFound("Không tìm thấy API endpoint: [{$method}] /api/v1/{$endpoint}");
    }
} catch (InvalidArgumentException $e) {
    Response::badRequest($e->getMessage());
} catch (Throwable $e) {
    $errors = env('APP_DEBUG', false) ? ['exception' => $e->getMessage()] : null;
    Response::serverError('Lỗi hệ thống máy chủ.', $errors);
}
