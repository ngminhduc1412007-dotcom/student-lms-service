<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Quiz.php';
require_once dirname(__DIR__) . '/Models/Learning.php';

/**
 * Class QuizController
 * Chức năng Kiểm tra trắc nghiệm:
 * - GET  /api/v1/quizzes/{lesson_id}
 * - POST /api/v1/quizzes/{quiz_id}/submit
 */
class QuizController
{
    /**
     * GET /api/v1/quizzes/{lesson_id}
     * Kiểm tra học viên đã ghi danh khóa học, trả danh sách câu hỏi từ quiz_questions
     * nhưng TUYỆT ĐỐI loại bỏ cột correct_option / correct_answer khỏi JSON trả về.
     */
    public function showByLesson(int $lessonId): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        if ($lessonId <= 0) {
            Response::badRequest('Mã bài học (lesson_id) không hợp lệ.');
        }

        $quizModel = new Quiz();
        $quiz      = $quizModel->findByLessonId($lessonId);

        if ($quiz === null) {
            Response::notFound('Bài học này chưa có bài kiểm tra trắc nghiệm.');
        }

        $courseId      = (int) $quiz['course_id'];
        $learningModel = new Learning();
        $enrollment    = $learningModel->getEnrollment($userId, $courseId);

        if ($enrollment === null) {
            Response::forbidden('Bạn chưa ghi danh vào khóa học này nên không thể làm bài kiểm tra.');
        }

        $quizId      = (int) $quiz['id'];
        $questions   = $quizModel->getQuestionsForStudent($quizId);
        $history     = $quizModel->getUserAttemptHistory($quizId, $userId);
        $maxAttempts = $quiz['max_attempts'] !== null ? (int) $quiz['max_attempts'] : null;

        Response::success([
            'quiz' => [
                'id'                 => $quizId,
                'course_id'          => $courseId,
                'lesson_id'          => (int) $quiz['lesson_id'],
                'title'              => $quiz['title'],
                'description'        => $quiz['description'],
                'time_limit_minutes' => $quiz['time_limit_minutes'] !== null ? (int) $quiz['time_limit_minutes'] : null,
                'pass_percentage'    => (float) $quiz['pass_percentage'],
                'max_attempts'       => $maxAttempts,
                'attempts_used'      => count($history),
                'remaining_attempts' => $maxAttempts !== null ? max(0, $maxAttempts - count($history)) : null,
                'questions_count'    => count($questions),
            ],
            'questions' => $questions,
            'history'   => $history,
        ], 'Lấy đề bài kiểm tra thành công.');
    }

    /**
     * POST /api/v1/quizzes/{quiz_id}/submit
     * Nhận mảng đáp án người dùng chọn, so sánh với correct_answer / correct_option trong DB
     * để chấm điểm phía Server, lưu vào quiz_attempts (score, passed) và trả điểm số kèm lịch sử làm bài.
     */
    public function submit(int $quizId): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        if ($quizId <= 0) {
            Response::badRequest('Mã bài kiểm tra (quiz_id) không hợp lệ.');
        }

        $quizModel = new Quiz();
        $quiz      = $quizModel->findById($quizId);

        if ($quiz === null) {
            Response::notFound('Không tìm thấy bài kiểm tra yêu cầu.');
        }

        $courseId      = (int) $quiz['course_id'];
        $learningModel = new Learning();
        $enrollment    = $learningModel->getEnrollment($userId, $courseId);

        if ($enrollment === null) {
            Response::forbidden('Bạn chưa ghi danh vào khóa học này nên không thể nộp bài kiểm tra.');
        }

        // Kiểm tra giới hạn số lần làm bài (max_attempts)
        $maxAttempts  = $quiz['max_attempts'] !== null ? (int) $quiz['max_attempts'] : null;
        $attemptsUsed = $quizModel->countUserAttempts($quizId, $userId);
        if ($maxAttempts !== null && $attemptsUsed >= $maxAttempts) {
            Response::forbidden("Bạn đã vượt quá số lần làm bài tối đa ({$maxAttempts} lần) cho bài kiểm tra này.");
        }

        $input      = self::getRequestInput();
        $rawAnswers = $input['answers'] ?? null;

        if (!is_array($rawAnswers)) {
            Response::validationError(
                ['answers' => 'Vui lòng gửi danh sách đáp án (answers) dạng mảng hoặc object.'],
                'Dữ liệu nộp bài không hợp lệ.'
            );
        }

        // Chuẩn hóa đáp án người dùng về dạng map [question_id => 'A' hoặc 'A,C']
        $normalizedAnswers = self::normalizeSubmittedAnswers($rawAnswers);

        // Lấy danh sách câu hỏi kèm đáp án đúng từ DB để chấm điểm phía Server
        $questions = $quizModel->getQuestionsForGrading($quizId);
        if (empty($questions)) {
            Response::badRequest('Bài kiểm tra chưa có câu hỏi nào để chấm điểm.');
        }

        $totalPoints  = 0.0;
        $earnedScore  = 0.0;
        $correctCount = 0;
        $reviewItems  = [];

        foreach ($questions as $q) {
            $qId           = (int) $q['id'];
            $qPoints       = (float) ($q['points'] ?? 1.0);
            $correctOption = self::normalizeOptionString((string) ($q['correct_option'] ?? $q['correct_answer'] ?? ''));
            $selected      = self::normalizeOptionString((string) ($normalizedAnswers[$qId] ?? ''));

            $totalPoints += $qPoints;
            $isCorrect   = ($selected !== '' && $selected === $correctOption);

            if ($isCorrect) {
                $earnedScore += $qPoints;
                $correctCount++;
            }

            $reviewItems[] = [
                'question_id'     => $qId,
                'selected_option' => $selected !== '' ? $selected : null,
                'is_correct'      => $isCorrect,
                'points_earned'   => $isCorrect ? $qPoints : 0.0,
                'max_points'      => $qPoints,
                'explanation'     => $q['explanation'] ?? null,
            ];
        }

        $percentage     = $totalPoints > 0 ? round(($earnedScore / $totalPoints) * 100, 2) : 0.0;
        $passPercentage = (float) ($quiz['pass_percentage'] ?? 70.0);
        $isPassed       = ($percentage >= $passPercentage) ? 1 : 0;

        $startedAt = !empty($input['started_at']) && strtotime((string) $input['started_at']) !== false
            ? date('Y-m-d H:i:s', strtotime((string) $input['started_at']))
            : date('Y-m-d H:i:s');

        // Lưu kết quả vào bảng quiz_attempts
        $attempt = $quizModel->createAttempt([
            'quiz_id'      => $quizId,
            'user_id'      => $userId,
            'score'        => round($earnedScore, 2),
            'total_points' => round($totalPoints, 2),
            'percentage'   => $percentage,
            'is_passed'    => $isPassed,
            'answers'      => $normalizedAnswers,
            'started_at'   => $startedAt,
        ]);

        // Nếu bài Quiz gắn với bài học và học viên đã đạt (passed) -> tự động cập nhật hoàn thành bài học
        if ($isPassed === 1 && !empty($quiz['lesson_id'])) {
            $learningModel->saveLessonProgress($userId, $courseId, (int) $quiz['lesson_id'], 0, 1);
        }

        // Lấy toàn bộ lịch sử làm bài của học viên cho Quiz này
        $history = $quizModel->getUserAttemptHistory($quizId, $userId);

        Response::success([
            'attempt'         => $attempt,
            'score'           => $attempt['score'],
            'total_points'    => $attempt['total_points'],
            'percentage'      => $attempt['percentage'],
            'pass_percentage' => $passPercentage,
            'passed'          => ($isPassed === 1),
            'correct_count'   => $correctCount,
            'total_questions' => count($questions),
            'review'          => $reviewItems,
            'history'         => $history,
        ], $isPassed === 1
            ? 'Chúc mừng! Bạn đã vượt qua bài kiểm tra.'
            : 'Bạn chưa đạt điểm tối thiểu. Vui lòng ôn tập và thử lại.');
    }

    /**
     * Chuẩn hóa dữ liệu answers (hỗ trợ cả {"1": "C"} và [{"question_id": 1, "selected_option": "C"}])
     */
    private static function normalizeSubmittedAnswers(array $rawAnswers): array
    {
        $normalized = [];

        foreach ($rawAnswers as $key => $value) {
            if (is_array($value) && isset($value['question_id'])) {
                $qId = (int) $value['question_id'];
                $ans = $value['selected_option'] ?? $value['answer'] ?? $value['option'] ?? '';
                if ($qId > 0) {
                    $normalized[$qId] = is_array($ans) ? implode(',', $ans) : (string) $ans;
                }
            } elseif (is_numeric($key) && (int) $key > 0) {
                $qId              = (int) $key;
                $normalized[$qId] = is_array($value) ? implode(',', $value) : (string) $value;
            }
        }

        return $normalized;
    }

    /**
     * Chuẩn hóa chuỗi đáp án (ví dụ: "c, a" -> "A,C") để so sánh chính xác cả câu nhiều lựa chọn
     */
    private static function normalizeOptionString(string $raw): string
    {
        $parts = array_filter(
            array_map(static fn(string $p): string => strtoupper(trim($p)), explode(',', $raw)),
            static fn(string $p): bool => $p !== ''
        );
        $parts = array_values(array_unique($parts));
        sort($parts);

        return implode(',', $parts);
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

