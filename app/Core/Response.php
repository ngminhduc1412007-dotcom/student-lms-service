<?php

/**
 * Class Response
 * Chuẩn hóa phản hồi JSON ({ success, data, message, errors })
 * kèm mã trạng thái HTTP chuẩn (200, 201, 400, 401, 403, 404, 422, 500).
 */
class Response
{
    public const HTTP_OK                    = 200;
    public const HTTP_CREATED               = 201;
    public const HTTP_BAD_REQUEST           = 400;
    public const HTTP_UNAUTHORIZED          = 401;
    public const HTTP_FORBIDDEN             = 403;
    public const HTTP_NOT_FOUND             = 404;
    public const HTTP_UNPROCESSABLE_ENTITY  = 422;
    public const HTTP_INTERNAL_SERVER_ERROR = 500;

    /**
     * Trả về phản hồi JSON theo cấu trúc chuẩn { success, data, message, errors }
     */
    public static function json(
        bool $success,
        mixed $data = null,
        string $message = '',
        mixed $errors = null,
        int $statusCode = self::HTTP_OK
    ): never {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
        }

        echo json_encode([
            'success' => $success,
            'data'    => $data,
            'message' => $message,
            'errors'  => $errors,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        exit;
    }

    /**
     * 200 OK - Yêu cầu thành công
     */
    public static function success(
        mixed $data = null,
        string $message = 'Thành công.',
        int $statusCode = self::HTTP_OK
    ): never {
        self::json(true, $data, $message, null, $statusCode);
    }

    /**
     * 201 Created - Tạo mới tài nguyên thành công
     */
    public static function created(
        mixed $data = null,
        string $message = 'Tạo mới thành công.'
    ): never {
        self::json(true, $data, $message, null, self::HTTP_CREATED);
    }

    /**
     * Trả về lỗi tổng quát với mã HTTP tùy chọn
     */
    public static function error(
        string $message = 'Đã có lỗi xảy ra.',
        int $statusCode = self::HTTP_BAD_REQUEST,
        mixed $errors = null,
        mixed $data = null
    ): never {
        self::json(false, $data, $message, $errors, $statusCode);
    }

    /**
     * 400 Bad Request - Yêu cầu không hợp lệ
     */
    public static function badRequest(
        string $message = 'Yêu cầu không hợp lệ.',
        mixed $errors = null
    ): never {
        self::json(false, null, $message, $errors, self::HTTP_BAD_REQUEST);
    }

    /**
     * 401 Unauthorized - Chưa đăng nhập hoặc token không hợp lệ
     */
    public static function unauthorized(
        string $message = 'Chưa xác thực hoặc phiên đăng nhập đã hết hạn.',
        mixed $errors = null
    ): never {
        self::json(false, null, $message, $errors, self::HTTP_UNAUTHORIZED);
    }

    /**
     * 403 Forbidden - Không đủ quyền truy cập
     */
    public static function forbidden(
        string $message = 'Bạn không có quyền thực hiện thao tác này.',
        mixed $errors = null
    ): never {
        self::json(false, null, $message, $errors, self::HTTP_FORBIDDEN);
    }

    /**
     * 404 Not Found - Không tìm thấy tài nguyên
     */
    public static function notFound(
        string $message = 'Không tìm thấy dữ liệu yêu cầu.',
        mixed $errors = null
    ): never {
        self::json(false, null, $message, $errors, self::HTTP_NOT_FOUND);
    }

    /**
     * 422 Unprocessable Entity - Lỗi kiểm tra dữ liệu đầu vào (Validation Error)
     */
    public static function validationError(
        mixed $errors = null,
        string $message = 'Dữ liệu đầu vào không hợp lệ.'
    ): never {
        self::json(false, null, $message, $errors, self::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * 500 Internal Server Error - Lỗi máy chủ
     */
    public static function serverError(
        string $message = 'Lỗi hệ thống máy chủ. Vui lòng thử lại sau.',
        mixed $errors = null
    ): never {
        self::json(false, null, $message, $errors, self::HTTP_INTERNAL_SERVER_ERROR);
    }
}

if (!class_exists('App\Core\Response', false)) {
    class_alias(Response::class, 'App\Core\Response');
}
if (!class_exists('Api\Core\Response', false)) {
    class_alias(Response::class, 'Api\Core\Response');
}

