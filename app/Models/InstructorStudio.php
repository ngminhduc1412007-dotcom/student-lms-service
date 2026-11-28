<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class InstructorStudio
 * Model xử lý toàn bộ nghiệp vụ dữ liệu cho Instructor Studio:
 * - CRUD Khóa học, sinh slug tiếng Việt không dấu không trùng, gửi duyệt
 * - CRUD Sections, Lessons, Reorder Lessons, Quizzes, Quiz Questions
 * - Kiểm tra quyền sở hữu (Anti-IDOR), Danh sách học viên & Báo cáo doanh thu
 */
class InstructorStudio
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Chuyển chuỗi tiếng Việt có dấu thành slug ASCII sạch (không dấu, chữ thường, nối bằng '-')
     */
    public static function slugifyVietnamese(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        $vietnameseMap = [
            'a' => ['á', 'à', 'ả', 'ã', 'ạ', 'ă', 'ắ', 'ằ', 'ẳ', 'ẵ', 'ặ', 'â', 'ấ', 'ầ', 'ẩ', 'ẫ', 'ậ'],
            'd' => ['đ'],
            'e' => ['é', 'è', 'ẻ', 'ẽ', 'ẹ', 'ê', 'ế', 'ề', 'ể', 'ễ', 'ệ'],
            'i' => ['í', 'ì', 'ỉ', 'ĩ', 'ị'],
            'o' => ['ó', 'ò', 'ỏ', 'õ', 'ọ', 'ô', 'ố', 'ồ', 'ổ', 'ỗ', 'ộ', 'ơ', 'ớ', 'ờ', 'ở', 'ỡ', 'ợ'],
            'u' => ['ú', 'ù', 'ủ', 'ũ', 'ụ', 'ư', 'ứ', 'ừ', 'ử', 'ữ', 'ự'],
            'y' => ['ý', 'ỳ', 'ỷ', 'ỹ', 'ỵ'],
        ];

        foreach ($vietnameseMap as $ascii => $chars) {
            $text = str_replace($chars, $ascii, $text);
        }

        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        $text = trim($text, '-');

        return $text !== '' ? $text : 'item-' . time();
    }

    /**
     * Sinh slug duy nhất cho bảng courses
     */
    public function generateUniqueCourseSlug(string $title, ?int $excludeCourseId = null): string
    {
        $baseSlug = mb_substr(self::slugifyVietnamese($title), 0, 190);
        $slug     = $baseSlug;
        $counter  = 2;

        while (true) {
            if ($excludeCourseId !== null) {
                $stmt = $this->db->prepare('SELECT 1 FROM `courses` WHERE `slug` = :slug AND `id` != :exclude_id LIMIT 1');
                $stmt->execute(['slug' => $slug, 'exclude_id' => $excludeCourseId]);
            } else {
                $stmt = $this->db->prepare('SELECT 1 FROM `courses` WHERE `slug` = :slug LIMIT 1');
                $stmt->execute(['slug' => $slug]);
            }

            if (!$stmt->fetchColumn()) {
                return $slug;
            }

            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }
    }

    /**
     * Sinh slug duy nhất cho bảng lessons trong cùng một khóa học (UNIQUE course_id, slug)
     */
    public function generateUniqueLessonSlug(int $courseId, string $title, ?int $excludeLessonId = null): string
    {
        $baseSlug = mb_substr(self::slugifyVietnamese($title), 0, 190);
        $slug     = $baseSlug;
        $counter  = 2;

        while (true) {
            if ($excludeLessonId !== null) {
                $stmt = $this->db->prepare(
                    'SELECT 1 FROM `lessons` WHERE `course_id` = :course_id AND `slug` = :slug AND `id` != :exclude_id LIMIT 1'
                );
                $stmt->execute([
                    'course_id'  => $courseId,
                    'slug'       => $slug,
                    'exclude_id' => $excludeLessonId,
                ]);
            } else {
                $stmt = $this->db->prepare(
                    'SELECT 1 FROM `lessons` WHERE `course_id` = :course_id AND `slug` = :slug LIMIT 1'
                );
                $stmt->execute([
                    'course_id' => $courseId,
                    'slug'      => $slug,
                ]);
            }

            if (!$stmt->fetchColumn()) {
                return $slug;
            }

            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }
    }

    // ========================================================================
    // 1. CRUD KHÓA HỌC & GỬI DUYỆT
    // ========================================================================

    public function getInstructorCourses(int $instructorId, ?string $statusFilter = null): array
    {
        $where  = ['c.`instructor_id` = :instructor_id'];
        $params = ['instructor_id' => $instructorId];

        if ($statusFilter !== null && $statusFilter !== '') {
            $where[]          = 'c.`status` = :status';
            $params['status'] = $statusFilter;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $sql = "SELECT
                    c.*,
                    cat.`name` AS `category_name`,
                    (SELECT COUNT(s.`id`) FROM `sections` s WHERE s.`course_id` = c.`id`) AS `sections_count`,
                    (SELECT COUNT(l.`id`) FROM `lessons` l WHERE l.`course_id` = c.`id`) AS `lessons_count`,
                    (SELECT COUNT(e.`id`) FROM `enrollments` e WHERE e.`course_id` = c.`id` AND e.`status` IN ('active', 'completed')) AS `students_count`,
                    (SELECT COALESCE(ROUND(AVG(r.`rating`), 2), 0) FROM `reviews` r WHERE r.`course_id` = c.`id` AND r.`status` = 'approved') AS `avg_rating`
                FROM `courses` c
                LEFT JOIN `categories` cat ON cat.`id` = c.`category_id`
                {$whereSql}
                ORDER BY c.`created_at` DESC, c.`id` DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function findCourseById(int $courseId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `courses` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $courseId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createCourse(array $data): array
    {
        $sql = 'INSERT INTO `courses`
                    (`instructor_id`, `category_id`, `title`, `slug`, `short_description`, `description`,
                     `thumbnail`, `preview_video_url`, `price`, `discount_price`, `level`, `language`, `duration_minutes`, `status`)
                VALUES
                    (:instructor_id, :category_id, :title, :slug, :short_description, :description,
                     :thumbnail, :preview_video_url, :price, :discount_price, :level, :language, :duration_minutes, :status)';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'instructor_id'     => (int) $data['instructor_id'],
            'category_id'       => $data['category_id'],
            'title'             => $data['title'],
            'slug'              => $data['slug'],
            'short_description' => $data['short_description'],
            'description'       => $data['description'],
            'thumbnail'         => $data['thumbnail'],
            'preview_video_url' => $data['preview_video_url'],
            'price'             => (float) $data['price'],
            'discount_price'    => $data['discount_price'],
            'level'             => $data['level'],
            'language'          => $data['language'],
            'duration_minutes'  => (int) ($data['duration_minutes'] ?? 0),
            'status'            => $data['status'] ?? 'draft',
        ]);

        return $this->findCourseById((int) $this->db->lastInsertId()) ?? [];
    }

    public function updateCourse(int $courseId, array $data): array
    {
        $sql = 'UPDATE `courses`
                SET `category_id`       = :category_id,
                    `title`             = :title,
                    `slug`              = :slug,
                    `short_description` = :short_description,
                    `description`       = :description,
                    `thumbnail`         = :thumbnail,
                    `preview_video_url` = :preview_video_url,
                    `price`             = :price,
                    `discount_price`    = :discount_price,
                    `level`             = :level,
                    `language`          = :language,
                    `duration_minutes`  = :duration_minutes
                WHERE `id` = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'category_id'       => $data['category_id'],
            'title'             => $data['title'],
            'slug'              => $data['slug'],
            'short_description' => $data['short_description'],
            'description'       => $data['description'],
            'thumbnail'         => $data['thumbnail'],
            'preview_video_url' => $data['preview_video_url'],
            'price'             => (float) $data['price'],
            'discount_price'    => $data['discount_price'],
            'level'             => $data['level'],
            'language'          => $data['language'],
            'duration_minutes'  => (int) ($data['duration_minutes'] ?? 0),
            'id'                => $courseId,
        ]);

        return $this->findCourseById($courseId) ?? [];
    }

    public function courseHasOrders(int $courseId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM `order_items` WHERE `course_id` = :course_id LIMIT 1');
        $stmt->execute(['course_id' => $courseId]);
        return (bool) $stmt->fetchColumn();
    }

    public function deleteCourse(int $courseId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `courses` WHERE `id` = :id');
        return $stmt->execute(['id' => $courseId]);
    }

    public function updateCourseStatus(int $courseId, string $status): array
    {
        $stmt = $this->db->prepare('UPDATE `courses` SET `status` = :status WHERE `id` = :id');
        $stmt->execute([
            'status' => $status,
            'id'     => $courseId,
        ]);

        return $this->findCourseById($courseId) ?? [];
    }

    // ========================================================================
    // 2. CRUD SECTIONS (CHƯƠNG HỌC)
    // ========================================================================

    public function findSectionWithOwner(int $sectionId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.*, c.`instructor_id`
             FROM `sections` s
             INNER JOIN `courses` c ON c.`id` = s.`course_id`
             WHERE s.`id` = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $sectionId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createSection(int $courseId, string $title, ?string $description, ?int $sortOrder): array
    {
        if ($sortOrder === null) {
            $maxStmt = $this->db->prepare('SELECT COALESCE(MAX(`sort_order`), 0) + 1 FROM `sections` WHERE `course_id` = :course_id');
            $maxStmt->execute(['course_id' => $courseId]);
            $sortOrder = (int) $maxStmt->fetchColumn();
        }

        $stmt = $this->db->prepare(
            'INSERT INTO `sections` (`course_id`, `title`, `description`, `sort_order`)
             VALUES (:course_id, :title, :description, :sort_order)'
        );
        $stmt->execute([
            'course_id'   => $courseId,
            'title'       => $title,
            'description' => $description,
            'sort_order'  => $sortOrder,
        ]);

        return $this->findSectionWithOwner((int) $this->db->lastInsertId()) ?? [];
    }

    public function updateSection(int $sectionId, string $title, ?string $description, int $sortOrder): array
    {
        $stmt = $this->db->prepare(
            'UPDATE `sections`
             SET `title` = :title, `description` = :description, `sort_order` = :sort_order
             WHERE `id` = :id'
        );
        $stmt->execute([
            'title'       => $title,
            'description' => $description,
            'sort_order'  => $sortOrder,
            'id'          => $sectionId,
        ]);

        return $this->findSectionWithOwner($sectionId) ?? [];
    }

    public function deleteSection(int $sectionId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `sections` WHERE `id` = :id');
        return $stmt->execute(['id' => $sectionId]);
    }

    // ========================================================================
    // 3. CRUD LESSONS (BÀI HỌC) & REORDER SORT_ORDER
    // ========================================================================

    public function findLessonWithOwner(int $lessonId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT l.*, c.`instructor_id`
             FROM `lessons` l
             INNER JOIN `courses` c ON c.`id` = l.`course_id`
             WHERE l.`id` = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $lessonId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createLesson(array $data): array
    {
        $sectionId = (int) $data['section_id'];
        $sortOrder = $data['sort_order'];

        if ($sortOrder === null) {
            $maxStmt = $this->db->prepare('SELECT COALESCE(MAX(`sort_order`), 0) + 1 FROM `lessons` WHERE `section_id` = :section_id');
            $maxStmt->execute(['section_id' => $sectionId]);
            $sortOrder = (int) $maxStmt->fetchColumn();
        }

        $sql = 'INSERT INTO `lessons`
                    (`section_id`, `course_id`, `title`, `slug`, `lesson_type`, `video_url`,
                     `attachment_path`, `content`, `duration_seconds`, `is_preview`, `sort_order`)
                VALUES
                    (:section_id, :course_id, :title, :slug, :lesson_type, :video_url,
                     :attachment_path, :content, :duration_seconds, :is_preview, :sort_order)';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'section_id'       => $sectionId,
            'course_id'        => (int) $data['course_id'],
            'title'            => $data['title'],
            'slug'             => $data['slug'],
            'lesson_type'      => $data['lesson_type'],
            'video_url'        => $data['video_url'],
            'attachment_path'  => $data['attachment_path'],
            'content'          => $data['content'],
            'duration_seconds' => (int) ($data['duration_seconds'] ?? 0),
            'is_preview'       => (int) ($data['is_preview'] ?? 0),
            'sort_order'       => (int) $sortOrder,
        ]);

        return $this->findLessonWithOwner((int) $this->db->lastInsertId()) ?? [];
    }

    public function updateLesson(int $lessonId, array $data): array
    {
        $sql = 'UPDATE `lessons`
                SET `section_id`       = :section_id,
                    `title`            = :title,
                    `slug`             = :slug,
                    `lesson_type`      = :lesson_type,
                    `video_url`        = :video_url,
                    `attachment_path`  = :attachment_path,
                    `content`          = :content,
                    `duration_seconds` = :duration_seconds,
                    `is_preview`       = :is_preview,
                    `sort_order`       = :sort_order
                WHERE `id` = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'section_id'       => (int) $data['section_id'],
            'title'            => $data['title'],
            'slug'             => $data['slug'],
            'lesson_type'      => $data['lesson_type'],
            'video_url'        => $data['video_url'],
            'attachment_path'  => $data['attachment_path'],
            'content'          => $data['content'],
            'duration_seconds' => (int) ($data['duration_seconds'] ?? 0),
            'is_preview'       => (int) ($data['is_preview'] ?? 0),
            'sort_order'       => (int) $data['sort_order'],
            'id'               => $lessonId,
        ]);

        return $this->findLessonWithOwner($lessonId) ?? [];
    }

    public function deleteLesson(int $lessonId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `lessons` WHERE `id` = :id');
        return $stmt->execute(['id' => $lessonId]);
    }

    /**
     * Lấy danh sách lesson cùng instructor_id để kiểm tra quyền sở hữu hàng loạt trước khi reorder
     */
    public function getLessonsWithOwnerByIds(array $lessonIds): array
    {
        if (empty($lessonIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($lessonIds), '?'));
        $stmt         = $this->db->prepare(
            "SELECT l.`id`, l.`course_id`, l.`section_id`, c.`instructor_id`
             FROM `lessons` l
             INNER JOIN `courses` c ON c.`id` = l.`course_id`
             WHERE l.`id` IN ({$placeholders})"
        );
        $stmt->execute($lessonIds);

        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    /**
     * Cập nhật hàng loạt sort_order (và section_id nếu di chuyển chương) trong một Transaction
     */
    public function reorderLessons(array $items): int
    {
        $this->db->beginTransaction();

        try {
            $updated = 0;
            $stmtWithSection = $this->db->prepare(
                'UPDATE `lessons` SET `sort_order` = :sort_order, `section_id` = :section_id WHERE `id` = :id'
            );
            $stmtOrderOnly = $this->db->prepare(
                'UPDATE `lessons` SET `sort_order` = :sort_order WHERE `id` = :id'
            );

            foreach ($items as $item) {
                if (isset($item['section_id']) && $item['section_id'] !== null) {
                    $stmtWithSection->execute([
                        'sort_order' => (int) $item['sort_order'],
                        'section_id' => (int) $item['section_id'],
                        'id'         => (int) $item['id'],
                    ]);
                } else {
                    $stmtOrderOnly->execute([
                        'sort_order' => (int) $item['sort_order'],
                        'id'         => (int) $item['id'],
                    ]);
                }
                $updated++;
            }

            $this->db->commit();
            return $updated;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    // ========================================================================
    // 4. CRUD QUIZZES & QUIZ_QUESTIONS
    // ========================================================================

    public function findQuizWithOwner(int $quizId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT q.*, c.`instructor_id`
             FROM `quizzes` q
             INNER JOIN `courses` c ON c.`id` = q.`course_id`
             WHERE q.`id` = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $quizId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createQuiz(array $data): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO `quizzes`
                 (`course_id`, `lesson_id`, `title`, `description`, `time_limit_minutes`, `pass_percentage`, `max_attempts`)
             VALUES
                 (:course_id, :lesson_id, :title, :description, :time_limit_minutes, :pass_percentage, :max_attempts)'
        );
        $stmt->execute([
            'course_id'          => (int) $data['course_id'],
            'lesson_id'          => $data['lesson_id'],
            'title'              => $data['title'],
            'description'        => $data['description'],
            'time_limit_minutes' => $data['time_limit_minutes'],
            'pass_percentage'    => (float) $data['pass_percentage'],
            'max_attempts'       => $data['max_attempts'],
        ]);

        return $this->findQuizWithOwner((int) $this->db->lastInsertId()) ?? [];
    }

    public function updateQuiz(int $quizId, array $data): array
    {
        $stmt = $this->db->prepare(
            'UPDATE `quizzes`
             SET `lesson_id`          = :lesson_id,
                 `title`              = :title,
                 `description`        = :description,
                 `time_limit_minutes` = :time_limit_minutes,
                 `pass_percentage`    = :pass_percentage,
                 `max_attempts`       = :max_attempts
             WHERE `id` = :id'
        );
        $stmt->execute([
            'lesson_id'          => $data['lesson_id'],
            'title'              => $data['title'],
            'description'        => $data['description'],
            'time_limit_minutes' => $data['time_limit_minutes'],
            'pass_percentage'    => (float) $data['pass_percentage'],
            'max_attempts'       => $data['max_attempts'],
            'id'                 => $quizId,
        ]);

        return $this->findQuizWithOwner($quizId) ?? [];
    }

    public function deleteQuiz(int $quizId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `quizzes` WHERE `id` = :id');
        return $stmt->execute(['id' => $quizId]);
    }

    public function findQuizQuestionWithOwner(int $questionId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT qq.*, q.`course_id`, c.`instructor_id`
             FROM `quiz_questions` qq
             INNER JOIN `quizzes` q ON q.`id` = qq.`quiz_id`
             INNER JOIN `courses` c ON c.`id` = q.`course_id`
             WHERE qq.`id` = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $questionId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createQuizQuestion(array $data): array
    {
        $quizId    = (int) $data['quiz_id'];
        $sortOrder = $data['sort_order'];

        if ($sortOrder === null) {
            $maxStmt = $this->db->prepare('SELECT COALESCE(MAX(`sort_order`), 0) + 1 FROM `quiz_questions` WHERE `quiz_id` = :quiz_id');
            $maxStmt->execute(['quiz_id' => $quizId]);
            $sortOrder = (int) $maxStmt->fetchColumn();
        }

        $stmt = $this->db->prepare(
            'INSERT INTO `quiz_questions`
                 (`quiz_id`, `question_text`, `question_type`, `options_json`, `correct_answer`, `explanation`, `points`, `sort_order`)
             VALUES
                 (:quiz_id, :question_text, :question_type, :options_json, :correct_answer, :explanation, :points, :sort_order)'
        );
        $stmt->execute([
            'quiz_id'        => $quizId,
            'question_text'  => $data['question_text'],
            'question_type'  => $data['question_type'],
            'options_json'   => json_encode($data['options'], JSON_UNESCAPED_UNICODE),
            'correct_answer' => $data['correct_answer'],
            'explanation'    => $data['explanation'],
            'points'         => (float) $data['points'],
            'sort_order'     => (int) $sortOrder,
        ]);

        return $this->findQuizQuestionWithOwner((int) $this->db->lastInsertId()) ?? [];
    }

    public function updateQuizQuestion(int $questionId, array $data): array
    {
        $stmt = $this->db->prepare(
            'UPDATE `quiz_questions`
             SET `question_text`  = :question_text,
                 `question_type`  = :question_type,
                 `options_json`   = :options_json,
                 `correct_answer` = :correct_answer,
                 `explanation`    = :explanation,
                 `points`         = :points,
                 `sort_order`     = :sort_order
             WHERE `id` = :id'
        );
        $stmt->execute([
            'question_text'  => $data['question_text'],
            'question_type'  => $data['question_type'],
            'options_json'   => json_encode($data['options'], JSON_UNESCAPED_UNICODE),
            'correct_answer' => $data['correct_answer'],
            'explanation'    => $data['explanation'],
            'points'         => (float) $data['points'],
            'sort_order'     => (int) $data['sort_order'],
            'id'             => $questionId,
        ]);

        return $this->findQuizQuestionWithOwner($questionId) ?? [];
    }

    public function deleteQuizQuestion(int $questionId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `quiz_questions` WHERE `id` = :id');
        return $stmt->execute(['id' => $questionId]);
    }

    // ========================================================================
    // 5. DANH SÁCH HỌC VIÊN & DOANH THU THEO KHÓA HỌC
    // ========================================================================

    /**
     * Lấy danh sách học viên ghi danh vào khóa học kèm % tiến độ học
     */
    public function getCourseStudents(int $courseId): array
    {
        $sql = "SELECT
                    e.`id` AS `enrollment_id`,
                    e.`user_id`,
                    e.`progress_percent`,
                    e.`status`,
                    e.`enrolled_at`,
                    e.`completed_at`,
                    u.`full_name`,
                    u.`email`,
                    u.`phone`,
                    u.`avatar`,
                    (SELECT COUNT(l.`id`) FROM `lessons` l WHERE l.`course_id` = e.`course_id`) AS `total_lessons_count`,
                    (SELECT COUNT(lp.`id`) FROM `lesson_progress` lp WHERE lp.`user_id` = e.`user_id` AND lp.`course_id` = e.`course_id` AND lp.`is_completed` = 1) AS `completed_lessons_count`
                FROM `enrollments` e
                INNER JOIN `users` u ON u.`id` = e.`user_id`
                WHERE e.`course_id` = :course_id
                  AND e.`status` IN ('active', 'completed')
                ORDER BY e.`enrolled_at` DESC, e.`id` DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['course_id' => $courseId]);
        $rows = $stmt->fetchAll();

        return array_map(static function (array $row): array {
            $progressPct = round((float) ($row['progress_percent'] ?? 0), 2);

            return [
                'enrollment_id'           => (int) $row['enrollment_id'],
                'user_id'                 => (int) $row['user_id'],
                'full_name'               => $row['full_name'],
                'email'                   => $row['email'],
                'phone'                   => $row['phone'],
                'avatar'                  => $row['avatar'],
                'progress_pct'            => $progressPct,
                'progress_percent'        => $progressPct,
                'completed_lessons_count' => (int) ($row['completed_lessons_count'] ?? 0),
                'total_lessons_count'     => (int) ($row['total_lessons_count'] ?? 0),
                'status'                  => $row['status'],
                'enrolled_at'             => $row['enrolled_at'],
                'completed_at'            => $row['completed_at'],
            ];
        }, $rows);
    }

    /**
     * Tính tổng doanh thu theo từng khóa học từ các đơn hàng đã thanh toán (payment_status = 'paid')
     */
    public function getInstructorRevenue(int $instructorId): array
    {
        try {
            $sql = "SELECT
                        c.`id` AS `course_id`,
                        c.`title`,
                        c.`slug`,
                        c.`status`,
                        c.`price`,
                        c.`discount_price`,
                        COUNT(DISTINCT CASE WHEN o.`payment_status` = 'paid' THEN oi.`id` END) AS `sold_count`,
                        COALESCE(SUM(CASE WHEN o.`payment_status` = 'paid' THEN oi.`price_at_purchase` ELSE 0 END), 0) AS `total_revenue`
                    FROM `courses` c
                    LEFT JOIN `order_items` oi ON oi.`course_id` = c.`id`
                    LEFT JOIN `orders` o ON o.`id` = oi.`order_id`
                    WHERE c.`instructor_id` = :instructor_id
                    GROUP BY c.`id`, c.`title`, c.`slug`, c.`status`, c.`price`, c.`discount_price`
                    ORDER BY `total_revenue` DESC, c.`id` DESC";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(['instructor_id' => $instructorId]);
            $rows = $stmt->fetchAll();
        } catch (PDOException) {
            // Tương thích dự phòng nếu cột tên là price thay vì price_at_purchase
            $sql = "SELECT
                        c.`id` AS `course_id`,
                        c.`title`,
                        c.`slug`,
                        c.`status`,
                        c.`price`,
                        c.`discount_price`,
                        COUNT(DISTINCT CASE WHEN o.`payment_status` = 'paid' THEN oi.`id` END) AS `sold_count`,
                        COALESCE(SUM(CASE WHEN o.`payment_status` = 'paid' THEN oi.`price` ELSE 0 END), 0) AS `total_revenue`
                    FROM `courses` c
                    LEFT JOIN `order_items` oi ON oi.`course_id` = c.`id`
                    LEFT JOIN `orders` o ON o.`id` = oi.`order_id`
                    WHERE c.`instructor_id` = :instructor_id
                    GROUP BY c.`id`, c.`title`, c.`slug`, c.`status`, c.`price`, c.`discount_price`
                    ORDER BY `total_revenue` DESC, c.`id` DESC";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(['instructor_id' => $instructorId]);
            $rows = $stmt->fetchAll();
        }

        $grandTotalRevenue = 0.0;
        $totalCoursesSold  = 0;

        $courses = array_map(static function (array $row) use (&$grandTotalRevenue, &$totalCoursesSold): array {
            $rev  = round((float) ($row['total_revenue'] ?? 0), 2);
            $sold = (int) ($row['sold_count'] ?? 0);

            $grandTotalRevenue += $rev;
            $totalCoursesSold  += $sold;

            return [
                'course_id'      => (int) $row['course_id'],
                'title'          => $row['title'],
                'slug'           => $row['slug'],
                'status'         => $row['status'],
                'price'          => (float) $row['price'],
                'discount_price' => $row['discount_price'] !== null ? (float) $row['discount_price'] : null,
                'sold_count'     => $sold,
                'total_revenue'  => $rev,
            ];
        }, $rows);

        return [
            'summary' => [
                'total_revenue'      => round($grandTotalRevenue, 2),
                'total_courses_sold' => $totalCoursesSold,
                'total_courses'      => count($courses),
            ],
            'courses' => $courses,
        ];
    }
}

