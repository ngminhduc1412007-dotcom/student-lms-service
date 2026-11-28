<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/AdminDashboard.php';
require_once dirname(__DIR__) . '/Models/Order.php';

/**
 * Class AdminController
 * Admin Dashboard - Áp dụng middleware requireRole(['admin']) cho toàn bộ tuyến đường /api/v1/admin/*
 */
class AdminController
{
    private array $adminUser;
    private AdminDashboard $model;

    public function __construct()
    {
        // Bắt buộc vai trò admin cho mọi route /api/v1/admin/* (trả 403 Forbidden với mọi tài khoản khác)
        $this->adminUser = Auth::requireRole(['admin']);
        $this->model     = new AdminDashboard();
    }

    // ========================================================================
    // 1. GET /api/v1/admin/stats
    // ========================================================================

    /**
     * GET /api/v1/admin/stats?months=12
     * Tổng hợp doanh thu 6–12 tháng gần nhất (GROUP BY DATE_FORMAT(created_at, '%Y-%m')),
     * số học viên mới, số khóa học đang bán và top khóa học bán chạy.
     */
    public function stats(): never
    {
        $months = isset($_GET['months']) && is_numeric($_GET['months']) ? (int) $_GET['months'] : 12;
        $months = min(12, max(6, $months));

        $stats = $this->model->getStats($months);
        Response::success($stats, 'Lấy dữ liệu thống kê quản trị thành công.');
    }

    // ========================================================================
    // 2. QUẢN LÝ & DUYỆT KHÓA HỌC
    // ========================================================================

    /**
     * GET /api/v1/admin/courses
     */
    public function listCourses(): never
    {
        $result = $this->model->getCourses([
            'q'           => $_GET['q'] ?? '',
            'status'      => $_GET['status'] ?? '',
            'category_id' => $_GET['category_id'] ?? '',
            'page'        => $_GET['page'] ?? 1,
            'limit'       => $_GET['limit'] ?? 15,
        ]);

        Response::success($result, 'Lấy danh sách khóa học quản trị thành công.');
    }

    /**
     * PATCH /api/v1/admin/courses/{id}/status
     * Duyệt (published), từ chối (rejected), ẩn (hidden/archived) hoặc đưa về draft/pending.
     */
    public function updateCourseStatus(int $courseId): never
    {
        if ($courseId <= 0) {
            Response::badRequest('Mã khóa học không hợp lệ.');
        }

        $input   = self::getRequestInput();
        $status  = strtolower(trim((string) ($input['status'] ?? '')));
        $allowed = ['published', 'rejected', 'hidden', 'archived', 'draft', 'pending'];

        if ($status === '' || !in_array($status, $allowed, true)) {
            Response::validationError(
                ['status' => 'Trạng thái không hợp lệ. Chấp nhận: published, rejected, hidden, archived, draft, pending.'],
                'Dữ liệu cập nhật trạng thái khóa học không hợp lệ.'
            );
        }

        $updated = $this->model->updateCourseStatus($courseId, $status);
        if ($updated === null) {
            Response::notFound('Không tìm thấy khóa học yêu cầu.');
        }

        Response::success(['course' => $updated], "Cập nhật trạng thái khóa học sang '{$updated['status']}' thành công.");
    }

    // ========================================================================
    // 3. QUẢN LÝ NGƯỜI DÙNG
    // ========================================================================

    /**
     * GET /api/v1/admin/users
     */
    public function listUsers(): never
    {
        $result = $this->model->getUsers([
            'q'         => $_GET['q'] ?? '',
            'role'      => $_GET['role'] ?? '',
            'is_active' => $_GET['is_active'] ?? '',
            'page'      => $_GET['page'] ?? 1,
            'limit'     => $_GET['limit'] ?? 15,
        ]);

        Response::success($result, 'Lấy danh sách người dùng thành công.');
    }

    /**
     * PATCH /api/v1/admin/users/{id}
     * Khóa/mở tài khoản (is_active = 0/1) và nâng quyền lên instructor (hoặc đổi role).
     */
    public function updateUser(int $userId): never
    {
        if ($userId <= 0) {
            Response::badRequest('Mã người dùng không hợp lệ.');
        }

        $input    = self::getRequestInput();
        $isActive = null;
        $role     = null;
        $errors   = [];

        if (array_key_exists('is_active', $input)) {
            $isActive = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive === null) {
                $errors['is_active'] = 'Giá trị is_active phải là 0 hoặc 1.';
            } else {
                $isActive = $isActive ? 1 : 0;
            }
        }

        if (array_key_exists('role', $input) && trim((string) $input['role']) !== '') {
            $role = strtolower(trim((string) $input['role']));
            if (!in_array($role, ['student', 'instructor', 'admin'], true)) {
                $errors['role'] = 'Vai trò không hợp lệ (student, instructor, admin).';
            }
        }

        if ($isActive === null && $role === null) {
            $errors['payload'] = 'Vui lòng truyền ít nhất một trường cần cập nhật (is_active hoặc role).';
        }

        // Bảo vệ an toàn: không cho phép Admin tự khóa hoặc tự hạ quyền tài khoản của chính mình
        if ($userId === (int) $this->adminUser['id']) {
            if ($isActive === 0) {
                $errors['is_active'] = 'Không thể tự khóa tài khoản quản trị viên đang đăng nhập.';
            }
            if ($role !== null && $role !== 'admin') {
                $errors['role'] = 'Không thể tự hạ quyền tài khoản quản trị viên đang đăng nhập.';
            }
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu cập nhật người dùng không hợp lệ.');
        }

        $updated = $this->model->updateUserAdminFields($userId, $isActive, $role);
        if ($updated === null) {
            Response::notFound('Không tìm thấy tài khoản người dùng.');
        }

        Response::success(['user' => $updated], 'Cập nhật tài khoản người dùng thành công.');
    }

    // ========================================================================
    // 4. CRUD DANH MỤC (/api/v1/admin/categories)
    // ========================================================================

    public function listCategories(): never
    {
        $categories = $this->model->getAllCategories();
        Response::success([
            'categories' => $categories,
            'total'      => count($categories),
        ], 'Lấy danh sách danh mục quản trị thành công.');
    }

    public function createCategory(): never
    {
        $input       = self::getRequestInput();
        $name        = trim((string) ($input['name'] ?? ''));
        $parentId    = isset($input['parent_id']) && is_numeric($input['parent_id']) ? (int) $input['parent_id'] : null;
        $description = isset($input['description']) ? trim((string) $input['description']) : null;
        $icon        = isset($input['icon']) ? trim((string) $input['icon']) : null;
        $status      = trim((string) ($input['status'] ?? 'active'));

        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Tên danh mục không được để trống và tối đa 100 ký tự.';
        }
        if (!in_array($status, ['active', 'inactive'], true)) {
            $errors['status'] = "Trạng thái danh mục chỉ nhận 'active' hoặc 'inactive'.";
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu tạo danh mục không hợp lệ.');
        }

        $slugSource = !empty($input['slug']) ? (string) $input['slug'] : $name;
        $slug       = $this->model->generateUniqueCategorySlug($slugSource);

        $category = $this->model->createCategory([
            'parent_id'   => $parentId,
            'name'        => $name,
            'slug'        => $slug,
            'description' => $description !== '' ? $description : null,
            'icon'        => $icon !== '' ? $icon : null,
            'status'      => $status,
        ]);

        Response::created(['category' => $category], 'Tạo danh mục mới thành công.');
    }

    public function updateCategory(int $categoryId): never
    {
        $existing = $this->model->findCategoryById($categoryId);
        if ($existing === null) {
            Response::notFound('Không tìm thấy danh mục yêu cầu.');
        }

        $input       = self::getRequestInput();
        $name        = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $existing['name'];
        $parentId    = array_key_exists('parent_id', $input)
            ? (is_numeric($input['parent_id']) ? (int) $input['parent_id'] : null)
            : ($existing['parent_id'] !== null ? (int) $existing['parent_id'] : null);
        $description = array_key_exists('description', $input) ? trim((string) $input['description']) : $existing['description'];
        $icon        = array_key_exists('icon', $input) ? trim((string) $input['icon']) : $existing['icon'];
        $status      = array_key_exists('status', $input) ? trim((string) $input['status']) : (string) $existing['status'];

        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Tên danh mục không được để trống và tối đa 100 ký tự.';
        }
        if ($parentId === $categoryId) {
            $errors['parent_id'] = 'Danh mục không thể tự làm danh mục cha của chính nó.';
        }
        if (!in_array($status, ['active', 'inactive'], true)) {
            $errors['status'] = "Trạng thái danh mục chỉ nhận 'active' hoặc 'inactive'.";
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu cập nhật danh mục không hợp lệ.');
        }

        $slug = (string) $existing['slug'];
        if (!empty($input['slug'])) {
            $slug = $this->model->generateUniqueCategorySlug((string) $input['slug'], $categoryId);
        } elseif ($name !== (string) $existing['name']) {
            $slug = $this->model->generateUniqueCategorySlug($name, $categoryId);
        }

        $updated = $this->model->updateCategory($categoryId, [
            'parent_id'   => $parentId,
            'name'        => $name,
            'slug'        => $slug,
            'description' => $description !== '' ? $description : null,
            'icon'        => $icon !== '' ? $icon : null,
            'status'      => $status,
        ]);

        Response::success(['category' => $updated], 'Cập nhật danh mục thành công.');
    }

    public function deleteCategory(int $categoryId): never
    {
        if ($this->model->findCategoryById($categoryId) === null) {
            Response::notFound('Không tìm thấy danh mục yêu cầu.');
        }

        $this->model->deleteCategory($categoryId);
        Response::success(null, 'Xóa danh mục thành công.');
    }

    // ========================================================================
    // 5. CRUD MÃ GIẢM GIÁ (/api/v1/admin/coupons)
    // ========================================================================

    public function listCoupons(): never
    {
        $coupons = $this->model->getAllCoupons();
        Response::success([
            'coupons' => $coupons,
            'total'   => count($coupons),
        ], 'Lấy danh sách mã giảm giá thành công.');
    }

    public function createCoupon(): never
    {
        $input = self::getRequestInput();
        $data  = $this->validateCouponPayload($input, null);

        $coupon = $this->model->createCoupon($data);
        Response::created(['coupon' => $coupon], 'Tạo mã giảm giá mới thành công.');
    }

    public function updateCoupon(int $couponId): never
    {
        $existing = $this->model->findCouponById($couponId);
        if ($existing === null) {
            Response::notFound('Không tìm thấy mã giảm giá yêu cầu.');
        }

        $input  = array_merge($existing, self::getRequestInput());
        $data   = $this->validateCouponPayload($input, $couponId);
        $coupon = $this->model->updateCoupon($couponId, $data);

        Response::success(['coupon' => $coupon], 'Cập nhật mã giảm giá thành công.');
    }

    public function deleteCoupon(int $couponId): never
    {
        if ($this->model->findCouponById($couponId) === null) {
            Response::notFound('Không tìm thấy mã giảm giá yêu cầu.');
        }

        $this->model->deleteCoupon($couponId);
        Response::success(null, 'Xóa mã giảm giá thành công.');
    }

    // ========================================================================
    // 6. QUẢN LÝ & DUYỆT ĐƠN HÀNG CHUYỂN KHOẢN
    // ========================================================================

    /**
     * GET /api/v1/admin/orders
     */
    public function listOrders(): never
    {
        $result = $this->model->getOrders([
            'payment_status' => $_GET['payment_status'] ?? $_GET['status'] ?? '',
            'payment_method' => $_GET['payment_method'] ?? '',
            'q'              => $_GET['q'] ?? '',
            'page'           => $_GET['page'] ?? 1,
            'limit'          => $_GET['limit'] ?? 15,
        ]);

        Response::success($result, 'Lấy danh sách đơn hàng thành công.');
    }

    /**
     * PATCH /api/v1/admin/orders/{id}/approve
     * Duyệt đơn hàng chuyển khoản VietQR: chuyển payment_status sang 'paid'
     * và tự động tạo bản ghi trong enrollments trong một MySQL Transaction.
     */
    public function approveOrder(int $orderId): never
    {
        if ($orderId <= 0) {
            Response::badRequest('Mã đơn hàng không hợp lệ.');
        }

        $orderModel = new Order();
        $order      = $orderModel->findById($orderId);

        if ($order === null) {
            Response::notFound('Không tìm thấy đơn hàng yêu cầu.');
        }

        if ($order['payment_status'] === 'paid') {
            Response::badRequest('Đơn hàng này đã được duyệt thanh toán trước đó.');
        }

        if ($order['payment_status'] !== 'pending') {
            Response::badRequest("Không thể duyệt đơn hàng đang ở trạng thái '{$order['payment_status']}'.");
        }

        $input          = self::getRequestInput();
        $transactionRef = !empty($input['transaction_ref'])
            ? trim((string) $input['transaction_ref'])
            : 'ADMIN-APPROVE-' . (string) $order['order_code'];

        $paymentMethod = (string) ($order['payment_method'] ?: 'bank_transfer');

        // Cập nhật orders -> 'paid' và tự động chèn enrollments trong một Transaction
        $result = $orderModel->markAsPaidAndEnroll($orderId, $paymentMethod, $transactionRef);

        Response::success([
            'order'               => $result['order'],
            'enrolled_course_ids' => $result['enrolled_course_ids'],
        ], 'Duyệt đơn hàng chuyển khoản thành công và đã tự động ghi danh khóa học cho học viên.');
    }

    // ========================================================================
    // HELPERS
    // ========================================================================

    private function validateCouponPayload(array $input, ?int $excludeId): array
    {
        $code              = strtoupper(trim((string) ($input['code'] ?? '')));
        $description       = isset($input['description']) ? trim((string) $input['description']) : null;
        $discountType      = strtolower(trim((string) ($input['discount_type'] ?? 'percent')));
        $discountValue     = isset($input['discount_value']) ? (float) $input['discount_value'] : -1.0;
        $minOrderAmount    = isset($input['min_order_amount']) && $input['min_order_amount'] !== '' ? (float) $input['min_order_amount'] : 0.0;
        $maxDiscountAmount = isset($input['max_discount_amount']) && $input['max_discount_amount'] !== '' ? (float) $input['max_discount_amount'] : null;
        $usageLimitRaw     = $input['usage_limit'] ?? $input['max_uses'] ?? null;
        $usageLimit        = ($usageLimitRaw !== null && $usageLimitRaw !== '') ? (int) $usageLimitRaw : null;
        $startsAt          = !empty($input['starts_at']) ? date('Y-m-d H:i:s', strtotime((string) $input['starts_at'])) : null;
        $expiresAt         = !empty($input['expires_at']) ? date('Y-m-d H:i:s', strtotime((string) $input['expires_at'])) : null;
        $isActive          = isset($input['is_active']) ? (filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 1;

        $errors = [];

        if ($code === '' || !preg_match('/^[A-Z0-9_\-]{3,50}$/', $code)) {
            $errors['code'] = 'Mã giảm giá phải từ 3–50 ký tự gồm chữ in hoa, số, dấu gạch ngang hoặc gạch dưới.';
        } elseif ($this->model->couponCodeExists($code, $excludeId)) {
            $errors['code'] = 'Mã giảm giá này đã tồn tại.';
        }

        if (!in_array($discountType, ['percent', 'fixed'], true)) {
            $errors['discount_type'] = "Loại giảm giá chỉ chấp nhận 'percent' hoặc 'fixed'.";
        }

        if ($discountValue <= 0) {
            $errors['discount_value'] = 'Giá trị giảm giá phải lớn hơn 0.';
        } elseif ($discountType === 'percent' && $discountValue > 100) {
            $errors['discount_value'] = 'Phần trăm giảm giá không được vượt quá 100%.';
        }

        if ($minOrderAmount < 0) {
            $errors['min_order_amount'] = 'Giá trị đơn tối thiểu không được âm.';
        }

        if ($usageLimit !== null && $usageLimit < 1) {
            $errors['usage_limit'] = 'Số lượt sử dụng tối đa phải lớn hơn hoặc bằng 1.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu mã giảm giá không hợp lệ.');
        }

        return [
            'code'                => $code,
            'description'         => $description !== '' ? $description : null,
            'discount_type'       => $discountType,
            'discount_value'      => $discountValue,
            'min_order_amount'    => $minOrderAmount,
            'max_discount_amount' => $maxDiscountAmount,
            'usage_limit'         => $usageLimit,
            'starts_at'           => $startsAt,
            'expires_at'          => $expiresAt,
            'is_active'           => $isActive,
        ];
    }

    private static function getRequestInput(): array
    {
        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                return array_merge($_POST, $decoded);
            }

            parse_str($rawBody, $parsedForm);
            if (is_array($parsedForm) && !empty($parsedForm)) {
                return array_merge($_POST, $parsedForm);
            }
        }

        return $_POST;
    }
}

