<?php

require_once dirname(__DIR__) . '/Core/Database.php';
require_once __DIR__ . '/InstructorStudio.php';
require_once __DIR__ . '/Coupon.php';

/**
 * Class AdminDashboard
 * Model xử lý dữ liệu cho Admin Dashboard:
 * - Thống kê doanh thu 6–12 tháng, học viên mới, khóa học đang bán, top khóa bán chạy
 * - Quản lý & duyệt khóa học
 * - Quản lý, tìm kiếm, khóa/mở và nâng quyền người dùng
 * - CRUD Danh mục, CRUD Mã giảm giá, Quản lý đơn hàng
 */
class AdminDashboard
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    // ========================================================================
    // 1. THỐNG KÊ TỔNG QUAN & DOANH THU 6–12 THÁNG
    // ========================================================================

    public function getStats(int $months = 12): array
    {
        $months    = min(12, max(6, $months));
        $startDate = date('Y-m-01 00:00:00', strtotime('-' . ($months - 1) . ' months'));

        // 1. Tổng hợp doanh thu theo tháng (GROUP BY DATE_FORMAT(created_at, '%Y-%m'))
        $revStmt = $this->db->prepare(
            "SELECT
                 DATE_FORMAT(`created_at`, '%Y-%m') AS `month`,
                 COUNT(`id`) AS `orders_count`,
                 COALESCE(SUM(`final_amount`), 0) AS `revenue`
             FROM `orders`
             WHERE `payment_status` = 'paid'
               AND `created_at` >= :start_date
             GROUP BY DATE_FORMAT(`created_at`, '%Y-%m')
             ORDER BY `month` ASC"
        );
        $revStmt->execute(['start_date' => $startDate]);
        $revMap = [];
        foreach ($revStmt->fetchAll() as $row) {
            $revMap[$row['month']] = [
                'orders_count' => (int) $row['orders_count'],
                'revenue'      => round((float) $row['revenue'], 2),
            ];
        }

        // 2. Học viên mới theo từng tháng trong khoảng thời gian thống kê
        $stuStmt = $this->db->prepare(
            "SELECT
                 DATE_FORMAT(`created_at`, '%Y-%m') AS `month`,
                 COUNT(`id`) AS `new_students`
             FROM `users`
             WHERE `role` = 'student'
               AND `created_at` >= :start_date
             GROUP BY DATE_FORMAT(`created_at`, '%Y-%m')
             ORDER BY `month` ASC"
        );
        $stuStmt->execute(['start_date' => $startDate]);
        $stuMap = [];
        foreach ($stuStmt->fetchAll() as $row) {
            $stuMap[$row['month']] = (int) $row['new_students'];
        }

        // Đảm bảo đủ N tháng liên tục (điền 0 cho những tháng không có giao dịch)
        $monthlyRevenue = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $m = date('Y-m', strtotime("-{$i} months"));
            $monthlyRevenue[] = [
                'month'        => $m,
                'revenue'      => $revMap[$m]['revenue'] ?? 0.0,
                'orders_count' => $revMap[$m]['orders_count'] ?? 0,
                'new_students' => $stuMap[$m] ?? 0,
            ];
        }

        // 3. Các chỉ số KPI tổng quan
        $totalRevenue = (float) $this->db->query(
            "SELECT COALESCE(SUM(`final_amount`), 0) FROM `orders` WHERE `payment_status` = 'paid'"
        )->fetchColumn();

        $totalPaidOrders = (int) $this->db->query(
            "SELECT COUNT(`id`) FROM `orders` WHERE `payment_status` = 'paid'"
        )->fetchColumn();

        $pendingOrders = (int) $this->db->query(
            "SELECT COUNT(`id`) FROM `orders` WHERE `payment_status` = 'pending'"
        )->fetchColumn();

        $totalStudents = (int) $this->db->query(
            "SELECT COUNT(`id`) FROM `users` WHERE `role` = 'student'"
        )->fetchColumn();

        $newStudentsLast30Days = (int) $this->db->query(
            "SELECT COUNT(`id`) FROM `users`
             WHERE `role` = 'student'
               AND `created_at` >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
        )->fetchColumn();

        $publishedCoursesCount = (int) $this->db->query(
            "SELECT COUNT(`id`) FROM `courses` WHERE `status` = 'published'"
        )->fetchColumn();

        $pendingCoursesCount = (int) $this->db->query(
            "SELECT COUNT(`id`) FROM `courses` WHERE `status` = 'pending'"
        )->fetchColumn();

        // 4. Top khóa học bán chạy nhất
        try {
            $topSql = "SELECT
                           c.`id`,
                           c.`title`,
                           c.`slug`,
                           c.`thumbnail`,
                           c.`price`,
                           c.`discount_price`,
                           u.`full_name` AS `instructor_name`,
                           COUNT(oi.`id`) AS `sold_count`,
                           COALESCE(SUM(oi.`price_at_purchase`), 0) AS `total_revenue`
                       FROM `courses` c
                       INNER JOIN `order_items` oi ON oi.`course_id` = c.`id`
                       INNER JOIN `orders` o ON o.`id` = oi.`order_id` AND o.`payment_status` = 'paid'
                       LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
                       GROUP BY c.`id`, c.`title`, c.`slug`, c.`thumbnail`, c.`price`, c.`discount_price`, u.`full_name`
                       ORDER BY `sold_count` DESC, `total_revenue` DESC
                       LIMIT 10";
            $topRows = $this->db->query($topSql)->fetchAll();
        } catch (PDOException) {
            $topSql = "SELECT
                           c.`id`,
                           c.`title`,
                           c.`slug`,
                           c.`thumbnail`,
                           c.`price`,
                           c.`discount_price`,
                           u.`full_name` AS `instructor_name`,
                           COUNT(oi.`id`) AS `sold_count`,
                           COALESCE(SUM(oi.`price`), 0) AS `total_revenue`
                       FROM `courses` c
                       INNER JOIN `order_items` oi ON oi.`course_id` = c.`id`
                       INNER JOIN `orders` o ON o.`id` = oi.`order_id` AND o.`payment_status` = 'paid'
                       LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
                       GROUP BY c.`id`, c.`title`, c.`slug`, c.`thumbnail`, c.`price`, c.`discount_price`, u.`full_name`
                       ORDER BY `sold_count` DESC, `total_revenue` DESC
                       LIMIT 10";
            $topRows = $this->db->query($topSql)->fetchAll();
        }

        $topCourses = array_map(static function (array $row): array {
            return [
                'id'              => (int) $row['id'],
                'title'           => $row['title'],
                'slug'            => $row['slug'],
                'thumbnail'       => $row['thumbnail'],
                'price'           => (float) $row['price'],
                'discount_price'  => $row['discount_price'] !== null ? (float) $row['discount_price'] : null,
                'instructor_name' => $row['instructor_name'],
                'sold_count'      => (int) $row['sold_count'],
                'total_revenue'   => round((float) $row['total_revenue'], 2),
            ];
        }, $topRows);

        return [
            'overview' => [
                'total_revenue'            => round($totalRevenue, 2),
                'total_paid_orders'        => $totalPaidOrders,
                'pending_orders'           => $pendingOrders,
                'total_students'           => $totalStudents,
                'new_students_last_30_days' => $newStudentsLast30Days,
                'published_courses_count'  => $publishedCoursesCount,
                'pending_courses_count'    => $pendingCoursesCount,
            ],
            'months_range'    => $months,
            'monthly_revenue' => $monthlyRevenue,
            'top_courses'     => $topCourses,
        ];
    }

    // ========================================================================
    // 2. QUẢN LÝ & DUYỆT KHÓA HỌC
    // ========================================================================

    public function getCourses(array $filters = []): array
    {
        $where  = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]           = '(c.`title` LIKE :q_title OR u.`full_name` LIKE :q_inst)';
            $params['q_title'] = '%' . $q . '%';
            $params['q_inst']  = '%' . $q . '%';
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[]          = 'c.`status` = :status';
            $params['status'] = $status;
        }

        if (!empty($filters['category_id']) && is_numeric($filters['category_id'])) {
            $where[]               = 'c.`category_id` = :category_id';
            $params['category_id'] = (int) $filters['category_id'];
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        $page     = max(1, (int) ($filters['page'] ?? 1));
        $limit    = min(50, max(1, (int) ($filters['limit'] ?? 15)));
        $offset   = ($page - 1) * $limit;

        $countStmt = $this->db->prepare(
            "SELECT COUNT(c.`id`)
             FROM `courses` c
             LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
             {$whereSql}"
        );
        foreach ($params as $k => $v) {
            $countStmt->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT
                    c.*,
                    cat.`name` AS `category_name`,
                    u.`full_name` AS `instructor_name`,
                    u.`email` AS `instructor_email`,
                    (SELECT COUNT(l.`id`) FROM `lessons` l WHERE l.`course_id` = c.`id`) AS `lessons_count`,
                    (SELECT COUNT(e.`id`) FROM `enrollments` e WHERE e.`course_id` = c.`id` AND e.`status` IN ('active', 'completed')) AS `students_count`
                FROM `courses` c
                LEFT JOIN `categories` cat ON cat.`id` = c.`category_id`
                LEFT JOIN `users` u ON u.`id` = c.`instructor_id`
                {$whereSql}
                ORDER BY FIELD(c.`status`, 'pending', 'draft', 'published', 'rejected', 'hidden', 'archived'), c.`created_at` DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'courses'    => $stmt->fetchAll(),
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function updateCourseStatus(int $courseId, string $status): ?array
    {
        $checkStmt = $this->db->prepare('SELECT * FROM `courses` WHERE `id` = :id LIMIT 1');
        $checkStmt->execute(['id' => $courseId]);
        if (!$checkStmt->fetch()) {
            return null;
        }

        try {
            $stmt = $this->db->prepare('UPDATE `courses` SET `status` = :status WHERE `id` = :id');
            $stmt->execute(['status' => $status, 'id' => $courseId]);
        } catch (PDOException) {
            // Dự phòng nếu ENUM cũ chỉ có draft/pending/published/archived
            $fallbackStatus = match ($status) {
                'rejected' => 'draft',
                'hidden'   => 'archived',
                default    => $status,
            };
            $stmt = $this->db->prepare('UPDATE `courses` SET `status` = :status WHERE `id` = :id');
            $stmt->execute(['status' => $fallbackStatus, 'id' => $courseId]);
        }

        $fetchStmt = $this->db->prepare('SELECT * FROM `courses` WHERE `id` = :id LIMIT 1');
        $fetchStmt->execute(['id' => $courseId]);
        $updated = $fetchStmt->fetch();

        return $updated ?: null;
    }

    // ========================================================================
    // 3. QUẢN LÝ NGƯỜI DÙNG (TÌM KIẾM, KHÓA/MỞ, NÂNG QUYỀN)
    // ========================================================================

    public function getUsers(array $filters = []): array
    {
        $where  = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]           = '(`full_name` LIKE :q_name OR `email` LIKE :q_email OR `phone` LIKE :q_phone)';
            $keyword           = '%' . $q . '%';
            $params['q_name']  = $keyword;
            $params['q_email'] = $keyword;
            $params['q_phone'] = $keyword;
        }

        $role = trim((string) ($filters['role'] ?? ''));
        if ($role !== '') {
            $where[]        = '`role` = :role';
            $params['role'] = $role;
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $activeFlag          = (int) $filters['is_active'] === 1 ? 1 : 0;
            $where[]             = '`is_active` = :is_active';
            $params['is_active'] = $activeFlag;
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        $page     = max(1, (int) ($filters['page'] ?? 1));
        $limit    = min(50, max(1, (int) ($filters['limit'] ?? 15)));
        $offset   = ($page - 1) * $limit;

        $countStmt = $this->db->prepare("SELECT COUNT(`id`) FROM `users` {$whereSql}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->db->prepare(
            "SELECT `id`, `full_name`, `email`, `phone`, `avatar`, `role`, `status`, `is_active`, `verified_at`, `created_at`, `updated_at`
             FROM `users`
             {$whereSql}
             ORDER BY `created_at` DESC, `id` DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'users'      => $stmt->fetchAll(),
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function updateUserAdminFields(int $userId, ?int $isActive, ?string $role): ?array
    {
        $checkStmt = $this->db->prepare('SELECT * FROM `users` WHERE `id` = :id LIMIT 1');
        $checkStmt->execute(['id' => $userId]);
        $existing = $checkStmt->fetch();

        if (!$existing) {
            return null;
        }

        $newIsActive = $isActive !== null ? $isActive : (int) ($existing['is_active'] ?? 1);
        $newStatus   = $isActive !== null
            ? ($isActive === 1 ? 'active' : 'banned')
            : (string) $existing['status'];
        $newRole     = $role ?? (string) $existing['role'];

        try {
            $stmt = $this->db->prepare(
                'UPDATE `users` SET `is_active` = :is_active, `status` = :status, `role` = :role WHERE `id` = :id'
            );
            $stmt->execute([
                'is_active' => $newIsActive,
                'status'    => $newStatus,
                'role'      => $newRole,
                'id'        => $userId,
            ]);
        } catch (PDOException) {
            $stmt = $this->db->prepare(
                'UPDATE `users` SET `status` = :status, `role` = :role WHERE `id` = :id'
            );
            $stmt->execute([
                'status' => $newStatus,
                'role'   => $newRole,
                'id'     => $userId,
            ]);
        }

        $fetchStmt = $this->db->prepare(
            'SELECT `id`, `full_name`, `email`, `phone`, `avatar`, `role`, `status`, `is_active`, `verified_at`, `created_at`, `updated_at`
             FROM `users`
             WHERE `id` = :id
             LIMIT 1'
        );
        $fetchStmt->execute(['id' => $userId]);
        $updated = $fetchStmt->fetch();

        return $updated ?: null;
    }

    // ========================================================================
    // 4. CRUD DANH MỤC (CATEGORIES)
    // ========================================================================

    public function generateUniqueCategorySlug(string $name, ?int $excludeId = null): string
    {
        $baseSlug = mb_substr(InstructorStudio::slugifyVietnamese($name), 0, 100);
        $slug     = $baseSlug;
        $counter  = 2;

        while (true) {
            if ($excludeId !== null) {
                $stmt = $this->db->prepare('SELECT 1 FROM `categories` WHERE `slug` = :slug AND `id` != :exclude_id LIMIT 1');
                $stmt->execute(['slug' => $slug, 'exclude_id' => $excludeId]);
            } else {
                $stmt = $this->db->prepare('SELECT 1 FROM `categories` WHERE `slug` = :slug LIMIT 1');
                $stmt->execute(['slug' => $slug]);
            }

            if (!$stmt->fetchColumn()) {
                return $slug;
            }

            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }
    }

    public function getAllCategories(): array
    {
        $sql = 'SELECT
                    cat.*,
                    COUNT(c.`id`) AS `courses_count`
                FROM `categories` cat
                LEFT JOIN `courses` c ON c.`category_id` = cat.`id`
                GROUP BY cat.`id`
                ORDER BY cat.`id` ASC';

        return $this->db->query($sql)->fetchAll();
    }

    public function findCategoryById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `categories` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createCategory(array $data): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO `categories` (`parent_id`, `name`, `slug`, `description`, `icon`, `status`)
             VALUES (:parent_id, :name, :slug, :description, :icon, :status)'
        );
        $stmt->execute([
            'parent_id'   => $data['parent_id'],
            'name'        => $data['name'],
            'slug'        => $data['slug'],
            'description' => $data['description'],
            'icon'        => $data['icon'],
            'status'      => $data['status'] ?? 'active',
        ]);

        return $this->findCategoryById((int) $this->db->lastInsertId()) ?? [];
    }

    public function updateCategory(int $id, array $data): array
    {
        $stmt = $this->db->prepare(
            'UPDATE `categories`
             SET `parent_id` = :parent_id, `name` = :name, `slug` = :slug,
                 `description` = :description, `icon` = :icon, `status` = :status
             WHERE `id` = :id'
        );
        $stmt->execute([
            'parent_id'   => $data['parent_id'],
            'name'        => $data['name'],
            'slug'        => $data['slug'],
            'description' => $data['description'],
            'icon'        => $data['icon'],
            'status'      => $data['status'],
            'id'          => $id,
        ]);

        return $this->findCategoryById($id) ?? [];
    }

    public function deleteCategory(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `categories` WHERE `id` = :id');
        return $stmt->execute(['id' => $id]);
    }

    // ========================================================================
    // 5. CRUD MÃ GIẢM GIÁ (COUPONS)
    // ========================================================================

    public function getAllCoupons(): array
    {
        $rows = $this->db->query('SELECT * FROM `coupons` ORDER BY `created_at` DESC, `id` DESC')->fetchAll();
        return array_map([Coupon::class, 'format'], $rows);
    }

    public function findCouponById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `coupons` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function couponCodeExists(string $code, ?int $excludeId = null): bool
    {
        if ($excludeId !== null) {
            $stmt = $this->db->prepare('SELECT 1 FROM `coupons` WHERE UPPER(`code`) = UPPER(:code) AND `id` != :exclude_id LIMIT 1');
            $stmt->execute(['code' => trim($code), 'exclude_id' => $excludeId]);
        } else {
            $stmt = $this->db->prepare('SELECT 1 FROM `coupons` WHERE UPPER(`code`) = UPPER(:code) LIMIT 1');
            $stmt->execute(['code' => trim($code)]);
        }

        return (bool) $stmt->fetchColumn();
    }

    public function createCoupon(array $data): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO `coupons`
                 (`code`, `description`, `discount_type`, `discount_value`, `min_order_amount`,
                  `max_discount_amount`, `usage_limit`, `starts_at`, `expires_at`, `is_active`)
             VALUES
                 (:code, :description, :discount_type, :discount_value, :min_order_amount,
                  :max_discount_amount, :usage_limit, :starts_at, :expires_at, :is_active)'
        );
        $stmt->execute([
            'code'                => strtoupper(trim($data['code'])),
            'description'         => $data['description'],
            'discount_type'       => $data['discount_type'],
            'discount_value'      => (float) $data['discount_value'],
            'min_order_amount'    => (float) ($data['min_order_amount'] ?? 0),
            'max_discount_amount' => $data['max_discount_amount'],
            'usage_limit'         => $data['usage_limit'],
            'starts_at'           => $data['starts_at'],
            'expires_at'          => $data['expires_at'],
            'is_active'           => (int) ($data['is_active'] ?? 1),
        ]);

        $created = $this->findCouponById((int) $this->db->lastInsertId());
        return $created ? Coupon::format($created) : [];
    }

    public function updateCoupon(int $id, array $data): array
    {
        $stmt = $this->db->prepare(
            'UPDATE `coupons`
             SET `code`                = :code,
                 `description`         = :description,
                 `discount_type`       = :discount_type,
                 `discount_value`      = :discount_value,
                 `min_order_amount`    = :min_order_amount,
                 `max_discount_amount` = :max_discount_amount,
                 `usage_limit`         = :usage_limit,
                 `starts_at`           = :starts_at,
                 `expires_at`          = :expires_at,
                 `is_active`           = :is_active
             WHERE `id` = :id'
        );
        $stmt->execute([
            'code'                => strtoupper(trim($data['code'])),
            'description'         => $data['description'],
            'discount_type'       => $data['discount_type'],
            'discount_value'      => (float) $data['discount_value'],
            'min_order_amount'    => (float) ($data['min_order_amount'] ?? 0),
            'max_discount_amount' => $data['max_discount_amount'],
            'usage_limit'         => $data['usage_limit'],
            'starts_at'           => $data['starts_at'],
            'expires_at'          => $data['expires_at'],
            'is_active'           => (int) ($data['is_active'] ?? 1),
            'id'                  => $id,
        ]);

        $updated = $this->findCouponById($id);
        return $updated ? Coupon::format($updated) : [];
    }

    public function deleteCoupon(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM `coupons` WHERE `id` = :id');
        return $stmt->execute(['id' => $id]);
    }

    // ========================================================================
    // 6. QUẢN LÝ ĐƠN HÀNG (LIST ĐƠN CHỜ DUYỆT)
    // ========================================================================

    public function getOrders(array $filters = []): array
    {
        $where  = [];
        $params = [];

        $status = trim((string) ($filters['payment_status'] ?? $filters['status'] ?? ''));
        if ($status !== '') {
            $where[]                  = 'o.`payment_status` = :payment_status';
            $params['payment_status'] = $status;
        }

        $method = trim((string) ($filters['payment_method'] ?? ''));
        if ($method !== '') {
            $where[]                  = 'o.`payment_method` = :payment_method';
            $params['payment_method'] = $method;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]           = '(o.`order_code` LIKE :q_code OR u.`full_name` LIKE :q_name OR u.`email` LIKE :q_email)';
            $kw                = '%' . $q . '%';
            $params['q_code']  = $kw;
            $params['q_name']  = $kw;
            $params['q_email'] = $kw;
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        $page     = max(1, (int) ($filters['page'] ?? 1));
        $limit    = min(50, max(1, (int) ($filters['limit'] ?? 15)));
        $offset   = ($page - 1) * $limit;

        $countStmt = $this->db->prepare(
            "SELECT COUNT(o.`id`)
             FROM `orders` o
             INNER JOIN `users` u ON u.`id` = o.`user_id`
             {$whereSql}"
        );
        foreach ($params as $k => $v) {
            $countStmt->bindValue(':' . $k, $v, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->db->prepare(
            "SELECT
                 o.*,
                 u.`full_name` AS `user_name`,
                 u.`email` AS `user_email`,
                 cp.`code` AS `coupon_code`
             FROM `orders` o
             INNER JOIN `users` u ON u.`id` = o.`user_id`
             LEFT JOIN `coupons` cp ON cp.`id` = o.`coupon_id`
             {$whereSql}
             ORDER BY FIELD(o.`payment_status`, 'pending', 'paid', 'failed', 'refunded'), o.`created_at` DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'orders'     => $stmt->fetchAll(),
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ];
    }
}

