<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Quiz (Model bảng quizzes, quiz_questions và quiz_attempts)
 */
class Quiz
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Tìm bài kiểm tra theo lesson_id
     */
    public function findByLessonId(int $lessonId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `quizzes` WHERE `lesson_id` = :lesson_id LIMIT 1');
        $stmt->execute(['lesson_id' => $lessonId]);
        $quiz = $stmt->fetch();

        return $quiz ?: null;
    }

    /**
     * Tìm bài kiểm tra theo quiz_id
     */
    public function findById(int $quizId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `quizzes` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $quizId]);
        $quiz = $stmt->fetch();

        return $quiz ?: null;
    }

    /**
     * Lấy danh sách câu hỏi cho học viên làm bài (TUYỆT ĐỐI loại bỏ correct_answer / correct_option và explanation)
     */
    public function getQuestionsForStudent(int $quizId): array
    {
        $stmt = $this->db->prepare(
            'SELECT `id`, `quiz_id`, `question_text`, `question_type`, `options_json`, `points`, `sort_order`
             FROM `quiz_questions`
             WHERE `quiz_id` = :quiz_id
             ORDER BY `sort_order` ASC, `id` ASC'
        );
        $stmt->execute(['quiz_id' => $quizId]);
        $rows = $stmt->fetchAll();

        return array_map(static function (array $row): array {
            $options = json_decode((string) $row['options_json'], true);
            if (!is_array($options)) {
                $options = [];
            }

            return [
                'id'            => (int) $row['id'],
                'quiz_id'       => (int) $row['quiz_id'],
                'question_text' => $row['question_text'],
                'question_type' => $row['question_type'],
                'options'       => $options,
                'points'        => (float) $row['points'],
                'sort_order'    => (int) $row['sort_order'],
            ];
        }, $rows);
    }

    /**
     * Lấy đầy đủ câu hỏi kèm đáp án đúng để chấm điểm phía Server (chỉ dùng nội bộ trong Backend)
     */
    public function getQuestionsForGrading(int $quizId): array
    {
        $stmt = $this->db->prepare(
            'SELECT *
             FROM `quiz_questions`
             WHERE `quiz_id` = :quiz_id
             ORDER BY `sort_order` ASC, `id` ASC'
        );
        $stmt->execute(['quiz_id' => $quizId]);
        return $stmt->fetchAll();
    }

    /**
     * Đếm số lần học viên đã nộp bài cho một quiz
     */
    public function countUserAttempts(int $quizId, int $userId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(`id`) FROM `quiz_attempts` WHERE `quiz_id` = :quiz_id AND `user_id` = :user_id'
        );
        $stmt->execute([
            'quiz_id' => $quizId,
            'user_id' => $userId,
        ]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Lưu kết quả một lượt làm bài vào bảng quiz_attempts
     */
    public function createAttempt(array $data): array
    {
        $sql = 'INSERT INTO `quiz_attempts`
                    (`quiz_id`, `user_id`, `score`, `total_points`, `percentage`, `is_passed`, `answers_json`, `started_at`, `submitted_at`)
                VALUES
                    (:quiz_id, :user_id, :score, :total_points, :percentage, :is_passed, :answers_json, :started_at, NOW())';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'quiz_id'      => (int) $data['quiz_id'],
            'user_id'      => (int) $data['user_id'],
            'score'        => (float) $data['score'],
            'total_points' => (float) $data['total_points'],
            'percentage'   => (float) $data['percentage'],
            'is_passed'    => (int) $data['is_passed'],
            'answers_json' => json_encode($data['answers'] ?? [], JSON_UNESCAPED_UNICODE),
            'started_at'   => $data['started_at'] ?? date('Y-m-d H:i:s'),
        ]);

        $attemptId = (int) $this->db->lastInsertId();

        $fetchStmt = $this->db->prepare('SELECT * FROM `quiz_attempts` WHERE `id` = :id LIMIT 1');
        $fetchStmt->execute(['id' => $attemptId]);
        $row = $fetchStmt->fetch();

        return $row ? self::formatAttempt($row) : [
            'id'           => $attemptId,
            'quiz_id'      => (int) $data['quiz_id'],
            'user_id'      => (int) $data['user_id'],
            'score'        => (float) $data['score'],
            'total_points' => (float) $data['total_points'],
            'percentage'   => (float) $data['percentage'],
            'passed'       => ((int) $data['is_passed'] === 1),
            'is_passed'    => (int) $data['is_passed'],
        ];
    }

    /**
     * Lấy lịch sử làm bài của học viên cho một bài Quiz (mới nhất trước)
     */
    public function getUserAttemptHistory(int $quizId, int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT `id`, `quiz_id`, `user_id`, `score`, `total_points`, `percentage`, `is_passed`, `answers_json`, `started_at`, `submitted_at`
             FROM `quiz_attempts`
             WHERE `quiz_id` = :quiz_id
               AND `user_id` = :user_id
             ORDER BY `submitted_at` DESC, `id` DESC'
        );
        $stmt->execute([
            'quiz_id' => $quizId,
            'user_id' => $userId,
        ]);

        return array_map([self::class, 'formatAttempt'], $stmt->fetchAll());
    }

    /**
     * Chuẩn hóa dữ liệu một lượt làm bài
     */
    public static function formatAttempt(array $row): array
    {
        $isPassed = (int) ($row['is_passed'] ?? 0);
        $answers  = json_decode((string) ($row['answers_json'] ?? '{}'), true);

        return [
            'id'           => (int) $row['id'],
            'quiz_id'      => (int) $row['quiz_id'],
            'user_id'      => (int) $row['user_id'],
            'score'        => (float) $row['score'],
            'total_points' => (float) $row['total_points'],
            'percentage'   => (float) $row['percentage'],
            'passed'       => ($isPassed === 1),
            'is_passed'    => $isPassed,
            'answers'      => is_array($answers) ? $answers : [],
            'started_at'   => $row['started_at'],
            'submitted_at' => $row['submitted_at'],
        ];
    }
}

