<?php

require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Coupon.php';

/**
 * Class CouponController
 * Xử lý kiểm tra mã giảm giá (/api/v1/coupons/*)
 */
class CouponController
{
    /**
     * POST /api/v1/coupons/validate
     * Kiểm tra mã giảm giá tồn tại, còn hạn (expires_at), chưa vượt max_uses (usage_limit)
     * và trả về phần trăm giảm / giá trị giảm hợp lệ.
     */
    public function validate(): never
    {
        $input = self::getRequestInput();
        $code  = trim((string) ($input['code'] ?? $input['coupon_code'] ?? ''));

        $orderAmount = null;
        if (isset($input['order_amount']) && $input['order_amount'] !== '') {
            $orderAmount = (float) $input['order_amount'];
        } elseif (isset($input['total_amount']) && $input['total_amount'] !== '') {
            $orderAmount = (float) $input['total_amount'];
        }

        if ($code === '') {
            Response::validationError(
                ['code' => 'Vui lòng nhập mã giảm giá cần kiểm tra.'],
                'Thiếu mã giảm giá.'
            );
        }

        if ($orderAmount !== null && $orderAmount < 0) {
            Response::validationError(
                ['order_amount' => 'Giá trị đơn hàng không hợp lệ.'],
                'Dữ liệu đầu vào không hợp lệ.'
            );
        }

        $couponModel = new Coupon();
        $result      = $couponModel->validateCode($code, $orderAmount, false);

        if (!$result['valid']) {
            Response::validationError(
                ['code' => $result['message']],
                $result['message']
            );
        }

        $couponData = $result['coupon'];

        Response::success([
            'coupon'              => $couponData,
            'code'                => $couponData['code'],
            'discount_type'       => $couponData['discount_type'],
            'discount_value'      => $couponData['discount_value'],
            'discount_percent'    => $couponData['discount_percent'],
            'max_discount_amount' => $couponData['max_discount_amount'],
            'min_order_amount'    => $couponData['min_order_amount'],
            'remaining_uses'      => $couponData['remaining_uses'],
            'expires_at'          => $couponData['expires_at'],
            'discount_amount'     => $orderAmount !== null ? $result['discount_amount'] : null,
            'final_amount'        => $result['final_amount'],
        ], 'Mã giảm giá hợp lệ.');
    }

    /**
     * Đọc dữ liệu đầu vào từ JSON body hoặc Form POST
     */
    private static function getRequestInput(): array
    {
        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                return array_merge($_POST, $decoded);
            }
        }

        return $_POST;
    }
}

