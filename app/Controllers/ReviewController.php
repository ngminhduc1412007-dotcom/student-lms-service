<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Review.php';
require_once dirname(__DIR__) . '/Models/Learning.php';

/**
 * Class ReviewController
 * Chức năng Đánh giá khóa học:
 * - POST /api/v1/courses/{course_id}/reviews
 */
class ReviewController
{
    /**
     * POST /api/v1/courses/{course_id}/reviews
     * Kiểm tra học viên đã ghi danh khóa học, ràng buộc 1 học viên chỉ có 1 đánh giá/khóa (có thể sửa lại),
     * kiểm tra rating từ 1 đến 5 và lưu vào bảng reviews.
     */
    public function upsert(int $courseId): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        if ($courseId <= 0) {
            Response::badRequest('Mã khóa học (course_id) không hợp lệ.');
        }

        $reviewModel = new Review();
        if (!$reviewModel->courseExists($courseId)) {
            Response::notFound('Không tìm thấy khóa học hoặc khóa học chưa được xuất bản.');
        }

        // 1. Kiểm tra học viên đã ghi danh vào khóa học hay chưa
        $learningModel = new Learning();
        if ($learningModel->getEnrollment($userId, $courseId) === null) {
            Response::forbidden('Bạn phải ghi danh vào khóa học này trước khi gửi đánh giá.');
        }

        // 2. Kiểm tra dữ liệu đầu vào (rating từ 1 đến 5, comment tùy chọn <= 2000 ký tự)
        $input      = self::getRequestInput();
        $rawRating  = $input['rating'] ?? null;
        $rawComment = isset($input['comment']) ? trim((string) $input['comment']) : '';

        $errors = [];

        if ($rawRating === null || $rawRating === '' || filter_var($rawRating, FILTER_VALIDATE_INT) === false) {
            $errors['rating'] = 'Vui lòng chọn số sao đánh giá (số nguyên từ 1 đến 5).';
        } else {
            $ratingInt = (int) $rawRating;
            if ($ratingInt < 1 || $ratingInt > 5) {
                $errors['rating'] = 'Điểm đánh giá (rating) phải nằm trong khoảng từ 1 đến 5 sao.';
            }
        }

        if ($rawComment !== '' && mb_strlen($rawComment) > 2000) {
            $errors['comment'] = 'Nội dung nhận xét không được vượt quá 2000 ký tự.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu đánh giá không hợp lệ.');
        }

        // 3. Lưu mới hoặc cập nhật đánh giá duy nhất của học viên cho khóa học này
        $result = $reviewModel->upsert(
            $courseId,
            $userId,
            (int) $rawRating,
            $rawComment !== '' ? $rawComment : null
        );

        $payload = [
            'review'         => $result['review'],
            'is_updated'     => $result['is_updated'],
            'course_summary' => $result['course_summary'],
        ];

        if ($result['is_updated']) {
            Response::success($payload, 'Cập nhật đánh giá khóa học thành công.');
        }

        Response::created($payload, 'Gửi đánh giá khóa học thành công.');
    }

    /**
     * Đọc dữ liệu đầu vào từ JSON body hoặc Form POST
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

