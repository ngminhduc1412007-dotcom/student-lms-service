<?php

/**
 * Class UploadService
 * Kiểm tra MIME type thật bằng finfo_file(), giới hạn dung lượng (ảnh <= 2MB, PDF <= 10MB),
 * đổi tên file ngẫu nhiên an toàn và lưu vào thư mục storage/uploads/ cấm thực thi .php.
 */
class UploadService
{
    public const MAX_IMAGE_SIZE = 2 * 1024 * 1024;  // 2 MB (2,097,152 bytes)
    public const MAX_PDF_SIZE   = 10 * 1024 * 1024; // 10 MB (10,485,760 bytes)

    /**
     * Ánh xạ MIME type thật sang phần mở rộng an toàn
     */
    private const IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    private const PDF_MIMES = [
        'application/pdf' => 'pdf',
    ];

    /**
     * Đường dẫn tuyệt đối tới thư mục gốc lưu file upload (storage/uploads)
     */
    public static function getBaseUploadDir(): string
    {
        return dirname(__DIR__, 2) . '/storage/uploads';
    }

    /**
     * Upload file ảnh (avatar, thumbnail khóa học) - tối đa 2MB
     *
     * @param array  $file   Mảng phần tử từ $_FILES['field']
     * @param string $subDir Thư mục con (ví dụ: 'avatars', 'courses')
     * @return array{path: string, filename: string, mime: string, size: int}
     */
    public static function uploadImage(array $file, string $subDir = 'images'): array
    {
        return self::upload($file, 'image', $subDir);
    }

    /**
     * Upload tài liệu PDF (tài liệu bài giảng, chứng chỉ) - tối đa 10MB
     *
     * @param array  $file   Mảng phần tử từ $_FILES['field']
     * @param string $subDir Thư mục con (ví dụ: 'documents', 'certificates')
     * @return array{path: string, filename: string, mime: string, size: int}
     */
    public static function uploadPdf(array $file, string $subDir = 'documents'): array
    {
        return self::upload($file, 'pdf', $subDir);
    }

    /**
     * Xử lý kiểm tra và lưu file upload an toàn
     *
     * @param array  $file   Mảng từ $_FILES['...']
     * @param string $type   Loại file cho phép: 'image' | 'pdf' | 'auto'
     * @param string $subDir Thư mục con bên trong storage/uploads/
     * @return array{path: string, filename: string, mime: string, size: int}
     * @throws InvalidArgumentException|RuntimeException
     */
    public static function upload(array $file, string $type = 'auto', string $subDir = ''): array
    {
        // 1. Kiểm tra cấu trúc mảng $_FILES và mã lỗi upload
        if (!isset($file['error'], $file['tmp_name'], $file['size']) || is_array($file['error'])) {
            throw new InvalidArgumentException('Dữ liệu file tải lên không hợp lệ.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(self::getUploadErrorMessage((int) $file['error']));
        }

        $tmpPath = (string) $file['tmp_name'];
        $fileSize = (int) $file['size'];

        if ($fileSize <= 0) {
            throw new InvalidArgumentException('File tải lên rỗng.');
        }

        if (!is_uploaded_file($tmpPath)) {
            throw new RuntimeException('Phát hiện file không được tải lên qua giao thức HTTP POST hợp lệ.');
        }

        // 2. Kiểm tra MIME type thật của file bằng finfo_file()
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw new RuntimeException('Không thể khởi tạo bộ kiểm tra MIME type (finfo).');
        }

        $realMime = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);

        if (!is_string($realMime) || $realMime === '') {
            throw new InvalidArgumentException('Không thể xác định định dạng thật của file.');
        }

        // 3. Đối chiếu MIME type và giới hạn dung lượng theo từng loại (Ảnh <= 2MB, PDF <= 10MB)
        $allowedMimes = match ($type) {
            'image' => self::IMAGE_MIMES,
            'pdf'   => self::PDF_MIMES,
            'auto'  => array_merge(self::IMAGE_MIMES, self::PDF_MIMES),
            default => throw new InvalidArgumentException("Loại cấu hình upload '{$type}' không được hỗ trợ."),
        };

        if (!array_key_exists($realMime, $allowedMimes)) {
            $expectedDesc = match ($type) {
                'image' => 'ảnh (JPG, PNG, WEBP, GIF)',
                'pdf'   => 'tài liệu PDF',
                default => 'ảnh (JPG, PNG, WEBP, GIF) hoặc tài liệu PDF',
            };
            throw new InvalidArgumentException("Định dạng file không hợp lệ ({$realMime}). Chỉ chấp nhận {$expectedDesc}.");
        }

        $isImage = array_key_exists($realMime, self::IMAGE_MIMES);
        $maxSize = $isImage ? self::MAX_IMAGE_SIZE : self::MAX_PDF_SIZE;

        if ($fileSize > $maxSize) {
            $maxMb = $isImage ? '2MB' : '10MB';
            $label = $isImage ? 'File ảnh' : 'Tài liệu PDF';
            throw new InvalidArgumentException("{$label} vượt quá dung lượng tối đa cho phép ({$maxMb}).");
        }

        // Kiểm tra bổ sung bằng getimagesize() đối với file ảnh để đảm bảo cấu trúc pixel hợp lệ
        if ($isImage && @getimagesize($tmpPath) === false) {
            throw new InvalidArgumentException('Nội dung file ảnh bị hỏng hoặc không hợp lệ.');
        }

        // 4. Chuẩn bị thư mục lưu trữ và đảm bảo có .htaccess cấm chạy .php
        $baseDir = self::getBaseUploadDir();
        self::ensureSecureUploadDirectory($baseDir);

        $cleanSubDir = trim(preg_replace('/[^a-zA-Z0-9_\-\/]/', '', $subDir) ?? '', '/');
        $targetDir   = $cleanSubDir !== '' ? $baseDir . '/' . $cleanSubDir : $baseDir;

        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Không thể tạo thư mục lưu trữ file.');
        }

        // 5. Đổi tên file ngẫu nhiên hoàn toàn (32 ký tự hex) + phần mở rộng chuẩn từ MIME type
        $extension  = $allowedMimes[$realMime];
        $randomName = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = $targetDir . '/' . $randomName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            throw new RuntimeException('Không thể lưu file vào thư mục đích.');
        }

        @chmod($destination, 0644);

        $relativePath = '/storage/uploads/' . ($cleanSubDir !== '' ? $cleanSubDir . '/' : '') . $randomName;

        return [
            'path'     => $relativePath,
            'filename' => $randomName,
            'mime'     => $realMime,
            'size'     => $fileSize,
        ];
    }

    /**
     * Xóa file đã upload một cách an toàn (chống Path Traversal)
     */
    public static function delete(?string $relativePath): bool
    {
        if ($relativePath === null || trim($relativePath) === '') {
            return false;
        }

        $baseDir  = realpath(self::getBaseUploadDir());
        $fullPath = realpath(dirname(__DIR__, 2) . '/' . ltrim($relativePath, '/'));

        if ($baseDir === false || $fullPath === false) {
            return false;
        }

        // Đảm bảo file nằm bên trong storage/uploads và không phải là .htaccess hay .gitkeep
        $basename = basename($fullPath);
        if (!str_starts_with($fullPath, $baseDir) || in_array($basename, ['.htaccess', '.gitkeep'], true)) {
            return false;
        }

        return is_file($fullPath) && @unlink($fullPath);
    }

    /**
     * Đảm bảo thư mục storage/uploads tồn tại và luôn có file .htaccess cấm thực thi mã PHP/Script
     */
    private static function ensureSecureUploadDirectory(string $baseDir): void
    {
        if (!is_dir($baseDir) && !mkdir($baseDir, 0755, true) && !is_dir($baseDir)) {
            throw new RuntimeException('Không thể khởi tạo thư mục storage/uploads.');
        }

        $htaccessPath = $baseDir . '/.htaccess';
        if (!is_file($htaccessPath)) {
            $rules = <<<'HTACCESS'
# Cấm thực thi mọi kịch bản PHP / CGI trong thư mục uploads
Options -Indexes -ExecCGI

<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php8.c>
    php_flag engine off
</IfModule>

RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .pl .py .cgi .asp .js
RemoveType .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .pl .py .cgi .asp .js

<FilesMatch "\.(php[0-9]?|phtml|phar|pl|py|cgi|sh|bash|exe|bat|cmd|htaccess)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>
</FilesMatch>
HTACCESS;
            @file_put_contents($htaccessPath, $rules . PHP_EOL);
        }
    }

    /**
     * Thông báo lỗi tương ứng với các hằng số UPLOAD_ERR_* của PHP
     */
    private static function getUploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Dung lượng file vượt quá giới hạn cho phép của máy chủ.',
            UPLOAD_ERR_PARTIAL                        => 'File chỉ mới được tải lên một phần. Vui lòng thử lại.',
            UPLOAD_ERR_NO_FILE                        => 'Chưa có file nào được chọn để tải lên.',
            UPLOAD_ERR_NO_TMP_DIR                     => 'Máy chủ thiếu thư mục tạm để xử lý upload.',
            UPLOAD_ERR_CANT_WRITE                     => 'Không thể ghi file lên ổ đĩa máy chủ.',
            UPLOAD_ERR_EXTENSION                      => 'Quá trình tải file bị dừng bởi tiện ích mở rộng PHP.',
            default                                   => 'Lỗi không xác định khi tải file lên.',
        };
    }
}

if (!class_exists('App\Core\UploadService', false)) {
    class_alias(UploadService::class, 'App\Core\UploadService');
}
if (!class_exists('Api\Core\UploadService', false)) {
    class_alias(UploadService::class, 'Api\Core\UploadService');
}

