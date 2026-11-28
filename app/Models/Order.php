<?php

require_once dirname(__DIR__) . '/Core/Database.php';
require_once __DIR__ . '/Coupon.php';

/**
 * Class Order (Model bảng orders, order_items và ghi danh enrollments khi thanh toán thành công)
 */
class Order
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Sinh mã đơn hàng duy nhất (order_code), ví dụ: LMS20261128A7F9K2
     */
    public function generateUniqueOrderCode(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = 'LMS' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $this->db->prepare('SELECT 1 FROM `orders` WHERE `order_code` = :code LIMIT 1');
            $stmt->execute(['code' => $code]);
            if (!$stmt->fetchColumn()) {
                return $code;
            }
        }

        return 'LMS' . date('YmdHis') . strtoupper(bin2hex(random_bytes(2)));
    }

    /**
     * Lấy danh sách course_id mà người dùng đã mua/ghi danh (status active/completed hoặc đơn paid)
     */
    public function getOwnedCourseIds(int $userId, array $courseIds): array
    {
        if (empty($courseIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        $sql = "SELECT DISTINCT `course_id`
                FROM (
                    SELECT `course_id`
                    FROM `enrollments`
                    WHERE `user_id` = ?
                      AND `status` IN ('active', 'completed')
                      AND `course_id` IN ({$placeholders})
                    UNION
                    SELECT oi.`course_id`
                    FROM `order_items` oi
                    INNER JOIN `orders` o ON o.`id` = oi.`order_id`
                    WHERE o.`user_id` = ?
                      AND o.`payment_status` = 'paid'
                      AND oi.`course_id` IN ({$placeholders})
                ) AS owned";

        $params = array_merge([$userId], $courseIds, [$userId], $courseIds);
        $stmt   = $this->db->prepare($sql);
        $stmt->execute($params);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Truy vấn thông tin và giá thật từ bảng courses (chỉ lấy khóa đã xuất bản)
     */
    public function getPublishedCoursesByIds(array $courseIds): array
    {
        if (empty($courseIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        $sql          = "SELECT `id`, `title`, `slug`, `thumbnail`, `price`, `discount_price`, `status`
                         FROM `courses`
                         WHERE `id` IN ({$placeholders})
                           AND `status` = 'published'";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($courseIds);

        return $stmt->fetchAll();
    }

    /**
     * Tạo đơn hàng mới trong một MySQL Transaction:
     * - Không tin giá từ Frontend, tự tính tổng tiền từ giá thật trong DB
     * - Kiểm tra & khóa dòng mã giảm giá (FOR UPDATE), tăng used_count
     * - Lưu vào orders và order_items (price_at_purchase)
     * - Nếu final_amount = 0 thì tự động chuyển sang 'paid' và ghi danh vào enrollments
     */
    public function createOrderTransaction(
        int $userId,
        array $courses,
        ?string $couponCode,
        string $paymentMethod = 'bank_transfer'
    ): array {
        $couponModel = new Coupon();

        $this->db->beginTransaction();

        try {
            // 1. Tính tổng tiền thật từ dữ liệu bảng courses
            $totalAmount = 0.0;
            $orderItems  = [];

            foreach ($courses as $course) {
                $price          = (float) $course['price'];
                $discountPrice  = $course['discount_price'] !== null ? (float) $course['discount_price'] : null;
                $effectivePrice = max(0.0, $discountPrice ?? $price);

                $totalAmount += $effectivePrice;
                $orderItems[] = [
                    'course_id'         => (int) $course['id'],
                    'title'             => $course['title'],
                    'slug'              => $course['slug'],
                    'thumbnail'         => $course['thumbnail'],
                    'price_at_purchase' => $effectivePrice,
                ];
            }

            $totalAmount = round($totalAmount, 2);

            // 2. Áp dụng mã giảm giá (nếu có) với khóa FOR UPDATE
            $couponId       = null;
            $discountAmount = 0.0;
            $appliedCoupon  = null;

            if ($couponCode !== null && trim($couponCode) !== '') {
                $validation = $couponModel->validateCode($couponCode, $totalAmount, true);
                if (!$validation['valid']) {
                    throw new InvalidArgumentException($validation['message']);
                }

                $appliedCoupon  = $validation['coupon'];
                $couponId       = (int) $appliedCoupon['id'];
                $discountAmount = (float) $validation['discount_amount'];

                $couponModel->incrementUsedCount($couponId);
            }

            $finalAmount = max(0.0, round($totalAmount - $discountAmount, 2));

            // 3. Xác định trạng thái thanh toán ban đầu
            $isFreeOrder   = ($finalAmount <= 0);
            $finalMethod   = $isFreeOrder ? 'free' : $paymentMethod;
            $paymentStatus = $isFreeOrder ? 'paid' : 'pending';
            $paidAt        = $isFreeOrder ? date('Y-m-d H:i:s') : null;
            $orderCode     = $this->generateUniqueOrderCode();

            // 4. Lưu vào bảng orders
            $orderStmt = $this->db->prepare(
                'INSERT INTO `orders`
                 (`order_code`, `user_id`, `coupon_id`, `total_amount`, `discount_amount`, `final_amount`, `payment_method`, `payment_status`, `paid_at`)
                 VALUES
                 (:order_code, :user_id, :coupon_id, :total_amount, :discount_amount, :final_amount, :payment_method, :payment_status, :paid_at)'
            );
            $orderStmt->execute([
                'order_code'      => $orderCode,
                'user_id'         => $userId,
                'coupon_id'       => $couponId,
                'total_amount'    => $totalAmount,
                'discount_amount' => $discountAmount,
                'final_amount'    => $finalAmount,
                'payment_method'  => $finalMethod,
                'payment_status'  => $paymentStatus,
                'paid_at'         => $paidAt,
            ]);

            $orderId = (int) $this->db->lastInsertId();

            // 5. Lưu chi tiết từng khóa học vào order_items (price_at_purchase)
            foreach ($orderItems as $item) {
                $this->insertOrderItem($orderId, $item['course_id'], $item['price_at_purchase']);
            }

            // 6. Nếu đơn miễn phí (0đ) -> tự động ghi danh ngay vào bảng enrollments
            if ($isFreeOrder) {
                foreach ($orderItems as $item) {
                    $this->enrollUserInCourse($userId, $item['course_id']);
                }
            }

            $this->db->commit();

            return [
                'id'              => $orderId,
                'order_code'      => $orderCode,
                'user_id'         => $userId,
                'coupon'          => $appliedCoupon,
                'total_amount'    => $totalAmount,
                'discount_amount' => $discountAmount,
                'final_amount'    => $finalAmount,
                'payment_method'  => $finalMethod,
                'payment_status'  => $paymentStatus,
                'paid_at'         => $paidAt,
                'items'           => $orderItems,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Tìm đơn hàng theo ID
     */
    public function findById(int $orderId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `orders` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $orderId]);
        $order = $stmt->fetch();

        return $order ?: null;
    }

    /**
     * Tìm đơn hàng theo order_code
     */
    public function findByOrderCode(string $orderCode): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `orders` WHERE `order_code` = :order_code LIMIT 1');
        $stmt->execute(['order_code' => trim($orderCode)]);
        $order = $stmt->fetch();

        return $order ?: null;
    }

    /**
     * Cập nhật phương thức thanh toán cho đơn hàng đang chờ
     */
    public function updatePaymentMethod(int $orderId, string $method): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE `orders` SET `payment_method` = :method WHERE `id` = :id AND `payment_status` = 'pending'"
        );
        return $stmt->execute([
            'method' => $method,
            'id'     => $orderId,
        ]);
    }

    /**
     * Đánh dấu đơn hàng thất bại (nếu đang ở trạng thái pending)
     */
    public function markAsFailed(int $orderId, ?string $transactionRef = null): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE `orders`
             SET `payment_status` = 'failed',
                 `transaction_ref` = COALESCE(:transaction_ref, `transaction_ref`)
             WHERE `id` = :id
               AND `payment_status` = 'pending'"
        );
        return $stmt->execute([
            'transaction_ref' => $transactionRef,
            'id'              => $orderId,
        ]);
    }

    /**
     * Xác nhận đơn hàng đã thanh toán (paid) và tự động chèn bản ghi vào enrollments trong một Transaction
     * (An toàn Idempotent: gọi lại nhiều lần không bị lỗi trùng lặp)
     */
    public function markAsPaidAndEnroll(int $orderId, string $paymentMethod, ?string $transactionRef = null): array
    {
        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare('SELECT * FROM `orders` WHERE `id` = :id LIMIT 1 FOR UPDATE');
            $stmt->execute(['id' => $orderId]);
            $order = $stmt->fetch();

            if (!$order) {
                throw new RuntimeException('Không tìm thấy đơn hàng.');
            }

            if ($order['payment_status'] !== 'paid') {
                $updateStmt = $this->db->prepare(
                    "UPDATE `orders`
                     SET `payment_status` = 'paid',
                         `payment_method` = :payment_method,
                         `transaction_ref` = :transaction_ref,
                         `paid_at` = NOW()
                     WHERE `id` = :id"
                );
                $updateStmt->execute([
                    'payment_method'  => $paymentMethod,
                    'transaction_ref' => $transactionRef,
                    'id'              => $orderId,
                ]);
            }

            // Lấy danh sách khóa học trong đơn hàng và tự động chèn vào bảng enrollments
            $itemStmt = $this->db->prepare('SELECT `course_id` FROM `order_items` WHERE `order_id` = :order_id');
            $itemStmt->execute(['order_id' => $orderId]);
            $courseIds = array_map('intval', $itemStmt->fetchAll(PDO::FETCH_COLUMN));

            $userId = (int) $order['user_id'];
            foreach ($courseIds as $courseId) {
                $this->enrollUserInCourse($userId, $courseId);
            }

            $this->db->commit();

            $updatedOrder = $this->findById($orderId);

            return [
                'order'               => $updatedOrder,
                'enrolled_course_ids' => $courseIds,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lấy lịch sử đơn hàng và danh sách khóa học trong từng đơn của người dùng đang đăng nhập
     */
    public function getOrdersByUserId(int $userId): array
    {
        $sql = 'SELECT
                    o.`id`,
                    o.`order_code`,
                    o.`user_id`,
                    o.`coupon_id`,
                    o.`total_amount`,
                    o.`discount_amount`,
                    o.`final_amount`,
                    o.`payment_method`,
                    o.`payment_status`,
                    o.`transaction_ref`,
                    o.`paid_at`,
                    o.`created_at`,
                    o.`updated_at`,
                    cp.`code` AS `coupon_code`
                FROM `orders` o
                LEFT JOIN `coupons` cp ON cp.`id` = o.`coupon_id`
                WHERE o.`user_id` = :user_id
                ORDER BY o.`created_at` DESC, o.`id` DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        $orders = $stmt->fetchAll();

        if (empty($orders)) {
            return [];
        }

        $orderIds     = array_map(static fn(array $o): int => (int) $o['id'], $orders);
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

        // Truy vấn danh sách khóa học trong từng đơn hàng (tương thích cả tên cột price_at_purchase và price)
        try {
            $itemSql = "SELECT
                            oi.`id`,
                            oi.`order_id`,
                            oi.`course_id`,
                            oi.`price_at_purchase` AS `price_at_purchase`,
                            c.`title` AS `course_title`,
                            c.`slug` AS `course_slug`,
                            c.`thumbnail` AS `course_thumbnail`
                        FROM `order_items` oi
                        LEFT JOIN `courses` c ON c.`id` = oi.`course_id`
                        WHERE oi.`order_id` IN ({$placeholders})
                        ORDER BY oi.`id` ASC";
            $itemStmt = $this->db->prepare($itemSql);
            $itemStmt->execute($orderIds);
            $itemsRaw = $itemStmt->fetchAll();
        } catch (PDOException) {
            $itemSql = "SELECT
                            oi.`id`,
                            oi.`order_id`,
                            oi.`course_id`,
                            oi.`price` AS `price_at_purchase`,
                            c.`title` AS `course_title`,
                            c.`slug` AS `course_slug`,
                            c.`thumbnail` AS `course_thumbnail`
                        FROM `order_items` oi
                        LEFT JOIN `courses` c ON c.`id` = oi.`course_id`
                        WHERE oi.`order_id` IN ({$placeholders})
                        ORDER BY oi.`id` ASC";
            $itemStmt = $this->db->prepare($itemSql);
            $itemStmt->execute($orderIds);
            $itemsRaw = $itemStmt->fetchAll();
        }

        $itemsByOrder = [];
        foreach ($itemsRaw as $item) {
            $oid                   = (int) $item['order_id'];
            $itemsByOrder[$oid][]  = [
                'id'                => (int) $item['id'],
                'course_id'         => (int) $item['course_id'],
                'title'             => $item['course_title'],
                'slug'              => $item['course_slug'],
                'thumbnail'         => $item['course_thumbnail'],
                'price_at_purchase' => (float) $item['price_at_purchase'],
            ];
        }

        return array_map(static function (array $order) use ($itemsByOrder): array {
            $oid = (int) $order['id'];

            return [
                'id'              => $oid,
                'order_code'      => $order['order_code'],
                'coupon_code'     => $order['coupon_code'],
                'total_amount'    => (float) $order['total_amount'],
                'discount_amount' => (float) $order['discount_amount'],
                'final_amount'    => (float) $order['final_amount'],
                'payment_method'  => $order['payment_method'],
                'payment_status'  => $order['payment_status'],
                'transaction_ref' => $order['transaction_ref'],
                'paid_at'         => $order['paid_at'],
                'created_at'      => $order['created_at'],
                'items'           => $itemsByOrder[$oid] ?? [],
            ];
        }, $orders);
    }

    /**
     * Chèn bản ghi vào order_items (tự động tương thích cả cột price_at_purchase và price)
     */
    private function insertOrderItem(int $orderId, int $courseId, float $priceAtPurchase): void
    {
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO `order_items` (`order_id`, `course_id`, `price_at_purchase`)
                 VALUES (:order_id, :course_id, :price_at_purchase)'
            );
            $stmt->execute([
                'order_id'          => $orderId,
                'course_id'         => $courseId,
                'price_at_purchase' => $priceAtPurchase,
            ]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'price_at_purchase')) {
                $stmt = $this->db->prepare(
                    'INSERT INTO `order_items` (`order_id`, `course_id`, `price`)
                     VALUES (:order_id, :course_id, :price)'
                );
                $stmt->execute([
                    'order_id'  => $orderId,
                    'course_id' => $courseId,
                    'price'     => $priceAtPurchase,
                ]);
            } else {
                throw $e;
            }
        }
    }

    /**
     * Ghi danh học viên vào khóa học (INSERT ... ON DUPLICATE KEY UPDATE chống trùng lặp)
     */
    private function enrollUserInCourse(int $userId, int $courseId): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO `enrollments` (`user_id`, `course_id`, `progress_percent`, `status`)
             VALUES (:user_id, :course_id, 0.00, 'active')
             ON DUPLICATE KEY UPDATE
                 `status` = IF(`status` = 'cancelled', 'active', `status`)"
        );
        $stmt->execute([
            'user_id'   => $userId,
            'course_id' => $courseId,
        ]);
    }
}

