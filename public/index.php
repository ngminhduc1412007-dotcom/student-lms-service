<?php

/**
 * Front Controller & Router (public/index.php)
 */

require_once dirname(__DIR__) . '/config/env.php';

$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$urlParam   = trim((string) ($_GET['url'] ?? ''), '/');

// Nếu request gọi vào /api/v1/* (ví dụ khi chạy qua PHP built-in server hoặc DocumentRoot = public/),
// chuyển tiếp sang bộ định tuyến API tại api/index.php
if (preg_match('#^api/v1(?:/(.*))?$#i', $urlParam, $matches)) {
    $_GET['url'] = $matches[1] ?? '';
    require dirname(__DIR__) . '/api/index.php';
    exit;
}

if (preg_match('#/api/v1(?:/(.*))?$#i', $requestUri, $matches)) {
    $_GET['url'] = $matches[1] ?? '';
    require dirname(__DIR__) . '/api/index.php';
    exit;
}

// Khởi tạo Session và CSRF cho giao diện Web
require_once dirname(__DIR__) . '/app/Core/Auth.php';
require_once dirname(__DIR__) . '/app/Core/Csrf.php';

Auth::initSession();
Csrf::getToken();

// Phục vụ giao diện Frontend SPA (public/index.html)
$indexHtml = __DIR__ . '/index.html';
if (is_file($indexHtml)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($indexHtml);
    exit;
}

// Render giao diện LearnSpace sau khi khởi tạo PHP Session và CSRF.
// API requests đã được xử lý và exit ở phía trên.
$frontendFile = __DIR__ . '/index.html';
if (is_file($frontendFile)) {
    readfile($frontendFile);
    exit;
}

http_response_code(404);
echo 'Frontend chưa được cài đặt.';
