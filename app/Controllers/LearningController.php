<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Learning.php';

/**
 * Class LearningController
 * Chức năng Phòng học trực tuyến & Tiến độ học:
 * - GET  /api/v1/my-courses
 * - GET  /api/v1/learn/{course_id}
 * - POST /api/v1/learn/progress
 */
class LearningController
{
    /**
     * GET /api/v1/my-courses
     * Trả danh sách khóa học học viên đã ghi danh kèm progress_pct và last_lesson_id để bấm "Tiếp tục học".
     */
    public function myCourses(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        $learningModel = new Learning();
        $courses       = $learningModel->getMyCourses($userId);

        Response::success([
            'courses' => $courses,
            'total'   => count($courses),
        ], 'Lấy danh sách khóa học của tôi thành công.');
    }

    /**
     * GET /api/v1/learn/{course_id}
     * Kiểm tra người dùng có bản ghi trong enrollments (không có trả 403),
     * trả đầy đủ Chương, Bài học (kèm video_url, tài liệu PDF) và trạng thái hoàn thành từ lesson_progress.
     */
    public function learn(int $courseId): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        if ($courseId <= 0) {
            Response::badRequest('Mã khóa học (course_id) không hợp lệ.');
        }

        $learningModel = new Learning();
        $enrollment    = $learningModel->getEnrollment($userId, $courseId);

        // Bắt buộc kiểm tra bản ghi trong enrollments, không có trả 403 Forbidden
        if ($enrollment === null) {
            Response::forbidden('Bạn chưa ghi danh vào khóa học này nên không thể truy cập phòng học.');
        }

        $data = $learningModel->getLearningContent($userId, $courseId, $enrollment);
        if ($data === null) {
            Response::notFound('Không tìm thấy dữ liệu khóa học.');
        }

        Response::success($data, 'Lấy nội dung phòng học thành công.');
    }

    /**
     * POST /api/v1/learn/progress
     * Nhận lesson_id, last_position_sec, is_completed;
     * dùng INSERT ... ON DUPLICATE KEY UPDATE vào lesson_progress,
     * sau đó tính lại progress_pct = (số bài hoàn thành / tổng số bài) * 100 và cập nhật vào enrollments.
     */
    public function updateProgress(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];
        $input    = self::getRequestInput();

        $lessonId        = isset($input['lesson_id']) && is_numeric($input['lesson_id']) ? (int) $input['lesson_id'] : 0;
        $lastPositionSec = $input['last_position_sec'] ?? $input['watched_seconds'] ?? 0;
        $rawCompleted    = $input['is_completed'] ?? 0;

        $errors = [];

        if ($lessonId <= 0) {
            $errors['lesson_id'] = 'Vui lòng cung cấp lesson_id hợp lệ.';
        }

        if (!is_numeric($lastPositionSec) || (int) $lastPositionSec < 0) {
            $errors['last_position_sec'] = 'Vị trí thời gian xem (last_position_sec) phải là số nguyên không âm.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu cập nhật tiến độ học không hợp lệ.');
        }

        $isCompleted = filter_var($rawCompleted, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

        $learningModel = new Learning();
        $lesson        = $learningModel->findLessonById($lessonId);

        if ($lesson === null) {
            Response::notFound('Không tìm thấy bài học yêu cầu.');
        }

        $courseId   = (int) $lesson['course_id'];
        $enrollment = $learningModel->getEnrollment($userId, $courseId);

        if ($enrollment === null) {
            Response::forbidden('Bạn chưa ghi danh vào khóa học chứa bài học này.');
        }

        $result = $learningModel->saveLessonProgress(
            $userId,
            $courseId,
            $lessonId,
            (int) $lastPositionSec,
            $isCompleted
        );

        Response::success($result, 'Cập nhật tiến độ học tập thành công.');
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

