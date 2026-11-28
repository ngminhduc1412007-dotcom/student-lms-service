<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Certificate (Model bảng certificates & kiểm tra điều kiện cấp chứng chỉ)
 */
class Certificate
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Sinh mã chứng chỉ duy nhất (ví dụ: CERT-LMS-2026-A9F2C4E1)
     */
    public function generateUniqueCode(): string
    {
        $year = date('Y');
        for ($i = 0; $i < 10; $i++) {
            $code = sprintf('CERT-LMS-%s-%s', $year, strtoupper(bin2hex(random_bytes(4))));
            $stmt = $this->db->prepare('SELECT 1 FROM `certificates` WHERE `certificate_code` = :code LIMIT 1');
            $stmt->execute(['code' => $code]);
            if (!$stmt->fetchColumn()) {
                return $code;
            }
        }

        return sprintf('CERT-LMS-%s-%s', date('Ymd'), strtoupper(bin2hex(random_bytes(4))));
    }

    /**
     * Tìm chứng chỉ đã cấp của học viên cho một khóa học
     */
    public function findByUserAndCourse(int $userId, int $courseId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT `certificate_code` FROM `certificates` WHERE `user_id` = :user_id AND `course_id` = :course_id LIMIT 1'
        );
        $stmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);
        $code = $stmt->fetchColumn();

        if (!$code) {
            return null;
        }

        return $this->findByCode((string) $code);
    }

    /**
     * Tra cứu công khai thông tin chi tiết chứng chỉ theo certificate_code
     */
    public function findByCode(string $code): ?array
    {
        $sql = 'SELECT
                    cert.`id`,
                    cert.`user_id`,
                    cert.`course_id`,
                    cert.`certificate_code`,
                    cert.`pdf_path`,
                    cert.`issued_at`,
                    stu.`full_name` AS `student_name`,
                    stu.`email` AS `student_email`,
                    stu.`avatar` AS `student_avatar`,
                    c.`title` AS `course_title`,
                    c.`slug` AS `course_slug`,
                    c.`level` AS `course_level`,
                    c.`duration_minutes` AS `course_duration_minutes`,
                    ins.`id` AS `instructor_id`,
                    ins.`full_name` AS `instructor_name`
                FROM `certificates` cert
                INNER JOIN `users` stu ON stu.`id` = cert.`user_id`
                INNER JOIN `courses` c ON c.`id` = cert.`course_id`
                LEFT JOIN `users` ins ON ins.`id` = c.`instructor_id`
                WHERE cert.`certificate_code` = :code
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['code' => trim($code)]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        return [
            'id'               => (int) $row['id'],
            'certificate_code' => $row['certificate_code'],
            'pdf_path'         => $row['pdf_path'],
            'issued_at'        => $row['issued_at'],
            'valid'            => true,
            'student'          => [
                'id'        => (int) $row['user_id'],
                'full_name' => $row['student_name'],
                'avatar'    => $row['student_avatar'],
            ],
            'course'           => [
                'id'               => (int) $row['course_id'],
                'title'            => $row['course_title'],
                'slug'             => $row['course_slug'],
                'level'            => $row['course_level'],
                'duration_minutes' => (int) $row['course_duration_minutes'],
            ],
            'instructor'       => [
                'id'        => $row['instructor_id'] !== null ? (int) $row['instructor_id'] : null,
                'full_name' => $row['instructor_name'],
            ],
        ];
    }

    /**
     * Kiểm tra điều kiện cấp chứng chỉ cho học viên:
     * 1. Tiến độ hoàn thành khóa học >= 80%
     * 2. Đã vượt qua (is_passed = 1) tất cả các bài Quiz bắt buộc của khóa học
     */
    public function checkEligibility(int $userId, int $courseId, array $enrollment): array
    {
        // Tính tiến độ thực tế từ bảng lessons và lesson_progress để đảm bảo chính xác
        $totalStmt = $this->db->prepare('SELECT COUNT(`id`) FROM `lessons` WHERE `course_id` = :course_id');
        $totalStmt->execute(['course_id' => $courseId]);
        $totalLessons = (int) $totalStmt->fetchColumn();

        $doneStmt = $this->db->prepare(
            'SELECT COUNT(DISTINCT lp.`lesson_id`)
             FROM `lesson_progress` lp
             INNER JOIN `lessons` l ON l.`id` = lp.`lesson_id`
             WHERE lp.`user_id` = :user_id
               AND l.`course_id` = :course_id
               AND lp.`is_completed` = 1'
        );
        $doneStmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);
        $completedLessons = (int) $doneStmt->fetchColumn();

        $calculatedPct = $totalLessons > 0
            ? round(($completedLessons / $totalLessons) * 100, 2)
            : (float) ($enrollment['progress_percent'] ?? 0);

        $progressPct = max($calculatedPct, (float) ($enrollment['progress_percent'] ?? 0));

        // Lấy danh sách toàn bộ Quiz bắt buộc của khóa học và kiểm tra đã pass chưa
        $quizStmt = $this->db->prepare(
            'SELECT
                 q.`id`,
                 q.`title`,
                 q.`pass_percentage`,
                 EXISTS (
                     SELECT 1
                     FROM `quiz_attempts` qa
                     WHERE qa.`quiz_id` = q.`id`
                       AND qa.`user_id` = :user_id
                       AND qa.`is_passed` = 1
                 ) AS `has_passed`
             FROM `quizzes` q
             WHERE q.`course_id` = :course_id
             ORDER BY q.`id` ASC'
        );
        $quizStmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);
        $quizzes = $quizStmt->fetchAll();

        $unpassedQuizzes = [];
        foreach ($quizzes as $quiz) {
            if ((int) $quiz['has_passed'] !== 1) {
                $unpassedQuizzes[] = [
                    'id'              => (int) $quiz['id'],
                    'title'           => $quiz['title'],
                    'pass_percentage' => (float) $quiz['pass_percentage'],
                ];
            }
        }

        $meetsProgress = ($progressPct >= 80.0);
        $meetsQuizzes  = empty($unpassedQuizzes);

        return [
            'eligible'           => $meetsProgress && $meetsQuizzes,
            'progress_pct'       => round($progressPct, 2),
            'required_progress'  => 80.0,
            'meets_progress'     => $meetsProgress,
            'meets_quizzes'      => $meetsQuizzes,
            'total_quizzes'      => count($quizzes),
            'unpassed_quizzes'   => $unpassedQuizzes,
        ];
    }

    /**
     * Cấp và lưu chứng chỉ mới vào bảng certificates
     */
    public function issue(int $userId, int $courseId): array
    {
        $code = $this->generateUniqueCode();

        $stmt = $this->db->prepare(
            'INSERT INTO `certificates` (`user_id`, `course_id`, `certificate_code`, `issued_at`)
             VALUES (:user_id, :course_id, :certificate_code, NOW())'
        );
        $stmt->execute([
            'user_id'          => $userId,
            'course_id'        => $courseId,
            'certificate_code' => $code,
        ]);

        return $this->findByCode($code) ?? [
            'user_id'          => $userId,
            'course_id'        => $courseId,
            'certificate_code' => $code,
            'valid'            => true,
        ];
    }
}

