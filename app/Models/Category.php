<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Category (Model bảng categories)
 */
class Category
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Lấy danh sách danh mục kèm tổng số khóa học đã xuất bản (status = 'published') trong mỗi danh mục
     */
    public function getAllWithPublishedCourseCount(bool $onlyActive = true): array
    {
        $whereClause = $onlyActive ? "WHERE cat.`status` = 'active'" : '';

        $sql = "SELECT
                    cat.`id`,
                    cat.`parent_id`,
                    cat.`name`,
                    cat.`slug`,
                    cat.`description`,
                    cat.`icon`,
                    cat.`status`,
                    cat.`created_at`,
                    cat.`updated_at`,
                    COUNT(c.`id`) AS `published_courses_count`
                FROM `categories` cat
                LEFT JOIN `courses` c
                    ON c.`category_id` = cat.`id`
                   AND c.`status` = 'published'
                {$whereClause}
                GROUP BY
                    cat.`id`,
                    cat.`parent_id`,
                    cat.`name`,
                    cat.`slug`,
                    cat.`description`,
                    cat.`icon`,
                    cat.`status`,
                    cat.`created_at`,
                    cat.`updated_at`
                ORDER BY cat.`id` ASC";

        $stmt = $this->db->query($sql);
        $rows = $stmt->fetchAll();

        return array_map(static function (array $row): array {
            $count = (int) ($row['published_courses_count'] ?? 0);

            return [
                'id'                      => (int) $row['id'],
                'parent_id'               => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
                'name'                    => $row['name'],
                'slug'                    => $row['slug'],
                'description'             => $row['description'],
                'icon'                    => $row['icon'],
                'status'                  => $row['status'],
                'published_courses_count' => $count,
                'courses_count'           => $count,
                'created_at'              => $row['created_at'],
                'updated_at'              => $row['updated_at'],
            ];
        }, $rows);
    }

    /**
     * Tìm danh mục theo ID
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `categories` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $category = $stmt->fetch();

        return $category ?: null;
    }

    /**
     * Tìm danh mục theo Slug
     */
    public function findBySlug(string $slug): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `categories` WHERE `slug` = :slug LIMIT 1');
        $stmt->execute(['slug' => trim($slug)]);
        $category = $stmt->fetch();

        return $category ?: null;
    }
}

