<?php

require_once dirname(__DIR__, 2) . '/config/env.php';
require_once __DIR__ . '/Response.php';

/**
 * Class Auth
 * Quản lý PHP Session an toàn (HttpOnly, SameSite=Lax, Secure),
 * xác thực người dùng và cung cấp middleware requireLogin(), requireRole().
 */
class Auth
{
    /**
     * Khởi tạo PHP Session với các cờ bảo mật Cookie: HttpOnly, SameSite=Lax, Secure
     */
    public static function initSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $lifetimeMinutes = (int) env('SESSION_LIFETIME', 120);
        $lifetimeSeconds = max(0, $lifetimeMinutes * 60);

        // Bật cờ Secure khi chạy trên HTTPS hoặc khi cấu hình ép buộc trong .env
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443)
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || (bool) env('SESSION_SECURE', false);

        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.cookie_secure', $isHttps ? '1' : '0');

        session_set_cookie_params([
            'lifetime' => $lifetimeSeconds,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    /**
     * Lưu thông tin người dùng vào Session sau khi đăng nhập thành công
     */
    public static function login(array $user): void
    {
        self::initSession();

        // Tái tạo Session ID để chống tấn công Session Fixation
        session_regenerate_id(true);

        // Loại bỏ các trường nhạy cảm trước khi lưu vào Session
        unset($user['password_hash'], $user['reset_token'], $user['reset_token_expires_at']);

        $isActive = isset($user['is_active'])
            ? (int) $user['is_active']
            : ((($user['status'] ?? 'active') === 'active') ? 1 : 0);

        $_SESSION['user'] = [
            'id'        => (int) ($user['id'] ?? 0),
            'full_name' => (string) ($user['full_name'] ?? ''),
            'email'     => (string) ($user['email'] ?? ''),
            'phone'     => $user['phone'] ?? null,
            'avatar'    => $user['avatar'] ?? null,
            'role'      => (string) ($user['role'] ?? 'student'),
            'status'    => (string) ($user['status'] ?? 'active'),
            'is_active' => $isActive,
        ];
    }

    /**
     * Cập nhật lại thông tin user đang đăng nhập trong Session
     */
    public static function updateSessionUser(array $data): void
    {
        self::initSession();
        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            unset($data['password_hash'], $data['reset_token'], $data['reset_token_expires_at']);
            $_SESSION['user'] = array_merge($_SESSION['user'], $data);
        }
    }

    /**
     * Đăng xuất và hủy hoàn toàn Session + Cookie
     */
    public static function logout(): void
    {
        self::initSession();

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'] ?? '/',
                    'domain'   => $params['domain'] ?? '',
                    'secure'   => (bool) ($params['secure'] ?? false),
                    'httponly' => (bool) ($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?? 'Lax',
                ]
            );
        }

        session_destroy();
    }

    /**
     * Kiểm tra người dùng đã đăng nhập hay chưa
     */
    public static function check(): bool
    {
        self::initSession();
        return !empty($_SESSION['user']['id']);
    }

    /**
     * Lấy thông tin người dùng hiện tại
     */
    public static function user(): ?array
    {
        self::initSession();
        return self::check() ? $_SESSION['user'] : null;
    }

    /**
     * Lấy ID của người dùng đang đăng nhập
     */
    public static function id(): ?int
    {
        $user = self::user();
        return $user ? (int) $user['id'] : null;
    }

    /**
     * Lấy vai trò (role) của người dùng đang đăng nhập
     */
    public static function role(): ?string
    {
        $user = self::user();
        return $user['role'] ?? null;
    }

    /**
     * Kiểm tra người dùng hiện tại có thuộc một trong các vai trò cho phép không
     */
    public static function hasRole(array|string $roles): bool
    {
        $currentRole = self::role();
        if ($currentRole === null) {
            return false;
        }

        return in_array($currentRole, (array) $roles, true);
    }

    /**
     * Middleware: Yêu cầu người dùng phải đăng nhập
     * Trả về thông tin user nếu hợp lệ, ngược lại trả lỗi 401 JSON (hoặc redirect nếu chỉ định).
     */
    public static function requireLogin(?string $redirectUrl = null): array
    {
        if (!self::check()) {
            if ($redirectUrl !== null && !self::expectsJson()) {
                header('Location: ' . $redirectUrl);
                exit;
            }

            Response::unauthorized('Vui lòng đăng nhập để thực hiện chức năng này.');
        }

        $user = self::user();

        if (($user['status'] ?? 'active') !== 'active') {
            self::logout();
            Response::forbidden('Tài khoản của bạn đã bị khóa hoặc ngừng hoạt động.');
        }

        return $user;
    }

    /**
     * Middleware: Yêu cầu người dùng phải có vai trò nằm trong danh sách cho phép
     * Ví dụ: Auth::requireRole(['instructor', 'admin'])
     */
    public static function requireRole(array|string $roles, ?string $redirectUrl = null): array
    {
        $user = self::requireLogin($redirectUrl);
        $allowedRoles = (array) $roles;

        if (!in_array($user['role'] ?? '', $allowedRoles, true)) {
            if ($redirectUrl !== null && !self::expectsJson()) {
                header('Location: ' . $redirectUrl);
                exit;
            }

            Response::forbidden('Bạn không có quyền truy cập tài nguyên này.');
        }

        return $user;
    }

    /**
     * Kiểm tra request hiện tại có phải là gọi API hoặc AJAX/JSON hay không
     */
    private static function expectsJson(): bool
    {
        $uri          = $_SERVER['REQUEST_URI'] ?? '';
        $accept       = $_SERVER['HTTP_ACCEPT'] ?? '';
        $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';

        return str_contains($uri, '/api/')
            || str_contains($accept, 'application/json')
            || strtolower($requestedWith) === 'xmlhttprequest';
    }
}

if (!class_exists('App\Core\Auth', false)) {
    class_alias(Auth::class, 'App\Core\Auth');
}
if (!class_exists('Api\Core\Auth', false)) {
    class_alias(Auth::class, 'Api\Core\Auth');
}
