<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/LessonComment.php';
require_once dirname(__DIR__) . '/Models/Learning.php';

/**
 * Class CommentController
 * Chức năng Hỏi đáp Q&A trong bài học:
 * - GET  /api/v1/lessons/{lesson_id}/comments
 * - POST /api/v1/lessons/{lesson_id}/comments
 */
class CommentController
{
    /**
     * GET /api/v1/lessons/{lesson_id}/comments
     * Kiểm tra quyền ghi danh (hoặc là giảng viên của khóa học / Admin),
     * trả danh sách câu hỏi và câu trả lời phân cấp theo parent_id.
     */
    public function index(int $lessonId): never
    {
        $authUser = Auth::requireLogin();
        $context  = $this->authorizeLessonAccess($lessonId, $authUser);

        $commentModel = new LessonComment();
        $result       = $commentModel->getTreeByLessonId($lessonId, (int) $context['instructor_id']);

        Response::success([
            'lesson_id'   => $lessonId,
            'course_id'   => (int) $context['course_id'],
            'comments'    => $result['comments'],
            'total_count' => $result['total_count'],
        ], 'Lấy danh sách hỏi đáp bài học thành công.');
    }

    /**
     * POST /api/v1/lessons/{lesson_id}/comments
     * Kiểm tra quyền ghi danh (hoặc là giảng viên của khóa học / Admin),
     * cho phép đăng câu hỏi mới (parent_id = null) hoặc phản hồi câu hỏi (parent_id > 0).
     */
    public function store(int $lessonId): never
    {
        $authUser = Auth::requireLogin();
        $this->authorizeLessonAccess($lessonId, $authUser);

        $input    = self::getRequestInput();
        $content  = trim((string) ($input['content'] ?? ''));
        $parentId = null;

        $errors = [];

        if ($content === '') {
            $errors['content'] = 'Vui lòng nhập nội dung câu hỏi hoặc phản hồi.';
        } elseif (mb_strlen($content) < 2 || mb_strlen($content) > 2000) {
            $errors['content'] = 'Nội dung phải có độ dài từ 2 đến 2000 ký tự.';
        }

        if (isset($input['parent_id']) && $input['parent_id'] !== '' && $input['parent_id'] !== null) {
            if (!is_numeric($input['parent_id']) || (int) $input['parent_id'] <= 0) {
                $errors['parent_id'] = 'Mã bình luận cha (parent_id) không hợp lệ.';
            } else {
                $parentId = (int) $input['parent_id'];
            }
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu hỏi đáp không hợp lệ.');
        }

        $commentModel = new LessonComment();

        // Nếu là câu trả lời (có parent_id), kiểm tra bình luận cha có tồn tại và thuộc đúng bài học này không
        if ($parentId !== null) {
            $parentComment = $commentModel->findById($parentId);
            if ($parentComment === null || (int) $parentComment['lesson_id'] !== $lessonId) {
                Response::notFound('Không tìm thấy câu hỏi gốc trong bài học này để phản hồi.');
            }
        }

        $created = $commentModel->create($lessonId, (int) $authUser['id'], $content, $parentId);

        Response::created([
            'comment' => $created,
        ], $parentId === null ? 'Đăng câu hỏi thành công.' : 'Gửi câu trả lời thành công.');
    }

    /**
     * Kiểm tra bài học tồn tại và người dùng đã ghi danh khóa học (hoặc là giảng viên của khóa / Admin)
     */
    private function authorizeLessonAccess(int $lessonId, array $authUser): array
    {
        if ($lessonId <= 0) {
            Response::badRequest('Mã bài học (lesson_id) không hợp lệ.');
        }

        $commentModel = new LessonComment();
        $context      = $commentModel->getLessonAccessContext($lessonId);

        if ($context === null) {
            Response::notFound('Không tìm thấy bài học yêu cầu.');
        }

        $userId       = (int) $authUser['id'];
        $userRole     = (string) ($authUser['role'] ?? 'student');
        $courseId     = (int) $context['course_id'];
        $instructorId = (int) $context['instructor_id'];

        $isOwnerInstructor = ($userId === $instructorId);
        $isAdmin           = ($userRole === 'admin');
        $isEnrolled        = (new Learning())->getEnrollment($userId, $courseId) !== null;

        if (!$isEnrolled && !$isOwnerInstructor && !$isAdmin) {
            Response::forbidden('Bạn cần ghi danh vào khóa học (hoặc là giảng viên của khóa) để tham gia hỏi đáp.');
        }

        return $context;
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

