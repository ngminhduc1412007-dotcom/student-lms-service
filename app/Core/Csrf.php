<?php

require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Response.php';

/**
 * Class Csrf
 * Sinh và kiểm tra header X-CSRF-Token cho mọi request POST, PUT, PATCH, DELETE.
 */
class Csrf
{
    public const SESSION_KEY = 'csrf_token';
    public const HEADER_NAME = 'X-CSRF-Token';

    private const PROTECTED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Lấy CSRF Token hiện tại trong Session (hoặc sinh mới nếu chưa có)
     */
    public static function getToken(): string
    {
        Auth::initSession();

        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    /**
     * Bí danh (alias) của getToken()
     */
    public static function generate(): string
    {
        return self::getToken();
    }

    /**
     * Làm mới (regenerate) CSRF Token trong Session
     */
    public static function regenerate(): string
    {
        Auth::initSession();
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));

        return $_SESSION[self::SESSION_KEY];
    }

    /**
     * Lấy CSRF Token gửi lên từ Header X-CSRF-Token (hoặc trường ẩn của Form)
     */
    public static function getRequestToken(): ?string
    {
        // 1. Ưu tiên đọc từ biến môi trường Server HTTP_X_CSRF_TOKEN
        if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            return trim((string) $_SERVER['HTTP_X_CSRF_TOKEN']);
        }

        // 2. Đọc từ danh sách HTTP Headers của Apache / FastCGI
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strcasecmp((string) $name, self::HEADER_NAME) === 0 && $value !== '') {
                        return trim((string) $value);
                    }
                }
            }
        }

        // 3. Hỗ trợ dự phòng từ Form POST (_csrf_token hoặc csrf_token)
        $formToken = $_POST['_csrf_token'] ?? $_POST['csrf_token'] ?? null;
        if (is_string($formToken) && $formToken !== '') {
            return trim($formToken);
        }

        return null;
    }

    /**
     * Kiểm tra tính hợp lệ của CSRF Token bằng hash_equals (chống Timing Attack)
     */
    public static function validate(?string $token = null): bool
    {
        Auth::initSession();

        $sessionToken = $_SESSION[self::SESSION_KEY] ?? '';
        $requestToken = $token ?? self::getRequestToken() ?? '';

        if (!is_string($sessionToken) || $sessionToken === '' || $requestToken === '') {
            return false;
        }

        return hash_equals($sessionToken, $requestToken);
    }

    /**
     * Middleware tự động kiểm tra X-CSRF-Token cho mọi request POST, PUT, PATCH, DELETE.
     * Trả về lỗi 403 Forbidden nếu token thiếu hoặc không khớp.
     */
    public static function verify(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if (!in_array($method, self::PROTECTED_METHODS, true)) {
            return;
        }

        if (!self::validate()) {
            Response::forbidden('CSRF token không hợp lệ hoặc đã hết hạn.');
        }
    }

    /**
     * Bí danh (alias) của verify()
     */
    public static function requireValidToken(): void
    {
        self::verify();
    }

    /**
     * Sinh thẻ <meta name="csrf-token"> để JavaScript (fetch/axios) đọc và gắn vào header X-CSRF-Token
     */
    public static function metaTag(): string
    {
        $token = htmlspecialchars(self::getToken(), ENT_QUOTES, 'UTF-8');
        return '<meta name="csrf-token" content="' . $token . '">';
    }

    /**
     * Sinh thẻ <input type="hidden"> cho các biểu mẫu HTML truyền thống
     */
    public static function inputField(): string
    {
        $token = htmlspecialchars(self::getToken(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="_csrf_token" value="' . $token . '">';
    }
}

if (!class_exists('App\Core\Csrf', false)) {
    class_alias(Csrf::class, 'App\Core\Csrf');
}
if (!class_exists('Api\Core\Csrf', false)) {
    class_alias(Csrf::class, 'Api\Core\Csrf');
}
