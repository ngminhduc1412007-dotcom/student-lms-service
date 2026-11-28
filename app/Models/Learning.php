<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Learning (Model xử lý Phòng học trực tuyến, enrollments và lesson_progress)
 */
class Learning
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Lấy bản ghi ghi danh hợp lệ (active hoặc completed) của học viên cho một khóa học
     */
    public function getEnrollment(int $userId, int $courseId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT *
             FROM `enrollments`
             WHERE `user_id` = :user_id
               AND `course_id` = :course_id
               AND `status` IN ('active', 'completed')
             LIMIT 1"
        );
        $stmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);

        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Lấy danh sách khóa học học viên đã ghi danh kèm progress_pct và last_lesson_id để bấm "Tiếp tục học"
     */
    public function getMyCourses(int $userId): array
    {
        $sql = "SELECT
                    e.`id` AS `enrollment_id`,
                    e.`course_id`,
                    e.`progress_percent`,
                    e.`status` AS `enrollment_status`,
                    e.`enrolled_at`,
                    e.`completed_at`,
                    c.`title`,
                    c.`slug`,
                    c.`short_description`,
                    c.`thumbnail`,
                    c.`level`,
                    c.`language`,
                    c.`duration_minutes`,
                    cat.`name` AS `category_name`,
                    cat.`slug` AS `category_slug`,
                    u.`full_name` AS `instructor_name`,
                    u.`avatar` AS `instructor_avatar`,
                    (
                        SELECT COUNT(l.`id`)
                        FROM `lessons` l
                        WHERE l.`course_id` = c.`id`
                    ) AS `total_lessons_count`,
                    (
                        SELECT COUNT(lp.`id`)
                        FROM `lesson_progress` lp
                        WHERE lp.`user_id` = e.`user_id`
                          AND lp.`course_id` = c.`id`
                          AND lp.`is_completed` = 1
                    ) AS `completed_lessons_count`,
                    COALESCE(
                        (
                            SELECT lp2.`lesson_id`
                            FROM `lesson_progress` lp2
                            WHERE lp2.`user_id` = e.`user_id`
                              AND lp2.`course_id` = c.`id`
                            ORDER BY lp2.`updated_at` DESC, lp2.`id` DESC
                            LIMIT 1
                        ),
                        (
                            SELECT l2.`id`
                            FROM `lessons` l2
                            INNER JOIN `sections` s2 ON s2.`id` = l2.`section_id`
                            WHERE l2.`course_id` = c.`id`
                            ORDER BY s2.`sort_order` ASC, s2.`id` ASC, l2.`sort_order` ASC, l2.`id` ASC
                            LIMIT 1
                        )
                    ) AS `last_lesson_id`
                FROM `enrollments` e
                INNER JOIN `courses` c ON c.`id` = e.`course_id`
                LEFT JOIN `categories` cat ON cat.`id` = c.`category_id`
                LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
                WHERE e.`user_id` = :user_id
                  AND e.`status` IN ('active', 'completed')
                ORDER BY e.`enrolled_at` DESC, e.`id` DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        $rows = $stmt->fetchAll();

        return array_map(static function (array $row): array {
            $progressPct = round((float) ($row['progress_percent'] ?? 0), 2);

            return [
                'enrollment_id'           => (int) $row['enrollment_id'],
                'course_id'               => (int) $row['course_id'],
                'title'                   => $row['title'],
                'slug'                    => $row['slug'],
                'short_description'       => $row['short_description'],
                'thumbnail'               => $row['thumbnail'],
                'level'                   => $row['level'],
                'language'                => $row['language'],
                'duration_minutes'        => (int) $row['duration_minutes'],
                'category_name'           => $row['category_name'],
                'category_slug'           => $row['category_slug'],
                'instructor_name'         => $row['instructor_name'],
                'instructor_avatar'       => $row['instructor_avatar'],
                'progress_pct'            => $progressPct,
                'progress_percent'        => $progressPct,
                'completed_lessons_count' => (int) ($row['completed_lessons_count'] ?? 0),
                'total_lessons_count'     => (int) ($row['total_lessons_count'] ?? 0),
                'last_lesson_id'          => $row['last_lesson_id'] !== null ? (int) $row['last_lesson_id'] : null,
                'status'                  => $row['enrollment_status'],
                'enrolled_at'             => $row['enrolled_at'],
                'completed_at'            => $row['completed_at'],
            ];
        }, $rows);
    }

    /**
     * Lấy đầy đủ dữ liệu phòng học cho học viên đã ghi danh:
     * - Thông tin khóa học & tiến độ tổng thể
     * - Danh sách Chương (sections) và Bài học (lessons) kèm đầy đủ video_url, attachment_path (PDF), content
     * - Trạng thái hoàn thành & vị trí xem (last_position_sec) của từng bài từ lesson_progress
     */
    public function getLearningContent(int $userId, int $courseId, array $enrollment): ?array
    {
        $courseStmt = $this->db->prepare(
            'SELECT
                 c.`id`, c.`title`, c.`slug`, c.`short_description`, c.`thumbnail`,
                 c.`level`, c.`language`, c.`duration_minutes`,
                 u.`id` AS `instructor_id`, u.`full_name` AS `instructor_name`, u.`avatar` AS `instructor_avatar`
             FROM `courses` c
             LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
             WHERE c.`id` = :course_id
             LIMIT 1'
        );
        $courseStmt->execute(['course_id' => $courseId]);
        $course = $courseStmt->fetch();

        if (!$course) {
            return null;
        }

        // 1. Lấy danh sách Chương (sections)
        $sectionStmt = $this->db->prepare(
            'SELECT `id`, `course_id`, `title`, `description`, `sort_order`
             FROM `sections`
             WHERE `course_id` = :course_id
             ORDER BY `sort_order` ASC, `id` ASC'
        );
        $sectionStmt->execute(['course_id' => $courseId]);
        $sectionsRaw = $sectionStmt->fetchAll();

        // 2. Lấy danh sách Bài học (lessons) kết hợp tiến độ học từ lesson_progress
        $lessonStmt = $this->db->prepare(
            'SELECT
                 l.`id`,
                 l.`section_id`,
                 l.`course_id`,
                 l.`title`,
                 l.`slug`,
                 l.`lesson_type`,
                 l.`video_url`,
                 l.`attachment_path`,
                 l.`content`,
                 l.`duration_seconds`,
                 l.`is_preview`,
                 l.`sort_order`,
                 COALESCE(lp.`is_completed`, 0) AS `is_completed`,
                 COALESCE(lp.`watched_seconds`, 0) AS `last_position_sec`,
                 lp.`completed_at`,
                 lp.`updated_at` AS `progress_updated_at`
             FROM `lessons` l
             LEFT JOIN `lesson_progress` lp
                 ON lp.`lesson_id` = l.`id`
                AND lp.`user_id` = :user_id
             WHERE l.`course_id` = :course_id
             ORDER BY l.`sort_order` ASC, l.`id` ASC'
        );
        $lessonStmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);
        $lessonsRaw = $lessonStmt->fetchAll();

        $lessonsBySection = [];
        $totalLessons     = 0;
        $completedLessons = 0;
        $lastLessonId     = null;
        $latestUpdatedAt  = null;
        $firstLessonId    = null;

        foreach ($lessonsRaw as $lesson) {
            $totalLessons++;
            $lessonId    = (int) $lesson['id'];
            $sectionId   = (int) $lesson['section_id'];
            $isCompleted = (int) $lesson['is_completed'];

            if ($firstLessonId === null) {
                $firstLessonId = $lessonId;
            }

            if ($isCompleted === 1) {
                $completedLessons++;
            }

            if (!empty($lesson['progress_updated_at'])) {
                if ($latestUpdatedAt === null || $lesson['progress_updated_at'] > $latestUpdatedAt) {
                    $latestUpdatedAt = $lesson['progress_updated_at'];
                    $lastLessonId    = $lessonId;
                }
            }

            $lessonsBySection[$sectionId][] = [
                'id'                => $lessonId,
                'section_id'        => $sectionId,
                'course_id'         => (int) $lesson['course_id'],
                'title'             => $lesson['title'],
                'slug'              => $lesson['slug'],
                'lesson_type'       => $lesson['lesson_type'],
                'video_url'         => $lesson['video_url'],
                'attachment_path'   => $lesson['attachment_path'],
                'pdf_url'           => $lesson['attachment_path'],
                'content'           => $lesson['content'],
                'duration_seconds'  => (int) $lesson['duration_seconds'],
                'is_preview'        => (int) $lesson['is_preview'],
                'sort_order'        => (int) $lesson['sort_order'],
                'is_completed'      => $isCompleted,
                'last_position_sec' => (int) $lesson['last_position_sec'],
                'completed_at'      => $lesson['completed_at'],
            ];
        }

        $sections = array_map(static function (array $sec) use ($lessonsBySection): array {
            $secId      = (int) $sec['id'];
            $secLessons = $lessonsBySection[$secId] ?? [];

            return [
                'id'            => $secId,
                'course_id'     => (int) $sec['course_id'],
                'title'         => $sec['title'],
                'description'   => $sec['description'],
                'sort_order'    => (int) $sec['sort_order'],
                'lessons_count' => count($secLessons),
                'lessons'       => $secLessons,
            ];
        }, $sectionsRaw);

        $progressPct = round((float) ($enrollment['progress_percent'] ?? 0), 2);

        return [
            'course' => [
                'id'                => (int) $course['id'],
                'title'             => $course['title'],
                'slug'              => $course['slug'],
                'short_description' => $course['short_description'],
                'thumbnail'         => $course['thumbnail'],
                'level'             => $course['level'],
                'language'          => $course['language'],
                'duration_minutes'  => (int) $course['duration_minutes'],
                'instructor'        => [
                    'id'        => (int) $course['instructor_id'],
                    'full_name' => $course['instructor_name'],
                    'avatar'    => $course['instructor_avatar'],
                ],
            ],
            'enrollment' => [
                'id'                      => (int) $enrollment['id'],
                'status'                  => $enrollment['status'],
                'progress_pct'            => $progressPct,
                'progress_percent'        => $progressPct,
                'completed_lessons_count' => $completedLessons,
                'total_lessons_count'     => $totalLessons,
                'last_lesson_id'          => $lastLessonId ?? $firstLessonId,
                'enrolled_at'             => $enrollment['enrolled_at'],
                'completed_at'            => $enrollment['completed_at'],
            ],
            'sections' => $sections,
        ];
    }

    /**
     * Tìm thông tin bài học theo lesson_id
     */
    public function findLessonById(int $lessonId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT `id`, `section_id`, `course_id`, `title`, `duration_seconds`
             FROM `lessons`
             WHERE `id` = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $lessonId]);
        $lesson = $stmt->fetch();

        return $lesson ?: null;
    }

    /**
     * Cập nhật tiến độ bài học bằng INSERT ... ON DUPLICATE KEY UPDATE vào lesson_progress,
     * sau đó tính lại progress_pct = (số bài hoàn thành / tổng số bài) * 100 và cập nhật vào enrollments.
     */
    public function saveLessonProgress(
        int $userId,
        int $courseId,
        int $lessonId,
        int $lastPositionSec,
        int $isCompleted
    ): array {
        $this->db->beginTransaction();

        try {
            // 1. Lưu / cập nhật tiến độ bài học trong lesson_progress
            $upsertSql = 'INSERT INTO `lesson_progress`
                              (`user_id`, `course_id`, `lesson_id`, `is_completed`, `watched_seconds`, `completed_at`)
                          VALUES
                              (:user_id, :course_id, :lesson_id, :is_completed, :watched_seconds, IF(:is_completed_ts = 1, NOW(), NULL))
                          ON DUPLICATE KEY UPDATE
                              `watched_seconds` = VALUES(`watched_seconds`),
                              `is_completed`    = IF(`is_completed` = 1, 1, VALUES(`is_completed`)),
                              `completed_at`    = IF(`completed_at` IS NULL AND VALUES(`is_completed`) = 1, NOW(), `completed_at`),
                              `updated_at`      = CURRENT_TIMESTAMP';

            $upsertStmt = $this->db->prepare($upsertSql);
            $upsertStmt->execute([
                'user_id'         => $userId,
                'course_id'       => $courseId,
                'lesson_id'       => $lessonId,
                'is_completed'    => $isCompleted,
                'watched_seconds' => $lastPositionSec,
                'is_completed_ts' => $isCompleted,
            ]);

            // 2. Đếm tổng số bài học trong khóa học
            $totalStmt = $this->db->prepare('SELECT COUNT(`id`) FROM `lessons` WHERE `course_id` = :course_id');
            $totalStmt->execute(['course_id' => $courseId]);
            $totalLessons = (int) $totalStmt->fetchColumn();

            // 3. Đếm số bài học đã hoàn thành của học viên trong khóa học này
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

            // 4. Tính progress_pct = (số bài hoàn thành / tổng số bài) * 100
            $progressPct = $totalLessons > 0
                ? round(($completedLessons / $totalLessons) * 100, 2)
                : 0.00;
            $progressPct = min(100.00, $progressPct);

            $isCourseCompleted = ($totalLessons > 0 && $completedLessons >= $totalLessons);
            $newStatus         = $isCourseCompleted ? 'completed' : 'active';

            // 5. Cập nhật progress_percent (và status/completed_at nếu đạt 100%) vào bảng enrollments
            $updateEnrollStmt = $this->db->prepare(
                "UPDATE `enrollments`
                 SET `progress_percent` = :progress_percent,
                     `status`           = IF(:is_done = 1, 'completed', `status`),
                     `completed_at`     = IF(:is_done_ts = 1 AND `completed_at` IS NULL, NOW(), `completed_at`)
                 WHERE `user_id` = :user_id
                   AND `course_id` = :course_id"
            );
            $updateEnrollStmt->execute([
                'progress_percent' => $progressPct,
                'is_done'          => $isCourseCompleted ? 1 : 0,
                'is_done_ts'       => $isCourseCompleted ? 1 : 0,
                'user_id'          => $userId,
                'course_id'        => $courseId,
            ]);

            $this->db->commit();

            return [
                'course_id'               => $courseId,
                'lesson_id'               => $lessonId,
                'last_position_sec'       => $lastPositionSec,
                'is_completed'            => $isCompleted,
                'completed_lessons_count' => $completedLessons,
                'total_lessons_count'     => $totalLessons,
                'progress_pct'            => $progressPct,
                'progress_percent'        => $progressPct,
                'enrollment_status'       => $newStatus,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}

