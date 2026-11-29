<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Course (Model bảng courses)
 */
class Course
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Truy vấn động danh sách khóa học đã xuất bản (status = 'published')
     * bằng PDO Prepared Statements theo: q, category, price_type, min_rating, sort, page, limit.
     */
    public function getPublishedCourses(array $filters = []): array
    {
        $where  = ["c.`status` = 'published'"];
        $params = [];

        // 1. Lọc theo từ khóa q (tìm trong title, slug, short_description, description)
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]            = '(c.`title` LIKE :q_title OR c.`slug` LIKE :q_slug OR c.`short_description` LIKE :q_short OR c.`description` LIKE :q_desc)';
            $keyword            = '%' . $q . '%';
            $params['q_title']  = $keyword;
            $params['q_slug']   = $keyword;
            $params['q_short']  = $keyword;
            $params['q_desc']   = $keyword;
        }

        // 2. Lọc theo danh mục (hỗ trợ cả ID số hoặc slug danh mục)
        $category = trim((string) ($filters['category'] ?? $filters['category_id'] ?? ''));
        if ($category !== '') {
            if (ctype_digit($category)) {
                $where[]               = 'c.`category_id` = :category_id';
                $params['category_id'] = (int) $category;
            } else {
                $where[]                 = 'cat.`slug` = :category_slug';
                $params['category_slug'] = $category;
            }
        }

        // 3. Lọc theo loại giá price_type (free / paid) dựa trên giá thực tế COALESCE(discount_price, price)
        $priceType = strtolower(trim((string) ($filters['price_type'] ?? '')));
        if ($priceType === 'free') {
            $where[] = 'COALESCE(c.`discount_price`, c.`price`) <= 0';
        } elseif ($priceType === 'paid') {
            $where[] = 'COALESCE(c.`discount_price`, c.`price`) > 0';
        }

        // 4. Lọc theo điểm đánh giá tối thiểu (min_rating)
        if (isset($filters['min_rating']) && $filters['min_rating'] !== '') {
            $minRating = (float) $filters['min_rating'];
            if ($minRating > 0) {
                $where[]              = 'COALESCE(rv.`avg_rating`, 0) >= :min_rating';
                $params['min_rating'] = $minRating;
            }
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        // 5. Sắp xếp (sort: newest | popular | price_asc | price_desc)
        $sort    = strtolower(trim((string) ($filters['sort'] ?? 'newest')));
        $orderBy = match ($sort) {
            'popular'    => 'COALESCE(en.`students_count`, 0) DESC, COALESCE(rv.`avg_rating`, 0) DESC, c.`id` DESC',
            'price_asc'  => 'COALESCE(c.`discount_price`, c.`price`) ASC, c.`id` DESC',
            'price_desc' => 'COALESCE(c.`discount_price`, c.`price`) DESC, c.`id` DESC',
            default      => 'c.`created_at` DESC, c.`id` DESC', // newest
        };

        // 6. Phân trang (page & limit)
        $page   = max(1, (int) ($filters['page'] ?? 1));
        $limit  = min(50, max(1, (int) ($filters['limit'] ?? 12)));
        $offset = ($page - 1) * $limit;

        $baseJoins = "FROM `courses` c
                      LEFT JOIN `categories` cat ON cat.`id` = c.`category_id`
                      LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
                      LEFT JOIN (
                          SELECT
                              `course_id`,
                              ROUND(AVG(`rating`), 2) AS `avg_rating`,
                              COUNT(`id`) AS `reviews_count`
                          FROM `reviews`
                          WHERE `status` = 'approved'
                          GROUP BY `course_id`
                      ) rv ON rv.`course_id` = c.`id`
                      LEFT JOIN (
                          SELECT
                              `course_id`,
                              COUNT(`id`) AS `students_count`
                          FROM `enrollments`
                          WHERE `status` IN ('active', 'completed')
                          GROUP BY `course_id`
                      ) en ON en.`course_id` = c.`id`";

        // Đếm tổng số bản ghi thỏa điều kiện
        $countSql  = "SELECT COUNT(c.`id`) {$baseJoins} {$whereSql}";
        $countStmt = $this->db->prepare($countSql);
        foreach ($params as $key => $value) {
            $countStmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        // Truy vấn danh sách khóa học theo trang
        $selectSql = "SELECT
                          c.`id`,
                          c.`instructor_id`,
                          c.`category_id`,
                          c.`title`,
                          c.`slug`,
                          c.`short_description`,
                          c.`thumbnail`,
                          c.`preview_video_url`,
                          c.`price`,
                          c.`discount_price`,
                          c.`level`,
                          c.`language`,
                          c.`duration_minutes`,
                          c.`status`,
                          c.`created_at`,
                          c.`updated_at`,
                          cat.`name` AS `category_name`,
                          cat.`slug` AS `category_slug`,
                          u.`full_name` AS `instructor_name`,
                          u.`avatar` AS `instructor_avatar`,
                          COALESCE(rv.`avg_rating`, 0) AS `avg_rating`,
                          COALESCE(rv.`reviews_count`, 0) AS `reviews_count`,
                          COALESCE(en.`students_count`, 0) AS `students_count`
                      {$baseJoins}
                      {$whereSql}
                      ORDER BY {$orderBy}
                      LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($selectSql);
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();

        $courses = array_map(static function (array $row): array {
            $price          = (float) $row['price'];
            $discountPrice  = $row['discount_price'] !== null ? (float) $row['discount_price'] : null;
            $effectivePrice = $discountPrice ?? $price;

            return [
                'id'                => (int) $row['id'],
                'title'             => $row['title'],
                'slug'              => $row['slug'],
                'short_description' => $row['short_description'],
                'thumbnail'         => $row['thumbnail'],
                'preview_video_url' => $row['preview_video_url'],
                'price'             => $price,
                'discount_price'    => $discountPrice,
                'effective_price'   => $effectivePrice,
                'is_free'           => $effectivePrice <= 0,
                'level'             => $row['level'],
                'language'          => $row['language'],
                'duration_minutes'  => (int) $row['duration_minutes'],
                'status'            => $row['status'],
                'avg_rating'        => (float) $row['avg_rating'],
                'reviews_count'     => (int) $row['reviews_count'],
                'students_count'    => (int) $row['students_count'],
                'category_id'       => $row['category_id'] !== null ? (int) $row['category_id'] : null,
                'category_name'     => $row['category_name'],
                'category_slug'     => $row['category_slug'],
                'category'          => $row['category_id'] !== null ? [
                    'id'   => (int) $row['category_id'],
                    'name' => $row['category_name'],
                    'slug' => $row['category_slug'],
                ] : null,
                'instructor_id'     => (int) $row['instructor_id'],
                'instructor_name'   => $row['instructor_name'],
                'instructor_avatar' => $row['instructor_avatar'],
                'instructor'        => [
                    'id'        => (int) $row['instructor_id'],
                    'full_name' => $row['instructor_name'],
                    'avatar'    => $row['instructor_avatar'],
                ],
                'created_at'        => $row['created_at'],
                'updated_at'        => $row['updated_at'],
            ];
        }, $rows);

        return [
            'courses'    => $courses,
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ];
    }

    /**
     * Lấy chi tiết khóa học đã xuất bản theo slug, bao gồm:
     * - Thông tin khóa học & danh mục
     * - Thông tin giảng viên
     * - Điểm sao trung bình (avg_rating) & tổng số học viên
     * - Danh sách Chương (sections) và Bài học (lessons)
     * - Danh sách đánh giá (reviews)
     * - Tự động ẩn video_url của các bài học có is_preview = 0 nếu người dùng chưa ghi danh
     */
    public function getCourseDetailBySlug(string $slug, ?int $currentUserId = null, ?string $currentUserRole = null): ?array
    {
        $sql = "SELECT
                    c.*,
                    cat.`name` AS `category_name`,
                    cat.`slug` AS `category_slug`,
                    u.`full_name` AS `instructor_name`,
                    u.`email` AS `instructor_email`,
                    u.`avatar` AS `instructor_avatar`,
                    u.`bio` AS `instructor_bio`,
                    COALESCE(rv.`avg_rating`, 0) AS `avg_rating`,
                    COALESCE(rv.`reviews_count`, 0) AS `reviews_count`,
                    COALESCE(en.`students_count`, 0) AS `students_count`
                FROM `courses` c
                LEFT JOIN `categories` cat ON cat.`id` = c.`category_id`
                LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
                LEFT JOIN (
                    SELECT
                        `course_id`,
                        ROUND(AVG(`rating`), 2) AS `avg_rating`,
                        COUNT(`id`) AS `reviews_count`
                    FROM `reviews`
                    WHERE `status` = 'approved'
                    GROUP BY `course_id`
                ) rv ON rv.`course_id` = c.`id`
                LEFT JOIN (
                    SELECT
                        `course_id`,
                        COUNT(`id`) AS `students_count`
                    FROM `enrollments`
                    WHERE `status` IN ('active', 'completed')
                    GROUP BY `course_id`
                ) en ON en.`course_id` = c.`id`
                WHERE c.`slug` = :slug
                  AND c.`status` = 'published'
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['slug' => trim($slug)]);
        $course = $stmt->fetch();

        if (!$course) {
            return null;
        }

        $courseId     = (int) $course['id'];
        $instructorId = (int) $course['instructor_id'];

        // 1. Kiểm tra người dùng hiện tại đã ghi danh vào khóa học chưa
        $isEnrolled = false;
        if ($currentUserId !== null && $currentUserId > 0) {
            $isEnrolled = $this->isUserEnrolled($currentUserId, $courseId);
        }

        // Quyền xem toàn bộ video_url: đã ghi danh, hoặc là giảng viên sở hữu khóa học / admin
        $canViewLockedContent = $isEnrolled
            || ($currentUserId !== null && $currentUserId === $instructorId)
            || ($currentUserRole === 'admin');

        // 2. Lấy danh sách Chương (sections) của khóa học
        $sectionStmt = $this->db->prepare(
            'SELECT `id`, `course_id`, `title`, `description`, `sort_order`, `created_at`, `updated_at`
             FROM `sections`
             WHERE `course_id` = :course_id
             ORDER BY `sort_order` ASC, `id` ASC'
        );
        $sectionStmt->execute(['course_id' => $courseId]);
        $sectionsRaw = $sectionStmt->fetchAll();

        // 3. Lấy danh sách Bài học (lessons) của khóa học
        $lessonStmt = $this->db->prepare(
            'SELECT
                 `id`, `section_id`, `course_id`, `title`, `slug`, `lesson_type`,
                 `video_url`, `attachment_path`, `content`, `duration_seconds`,
                 `is_preview`, `sort_order`, `created_at`, `updated_at`
             FROM `lessons`
             WHERE `course_id` = :course_id
             ORDER BY `sort_order` ASC, `id` ASC'
        );
        $lessonStmt->execute(['course_id' => $courseId]);
        $lessonsRaw = $lessonStmt->fetchAll();

        // Nhóm bài học vào từng chương và ẩn video_url nếu is_preview = 0 khi chưa ghi danh
        $lessonsBySection = [];
        $totalLessons     = 0;

        foreach ($lessonsRaw as $lesson) {
            $totalLessons++;
            $sectionId = (int) $lesson['section_id'];
            $isPreview = (int) $lesson['is_preview'];

            // Bắt buộc ẩn video_url (và tài liệu đính kèm) của bài học có is_preview = 0 nếu chưa ghi danh
            $canAccessLesson = ($isPreview === 1) || $canViewLockedContent;

            $lessonsBySection[$sectionId][] = [
                'id'               => (int) $lesson['id'],
                'section_id'       => $sectionId,
                'course_id'        => (int) $lesson['course_id'],
                'title'            => $lesson['title'],
                'slug'             => $lesson['slug'],
                'lesson_type'      => $lesson['lesson_type'],
                'video_url'        => $canAccessLesson ? $lesson['video_url'] : null,
                'attachment_path'  => $canAccessLesson ? $lesson['attachment_path'] : null,
                'content'          => $canAccessLesson ? $lesson['content'] : null,
                'duration_seconds' => (int) $lesson['duration_seconds'],
                'is_preview'       => $isPreview,
                'is_locked'        => !$canAccessLesson,
                'sort_order'       => (int) $lesson['sort_order'],
                'created_at'       => $lesson['created_at'],
                'updated_at'       => $lesson['updated_at'],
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

        // 4. Lấy danh sách Đánh giá (reviews) đã duyệt của khóa học
        $reviewStmt = $this->db->prepare(
            "SELECT
                 r.`id`,
                 r.`course_id`,
                 r.`user_id`,
                 r.`rating`,
                 r.`comment`,
                 r.`created_at`,
                 r.`updated_at`,
                 u.`full_name` AS `user_name`,
                 u.`avatar` AS `user_avatar`
             FROM `reviews` r
             INNER JOIN `users` u ON u.`id` = r.`user_id`
             WHERE r.`course_id` = :course_id
               AND r.`status` = 'approved'
             ORDER BY r.`created_at` DESC, r.`id` DESC"
        );
        $reviewStmt->execute(['course_id' => $courseId]);
        $reviewsRaw = $reviewStmt->fetchAll();

        $reviews = array_map(static function (array $rev): array {
            return [
                'id'         => (int) $rev['id'],
                'course_id'  => (int) $rev['course_id'],
                'user_id'    => (int) $rev['user_id'],
                'rating'     => (int) $rev['rating'],
                'comment'    => $rev['comment'],
                'created_at' => $rev['created_at'],
                'updated_at' => $rev['updated_at'],
                'user'       => [
                    'id'        => (int) $rev['user_id'],
                    'full_name' => $rev['user_name'],
                    'avatar'    => $rev['user_avatar'],
                ],
            ];
        }, $reviewsRaw);

        $price          = (float) $course['price'];
        $discountPrice  = $course['discount_price'] !== null ? (float) $course['discount_price'] : null;
        $effectivePrice = $discountPrice ?? $price;

        return [
            'id'                => $courseId,
            'title'             => $course['title'],
            'slug'              => $course['slug'],
            'short_description' => $course['short_description'],
            'description'       => $course['description'],
            'thumbnail'         => $course['thumbnail'],
            'preview_video_url' => $course['preview_video_url'],
            'price'             => $price,
            'discount_price'    => $discountPrice,
            'effective_price'   => $effectivePrice,
            'is_free'           => $effectivePrice <= 0,
            'level'             => $course['level'],
            'language'          => $course['language'],
            'duration_minutes'  => (int) $course['duration_minutes'],
            'status'            => $course['status'],
            'avg_rating'        => (float) $course['avg_rating'],
            'reviews_count'     => (int) $course['reviews_count'],
            'students_count'    => (int) $course['students_count'],
            'sections_count'    => count($sections),
            'lessons_count'     => $totalLessons,
            'is_enrolled'       => $isEnrolled,
            'category_id'       => $course['category_id'] !== null ? (int) $course['category_id'] : null,
            'category'          => $course['category_id'] !== null ? [
                'id'   => (int) $course['category_id'],
                'name' => $course['category_name'],
                'slug' => $course['category_slug'],
            ] : null,
            'instructor_id'     => $instructorId,
            'instructor'        => [
                'id'        => $instructorId,
                'full_name' => $course['instructor_name'],
                'email'     => $course['instructor_email'],
                'avatar'    => $course['instructor_avatar'],
                'bio'       => $course['instructor_bio'],
            ],
            'sections'          => $sections,
            'reviews'           => $reviews,
            'created_at'        => $course['created_at'],
            'updated_at'        => $course['updated_at'],
        ];
    }

    /**
     * Kiểm tra học viên đã ghi danh vào khóa học (trạng thái active hoặc completed) hay chưa
     */
    public function isUserEnrolled(int $userId, int $courseId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM `enrollments`
             WHERE `user_id` = :user_id
               AND `course_id` = :course_id
               AND `status` IN ('active', 'completed')
             LIMIT 1"
        );
        $stmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);

        return (bool) $stmt->fetchColumn();
    }
}

