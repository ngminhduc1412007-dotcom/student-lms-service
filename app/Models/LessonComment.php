<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class LessonComment (Model bảng lesson_comments - Hỏi đáp Q&A trong bài học)
 */
class LessonComment
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Lấy thông tin bài học kèm course_id và instructor_id để kiểm tra quyền truy cập Q&A
     */
    public function getLessonAccessContext(int $lessonId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT
                 l.`id` AS `lesson_id`,
                 l.`course_id`,
                 l.`title` AS `lesson_title`,
                 c.`instructor_id`
             FROM `lessons` l
             INNER JOIN `courses` c ON c.`id` = l.`course_id`
             WHERE l.`id` = :lesson_id
             LIMIT 1'
        );
        $stmt->execute(['lesson_id' => $lessonId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * Tìm bình luận theo ID
     */
    public function findById(int $commentId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT
                 lc.`id`,
                 lc.`lesson_id`,
                 lc.`user_id`,
                 lc.`parent_id`,
                 lc.`content`,
                 lc.`created_at`,
                 lc.`updated_at`,
                 u.`full_name` AS `user_name`,
                 u.`avatar` AS `user_avatar`,
                 u.`role` AS `user_role`
             FROM `lesson_comments` lc
             INNER JOIN `users` u ON u.`id` = lc.`user_id`
             WHERE lc.`id` = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $commentId]);
        $row = $stmt->fetch();

        return $row ? self::formatRow($row) : null;
    }

    /**
     * Lấy danh sách câu hỏi và câu trả lời theo cấu trúc phân cấp parent_id
     */
    public function getTreeByLessonId(int $lessonId, int $courseInstructorId): array
    {
        $stmt = $this->db->prepare(
            'SELECT
                 lc.`id`,
                 lc.`lesson_id`,
                 lc.`user_id`,
                 lc.`parent_id`,
                 lc.`content`,
                 lc.`created_at`,
                 lc.`updated_at`,
                 u.`full_name` AS `user_name`,
                 u.`avatar` AS `user_avatar`,
                 u.`role` AS `user_role`
             FROM `lesson_comments` lc
             INNER JOIN `users` u ON u.`id` = lc.`user_id`
             WHERE lc.`lesson_id` = :lesson_id
             ORDER BY lc.`created_at` ASC, lc.`id` ASC'
        );
        $stmt->execute(['lesson_id' => $lessonId]);
        $rows = $stmt->fetchAll();

        $nodes = [];
        foreach ($rows as $row) {
            $item                  = self::formatRow($row, $courseInstructorId);
            $item['replies']       = [];
            $nodes[$item['id']]    = $item;
        }

        // Xây dựng cây hỏi - đáp theo parent_id (hỗ trợ đa cấp)
        $tree = [];
        foreach ($nodes as $id => &$node) {
            $parentId = $node['parent_id'];
            if ($parentId !== null && isset($nodes[$parentId])) {
                $nodes[$parentId]['replies'][] = &$node;
            } else {
                $tree[] = &$node;
            }
        }
        unset($node);

        // Sắp xếp câu hỏi gốc mới nhất lên đầu, giữ thứ tự câu trả lời theo thời gian tăng dần
        usort($tree, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']) ?: ($b['id'] <=> $a['id']));

        return [
            'comments'    => $tree,
            'total_count' => count($rows),
        ];
    }

    /**
     * Thêm câu hỏi mới (parent_id = null) hoặc phản hồi (parent_id > 0)
     */
    public function create(int $lessonId, int $userId, string $content, ?int $parentId = null): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO `lesson_comments` (`lesson_id`, `user_id`, `parent_id`, `content`)
             VALUES (:lesson_id, :user_id, :parent_id, :content)'
        );
        $stmt->execute([
            'lesson_id' => $lessonId,
            'user_id'   => $userId,
            'parent_id' => $parentId,
            'content'   => $content,
        ]);

        $newId = (int) $this->db->lastInsertId();
        return $this->findById($newId) ?? [
            'id'        => $newId,
            'lesson_id' => $lessonId,
            'user_id'   => $userId,
            'parent_id' => $parentId,
            'content'   => $content,
        ];
    }

    /**
     * Chuẩn hóa dữ liệu bình luận kèm thông tin người đăng
     */
    private static function formatRow(array $row, ?int $courseInstructorId = null): array
    {
        $userId = (int) $row['user_id'];

        return [
            'id'                   => (int) $row['id'],
            'lesson_id'            => (int) $row['lesson_id'],
            'user_id'              => $userId,
            'parent_id'            => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'content'              => $row['content'],
            'is_course_instructor' => $courseInstructorId !== null && $userId === $courseInstructorId,
            'user'                 => [
                'id'        => $userId,
                'full_name' => $row['user_name'],
                'avatar'    => $row['user_avatar'],
                'role'      => $row['user_role'],
            ],
            'created_at'           => $row['created_at'],
            'updated_at'           => $row['updated_at'],
        ];
    }
}

