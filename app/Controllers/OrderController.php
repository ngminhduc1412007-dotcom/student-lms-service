<?php

require_once dirname(__DIR__, 2) . '/config/env.php';
require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Order.php';
require_once dirname(__DIR__) . '/Models/Coupon.php';

/**
 * Class OrderController
 * Xử lý Giỏ hàng, Tạo đơn hàng (Transaction), Thanh toán VNPay Sandbox,
 * Chuyển khoản VietQR và Lịch sử đơn hàng (/api/v1/orders*, /api/v1/payments/*)
 */
class OrderController
{
    /**
     * POST /api/v1/orders
     * - Nhận danh sách course_ids và coupon_code (nếu có)
     * - Kiểm tra người dùng chưa mua các khóa học đó
     * - Tự truy vấn giá thật từ bảng courses (tuyệt đối không tin tổng tiền Frontend gửi lên)
     * - Áp dụng mã giảm giá và lưu vào orders + order_items (price_at_purchase) trong một MySQL Transaction
     * - Nếu chọn chuyển khoản VietQR (bank_transfer / vietqr), trả kèm thông tin ngân hàng + QR chờ Admin duyệt
     */
    public function create(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];
        $input    = self::getRequestInput();

        // 1. Parse và chuẩn hóa danh sách course_ids
        $rawCourseIds = $input['course_ids'] ?? $input['courses'] ?? null;
        if ($rawCourseIds === null && isset($input['course_id'])) {
            $rawCourseIds = [$input['course_id']];
        }

        if (!is_array($rawCourseIds) || empty($rawCourseIds)) {
            Response::validationError(
                ['course_ids' => 'Vui lòng chọn ít nhất một khóa học để tạo đơn hàng.'],
                'Danh sách khóa học không hợp lệ.'
            );
        }

        $courseIds = [];
        foreach ($rawCourseIds as $cid) {
            if (is_array($cid) && isset($cid['id'])) {
                $cid = $cid['id'];
            }
            if (is_numeric($cid) && (int) $cid > 0) {
                $courseIds[] = (int) $cid;
            }
        }
        $courseIds = array_values(array_unique($courseIds));

        if (empty($courseIds)) {
            Response::validationError(
                ['course_ids' => 'Danh sách mã khóa học (course_id) không hợp lệ.'],
                'Danh sách khóa học không hợp lệ.'
            );
        }

        // Chuẩn hóa phương thức thanh toán
        $requestedMethod = strtolower(trim((string) ($input['payment_method'] ?? 'bank_transfer')));
        $paymentMethod   = match ($requestedMethod) {
            'vnpay'                  => 'vnpay',
            'momo'                   => 'momo',
            'vietqr', 'bank_transfer', '' => 'bank_transfer',
            default                  => 'bank_transfer',
        };

        $couponCode = isset($input['coupon_code']) ? trim((string) $input['coupon_code']) : null;
        if ($couponCode === '') {
            $couponCode = null;
        }

        $orderModel = new Order();

        // 2. Kiểm tra các khóa học có tồn tại và đang ở trạng thái published không
        $publishedCourses = $orderModel->getPublishedCoursesByIds($courseIds);
        $foundIds         = array_map(static fn(array $c): int => (int) $c['id'], $publishedCourses);
        $missingIds       = array_values(array_diff($courseIds, $foundIds));

        if (!empty($missingIds)) {
            Response::notFound(
                'Một hoặc nhiều khóa học không tồn tại hoặc chưa được xuất bản.',
                ['missing_course_ids' => $missingIds]
            );
        }

        // 3. Kiểm tra người dùng chưa mua / chưa ghi danh các khóa học này
        $ownedCourseIds = $orderModel->getOwnedCourseIds($userId, $courseIds);
        if (!empty($ownedCourseIds)) {
            Response::validationError(
                ['owned_course_ids' => $ownedCourseIds],
                'Bạn đã sở hữu hoặc đã ghi danh một số khóa học trong giỏ hàng.'
            );
        }

        // 4. Thực thi tạo đơn hàng + chi tiết đơn hàng + áp mã giảm giá trong một MySQL Transaction
        try {
            $order = $orderModel->createOrderTransaction($userId, $publishedCourses, $couponCode, $paymentMethod);
        } catch (InvalidArgumentException $e) {
            Response::validationError(['coupon_code' => $e->getMessage()], $e->getMessage());
        }

        // 5. Nếu đơn hàng ở trạng thái pending và phương thức là chuyển khoản VietQR -> đính kèm thông tin QR
        $responseData = ['order' => $order];
        if ($order['payment_status'] === 'pending' && $order['payment_method'] === 'bank_transfer') {
            $responseData['vietqr'] = self::buildVietQrInfo(
                (string) $order['order_code'],
                (float) $order['final_amount']
            );
        }

        $message = $order['payment_status'] === 'paid'
            ? 'Đơn hàng miễn phí đã được xác nhận và ghi danh khóa học thành công.'
            : 'Tạo đơn hàng thành công. Vui lòng tiến hành thanh toán.';

        Response::created($responseData, $message);
    }

    /**
     * POST /api/v1/payments/vnpay/create
     * Tạo URL thanh toán VNPay Sandbox kèm chữ ký vnp_SecureHash (HMAC-SHA512).
     */
    public function createVnpayPayment(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];
        $input    = self::getRequestInput();

        $order = $this->resolveUserPendingOrder($userId, $input);

        if ((float) $order['final_amount'] <= 0) {
            Response::badRequest('Đơn hàng có giá trị 0 VNĐ, không cần thanh toán qua VNPay.');
        }

        $orderModel = new Order();
        $orderModel->updatePaymentMethod((int) $order['id'], 'vnpay');

        $vnpTmnCode    = (string) env('VNPAY_TMN_CODE', 'DEMO_TMN_CODE');
        $vnpHashSecret = (string) env('VNPAY_HASH_SECRET', 'DEMO_VNPAY_HASH_SECRET_KEY_2026');
        $vnpUrl        = (string) env('VNPAY_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html');
        $vnpReturnUrl  = (string) env(
            'VNPAY_RETURN_URL',
            rtrim((string) env('APP_URL', 'http://localhost/lms-project'), '/') . '/api/v1/payments/vnpay/return'
        );

        $orderCode  = (string) $order['order_code'];
        $amountVnd  = (int) round((float) $order['final_amount'] * 100); // VNPay yêu cầu nhân 100
        $createDate = date('YmdHis');
        $expireDate = date('YmdHis', time() + 15 * 60); // Hạn thanh toán 15 phút
        $clientIp   = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $locale     = in_array(($input['locale'] ?? 'vn'), ['vn', 'en'], true) ? $input['locale'] : 'vn';

        $vnpParams = [
            'vnp_Version'    => '2.1.0',
            'vnp_TmnCode'    => $vnpTmnCode,
            'vnp_Amount'     => $amountVnd,
            'vnp_Command'    => 'pay',
            'vnp_CreateDate' => $createDate,
            'vnp_CurrCode'   => 'VND',
            'vnp_IpAddr'     => $clientIp,
            'vnp_Locale'     => $locale,
            'vnp_OrderInfo'  => 'Thanh toan don hang ' . $orderCode,
            'vnp_OrderType'  => 'other',
            'vnp_ReturnUrl'  => $vnpReturnUrl,
            'vnp_TxnRef'     => $orderCode,
            'vnp_ExpireDate' => $expireDate,
        ];

        if (!empty($input['bank_code'])) {
            $vnpParams['vnp_BankCode'] = trim((string) $input['bank_code']);
        }

        ksort($vnpParams);

        $queryParts = [];
        $hashParts  = [];
        foreach ($vnpParams as $key => $value) {
            $encodedKey   = urlencode((string) $key);
            $encodedValue = urlencode((string) $value);
            $queryParts[] = $encodedKey . '=' . $encodedValue;
            $hashParts[]  = $encodedKey . '=' . $encodedValue;
        }

        $hashData      = implode('&', $hashParts);
        $vnpSecureHash = hash_hmac('sha512', $hashData, $vnpHashSecret);
        $paymentUrl    = $vnpUrl . '?' . implode('&', $queryParts) . '&vnp_SecureHash=' . $vnpSecureHash;

        Response::success([
            'order_id'       => (int) $order['id'],
            'order_code'     => $orderCode,
            'amount'         => (float) $order['final_amount'],
            'payment_url'    => $paymentUrl,
            'vnp_TxnRef'     => $orderCode,
            'vnp_SecureHash' => $vnpSecureHash,
            'expires_at'     => $expireDate,
        ], 'Khởi tạo đường dẫn thanh toán VNPay Sandbox thành công.');
    }

    /**
     * GET /api/v1/payments/vnpay/return
     * Xác thực chữ ký vnp_SecureHash từ VNPay trả về, đối chiếu số tiền,
     * cập nhật đơn hàng sang 'paid' và tự động chèn bản ghi vào enrollments.
     */
    public function vnpayReturn(): never
    {
        $vnpHashSecret = (string) env('VNPAY_HASH_SECRET', 'DEMO_VNPAY_HASH_SECRET_KEY_2026');
        $receivedHash  = (string) ($_GET['vnp_SecureHash'] ?? '');

        if ($receivedHash === '' || empty($_GET['vnp_TxnRef'])) {
            Response::badRequest('Thiếu tham số xác thực thanh toán từ VNPay.');
        }

        // 1. Thu thập toàn bộ tham số vnp_* (trừ vnp_SecureHash và vnp_SecureHashType)
        $inputData = [];
        foreach ($_GET as $key => $value) {
            if (str_starts_with((string) $key, 'vnp_') && !in_array($key, ['vnp_SecureHash', 'vnp_SecureHashType'], true)) {
                $inputData[$key] = (string) $value;
            }
        }

        ksort($inputData);

        $hashParts = [];
        foreach ($inputData as $key => $value) {
            $hashParts[] = urlencode((string) $key) . '=' . urlencode((string) $value);
        }

        $hashData     = implode('&', $hashParts);
        $expectedHash = hash_hmac('sha512', $hashData, $vnpHashSecret);

        // 2. Kiểm tra chữ ký vnp_SecureHash bằng hash_equals chống Timing Attack
        if (!hash_equals(strtolower($expectedHash), strtolower($receivedHash))) {
            Response::badRequest('Chữ ký bảo mật VNPay (vnp_SecureHash) không hợp lệ.');
        }

        // 3. Tìm đơn hàng theo vnp_TxnRef (order_code) và đối chiếu số tiền
        $orderCode = trim((string) ($_GET['vnp_TxnRef'] ?? ''));
        $orderModel = new Order();
        $order      = $orderModel->findByOrderCode($orderCode);

        if ($order === null) {
            Response::notFound('Không tìm thấy đơn hàng tương ứng với mã giao dịch VNPay.');
        }

        $vnpAmount      = isset($_GET['vnp_Amount']) ? ((float) $_GET['vnp_Amount'] / 100) : 0.0;
        $expectedAmount = (float) $order['final_amount'];

        if (abs($vnpAmount - $expectedAmount) > 0.01) {
            Response::badRequest('Số tiền thanh toán từ VNPay không khớp với giá trị đơn hàng.');
        }

        $responseCode      = (string) ($_GET['vnp_ResponseCode'] ?? '');
        $transactionStatus = (string) ($_GET['vnp_TransactionStatus'] ?? '00');
        $transactionNo     = (string) ($_GET['vnp_TransactionNo'] ?? '');

        // 4. Giao dịch thành công (vnp_ResponseCode = '00' và vnp_TransactionStatus = '00')
        if ($responseCode === '00' && $transactionStatus === '00') {
            $result = $orderModel->markAsPaidAndEnroll(
                (int) $order['id'],
                'vnpay',
                $transactionNo !== '' ? $transactionNo : $orderCode
            );

            Response::success([
                'order_code'          => $orderCode,
                'payment_status'      => 'paid',
                'transaction_ref'     => $transactionNo !== '' ? $transactionNo : $orderCode,
                'amount'              => $expectedAmount,
                'enrolled_course_ids' => $result['enrolled_course_ids'],
                'order'               => $result['order'],
            ], 'Thanh toán VNPay thành công và đã tự động ghi danh khóa học.');
        }

        // 5. Giao dịch thất bại hoặc người dùng hủy thanh toán
        $orderModel->markAsFailed((int) $order['id'], $transactionNo !== '' ? $transactionNo : null);

        Response::badRequest(
            'Thanh toán VNPay không thành công hoặc đã bị hủy.',
            [
                'order_code'        => $orderCode,
                'vnp_ResponseCode'  => $responseCode,
                'payment_status'    => 'failed',
            ]
        );
    }

    /**
     * POST /api/v1/payments/vietqr/create
     * Trả thông tin tài khoản ngân hàng, nội dung chuyển khoản (order_code duy nhất ở trạng thái pending)
     * và đường dẫn mã QR VietQR để người dùng quét thanh toán chờ Admin duyệt.
     */
    public function createVietqrPayment(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];
        $input    = self::getRequestInput();

        $order = $this->resolveUserPendingOrder($userId, $input);

        if ((float) $order['final_amount'] <= 0) {
            Response::badRequest('Đơn hàng có giá trị 0 VNĐ, không cần chuyển khoản.');
        }

        $orderModel = new Order();
        $orderModel->updatePaymentMethod((int) $order['id'], 'bank_transfer');

        $vietqr = self::buildVietQrInfo(
            (string) $order['order_code'],
            (float) $order['final_amount']
        );

        Response::success([
            'order_id'       => (int) $order['id'],
            'order_code'     => (string) $order['order_code'],
            'payment_status' => 'pending',
            'payment_method' => 'bank_transfer',
            'amount'         => (float) $order['final_amount'],
            'vietqr'         => $vietqr,
        ], 'Khởi tạo thông tin chuyển khoản VietQR thành công. Vui lòng chuyển khoản đúng nội dung để Admin xác nhận.');
    }

    /**
     * GET /api/v1/orders/my
     * Trả lịch sử đơn hàng, trạng thái thanh toán và danh sách khóa học trong từng đơn của người dùng đang đăng nhập.
     */
    public function myOrders(): never
    {
        $authUser = Auth::requireLogin();
        $userId   = (int) $authUser['id'];

        $orderModel = new Order();
        $orders     = $orderModel->getOrdersByUserId($userId);

        // Đính kèm sẵn thông tin VietQR cho các đơn chuyển khoản đang ở trạng thái pending
        foreach ($orders as &$order) {
            if ($order['payment_status'] === 'pending' && $order['payment_method'] === 'bank_transfer') {
                $order['vietqr'] = self::buildVietQrInfo(
                    (string) $order['order_code'],
                    (float) $order['final_amount']
                );
            }
        }
        unset($order);

        Response::success([
            'orders' => $orders,
            'total'  => count($orders),
        ], 'Lấy lịch sử đơn hàng thành công.');
    }

    /**
     * Tìm và xác minh đơn hàng đang ở trạng thái pending thuộc về người dùng hiện tại
     */
    private function resolveUserPendingOrder(int $userId, array $input): array
    {
        $orderModel = new Order();
        $order      = null;

        if (!empty($input['order_id']) && is_numeric($input['order_id'])) {
            $order = $orderModel->findById((int) $input['order_id']);
        } elseif (!empty($input['order_code'])) {
            $order = $orderModel->findByOrderCode((string) $input['order_code']);
        } else {
            Response::validationError(
                ['order_code' => 'Vui lòng cung cấp order_id hoặc order_code.'],
                'Thiếu thông tin đơn hàng.'
            );
        }

        if ($order === null) {
            Response::notFound('Không tìm thấy đơn hàng yêu cầu.');
        }

        if ((int) $order['user_id'] !== $userId && Auth::role() !== 'admin') {
            Response::forbidden('Bạn không có quyền thanh toán đơn hàng của người khác.');
        }

        if ($order['payment_status'] === 'paid') {
            Response::badRequest('Đơn hàng này đã được thanh toán trước đó.');
        }

        if ($order['payment_status'] !== 'pending') {
            Response::badRequest("Không thể thanh toán đơn hàng ở trạng thái '{$order['payment_status']}'.");
        }

        return $order;
    }

    /**
     * Tạo thông tin ngân hàng, nội dung chuyển khoản (order_code) và URL ảnh mã VietQR
     */
    private static function buildVietQrInfo(string $orderCode, float $amount): array
    {
        $bankId      = (string) env('VIETQR_BANK_ID', 'MB');
        $bankName    = (string) env('VIETQR_BANK_NAME', 'Ngân hàng TMCP Quân đội (MB Bank)');
        $accountNo   = (string) env('VIETQR_ACCOUNT_NO', '090123456789');
        $accountName = (string) env('VIETQR_ACCOUNT_NAME', 'CONG TY GIAO DUC LMS PTIT');
        $template    = (string) env('VIETQR_TEMPLATE', 'compact2');

        $amountInt       = (int) round($amount);
        $transferContent = $orderCode;

        $qrImageUrl = sprintf(
            'https://img.vietqr.io/image/%s-%s-%s.png?amount=%d&addInfo=%s&accountName=%s',
            rawurlencode($bankId),
            rawurlencode($accountNo),
            rawurlencode($template),
            $amountInt,
            rawurlencode($transferContent),
            rawurlencode($accountName)
        );

        return [
            'bank_id'          => $bankId,
            'bank_name'        => $bankName,
            'account_no'       => $accountNo,
            'account_name'     => $accountName,
            'amount'           => $amountInt,
            'transfer_content' => $transferContent,
            'qr_image_url'     => $qrImageUrl,
            'note'             => 'Vui lòng chuyển khoản đúng số tiền và nội dung để Admin xác nhận đơn hàng.',
        ];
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

