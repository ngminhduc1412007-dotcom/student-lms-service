<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Models/Category.php';
require_once dirname(__DIR__) . '/Models/Course.php';

/**
 * Class CourseCatalogController
 * Chức năng Khám phá, Tìm kiếm & Chi tiết khóa học:
 * - GET /api/v1/categories
 * - GET /api/v1/courses
 * - GET /api/v1/courses/{slug}
 */
class CourseCatalogController
{
    private const ALLOWED_PRICE_TYPES = ['free', 'paid'];
    private const ALLOWED_SORTS       = ['newest', 'popular', 'price_asc', 'price_desc'];

    /**
     * GET /api/v1/categories
     * Trả danh sách danh mục kèm tổng số khóa học đã xuất bản (status = 'published') trong mỗi danh mục.
     */
    public function categories(): never
    {
        $categoryModel = new Category();
        $categories    = $categoryModel->getAllWithPublishedCourseCount(true);

        Response::success([
            'categories' => $categories,
            'total'      => count($categories),
        ], 'Lấy danh sách danh mục thành công.');
    }

    /**
     * GET /api/v1/courses
     * Hỗ trợ truy vấn động bằng PDO Prepared Statements theo:
     * - q (từ khóa)
     * - category (ID hoặc slug danh mục)
     * - price_type (free | paid)
     * - min_rating (0 - 5)
     * - sort (newest | popular | price_asc | price_desc)
     * - page và limit
     * Chỉ trả các khóa học có status = 'published'.
     */
    public function index(): never
    {
        $q         = trim((string) ($_GET['q'] ?? ''));
        $category  = trim((string) ($_GET['category'] ?? $_GET['category_id'] ?? ''));
        $priceType = strtolower(trim((string) ($_GET['price_type'] ?? '')));
        $minRating = $_GET['min_rating'] ?? '';
        $sort      = strtolower(trim((string) ($_GET['sort'] ?? 'newest')));
        $page      = isset($_GET['page']) ? (int) $_GET['page'] : 1;
        $limit     = isset($_GET['limit']) ? (int) $_GET['limit'] : 12;

        $errors = [];

        if ($priceType !== '' && !in_array($priceType, self::ALLOWED_PRICE_TYPES, true)) {
            $errors['price_type'] = "Tham số price_type chỉ chấp nhận 'free' hoặc 'paid'.";
        }

        if ($minRating !== '') {
            if (!is_numeric($minRating) || (float) $minRating < 0 || (float) $minRating > 5) {
                $errors['min_rating'] = 'Tham số min_rating phải nằm trong khoảng từ 0 đến 5.';
            }
        }

        if ($sort !== '' && !in_array($sort, self::ALLOWED_SORTS, true)) {
            $errors['sort'] = 'Tham số sort chỉ chấp nhận: newest, popular, price_asc, price_desc.';
        }

        if (!empty($errors)) {
            Response::validationError($errors, 'Tham số lọc khóa học không hợp lệ.');
        }

        $courseModel = new Course();
        $result      = $courseModel->getPublishedCourses([
            'q'          => $q,
            'category'   => $category,
            'price_type' => $priceType,
            'min_rating' => $minRating,
            'sort'       => $sort !== '' ? $sort : 'newest',
            'page'       => max(1, $page),
            'limit'      => min(50, max(1, $limit)),
        ]);

        Response::success($result, 'Lấy danh sách khóa học thành công.');
    }

    /**
     * GET /api/v1/courses/{slug}
     * Trả thông tin khóa học, thông tin giảng viên, điểm sao trung bình,
     * danh sách Chương/Bài học và đánh giá.
     * Bắt buộc ẩn video_url của các bài học có is_preview = 0 nếu người dùng chưa ghi danh.
     */
    public function show(string $slug): never
    {
        $slug = trim($slug);
        if ($slug === '') {
            Response::badRequest('Thiếu đường dẫn định danh (slug) của khóa học.');
        }

        $currentUserId   = Auth::id();
        $currentUserRole = Auth::role();

        $courseModel = new Course();
        $course      = $courseModel->getCourseDetailBySlug($slug, $currentUserId, $currentUserRole);

        if ($course === null) {
            Response::notFound('Không tìm thấy khóa học hoặc khóa học chưa được xuất bản.');
        }

        Response::success($course, 'Lấy thông tin chi tiết khóa học thành công.');
    }
}

