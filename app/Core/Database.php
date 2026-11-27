<?php

require_once dirname(__DIR__, 2) . '/config/env.php';

/**
 * Class Database
 * Kết nối MySQL bằng PDO theo mẫu thiết kế Singleton.
 * Đọc cấu hình từ file .env, bật ERRMODE_EXCEPTION và tắt ATTR_EMULATE_PREPARES.
 */
class Database
{
    private static ?Database $instance = null;
    private PDO $pdo;

    /**
     * Khởi tạo kết nối PDO (private để đảm bảo tính chất Singleton)
     */
    private function __construct()
    {
        $host     = env('DB_HOST', '127.0.0.1');
        $port     = env('DB_PORT', '3306');
        $dbname   = env('DB_DATABASE', env('DB_NAME', 'lms_project'));
        $username = env('DB_USERNAME', env('DB_USER', 'root'));
        $password = env('DB_PASSWORD', env('DB_PASS', ''));
        $charset  = env('DB_CHARSET', 'utf8mb4');

        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Bật ngoại lệ khi có lỗi SQL
            PDO::ATTR_EMULATE_PREPARES   => false,                  // Tắt giả lập Prepared Statements (dùng Native Prepared Statements)
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // Mặc định trả về mảng kết hợp
            PDO::ATTR_STRINGIFY_FETCHES  => false,                  // Giữ nguyên kiểu dữ liệu số (INT/FLOAT) từ MySQL
        ];

        try {
            $this->pdo = new PDO($dsn, (string) $username, (string) $password, $options);
        } catch (PDOException $e) {
            $isDebug = env('APP_DEBUG', false);
            $message = $isDebug
                ? 'Lỗi kết nối cơ sở dữ liệu: ' . $e->getMessage()
                : 'Không thể kết nối cơ sở dữ liệu. Vui lòng thử lại sau.';

            throw new RuntimeException($message, (int) $e->getCode(), $e);
        }
    }

    /**
     * Ngăn việc nhân bản đối tượng Singleton
     */
    private function __clone(): void {}

    /**
     * Ngăn việc giải tuần tự hóa (unserialize) đối tượng Singleton
     */
    public function __wakeup(): void
    {
        throw new RuntimeException('Không thể unserialize lớp Singleton Database.');
    }

    /**
     * Lấy thực thể duy nhất của lớp Database (Singleton Instance)
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Lấy đối tượng kết nối PDO (có thể gọi qua Database::getConnection() hoặc $db->getConnection())
     */
    public static function getConnection(): PDO
    {
        return self::getInstance()->pdo;
    }

    /**
     * Lấy đối tượng PDO
     */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Thực thi câu lệnh SQL với Prepared Statement
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
}

// Hỗ trợ tương thích cả khi gọi trực tiếp hoặc gọi qua Namespace App\Core / Api\Core
if (!class_exists('App\Core\Database', false)) {
    class_alias(Database::class, 'App\Core\Database');
}
if (!class_exists('Api\Core\Database', false)) {
    class_alias(Database::class, 'Api\Core\Database');
}
