<?php

require_once dirname(__DIR__) . '/Core/Auth.php';
require_once dirname(__DIR__) . '/Core/Response.php';
require_once dirname(__DIR__) . '/Core/UploadService.php';
require_once dirname(__DIR__) . '/Models/InstructorStudio.php';

/**
 * Class InstructorController
 * Instructor Studio - Áp dụng middleware requireRole(['instructor', 'admin'])
 * và kiểm tra quyền sở hữu (courses.instructor_id === current_user_id) để chống IDOR.
 */
class InstructorController
{
    private array $authUser;
    private InstructorStudio $model;

    public function __construct()
    {
        // Bắt buộc vai trò instructor hoặc admin cho mọi thao tác trong Instructor Studio
        $this->authUser = Auth::requireRole(['instructor', 'admin']);
        $this->model    = new InstructorStudio();
    }

    // ========================================================================
    // 1. CRUD KHÓA HỌC & GỬI DUYỆT
    // ========================================================================

    /**
     * GET /api/v1/instructor/courses
     */
    public function listCourses(): never
    {
        $statusFilter = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $courses      = $this->model->getInstructorCourses((int) $this->authUser['id'], $statusFilter);

        Response::success([
            'courses' => $courses,
            'total'   => count($courses),
        ], 'Lấy danh sách khóa học của giảng viên thành công.');
    }

    /**
     * POST /api/v1/instructor/courses
     * Tự sinh slug tiếng Việt không dấu không trùng, xử lý upload ảnh bìa (thumbnail) qua UploadService.
     */
    public function createCourse(): never
    {
        $input = self::getRequestInput();

        $title            = trim((string) ($input['title'] ?? ''));
        $categoryId       = isset($input['category_id']) && $input['category_id'] !== '' ? (int) $input['category_id'] : null;
        $shortDescription = isset($input['short_description']) ? trim((string) $input['short_description']) : null;
        $description      = isset($input['description']) ? (string) $input['description'] : null;
        $previewVideoUrl  = isset($input['preview_video_url']) ? trim((string) $input['preview_video_url']) : null;
        $price            = isset($input['price']) && $input['price'] !== '' ? (float) $input['price'] : 0.0;
        $discountPrice    = isset($input['discount_price']) && $input['discount_price'] !== '' ? (float) $input['discount_price'] : null;
        $level            = trim((string) ($input['level'] ?? 'all'));
        $language         = trim((string) ($input['language'] ?? 'Tiếng Việt'));
        $durationMinutes  = isset($input['duration_minutes']) ? max(0, (int) $input['duration_minutes']) : 0;

        $errors = $this->validateCourseInput($title, $price, $discountPrice, $level);
        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu tạo khóa học không hợp lệ.');
        }

        // Xử lý upload ảnh bìa khóa học (nếu có gửi kèm $_FILES['thumbnail'])
        $thumbnailPath = isset($input['thumbnail']) ? trim((string) $input['thumbnail']) : null;
        if (!empty($_FILES['thumbnail']) && is_array($_FILES['thumbnail']) && ($_FILES['thumbnail']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $uploaded      = UploadService::uploadImage($_FILES['thumbnail'], 'courses');
                $thumbnailPath = $uploaded['path'];
            } catch (Throwable $e) {
                Response::validationError(['thumbnail' => $e->getMessage()], $e->getMessage());
            }
        }

        // Tự sinh slug tiếng Việt không dấu không trùng
        $slugSource = !empty($input['slug']) ? (string) $input['slug'] : $title;
        $slug       = $this->model->generateUniqueCourseSlug($slugSource);

        $course = $this->model->createCourse([
            'instructor_id'     => (int) $this->authUser['id'],
            'category_id'       => $categoryId,
            'title'             => $title,
            'slug'              => $slug,
            'short_description' => $shortDescription !== '' ? $shortDescription : null,
            'description'       => $description !== '' ? $description : null,
            'thumbnail'         => $thumbnailPath !== '' ? $thumbnailPath : null,
            'preview_video_url' => $previewVideoUrl !== '' ? $previewVideoUrl : null,
            'price'             => $price,
            'discount_price'    => $discountPrice,
            'level'             => $level,
            'language'          => $language !== '' ? $language : 'Tiếng Việt',
            'duration_minutes'  => $durationMinutes,
            'status'            => 'draft',
        ]);

        Response::created(['course' => $course], 'Tạo khóa học mới (trạng thái draft) thành công.');
    }

    /**
     * PUT /api/v1/instructor/courses/{id}
     */
    public function updateCourse(int $courseId): never
    {
        $existing = $this->requireCourseOwnership($courseId);
        $input    = self::getRequestInput();

        $title            = array_key_exists('title', $input) ? trim((string) $input['title']) : (string) $existing['title'];
        $categoryId       = array_key_exists('category_id', $input)
            ? ($input['category_id'] !== '' && $input['category_id'] !== null ? (int) $input['category_id'] : null)
            : ($existing['category_id'] !== null ? (int) $existing['category_id'] : null);
        $shortDescription = array_key_exists('short_description', $input) ? trim((string) $input['short_description']) : $existing['short_description'];
        $description      = array_key_exists('description', $input) ? (string) $input['description'] : $existing['description'];
        $previewVideoUrl  = array_key_exists('preview_video_url', $input) ? trim((string) $input['preview_video_url']) : $existing['preview_video_url'];
        $price            = array_key_exists('price', $input) ? (float) $input['price'] : (float) $existing['price'];
        $discountPrice    = array_key_exists('discount_price', $input)
            ? ($input['discount_price'] !== '' && $input['discount_price'] !== null ? (float) $input['discount_price'] : null)
            : ($existing['discount_price'] !== null ? (float) $existing['discount_price'] : null);
        $level            = array_key_exists('level', $input) ? trim((string) $input['level']) : (string) $existing['level'];
        $language         = array_key_exists('language', $input) ? trim((string) $input['language']) : (string) $existing['language'];
        $durationMinutes  = array_key_exists('duration_minutes', $input) ? max(0, (int) $input['duration_minutes']) : (int) $existing['duration_minutes'];

        $errors = $this->validateCourseInput($title, $price, $discountPrice, $level);
        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu cập nhật khóa học không hợp lệ.');
        }

        // Xử lý cập nhật ảnh bìa mới nếu có file upload
        $thumbnailPath = array_key_exists('thumbnail', $input) ? trim((string) $input['thumbnail']) : $existing['thumbnail'];
        if (!empty($_FILES['thumbnail']) && is_array($_FILES['thumbnail']) && ($_FILES['thumbnail']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $uploaded = UploadService::uploadImage($_FILES['thumbnail'], 'courses');
                if (!empty($existing['thumbnail']) && str_starts_with((string) $existing['thumbnail'], '/storage/uploads/')) {
                    UploadService::delete((string) $existing['thumbnail']);
                }
                $thumbnailPath = $uploaded['path'];
            } catch (Throwable $e) {
                Response::validationError(['thumbnail' => $e->getMessage()], $e->getMessage());
            }
        }

        // Cập nhật slug không trùng nếu tiêu đề hoặc slug thay đổi
        $slug = (string) $existing['slug'];
        if (!empty($input['slug'])) {
            $slug = $this->model->generateUniqueCourseSlug((string) $input['slug'], $courseId);
        } elseif ($title !== (string) $existing['title']) {
            $slug = $this->model->generateUniqueCourseSlug($title, $courseId);
        }

        $updated = $this->model->updateCourse($courseId, [
            'category_id'       => $categoryId,
            'title'             => $title,
            'slug'              => $slug,
            'short_description' => $shortDescription !== '' ? $shortDescription : null,
            'description'       => $description !== '' ? $description : null,
            'thumbnail'         => $thumbnailPath !== '' ? $thumbnailPath : null,
            'preview_video_url' => $previewVideoUrl !== '' ? $previewVideoUrl : null,
            'price'             => $price,
            'discount_price'    => $discountPrice,
            'level'             => $level,
            'language'          => $language !== '' ? $language : 'Tiếng Việt',
            'duration_minutes'  => $durationMinutes,
        ]);

        Response::success(['course' => $updated], 'Cập nhật thông tin khóa học thành công.');
    }

    /**
     * DELETE /api/v1/instructor/courses/{id}
     */
    public function deleteCourse(int $courseId): never
    {
        $existing = $this->requireCourseOwnership($courseId);

        if ($this->model->courseHasOrders($courseId)) {
            // Khóa học đã có đơn hàng -> chuyển sang archived thay vì xóa cứng để bảo toàn lịch sử giao dịch
            $archived = $this->model->updateCourseStatus($courseId, 'archived');
            Response::success(
                ['course' => $archived, 'archived' => true],
                'Khóa học đã có phát sinh đơn hàng nên đã được chuyển sang trạng thái lưu trữ (archived).'
            );
        }

        $this->model->deleteCourse($courseId);

        if (!empty($existing['thumbnail']) && str_starts_with((string) $existing['thumbnail'], '/storage/uploads/')) {
            UploadService::delete((string) $existing['thumbnail']);
        }

        Response::success(null, 'Xóa khóa học thành công.');
    }

    /**
     * PATCH /api/v1/instructor/courses/{id}/submit
     * Chuyển trạng thái khóa học từ draft sang pending để gửi Admin duyệt.
     */
    public function submitCourse(int $courseId): never
    {
        $existing = $this->requireCourseOwnership($courseId);

        if (($existing['status'] ?? '') !== 'draft') {
            Response::badRequest(
                "Chỉ khóa học đang ở trạng thái 'draft' mới có thể gửi duyệt (trạng thái hiện tại: '{$existing['status']}')."
            );
        }

        $updated = $this->model->updateCourseStatus($courseId, 'pending');

        Response::success(['course' => $updated], 'Đã gửi duyệt khóa học thành công (trạng thái: pending).');
    }

    // ========================================================================
    // 2. CRUD SECTIONS (CHƯƠNG HỌC)
    // ========================================================================

    /**
     * POST /api/v1/instructor/courses/{course_id}/sections (hoặc POST /api/v1/instructor/sections)
     */
    public function createSection(?int $courseId = null): never
    {
        $input    = self::getRequestInput();
        $courseId = $courseId ?? (isset($input['course_id']) ? (int) $input['course_id'] : 0);

        $this->requireCourseOwnership($courseId);

        $title       = trim((string) ($input['title'] ?? ''));
        $description = isset($input['description']) ? trim((string) $input['description']) : null;
        $sortOrder   = isset($input['sort_order']) && is_numeric($input['sort_order']) ? (int) $input['sort_order'] : null;

        if ($title === '' || mb_strlen($title) > 200) {
            Response::validationError(
                ['title' => 'Tiêu đề chương học không được để trống và tối đa 200 ký tự.'],
                'Dữ liệu chương học không hợp lệ.'
            );
        }

        $section = $this->model->createSection($courseId, $title, $description !== '' ? $description : null, $sortOrder);
        Response::created(['section' => $section], 'Tạo chương học mới thành công.');
    }

    /**
     * PUT /api/v1/instructor/sections/{id}
     */
    public function updateSection(int $sectionId): never
    {
        $existing = $this->requireSectionOwnership($sectionId);
        $input    = self::getRequestInput();

        $title       = array_key_exists('title', $input) ? trim((string) $input['title']) : (string) $existing['title'];
        $description = array_key_exists('description', $input) ? trim((string) $input['description']) : $existing['description'];
        $sortOrder   = array_key_exists('sort_order', $input) && is_numeric($input['sort_order'])
            ? (int) $input['sort_order']
            : (int) $existing['sort_order'];

        if ($title === '' || mb_strlen($title) > 200) {
            Response::validationError(
                ['title' => 'Tiêu đề chương học không được để trống và tối đa 200 ký tự.'],
                'Dữ liệu chương học không hợp lệ.'
            );
        }

        $updated = $this->model->updateSection($sectionId, $title, $description !== '' ? $description : null, $sortOrder);
        Response::success(['section' => $updated], 'Cập nhật chương học thành công.');
    }

    /**
     * DELETE /api/v1/instructor/sections/{id}
     */
    public function deleteSection(int $sectionId): never
    {
        $this->requireSectionOwnership($sectionId);
        $this->model->deleteSection($sectionId);

        Response::success(null, 'Xóa chương học thành công.');
    }

    // ========================================================================
    // 3. CRUD LESSONS (BÀI HỌC) & REORDER
    // ========================================================================

    /**
     * POST /api/v1/instructor/sections/{section_id}/lessons (hoặc POST /api/v1/instructor/lessons)
     */
    public function createLesson(?int $sectionId = null): never
    {
        $input     = self::getRequestInput();
        $sectionId = $sectionId ?? (isset($input['section_id']) ? (int) $input['section_id'] : 0);

        $section  = $this->requireSectionOwnership($sectionId);
        $courseId = (int) $section['course_id'];

        $title           = trim((string) ($input['title'] ?? ''));
        $lessonType      = trim((string) ($input['lesson_type'] ?? 'video'));
        $videoUrl        = isset($input['video_url']) ? trim((string) $input['video_url']) : null;
        $content         = isset($input['content']) ? (string) $input['content'] : null;
        $durationSeconds = isset($input['duration_seconds']) ? max(0, (int) $input['duration_seconds']) : 0;
        $isPreview       = !empty($input['is_preview']) ? 1 : 0;
        $sortOrder       = isset($input['sort_order']) && is_numeric($input['sort_order']) ? (int) $input['sort_order'] : null;

        $errors = $this->validateLessonInput($title, $lessonType);
        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu bài học không hợp lệ.');
        }

        // Hỗ trợ upload tài liệu PDF đính kèm qua UploadService
        $attachmentPath = isset($input['attachment_path']) ? trim((string) $input['attachment_path']) : null;
        $pdfFile        = $_FILES['attachment'] ?? $_FILES['pdf'] ?? null;
        if (is_array($pdfFile) && ($pdfFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $uploaded       = UploadService::uploadPdf($pdfFile, 'documents');
                $attachmentPath = $uploaded['path'];
            } catch (Throwable $e) {
                Response::validationError(['attachment' => $e->getMessage()], $e->getMessage());
            }
        }

        $slug   = $this->model->generateUniqueLessonSlug($courseId, $title);
        $lesson = $this->model->createLesson([
            'section_id'       => $sectionId,
            'course_id'        => $courseId,
            'title'            => $title,
            'slug'             => $slug,
            'lesson_type'      => $lessonType,
            'video_url'        => $videoUrl !== '' ? $videoUrl : null,
            'attachment_path'  => $attachmentPath !== '' ? $attachmentPath : null,
            'content'          => $content !== '' ? $content : null,
            'duration_seconds' => $durationSeconds,
            'is_preview'       => $isPreview,
            'sort_order'       => $sortOrder,
        ]);

        Response::created(['lesson' => $lesson], 'Tạo bài học mới thành công.');
    }

    /**
     * PUT /api/v1/instructor/lessons/{id}
     */
    public function updateLesson(int $lessonId): never
    {
        $existing = $this->requireLessonOwnership($lessonId);
        $courseId = (int) $existing['course_id'];
        $input    = self::getRequestInput();

        $sectionId = array_key_exists('section_id', $input) && is_numeric($input['section_id'])
            ? (int) $input['section_id']
            : (int) $existing['section_id'];

        // Nếu đổi sang section khác, kiểm tra section mới thuộc cùng khóa học của giảng viên
        if ($sectionId !== (int) $existing['section_id']) {
            $targetSection = $this->requireSectionOwnership($sectionId);
            if ((int) $targetSection['course_id'] !== $courseId) {
                Response::validationError(['section_id' => 'Chương học đích không thuộc cùng khóa học này.'], 'Dữ liệu không hợp lệ.');
            }
        }

        $title           = array_key_exists('title', $input) ? trim((string) $input['title']) : (string) $existing['title'];
        $lessonType      = array_key_exists('lesson_type', $input) ? trim((string) $input['lesson_type']) : (string) $existing['lesson_type'];
        $videoUrl        = array_key_exists('video_url', $input) ? trim((string) $input['video_url']) : $existing['video_url'];
        $content         = array_key_exists('content', $input) ? (string) $input['content'] : $existing['content'];
        $durationSeconds = array_key_exists('duration_seconds', $input) ? max(0, (int) $input['duration_seconds']) : (int) $existing['duration_seconds'];
        $isPreview       = array_key_exists('is_preview', $input) ? (!empty($input['is_preview']) ? 1 : 0) : (int) $existing['is_preview'];
        $sortOrder       = array_key_exists('sort_order', $input) && is_numeric($input['sort_order']) ? (int) $input['sort_order'] : (int) $existing['sort_order'];

        $errors = $this->validateLessonInput($title, $lessonType);
        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu bài học không hợp lệ.');
        }

        $attachmentPath = array_key_exists('attachment_path', $input) ? trim((string) $input['attachment_path']) : $existing['attachment_path'];
        $pdfFile        = $_FILES['attachment'] ?? $_FILES['pdf'] ?? null;
        if (is_array($pdfFile) && ($pdfFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $uploaded = UploadService::uploadPdf($pdfFile, 'documents');
                if (!empty($existing['attachment_path']) && str_starts_with((string) $existing['attachment_path'], '/storage/uploads/')) {
                    UploadService::delete((string) $existing['attachment_path']);
                }
                $attachmentPath = $uploaded['path'];
            } catch (Throwable $e) {
                Response::validationError(['attachment' => $e->getMessage()], $e->getMessage());
            }
        }

        $slug = ($title !== (string) $existing['title'])
            ? $this->model->generateUniqueLessonSlug($courseId, $title, $lessonId)
            : (string) $existing['slug'];

        $updated = $this->model->updateLesson($lessonId, [
            'section_id'       => $sectionId,
            'title'            => $title,
            'slug'             => $slug,
            'lesson_type'      => $lessonType,
            'video_url'        => $videoUrl !== '' ? $videoUrl : null,
            'attachment_path'  => $attachmentPath !== '' ? $attachmentPath : null,
            'content'          => $content !== '' ? $content : null,
            'duration_seconds' => $durationSeconds,
            'is_preview'       => $isPreview,
            'sort_order'       => $sortOrder,
        ]);

        Response::success(['lesson' => $updated], 'Cập nhật bài học thành công.');
    }

    /**
     * DELETE /api/v1/instructor/lessons/{id}
     */
    public function deleteLesson(int $lessonId): never
    {
        $existing = $this->requireLessonOwnership($lessonId);
        $this->model->deleteLesson($lessonId);

        if (!empty($existing['attachment_path']) && str_starts_with((string) $existing['attachment_path'], '/storage/uploads/')) {
            UploadService::delete((string) $existing['attachment_path']);
        }

        Response::success(null, 'Xóa bài học thành công.');
    }

    /**
     * PATCH /api/v1/instructor/lessons/reorder
     * Cập nhật cột sort_order cho danh sách bài học (hỗ trợ cả [{id, sort_order, section_id}] hoặc [lesson_id_1, lesson_id_2]).
     */
    public function reorderLessons(): never
    {
        $input    = self::getRequestInput();
        $rawItems = $input['lessons'] ?? $input['items'] ?? $input['order'] ?? null;

        if (!is_array($rawItems) || empty($rawItems)) {
            Response::validationError(
                ['lessons' => 'Vui lòng gửi danh sách bài học cần sắp xếp (lessons).'],
                'Dữ liệu sắp xếp không hợp lệ.'
            );
        }

        $normalized = [];
        $lessonIds  = [];

        foreach ($rawItems as $index => $item) {
            if (is_numeric($item) && (int) $item > 0) {
                $id           = (int) $item;
                $normalized[] = ['id' => $id, 'sort_order' => $index + 1, 'section_id' => null];
                $lessonIds[]  = $id;
            } elseif (is_array($item) && isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0) {
                $id           = (int) $item['id'];
                $sortOrder    = isset($item['sort_order']) && is_numeric($item['sort_order']) ? (int) $item['sort_order'] : ($index + 1);
                $sectionId    = isset($item['section_id']) && is_numeric($item['section_id']) ? (int) $item['section_id'] : null;
                $normalized[] = ['id' => $id, 'sort_order' => $sortOrder, 'section_id' => $sectionId];
                $lessonIds[]  = $id;
            }
        }

        if (empty($normalized)) {
            Response::validationError(['lessons' => 'Danh sách bài học không hợp lệ.'], 'Dữ liệu sắp xếp không hợp lệ.');
        }

        // Chống IDOR: xác minh TẤT CẢ bài học cần sắp xếp đều thuộc khóa học của giảng viên hiện tại
        $uniqueIds   = array_values(array_unique($lessonIds));
        $lessonMap   = $this->model->getLessonsWithOwnerByIds($uniqueIds);
        $currentUid  = (int) $this->authUser['id'];
        $isAdmin     = ($this->authUser['role'] ?? '') === 'admin';

        foreach ($uniqueIds as $lid) {
            if (!isset($lessonMap[$lid])) {
                Response::notFound("Không tìm thấy bài học có ID = {$lid}.");
            }
            if (!$isAdmin && (int) $lessonMap[$lid]['instructor_id'] !== $currentUid) {
                Response::forbidden("Bạn không có quyền sắp xếp bài học ID = {$lid} của giảng viên khác.");
            }
        }

        $updatedCount = $this->model->reorderLessons($normalized);

        Response::success([
            'updated_count' => $updatedCount,
            'lessons'       => $normalized,
        ], 'Cập nhật thứ tự bài học thành công.');
    }

    // ========================================================================
    // 4. CRUD QUIZZES & QUIZ_QUESTIONS
    // ========================================================================

    /**
     * POST /api/v1/instructor/quizzes
     */
    public function createQuiz(): never
    {
        $input    = self::getRequestInput();
        $courseId = isset($input['course_id']) ? (int) $input['course_id'] : 0;

        $this->requireCourseOwnership($courseId);

        $lessonId = isset($input['lesson_id']) && is_numeric($input['lesson_id']) ? (int) $input['lesson_id'] : null;
        if ($lessonId !== null) {
            $lesson = $this->requireLessonOwnership($lessonId);
            if ((int) $lesson['course_id'] !== $courseId) {
                Response::validationError(['lesson_id' => 'Bài học không thuộc khóa học này.'], 'Dữ liệu không hợp lệ.');
            }
        }

        $title            = trim((string) ($input['title'] ?? ''));
        $description      = isset($input['description']) ? trim((string) $input['description']) : null;
        $timeLimitMinutes = isset($input['time_limit_minutes']) && $input['time_limit_minutes'] !== '' ? max(1, (int) $input['time_limit_minutes']) : null;
        $passPercentage   = isset($input['pass_percentage']) && $input['pass_percentage'] !== '' ? (float) $input['pass_percentage'] : 70.0;
        $maxAttempts      = isset($input['max_attempts']) && $input['max_attempts'] !== '' ? max(1, (int) $input['max_attempts']) : null;

        if ($title === '' || mb_strlen($title) > 200) {
            Response::validationError(['title' => 'Tiêu đề bài kiểm tra không được để trống và tối đa 200 ký tự.'], 'Dữ liệu không hợp lệ.');
        }

        if ($passPercentage < 0 || $passPercentage > 100) {
            Response::validationError(['pass_percentage' => 'Tỷ lệ điểm đạt (pass_percentage) phải từ 0 đến 100.'], 'Dữ liệu không hợp lệ.');
        }

        $quiz = $this->model->createQuiz([
            'course_id'          => $courseId,
            'lesson_id'          => $lessonId,
            'title'              => $title,
            'description'        => $description !== '' ? $description : null,
            'time_limit_minutes' => $timeLimitMinutes,
            'pass_percentage'    => $passPercentage,
            'max_attempts'       => $maxAttempts,
        ]);

        Response::created(['quiz' => $quiz], 'Tạo bài kiểm tra mới thành công.');
    }

    /**
     * PUT /api/v1/instructor/quizzes/{id}
     */
    public function updateQuiz(int $quizId): never
    {
        $existing = $this->requireQuizOwnership($quizId);
        $input    = self::getRequestInput();

        $lessonId = array_key_exists('lesson_id', $input)
            ? (is_numeric($input['lesson_id']) ? (int) $input['lesson_id'] : null)
            : ($existing['lesson_id'] !== null ? (int) $existing['lesson_id'] : null);

        if ($lessonId !== null) {
            $lesson = $this->requireLessonOwnership($lessonId);
            if ((int) $lesson['course_id'] !== (int) $existing['course_id']) {
                Response::validationError(['lesson_id' => 'Bài học không thuộc khóa học này.'], 'Dữ liệu không hợp lệ.');
            }
        }

        $title            = array_key_exists('title', $input) ? trim((string) $input['title']) : (string) $existing['title'];
        $description      = array_key_exists('description', $input) ? trim((string) $input['description']) : $existing['description'];
        $timeLimitMinutes = array_key_exists('time_limit_minutes', $input)
            ? ($input['time_limit_minutes'] !== '' && $input['time_limit_minutes'] !== null ? max(1, (int) $input['time_limit_minutes']) : null)
            : ($existing['time_limit_minutes'] !== null ? (int) $existing['time_limit_minutes'] : null);
        $passPercentage   = array_key_exists('pass_percentage', $input) ? (float) $input['pass_percentage'] : (float) $existing['pass_percentage'];
        $maxAttempts      = array_key_exists('max_attempts', $input)
            ? ($input['max_attempts'] !== '' && $input['max_attempts'] !== null ? max(1, (int) $input['max_attempts']) : null)
            : ($existing['max_attempts'] !== null ? (int) $existing['max_attempts'] : null);

        if ($title === '' || mb_strlen($title) > 200) {
            Response::validationError(['title' => 'Tiêu đề bài kiểm tra không được để trống và tối đa 200 ký tự.'], 'Dữ liệu không hợp lệ.');
        }

        $updated = $this->model->updateQuiz($quizId, [
            'lesson_id'          => $lessonId,
            'title'              => $title,
            'description'        => $description !== '' ? $description : null,
            'time_limit_minutes' => $timeLimitMinutes,
            'pass_percentage'    => $passPercentage,
            'max_attempts'       => $maxAttempts,
        ]);

        Response::success(['quiz' => $updated], 'Cập nhật bài kiểm tra thành công.');
    }

    /**
     * DELETE /api/v1/instructor/quizzes/{id}
     */
    public function deleteQuiz(int $quizId): never
    {
        $this->requireQuizOwnership($quizId);
        $this->model->deleteQuiz($quizId);

        Response::success(null, 'Xóa bài kiểm tra thành công.');
    }

    /**
     * POST /api/v1/instructor/quizzes/{quiz_id}/questions (hoặc POST /api/v1/instructor/quiz-questions)
     */
    public function createQuizQuestion(?int $quizId = null): never
    {
        $input  = self::getRequestInput();
        $quizId = $quizId ?? (isset($input['quiz_id']) ? (int) $input['quiz_id'] : 0);

        $this->requireQuizOwnership($quizId);

        $questionText  = trim((string) ($input['question_text'] ?? ''));
        $questionType  = trim((string) ($input['question_type'] ?? 'single_choice'));
        $options       = $input['options'] ?? $input['options_json'] ?? null;
        $correctAnswer = trim((string) ($input['correct_answer'] ?? $input['correct_option'] ?? ''));
        $explanation   = isset($input['explanation']) ? trim((string) $input['explanation']) : null;
        $points        = isset($input['points']) && is_numeric($input['points']) ? max(0.1, (float) $input['points']) : 1.0;
        $sortOrder     = isset($input['sort_order']) && is_numeric($input['sort_order']) ? (int) $input['sort_order'] : null;

        if (is_string($options)) {
            $options = json_decode($options, true);
        }

        $errors = $this->validateQuizQuestionInput($questionText, $questionType, $options, $correctAnswer);
        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu câu hỏi trắc nghiệm không hợp lệ.');
        }

        $question = $this->model->createQuizQuestion([
            'quiz_id'        => $quizId,
            'question_text'  => $questionText,
            'question_type'  => $questionType,
            'options'        => $options,
            'correct_answer' => strtoupper($correctAnswer),
            'explanation'    => $explanation !== '' ? $explanation : null,
            'points'         => $points,
            'sort_order'     => $sortOrder,
        ]);

        Response::created(['question' => $question], 'Thêm câu hỏi trắc nghiệm thành công.');
    }

    /**
     * PUT /api/v1/instructor/quiz-questions/{id}
     */
    public function updateQuizQuestion(int $questionId): never
    {
        $existing = $this->requireQuizQuestionOwnership($questionId);
        $input    = self::getRequestInput();

        $questionText  = array_key_exists('question_text', $input) ? trim((string) $input['question_text']) : (string) $existing['question_text'];
        $questionType  = array_key_exists('question_type', $input) ? trim((string) $input['question_type']) : (string) $existing['question_type'];
        $options       = $input['options'] ?? $input['options_json'] ?? json_decode((string) $existing['options_json'], true);
        $correctAnswer = array_key_exists('correct_answer', $input) || array_key_exists('correct_option', $input)
            ? trim((string) ($input['correct_answer'] ?? $input['correct_option'] ?? ''))
            : (string) $existing['correct_answer'];
        $explanation   = array_key_exists('explanation', $input) ? trim((string) $input['explanation']) : $existing['explanation'];
        $points        = array_key_exists('points', $input) && is_numeric($input['points']) ? max(0.1, (float) $input['points']) : (float) $existing['points'];
        $sortOrder     = array_key_exists('sort_order', $input) && is_numeric($input['sort_order']) ? (int) $input['sort_order'] : (int) $existing['sort_order'];

        if (is_string($options)) {
            $options = json_decode($options, true);
        }

        $errors = $this->validateQuizQuestionInput($questionText, $questionType, $options, $correctAnswer);
        if (!empty($errors)) {
            Response::validationError($errors, 'Dữ liệu câu hỏi trắc nghiệm không hợp lệ.');
        }

        $updated = $this->model->updateQuizQuestion($questionId, [
            'question_text'  => $questionText,
            'question_type'  => $questionType,
            'options'        => $options,
            'correct_answer' => strtoupper($correctAnswer),
            'explanation'    => $explanation !== '' ? $explanation : null,
            'points'         => $points,
            'sort_order'     => $sortOrder,
        ]);

        Response::success(['question' => $updated], 'Cập nhật câu hỏi trắc nghiệm thành công.');
    }

    /**
     * DELETE /api/v1/instructor/quiz-questions/{id}
     */
    public function deleteQuizQuestion(int $questionId): never
    {
        $this->requireQuizQuestionOwnership($questionId);
        $this->model->deleteQuizQuestion($questionId);

        Response::success(null, 'Xóa câu hỏi trắc nghiệm thành công.');
    }

    // ========================================================================
    // 5. DANH SÁCH HỌC VIÊN & DOANH THU
    // ========================================================================

    /**
     * GET /api/v1/instructor/courses/{id}/students
     * Trả danh sách học viên đã ghi danh vào khóa học cùng % tiến độ học.
     */
    public function courseStudents(int $courseId): never
    {
        $course   = $this->requireCourseOwnership($courseId);
        $students = $this->model->getCourseStudents($courseId);

        Response::success([
            'course' => [
                'id'    => (int) $course['id'],
                'title' => $course['title'],
                'slug'  => $course['slug'],
            ],
            'students' => $students,
            'total'    => count($students),
        ], 'Lấy danh sách học viên của khóa học thành công.');
    }

    /**
     * GET /api/v1/instructor/revenue
     * Trả tổng doanh thu theo từng khóa học từ các đơn hàng đã thanh toán (payment_status = 'paid').
     */
    public function revenue(): never
    {
        $revenue = $this->model->getInstructorRevenue((int) $this->authUser['id']);

        Response::success($revenue, 'Lấy báo cáo doanh thu giảng viên thành công.');
    }

    // ========================================================================
    // HELPERS: CHỐNG IDOR (KIỂM TRA QUYỀN SỞ HỮU) & VALIDATION
    // ========================================================================

    private function assertOwnership(int $ownerInstructorId): void
    {
        $currentUserId = (int) $this->authUser['id'];
        $isAdmin       = ($this->authUser['role'] ?? '') === 'admin';

        if (!$isAdmin && $ownerInstructorId !== $currentUserId) {
            Response::forbidden('Bạn không có quyền truy cập hoặc chỉnh sửa tài nguyên của giảng viên khác.');
        }
    }

    private function requireCourseOwnership(int $courseId): array
    {
        if ($courseId <= 0) {
            Response::badRequest('Mã khóa học không hợp lệ.');
        }

        $course = $this->model->findCourseById($courseId);
        if ($course === null) {
            Response::notFound('Không tìm thấy khóa học yêu cầu.');
        }

        $this->assertOwnership((int) $course['instructor_id']);
        return $course;
    }

    private function requireSectionOwnership(int $sectionId): array
    {
        if ($sectionId <= 0) {
            Response::badRequest('Mã chương học không hợp lệ.');
        }

        $section = $this->model->findSectionWithOwner($sectionId);
        if ($section === null) {
            Response::notFound('Không tìm thấy chương học yêu cầu.');
        }

        $this->assertOwnership((int) $section['instructor_id']);
        return $section;
    }

    private function requireLessonOwnership(int $lessonId): array
    {
        if ($lessonId <= 0) {
            Response::badRequest('Mã bài học không hợp lệ.');
        }

        $lesson = $this->model->findLessonWithOwner($lessonId);
        if ($lesson === null) {
            Response::notFound('Không tìm thấy bài học yêu cầu.');
        }

        $this->assertOwnership((int) $lesson['instructor_id']);
        return $lesson;
    }

    private function requireQuizOwnership(int $quizId): array
    {
        if ($quizId <= 0) {
            Response::badRequest('Mã bài kiểm tra không hợp lệ.');
        }

        $quiz = $this->model->findQuizWithOwner($quizId);
        if ($quiz === null) {
            Response::notFound('Không tìm thấy bài kiểm tra yêu cầu.');
        }

        $this->assertOwnership((int) $quiz['instructor_id']);
        return $quiz;
    }

    private function requireQuizQuestionOwnership(int $questionId): array
    {
        if ($questionId <= 0) {
            Response::badRequest('Mã câu hỏi trắc nghiệm không hợp lệ.');
        }

        $question = $this->model->findQuizQuestionWithOwner($questionId);
        if ($question === null) {
            Response::notFound('Không tìm thấy câu hỏi trắc nghiệm yêu cầu.');
        }

        $this->assertOwnership((int) $question['instructor_id']);
        return $question;
    }

    private function validateCourseInput(string $title, float $price, ?float $discountPrice, string $level): array
    {
        $errors = [];

        if ($title === '' || mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = 'Tiêu đề khóa học phải từ 3 đến 200 ký tự.';
        }

        if ($price < 0) {
            $errors['price'] = 'Giá khóa học không được nhỏ hơn 0.';
        }

        if ($discountPrice !== null && ($discountPrice < 0 || $discountPrice > $price)) {
            $errors['discount_price'] = 'Giá khuyến mãi phải nằm trong khoảng từ 0 đến giá gốc.';
        }

        if (!in_array($level, ['beginner', 'intermediate', 'advanced', 'all'], true)) {
            $errors['level'] = 'Cấp độ khóa học không hợp lệ (beginner, intermediate, advanced, all).';
        }

        return $errors;
    }

    private function validateLessonInput(string $title, string $lessonType): array
    {
        $errors = [];

        if ($title === '' || mb_strlen($title) > 200) {
            $errors['title'] = 'Tiêu đề bài học không được để trống và tối đa 200 ký tự.';
        }

        if (!in_array($lessonType, ['video', 'document', 'article', 'quiz'], true)) {
            $errors['lesson_type'] = 'Loại bài học không hợp lệ (video, document, article, quiz).';
        }

        return $errors;
    }

    private function validateQuizQuestionInput(string $questionText, string $questionType, mixed $options, string $correctAnswer): array
    {
        $errors = [];

        if ($questionText === '') {
            $errors['question_text'] = 'Nội dung câu hỏi không được để trống.';
        }

        if (!in_array($questionType, ['single_choice', 'multiple_choice', 'true_false'], true)) {
            $errors['question_type'] = 'Loại câu hỏi không hợp lệ (single_choice, multiple_choice, true_false).';
        }

        if (!is_array($options) || count($options) < 2) {
            $errors['options'] = 'Câu hỏi phải có ít nhất 2 phương án lựa chọn.';
        }

        if ($correctAnswer === '') {
            $errors['correct_answer'] = 'Vui lòng chỉ định đáp án đúng (correct_answer).';
        }

        return $errors;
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

