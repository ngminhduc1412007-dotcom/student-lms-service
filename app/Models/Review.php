<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Review (Model bảng reviews - Đánh giá khóa học)
 */
class Review
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Kiểm tra khóa học có tồn tại hay không
     */
    public function courseExists(int $courseId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM `courses` WHERE `id` = :id AND `status` = 'published' LIMIT 1");
        $stmt->execute(['id' => $courseId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Tìm đánh giá hiện có của một học viên cho một khóa học
     */
    public function findByUserAndCourse(int $userId, int $courseId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT
                 r.`id`,
                 r.`course_id`,
                 r.`user_id`,
                 r.`rating`,
                 r.`comment`,
                 r.`status`,
                 r.`created_at`,
                 r.`updated_at`,
                 u.`full_name` AS `user_name`,
                 u.`avatar` AS `user_avatar`
             FROM `reviews` r
             INNER JOIN `users` u ON u.`id` = r.`user_id`
             WHERE r.`user_id` = :user_id
               AND r.`course_id` = :course_id
             LIMIT 1'
        );
        $stmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);
        $row = $stmt->fetch();

        return $row ? self::formatRow($row) : null;
    }

    /**
     * Lưu hoặc cập nhật đánh giá (ràng buộc 1 học viên chỉ có 1 đánh giá/khóa qua UNIQUE(user_id, course_id))
     *
     * @return array{review: array, is_updated: bool, course_summary: array}
     */
    public function upsert(int $courseId, int $userId, int $rating, ?string $comment): array
    {
        $existing  = $this->findByUserAndCourse($userId, $courseId);
        $isUpdated = ($existing !== null);

        $sql = "INSERT INTO `reviews` (`course_id`, `user_id`, `rating`, `comment`, `status`)
                VALUES (:course_id, :user_id, :rating, :comment, 'approved')
                ON DUPLICATE KEY UPDATE
                    `rating`     = VALUES(`rating`),
                    `comment`    = VALUES(`comment`),
                    `updated_at` = CURRENT_TIMESTAMP";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'course_id' => $courseId,
            'user_id'   => $userId,
            'rating'    => $rating,
            'comment'   => $comment,
        ]);

        $review  = $this->findByUserAndCourse($userId, $courseId);
        $summary = $this->getCourseRatingSummary($courseId);

        return [
            'review'         => $review,
            'is_updated'     => $isUpdated,
            'course_summary' => $summary,
        ];
    }

    /**
     * Tính lại điểm trung bình sao và tổng số đánh giá của khóa học
     */
    public function getCourseRatingSummary(int $courseId): array
    {
        $stmt = $this->db->prepare(
            "SELECT
                 COALESCE(ROUND(AVG(`rating`), 2), 0) AS `avg_rating`,
                 COUNT(`id`) AS `reviews_count`
             FROM `reviews`
             WHERE `course_id` = :course_id
               AND `status` = 'approved'"
        );
        $stmt->execute(['course_id' => $courseId]);
        $row = $stmt->fetch();

        return [
            'course_id'     => $courseId,
            'avg_rating'    => (float) ($row['avg_rating'] ?? 0),
            'reviews_count' => (int) ($row['reviews_count'] ?? 0),
        ];
    }

    /**
     * Chuẩn hóa bản ghi đánh giá
     */
    private static function formatRow(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'course_id'  => (int) $row['course_id'],
            'user_id'    => (int) $row['user_id'],
            'rating'     => (int) $row['rating'],
            'comment'    => $row['comment'],
            'status'     => $row['status'],
            'user'       => [
                'id'        => (int) $row['user_id'],
                'full_name' => $row['user_name'],
                'avatar'    => $row['user_avatar'],
            ],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }
}

