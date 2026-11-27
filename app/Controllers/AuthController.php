<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Csrf.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Core/MailService.php';
require_once dirname(__DIR__) . '/Models/User.php';

/**
 * Class AuthController
 * Xử lý các API xác thực và khởi tạo phiên làm việc (/api/v1/auth/*)
 */
class AuthController
{
    /**
     * Thời gian hiệu lực của token đặt lại mật khẩu (20 phút - nằm trong khoảng 15–30 phút)
     */
    private const RESET_TOKEN_TTL_MINUTES = 20;

    /**
     * GET /api/v1/auth/me
     * Trả thông tin người dùng đang đăng nhập kèm csrf_token để Frontend khởi tạo phiên làm việc.
     */
    public function me(): never
    {
        Auth::initSession();
        $csrfToken = Csrf::getToken();

        if (!Auth::check()) {
            Response::success([
                'authenticated' => false,
                'user'          => null,
                'csrf_token'    => $csrfToken,
            ], 'Khởi tạo phiên làm việc cho khách thành công.');
        }

        $sessionUser = Auth::user();
        $userId      = (int) ($sessionUser['id'] ?? 0);

        // Đồng bộ dữ liệu mới nhất từ Database nếu kết nối sẵn sàng
        try {
            $userModel = new User();
            $freshUser = $userModel->findById($userId);

            $isActive = $freshUser !== null
                && ((int) ($freshUser['is_active'] ?? 1) === 1)
                && (($freshUser['status'] ?? 'active') === 'active');

            if (!$isActive) {
                Auth::logout();
                $newCsrfToken = Csrf::getToken();

                Response::success([
                    'authenticated' => false,
                    'user'          => null,
                    'csrf_token'    => $newCsrfToken,
                ], 'Phiên đăng nhập đã hết hiệu lực.');
            }

            Auth::updateSessionUser($freshUser);
            $user = $freshUser;
        } catch (Throwable) {
            // Dự phòng dùng dữ liệu trong Session nếu DB chưa khởi tạo
            $user = $sessionUser;
        }

        Response::success([
            'authenticated' => true,
            'user'          => $user,
            'csrf_token'    => $csrfToken,
        ], 'Lấy thông tin phiên làm việc thành công.');
    }

    /**
     * POST /api/v1/auth/register
     * Kiểm tra dữ liệu đầu vào, kiểm tra trùng email, băm mật khẩu bằng password_hash(),
     * tạo token kích hoạt và gửi email xác thực qua MailService.
     */
    public function register(): never
    {
        $input = self::getRequestInput();

        $fullName        = trim((string) ($input['full_name'] ?? $input['name'] ?? ''));
        $email           = trim(strtolower((string) ($input['email'] ?? '')));
        $password        = (string) ($input['password'] ?? '');
        $passwordConfirm = $input['password_confirmation'] ?? $input['confirm_password'] ?? null;
        $phone           = isset($input['phone']) ? trim((string) $input['phone']) : '';
        $requestedRole   = trim((string) ($input['role'] ?? 'student'));

        // 1. Kiểm tra dữ liệu đầu vào (Validation)
        $errors = [];

        if ($fullName === '') {
            $errors['full_name'] = 'Vui lòng nhập họ và tên.';
        } elseif (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            $errors['full_name'] = 'Họ và tên phải có độ dài từ 2 đến 100 ký tự.';
        }

        if ($email === '') {
            $errors['email'] = 'Vui lòng nhập địa chỉ email.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
            $errors['email'] = 'Địa chỉ email không đúng định dạng.';
        }

        if ($password === '') {
            $errors['password'] = 'Vui lòng nhập mật khẩu.';
        } elseif (mb_strlen($password) < 6) {
            $errors['password'] = 'Mật khẩu phải có ít nhất 6 ký tự.';
        }

        if ($passwordConfirm !== null && $password !== (string) $passwordConfirm) {
            $errors['password_confirmation'] = 'Mật khẩu xác nhận không khớp.';
        }

        if ($phone !== '' && !preg_match('/^[0-9+\-\s]{9,15}$/', $phone)) {
            $errors['phone'] = 'Số điện thoại không hợp lệ (9 - 15 chữ số).';
        }

        // Chỉ cho phép đăng ký vai trò student hoặc instructor (ngăn tự gán quyền admin)
        $role = in_array($requestedRole, ['student', 'instructor'], true) ? $requestedRole : 'student';

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu đăng ký không hợp lệ.');
        }

        // 2. Kiểm tra trùng Email trong cơ sở dữ liệu
        $userModel = new User();
        if ($userModel->emailExists($email)) {
            Response::validationError(
                ['email' => 'Địa chỉ email này đã được đăng ký.'],
                'Email đã tồn tại trong hệ thống.'
            );
        }

        // 3. Băm mật khẩu bằng password_hash() và sinh token kích hoạt ngẫu nhiên
        $passwordHash    = password_hash($password, PASSWORD_BCRYPT);
        $activationToken = bin2hex(random_bytes(32));

        // 4. Lưu tài khoản mới với trạng thái chờ kích hoạt (inactive, is_active = 0)
        $newUser = $userModel->create([
            'full_name'        => $fullName,
            'email'            => $email,
            'password_hash'    => $passwordHash,
            'phone'            => $phone !== '' ? $phone : null,
            'role'             => $role,
            'status'           => 'inactive',
            'is_active'        => 0,
            'activation_token' => $activationToken,
        ]);

        // 5. Gửi email xác thực tài khoản qua MailService
        $mailSent = MailService::sendVerificationEmail($email, $fullName, $activationToken);

        Response::created([
            'user'      => $newUser,
            'mail_sent' => $mailSent,
        ], 'Đăng ký tài khoản thành công. Vui lòng kiểm tra email để kích hoạt tài khoản.');
    }

    /**
     * GET /api/v1/auth/verify-email?token=...
     * Xác thực token kích hoạt, cập nhật cột verified_at và đánh dấu tài khoản hợp lệ (status = 'active', is_active = 1).
     */
    public function verifyEmail(): never
    {
        $token = trim((string) ($_GET['token'] ?? ''));

        if ($token === '') {
            Response::badRequest('Thiếu mã token xác thực email.');
        }

        $userModel = new User();
        $user      = $userModel->findByActivationToken($token);

        if ($user === null) {
            Response::badRequest('Mã kích hoạt không hợp lệ hoặc tài khoản đã được kích hoạt trước đó.');
        }

        if (($user['status'] ?? '') === 'banned') {
            Response::forbidden('Tài khoản này đã bị khóa, không thể kích hoạt.');
        }

        $verifiedUser = $userModel->verifyEmail((int) $user['id']);

        Response::success([
            'user' => $verifiedUser,
        ], 'Xác thực email và kích hoạt tài khoản thành công.');
    }

    /**
     * POST /api/v1/auth/login
     * Kiểm tra mật khẩu bằng password_verify(), kiểm tra tài khoản không bị khóa (is_active = 1),
     * gọi session_regenerate_id(true) chống Session Fixation.
     */
    public function login(): never
    {
        $input    = self::getRequestInput();
        $email    = trim(strtolower((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');

        $errors = [];
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Vui lòng nhập địa chỉ email hợp lệ.';
        }
        if ($password === '') {
            $errors['password'] = 'Vui lòng nhập mật khẩu.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Thông tin đăng nhập không hợp lệ.');
        }

        $userModel = new User();
        $user      = $userModel->findByEmail($email, true);

        // Kiểm tra tồn tại user và đối chiếu mật khẩu bằng password_verify()
        if ($user === null || !password_verify($password, (string) ($user['password_hash'] ?? ''))) {
            Response::unauthorized('Email hoặc mật khẩu không chính xác.');
        }

        // Kiểm tra tài khoản không bị khóa (is_active = 1 và status = 'active')
        $isActive = isset($user['is_active'])
            ? ((int) $user['is_active'] === 1)
            : (($user['status'] ?? 'active') === 'active');

        if (($user['status'] ?? '') === 'banned') {
            Response::forbidden('Tài khoản của bạn đã bị khóa.');
        }

        if (!$isActive || ($user['status'] ?? 'active') !== 'active') {
            if (!empty($user['activation_token'])) {
                Response::forbidden('Tài khoản chưa được kích hoạt. Vui lòng kiểm tra email để xác thực tài khoản.');
            }

            Response::forbidden('Tài khoản của bạn hiện đang bị khóa hoặc ngừng hoạt động.');
        }

        // Khởi tạo Session và gọi session_regenerate_id(true) chống Session Fixation
        Auth::initSession();
        session_regenerate_id(true);
        Auth::login($user);

        // Làm mới CSRF token cho phiên đăng nhập mới
        $csrfToken = Csrf::regenerate();

        Response::success([
            'user'       => User::sanitize($user),
            'csrf_token' => $csrfToken,
        ], 'Đăng nhập thành công.');
    }

    /**
     * POST /api/v1/auth/logout
     * Hủy session, xóa session cookie khi đăng xuất và cấp lại csrf_token mới cho phiên khách.
     */
    public function logout(): never
    {
        Auth::logout();

        // Khởi tạo lại phiên khách sạch và sinh CSRF token mới để Frontend có thể đăng nhập lại ngay
        Auth::initSession();
        $newCsrfToken = Csrf::regenerate();

        Response::success([
            'csrf_token' => $newCsrfToken,
        ], 'Đăng xuất thành công.');
    }

    /**
     * POST /api/v1/auth/forgot-password
     * Tạo token ngẫu nhiên, lưu bản băm SHA-256 vào reset_token_hash kèm hạn reset_expires_at (20 phút),
     * và gửi link đặt lại mật khẩu qua email.
     */
    public function forgotPassword(): never
    {
        $input = self::getRequestInput();
        $email = trim(strtolower((string) ($input['email'] ?? '')));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::validationError(
                ['email' => 'Vui lòng nhập địa chỉ email hợp lệ.'],
                'Dữ liệu đầu vào không hợp lệ.'
            );
        }

        $userModel = new User();
        $user      = $userModel->findByEmail($email, true);

        // Nếu tài khoản tồn tại và không bị cấm, sinh token và gửi email khôi phục
        if ($user !== null && ($user['status'] ?? '') !== 'banned') {
            $rawToken  = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $expiresAt = date('Y-m-d H:i:s', time() + (self::RESET_TOKEN_TTL_MINUTES * 60));

            $userModel->savePasswordResetToken((int) $user['id'], $tokenHash, $expiresAt);

            MailService::sendPasswordResetEmail(
                $email,
                (string) ($user['full_name'] ?? 'Học viên'),
                $rawToken,
                self::RESET_TOKEN_TTL_MINUTES
            );
        }

        Response::success(
            ['expires_in_minutes' => self::RESET_TOKEN_TTL_MINUTES],
            'Nếu địa chỉ email tồn tại trong hệ thống, đường dẫn đặt lại mật khẩu đã được gửi tới hộp thư của bạn.'
        );
    }

    /**
     * POST /api/v1/auth/reset-password
     * Đối chiếu bản băm của token với reset_token_hash và hạn reset_expires_at,
     * cập nhật mật khẩu mới (password_hash) rồi xóa token sau khi dùng.
     */
    public function resetPassword(): never
    {
        $input           = self::getRequestInput();
        $rawToken        = trim((string) ($input['token'] ?? $_GET['token'] ?? ''));
        $password        = (string) ($input['password'] ?? $input['new_password'] ?? '');
        $passwordConfirm = $input['password_confirmation'] ?? $input['confirm_password'] ?? null;

        $errors = [];

        if ($rawToken === '') {
            $errors['token'] = 'Thiếu mã token đặt lại mật khẩu.';
        }

        if ($password === '') {
            $errors['password'] = 'Vui lòng nhập mật khẩu mới.';
        } elseif (mb_strlen($password) < 6) {
            $errors['password'] = 'Mật khẩu mới phải có ít nhất 6 ký tự.';
        }

        if ($passwordConfirm !== null && $password !== (string) $passwordConfirm) {
            $errors['password_confirmation'] = 'Mật khẩu xác nhận không khớp.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu đặt lại mật khẩu không hợp lệ.');
        }

        // Băm token đầu vào để đối chiếu với cột reset_token_hash
        $tokenHash = hash('sha256', $rawToken);

        $userModel = new User();
        $user      = $userModel->findByValidResetTokenHash($tokenHash);

        if ($user === null) {
            Response::badRequest('Mã đặt lại mật khẩu không hợp lệ hoặc đã hết hạn (quá 20 phút).');
        }

        if (($user['status'] ?? '') === 'banned') {
            Response::forbidden('Tài khoản này đã bị khóa.');
        }

        $newPasswordHash = password_hash($password, PASSWORD_BCRYPT);
        $userModel->updatePasswordAndClearResetToken((int) $user['id'], $newPasswordHash);

        Response::success(
            null,
            'Đặt lại mật khẩu mới thành công. Bạn có thể đăng nhập bằng mật khẩu mới.'
        );
    }

    /**
     * Đọc dữ liệu đầu vào từ JSON body (application/json) hoặc Form POST ($_POST)
     */
    private static function getRequestInput(): array
    {
        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                return array_merge($_POST, $decoded);
            }
        }

        return $_POST;
    }
}
