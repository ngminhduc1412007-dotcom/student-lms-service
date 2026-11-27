<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Core/UploadService.php';
require_once dirname(__DIR__) . '/Models/User.php';

/**
 * Class ProfileController
 * Xử lý cập nhật hồ sơ cá nhân, đổi mật khẩu và tải ảnh đại diện (/api/v1/profile*)
 */
class ProfileController
{
    /**
     * PUT /api/v1/profile
     * Cập nhật thông tin cá nhân (full_name, phone, bio) của người dùng đang đăng nhập.
     */
    public function updateProfile(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];
        $input    = self::getRequestInput();

        $userModel   = new User();
        $currentUser = $userModel->findById($userId);
        if ($currentUser === null) {
            Response::notFound('Không tìm thấy tài khoản người dùng.');
        }

        $fullName = array_key_exists('full_name', $input) || array_key_exists('name', $input)
            ? trim((string) ($input['full_name'] ?? $input['name'] ?? ''))
            : (string) ($currentUser['full_name'] ?? '');

        $phone = array_key_exists('phone', $input)
            ? trim((string) ($input['phone'] ?? ''))
            : (string) ($currentUser['phone'] ?? '');

        $bio = array_key_exists('bio', $input)
            ? trim((string) ($input['bio'] ?? ''))
            : (string) ($currentUser['bio'] ?? '');

        $errors = [];

        if ($fullName === '') {
            $errors['full_name'] = 'Vui lòng nhập họ và tên.';
        } elseif (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            $errors['full_name'] = 'Họ và tên phải có độ dài từ 2 đến 100 ký tự.';
        }

        if ($phone !== '' && !preg_match('/^[0-9+\-\s]{9,15}$/', $phone)) {
            $errors['phone'] = 'Số điện thoại không hợp lệ (9 - 15 chữ số).';
        }

        if ($bio !== '' && mb_strlen($bio) > 1000) {
            $errors['bio'] = 'Giới thiệu bản thân không được vượt quá 1000 ký tự.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu cập nhật thông tin cá nhân không hợp lệ.');
        }

        $updatedUser = $userModel->updateProfile($userId, [
            'full_name' => $fullName,
            'phone'     => $phone !== '' ? $phone : null,
            'bio'       => $bio !== '' ? $bio : null,
        ]);

        if ($updatedUser !== null) {
            Auth::updateSessionUser($updatedUser);
        }

        Response::success([
            'user' => $updatedUser,
        ], 'Cập nhật thông tin cá nhân thành công.');
    }

    /**
     * PUT /api/v1/profile/password
     * Đổi mật khẩu cho người dùng đang đăng nhập (yêu cầu nhập đúng mật khẩu cũ).
     */
    public function updatePassword(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];
        $input    = self::getRequestInput();

        $currentPassword = (string) ($input['current_password'] ?? $input['old_password'] ?? '');
        $newPassword     = (string) ($input['new_password'] ?? $input['password'] ?? '');
        $confirmPassword = $input['password_confirmation']
            ?? $input['confirm_password']
            ?? $input['new_password_confirmation']
            ?? null;

        $errors = [];

        if ($currentPassword === '') {
            $errors['current_password'] = 'Vui lòng nhập mật khẩu hiện tại.';
        }

        if ($newPassword === '') {
            $errors['new_password'] = 'Vui lòng nhập mật khẩu mới.';
        } elseif (mb_strlen($newPassword) < 6) {
            $errors['new_password'] = 'Mật khẩu mới phải có ít nhất 6 ký tự.';
        }

        if ($confirmPassword !== null && $newPassword !== (string) $confirmPassword) {
            $errors['password_confirmation'] = 'Mật khẩu xác nhận không khớp.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu đổi mật khẩu không hợp lệ.');
        }

        $userModel = new User();
        $user      = $userModel->findById($userId, true);

        if ($user === null) {
            Response::notFound('Không tìm thấy tài khoản người dùng.');
        }

        // Kiểm tra mật khẩu cũ bằng password_verify()
        if (!password_verify($currentPassword, (string) ($user['password_hash'] ?? ''))) {
            Response::validationError(
                ['current_password' => 'Mật khẩu hiện tại không chính xác.'],
                'Mật khẩu hiện tại không chính xác.'
            );
        }

        $newPasswordHash = password_hash($newPassword, PASSWORD_BCRYPT);
        $userModel->updatePassword($userId, $newPasswordHash);

        // Làm mới Session ID sau khi đổi mật khẩu
        session_regenerate_id(true);

        Response::success(null, 'Đổi mật khẩu thành công.');
    }

    /**
     * POST /api/v1/profile/avatar
     * Tải ảnh đại diện (<= 2MB, kiểm tra MIME thật bằng finfo_file) qua UploadService.
     */
    public function uploadAvatar(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        $file = $_FILES['avatar'] ?? $_FILES['file'] ?? $_FILES['image'] ?? null;

        if ($file === null || !is_array($file)) {
            Response::validationError(
                ['avatar' => 'Vui lòng chọn file ảnh đại diện để tải lên.'],
                'Chưa có file ảnh đại diện được tải lên.'
            );
        }

        try {
            $uploadResult = UploadService::uploadImage($file, 'avatars');
        } catch (InvalidArgumentException $e) {
            Response::validationError(['avatar' => $e->getMessage()], $e->getMessage());
        } catch (Throwable $e) {
            Response::badRequest($e->getMessage());
        }

        $userModel   = new User();
        $currentUser = $userModel->findById($userId);

        // Xóa file ảnh đại diện cũ nếu nằm trong thư mục storage/uploads
        if (!empty($currentUser['avatar']) && str_starts_with((string) $currentUser['avatar'], '/storage/uploads/')) {
            UploadService::delete((string) $currentUser['avatar']);
        }

        $updatedUser = $userModel->updateAvatar($userId, $uploadResult['path']);

        if ($updatedUser !== null) {
            Auth::updateSessionUser($updatedUser);
        }

        Response::success([
            'avatar' => $uploadResult['path'],
            'user'   => $updatedUser,
        ], 'Cập nhật ảnh đại diện thành công.');
    }

    /**
     * Đọc dữ liệu đầu vào từ JSON body (application/json) hoặc Form (POST/PUT)
     */
    private static function getRequestInput(): array
    {
        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                return array_merge($_POST, $decoded);
            }

            // Hỗ trợ trường hợp PUT request gửi dạng application/x-www-form-urlencoded
            parse_str($rawBody, $parsedForm);
            if (is_array($parsedForm) && !empty($parsedForm)) {
                return array_merge($_POST, $parsedForm);
            }
        }

        return $_POST;
    }
}

