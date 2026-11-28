<?php

require_once dirname(__DIR__, 2) . '/config/env.php';
require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Learning.php';
require_once dirname(__DIR__) . '/Models/Certificate.php';

/**
 * Class CertificateController
 * Chức năng Cấp & Tra cứu Chứng chỉ hoàn thành khóa học:
 * - POST /api/v1/certificates/issue/{course_id}
 * - GET  /api/v1/certificates/{code}
 */
class CertificateController
{
    /**
     * POST /api/v1/certificates/issue/{course_id}
     * Kiểm tra học viên đạt tiến độ >= 80% và đã vượt qua các bài Quiz bắt buộc,
     * tự sinh mã chứng chỉ duy nhất (certificate_code) và lưu vào bảng certificates.
     */
    public function issue(int $courseId): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        if ($courseId <= 0) {
            Response::badRequest('Mã khóa học (course_id) không hợp lệ.');
        }

        // 1. Kiểm tra học viên đã ghi danh vào khóa học chưa
        $learningModel = new Learning();
        $enrollment    = $learningModel->getEnrollment($userId, $courseId);

        if ($enrollment === null) {
            Response::forbidden('Bạn chưa ghi danh vào khóa học này nên không thể nhận chứng chỉ.');
        }

        $certificateModel = new Certificate();

        // 2. Nếu chứng chỉ đã được cấp trước đó -> trả về luôn (Idempotent)
        $existing = $certificateModel->findByUserAndCourse($userId, $courseId);
        if ($existing !== null) {
            Response::success([
                'certificate' => $existing,
                'verify_url'  => self::buildVerifyUrl((string) $existing['certificate_code']),
            ], 'Chứng chỉ khóa học này đã được cấp trước đó.');
        }

        // 3. Kiểm tra điều kiện cấp chứng chỉ: tiến độ >= 80% và đã qua tất cả bài Quiz bắt buộc
        $eligibility = $certificateModel->checkEligibility($userId, $courseId, $enrollment);

        if (!$eligibility['eligible']) {
            $errors = [];

            if (!$eligibility['meets_progress']) {
                $errors['progress'] = sprintf(
                    'Tiến độ học hiện tại là %.2f%%, cần đạt tối thiểu 80%% để được cấp chứng chỉ.',
                    $eligibility['progress_pct']
                );
            }

            if (!$eligibility['meets_quizzes']) {
                $errors['quizzes']          = 'Bạn cần hoàn thành và vượt qua tất cả các bài Quiz bắt buộc của khóa học.';
                $errors['unpassed_quizzes'] = $eligibility['unpassed_quizzes'];
            }

            Response::validationError($errors, 'Bạn chưa đủ điều kiện để nhận chứng chỉ khóa học này.');
        }

        // 4. Sinh mã chứng chỉ duy nhất và lưu vào bảng certificates
        $certificate = $certificateModel->issue($userId, $courseId);

        Response::created([
            'certificate' => $certificate,
            'verify_url'  => self::buildVerifyUrl((string) $certificate['certificate_code']),
        ], 'Cấp chứng chỉ hoàn thành khóa học thành công.');
    }

    /**
     * GET /api/v1/certificates/{code}
     * API tra cứu công khai chứng chỉ theo mã certificate_code (không yêu cầu đăng nhập).
     */
    public function verify(string $code): never
    {
        $code = trim($code);
        if ($code === '') {
            Response::badRequest('Vui lòng cung cấp mã chứng chỉ cần tra cứu.');
        }

        $certificateModel = new Certificate();
        $certificate      = $certificateModel->findByCode($code);

        if ($certificate === null) {
            Response::notFound('Không tìm thấy chứng chỉ hợp lệ với mã tra cứu này.');
        }

        Response::success([
            'certificate' => $certificate,
            'verify_url'  => self::buildVerifyUrl((string) $certificate['certificate_code']),
        ], 'Tra cứu chứng chỉ thành công.');
    }

    /**
     * Tạo đường dẫn tra cứu công khai cho chứng chỉ
     */
    private static function buildVerifyUrl(string $code): string
    {
        $appUrl = rtrim((string) env('APP_URL', 'http://localhost/lms-project/public'), '/');
        return $appUrl . '/api/v1/certificates/' . rawurlencode($code);
    }
}

