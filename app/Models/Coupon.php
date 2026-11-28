<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class Coupon (Model bảng coupons)
 */
class Coupon
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Tìm mã giảm giá theo code (có tùy chọn FOR UPDATE khi chạy trong Transaction)
     */
    public function findByCode(string $code, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM `coupons` WHERE UPPER(`code`) = UPPER(:code) LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['code' => trim($code)]);
        $coupon = $stmt->fetch();

        return $coupon ?: null;
    }

    /**
     * Kiểm tra tính hợp lệ của mã giảm giá:
     * - Tồn tại & đang hoạt động (is_active = 1)
     * - Đã đến thời gian áp dụng (starts_at) và còn hạn (expires_at)
     * - Chưa vượt số lượt sử dụng tối đa (usage_limit / max_uses)
     * - Thỏa điều kiện giá trị đơn tối thiểu (nếu có orderAmount)
     *
     * @return array{valid: bool, message: string, coupon?: array, discount_amount?: float, final_amount?: float}
     */
    public function validateCode(string $code, ?float $orderAmount = null, bool $forUpdate = false): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['valid' => false, 'message' => 'Vui lòng nhập mã giảm giá.'];
        }

        $coupon = $this->findByCode($code, $forUpdate);
        if ($coupon === null) {
            return ['valid' => false, 'message' => 'Mã giảm giá không tồn tại.'];
        }

        if ((int) ($coupon['is_active'] ?? 0) !== 1) {
            return ['valid' => false, 'message' => 'Mã giảm giá hiện đang tạm ngưng áp dụng.'];
        }

        $now = time();

        if (!empty($coupon['starts_at']) && strtotime((string) $coupon['starts_at']) > $now) {
            return ['valid' => false, 'message' => 'Mã giảm giá chưa đến thời gian áp dụng.'];
        }

        if (!empty($coupon['expires_at']) && strtotime((string) $coupon['expires_at']) < $now) {
            return ['valid' => false, 'message' => 'Mã giảm giá đã hết hạn sử dụng.'];
        }

        $maxUses   = $coupon['usage_limit'] ?? $coupon['max_uses'] ?? null;
        $usedCount = (int) ($coupon['used_count'] ?? 0);

        if ($maxUses !== null && $usedCount >= (int) $maxUses) {
            return ['valid' => false, 'message' => 'Mã giảm giá đã hết lượt sử dụng.'];
        }

        $minOrderAmount = (float) ($coupon['min_order_amount'] ?? 0);
        if ($orderAmount !== null && $orderAmount < $minOrderAmount) {
            return [
                'valid'   => false,
                'message' => sprintf(
                    'Đơn hàng tối thiểu phải đạt %s VNĐ để áp dụng mã này.',
                    number_format($minOrderAmount, 0, ',', '.')
                ),
            ];
        }

        $discountAmount = $orderAmount !== null ? self::calculateDiscount($coupon, $orderAmount) : 0.0;
        $finalAmount    = $orderAmount !== null ? max(0.0, round($orderAmount - $discountAmount, 2)) : null;

        return [
            'valid'           => true,
            'message'         => 'Mã giảm giá hợp lệ.',
            'coupon'          => self::format($coupon),
            'raw_coupon'      => $coupon,
            'discount_amount' => $discountAmount,
            'final_amount'    => $finalAmount,
        ];
    }

    /**
     * Tính số tiền được giảm từ cấu hình của mã giảm giá
     */
    public static function calculateDiscount(array $coupon, float $totalAmount): float
    {
        if ($totalAmount <= 0) {
            return 0.0;
        }

        $type  = (string) ($coupon['discount_type'] ?? 'percent');
        $value = (float) ($coupon['discount_value'] ?? 0);

        if ($type === 'percent') {
            $discount = round($totalAmount * ($value / 100), 2);
            $maxCap   = isset($coupon['max_discount_amount']) && $coupon['max_discount_amount'] !== null
                ? (float) $coupon['max_discount_amount']
                : null;

            if ($maxCap !== null && $discount > $maxCap) {
                $discount = $maxCap;
            }
        } else {
            $discount = $value;
        }

        return min($totalAmount, max(0.0, round($discount, 2)));
    }

    /**
     * Tăng số lượt đã sử dụng (used_count) thêm 1
     */
    public function incrementUsedCount(int $couponId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE `coupons` SET `used_count` = `used_count` + 1 WHERE `id` = :id'
        );
        return $stmt->execute(['id' => $couponId]);
    }

    /**
     * Chuẩn hóa dữ liệu mã giảm giá trả về cho Frontend
     */
    public static function format(array $coupon): array
    {
        $maxUses       = $coupon['usage_limit'] ?? $coupon['max_uses'] ?? null;
        $usedCount     = (int) ($coupon['used_count'] ?? 0);
        $discountType  = (string) ($coupon['discount_type'] ?? 'percent');
        $discountValue = (float) ($coupon['discount_value'] ?? 0);

        return [
            'id'                  => (int) $coupon['id'],
            'code'                => (string) $coupon['code'],
            'description'         => $coupon['description'] ?? null,
            'discount_type'       => $discountType,
            'discount_value'      => $discountValue,
            'discount_percent'    => $discountType === 'percent' ? $discountValue : 0.0,
            'min_order_amount'    => (float) ($coupon['min_order_amount'] ?? 0),
            'max_discount_amount' => isset($coupon['max_discount_amount']) && $coupon['max_discount_amount'] !== null
                ? (float) $coupon['max_discount_amount']
                : null,
            'max_uses'            => $maxUses !== null ? (int) $maxUses : null,
            'usage_limit'         => $maxUses !== null ? (int) $maxUses : null,
            'used_count'          => $usedCount,
            'remaining_uses'      => $maxUses !== null ? max(0, (int) $maxUses - $usedCount) : null,
            'starts_at'           => $coupon['starts_at'] ?? null,
            'expires_at'          => $coupon['expires_at'] ?? null,
        ];
    }
}

