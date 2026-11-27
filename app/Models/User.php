<?php

require_once dirname(__DIR__) . '/Core/Database.php';

/**
 * Class User (Model bảng users)
 */
class User
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Tìm người dùng theo ID (loại bỏ các trường nhạy cảm khi trả về)
     */
    public function findById(int $id, bool $includeSensitive = false): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `users` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $user = $stmt->fetch();

        if (!$user) {
            return null;
        }

        return $includeSensitive ? $user : self::sanitize($user);
    }

    /**
     * Tìm người dùng theo Email
     */
    public function findByEmail(string $email, bool $includeSensitive = true): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM `users` WHERE `email` = :email LIMIT 1');
        $stmt->execute(['email' => trim(strtolower($email))]);
        $user = $stmt->fetch();

        if (!$user) {
            return null;
        }

        return $includeSensitive ? $user : self::sanitize($user);
    }

    /**
     * Kiểm tra email đã tồn tại trong bảng users hay chưa
     */
    public function emailExists(string $email): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM `users` WHERE `email` = :email LIMIT 1');
        $stmt->execute(['email' => trim(strtolower($email))]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Tìm người dùng theo token kích hoạt (activation_token)
     */
    public function findByActivationToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        try {
            $stmt = $this->db->prepare('SELECT * FROM `users` WHERE `activation_token` = :token LIMIT 1');
            $stmt->execute(['token' => $token]);
            $user = $stmt->fetch();
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'activation_token')) {
                $stmt = $this->db->prepare('SELECT * FROM `users` WHERE `reset_token` = :token LIMIT 1');
                $stmt->execute(['token' => $token]);
                $user = $stmt->fetch();
            } else {
                throw $e;
            }
        }

        return $user ?: null;
    }

    /**
     * Tạo người dùng mới kèm token kích hoạt tài khoản
     */
    public function create(array $data): array
    {
        $fullName        = trim((string) ($data['full_name'] ?? ''));
        $email           = trim(strtolower((string) ($data['email'] ?? '')));
        $passwordHash    = (string) ($data['password_hash'] ?? '');
        $phone           = isset($data['phone']) && $data['phone'] !== '' ? trim((string) $data['phone']) : null;
        $role            = (string) ($data['role'] ?? 'student');
        $status          = (string) ($data['status'] ?? 'inactive');
        $isActive        = isset($data['is_active']) ? (int) $data['is_active'] : ($status === 'active' ? 1 : 0);
        $activationToken = $data['activation_token'] ?? null;

        try {
            $sql = 'INSERT INTO `users` (`full_name`, `email`, `password_hash`, `phone`, `role`, `status`, `is_active`, `activation_token`)
                    VALUES (:full_name, :email, :password_hash, :phone, :role, :status, :is_active, :activation_token)';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                'full_name'        => $fullName,
                'email'            => $email,
                'password_hash'    => $passwordHash,
                'phone'            => $phone,
                'role'             => $role,
                'status'           => $status,
                'is_active'        => $isActive,
                'activation_token' => $activationToken,
            ]);
        } catch (PDOException) {
            $sql = 'INSERT INTO `users` (`full_name`, `email`, `password_hash`, `phone`, `role`, `status`, `reset_token`)
                    VALUES (:full_name, :email, :password_hash, :phone, :role, :status, :reset_token)';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                'full_name'     => $fullName,
                'email'         => $email,
                'password_hash' => $passwordHash,
                'phone'         => $phone,
                'role'          => $role,
                'status'        => $status,
                'reset_token'   => $activationToken,
            ]);
        }

        $newId = (int) $this->db->lastInsertId();
        return $this->findById($newId) ?? [
            'id'        => $newId,
            'full_name' => $fullName,
            'email'     => $email,
            'phone'     => $phone,
            'role'      => $role,
            'status'    => $status,
            'is_active' => $isActive,
        ];
    }

    /**
     * Kích hoạt tài khoản: cập nhật verified_at = NOW(), is_active = 1, status = 'active' và xóa activation_token
     */
    public function verifyEmail(int $userId): ?array
    {
        try {
            $sql = "UPDATE `users`
                    SET `verified_at` = NOW(),
                        `is_active` = 1,
                        `status` = 'active',
                        `activation_token` = NULL
                    WHERE `id` = :id";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(['id' => $userId]);
        } catch (PDOException) {
            $sql = "UPDATE `users`
                    SET `status` = 'active',
                        `reset_token` = NULL
                    WHERE `id` = :id";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(['id' => $userId]);
        }

        return $this->findById($userId);
    }

    /**
     * Lưu bản băm của token khôi phục mật khẩu vào reset_token_hash kèm hạn reset_expires_at
     */
    public function savePasswordResetToken(int $userId, string $tokenHash, string $expiresAt): bool
    {
        try {
            $sql = 'UPDATE `users`
                    SET `reset_token_hash` = :token_hash,
                        `reset_expires_at` = :expires_at
                    WHERE `id` = :id';
            $stmt = $this->db->prepare($sql);
            return $stmt->execute([
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'id'         => $userId,
            ]);
        } catch (PDOException) {
            // Dự phòng tương thích với tên cột cũ reset_token & reset_token_expires_at
            $sql = 'UPDATE `users`
                    SET `reset_token` = :token_hash,
                        `reset_token_expires_at` = :expires_at
                    WHERE `id` = :id';
            $stmt = $this->db->prepare($sql);
            return $stmt->execute([
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'id'         => $userId,
            ]);
        }
    }

    /**
     * Tìm người dùng có reset_token_hash khớp và hạn reset_expires_at còn hiệu lực
     */
    public function findByValidResetTokenHash(string $tokenHash): ?array
    {
        $now = date('Y-m-d H:i:s');

        try {
            $sql = 'SELECT * FROM `users`
                    WHERE `reset_token_hash` = :token_hash
                      AND `reset_expires_at` IS NOT NULL
                      AND `reset_expires_at` >= :now
                    LIMIT 1';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                'token_hash' => $tokenHash,
                'now'        => $now,
            ]);
            $user = $stmt->fetch();
        } catch (PDOException) {
            $sql = 'SELECT * FROM `users`
                    WHERE `reset_token` = :token_hash
                      AND `reset_token_expires_at` IS NOT NULL
                      AND `reset_token_expires_at` >= :now
                    LIMIT 1';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                'token_hash' => $tokenHash,
                'now'        => $now,
            ]);
            $user = $stmt->fetch();
        }

        return $user ?: null;
    }

    /**
     * Cập nhật mật khẩu mới đã băm và xóa reset_token_hash, reset_expires_at sau khi dùng
     */
    public function updatePasswordAndClearResetToken(int $userId, string $newPasswordHash): bool
    {
        try {
            $sql = 'UPDATE `users`
                    SET `password_hash` = :password_hash,
                        `reset_token_hash` = NULL,
                        `reset_expires_at` = NULL
                    WHERE `id` = :id';
            $stmt = $this->db->prepare($sql);
            return $stmt->execute([
                'password_hash' => $newPasswordHash,
                'id'            => $userId,
            ]);
        } catch (PDOException) {
            $sql = 'UPDATE `users`
                    SET `password_hash` = :password_hash,
                        `reset_token` = NULL,
                        `reset_token_expires_at` = NULL
                    WHERE `id` = :id';
            $stmt = $this->db->prepare($sql);
            return $stmt->execute([
                'password_hash' => $newPasswordHash,
                'id'            => $userId,
            ]);
        }
    }

    /**
     * Cập nhật thông tin cá nhân (full_name, phone, bio)
     */
    public function updateProfile(int $userId, array $data): ?array
    {
        $sql = 'UPDATE `users`
                SET `full_name` = :full_name,
                    `phone` = :phone,
                    `bio` = :bio
                WHERE `id` = :id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'full_name' => $data['full_name'],
            'phone'     => $data['phone'] ?? null,
            'bio'       => $data['bio'] ?? null,
            'id'        => $userId,
        ]);

        return $this->findById($userId);
    }

    /**
     * Cập nhật mật khẩu mới cho người dùng đang đăng nhập
     */
    public function updatePassword(int $userId, string $newPasswordHash): bool
    {
        $sql = 'UPDATE `users` SET `password_hash` = :password_hash WHERE `id` = :id';
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            'password_hash' => $newPasswordHash,
            'id'            => $userId,
        ]);
    }

    /**
     * Cập nhật đường dẫn ảnh đại diện (avatar)
     */
    public function updateAvatar(int $userId, string $avatarPath): ?array
    {
        $sql = 'UPDATE `users` SET `avatar` = :avatar WHERE `id` = :id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'avatar' => $avatarPath,
            'id'     => $userId,
        ]);

        return $this->findById($userId);
    }

    /**
     * Loại bỏ mật khẩu và các token bí mật khỏi dữ liệu trả về cho Client
     */
    public static function sanitize(array $user): array
    {
        unset(
            $user['password_hash'],
            $user['activation_token'],
            $user['reset_token_hash'],
            $user['reset_expires_at'],
            $user['reset_token'],
            $user['reset_token_expires_at']
        );

        if (isset($user['id'])) {
            $user['id'] = (int) $user['id'];
        }

        $user['is_active'] = isset($user['is_active'])
            ? (int) $user['is_active']
            : ((($user['status'] ?? 'active') === 'active') ? 1 : 0);

        return $user;
    }
}
