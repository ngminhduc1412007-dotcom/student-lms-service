<?php

require_once dirname(__DIR__, 2) . '/config/env.php';

/**
 * Class MailService
 * Gửi email xác thực tài khoản, khôi phục mật khẩu qua SMTP (hoặc ghi log khi chạy môi trường local).
 */
class MailService
{
    /**
     * Gửi email kích hoạt tài khoản sau khi đăng ký
     */
    public static function sendVerificationEmail(string $toEmail, string $fullName, string $activationToken): bool
    {
        $appName   = (string) env('APP_NAME', 'LMS Project');
        $appUrl    = rtrim((string) env('APP_URL', 'http://localhost/lms-project/public'), '/');
        $verifyUrl = $appUrl . '/api/v1/auth/verify-email?token=' . urlencode($activationToken);

        $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
        $safeUrl  = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');
        $subject  = "[{$appName}] Xác thực và kích hoạt tài khoản của bạn";

        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>{$subject}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #1f2937; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px; background-color: #ffffff;">
        <h2 style="color: #2563eb; margin-top: 0;">Xin chào {$safeName},</h2>
        <p>Cảm ơn bạn đã đăng ký tài khoản tại hệ thống <strong>{$appName}</strong>.</p>
        <p>Vui lòng nhấn vào nút bên dưới để xác thực địa chỉ email và kích hoạt tài khoản của bạn:</p>
        <p style="text-align: center; margin: 28px 0;">
            <a href="{$safeUrl}" style="background-color: #2563eb; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;">
                Kích hoạt tài khoản
            </a>
        </p>
        <p style="font-size: 14px; color: #4b5563;">
            Hoặc sao chép đường dẫn sau vào trình duyệt:<br>
            <a href="{$safeUrl}" style="color: #2563eb; word-break: break-all;">{$safeUrl}</a>
        </p>
        <p style="font-size: 13px; color: #6b7280; margin-top: 24px; border-top: 1px solid #e5e7eb; padding-top: 12px;">
            Mã kích hoạt của bạn: <code>{$activationToken}</code><br>
            Nếu bạn không thực hiện yêu cầu này, vui lòng bỏ qua email này.
        </p>
    </div>
</body>
</html>
HTML;

        return self::send($toEmail, $subject, $htmlBody, $fullName);
    }

    /**
     * Gửi email khôi phục mật khẩu chứa link và token đặt lại mật khẩu (hiệu lực 15-30 phút)
     */
    public static function sendPasswordResetEmail(
        string $toEmail,
        string $fullName,
        string $resetToken,
        int $expireMinutes = 20
    ): bool {
        $appName  = (string) env('APP_NAME', 'LMS Project');
        $appUrl   = rtrim((string) env('APP_URL', 'http://localhost/lms-project/public'), '/');
        $resetUrl = $appUrl . '/reset-password?token=' . urlencode($resetToken);

        $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
        $safeUrl  = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $subject  = "[{$appName}] Yêu cầu đặt lại mật khẩu";

        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>{$subject}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #1f2937; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px; background-color: #ffffff;">
        <h2 style="color: #dc2626; margin-top: 0;">Xin chào {$safeName},</h2>
        <p>Hệ thống <strong>{$appName}</strong> nhận được yêu cầu đặt lại mật khẩu cho tài khoản gắn với địa chỉ email này.</p>
        <p>Vui lòng nhấn vào nút bên dưới để tiến hành đặt mật khẩu mới (đường dẫn có hiệu lực trong vòng <strong>{$expireMinutes} phút</strong>):</p>
        <p style="text-align: center; margin: 28px 0;">
            <a href="{$safeUrl}" style="background-color: #dc2626; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;">
                Đặt lại mật khẩu
            </a>
        </p>
        <p style="font-size: 14px; color: #4b5563;">
            Hoặc sao chép đường dẫn sau vào trình duyệt:<br>
            <a href="{$safeUrl}" style="color: #dc2626; word-break: break-all;">{$safeUrl}</a>
        </p>
        <p style="font-size: 13px; color: #6b7280; margin-top: 24px; border-top: 1px solid #e5e7eb; padding-top: 12px;">
            Token đặt lại mật khẩu: <code>{$resetToken}</code><br>
            Nếu bạn không yêu cầu khôi phục mật khẩu, vui lòng bỏ qua email này. Tài khoản của bạn vẫn an toàn.
        </p>
    </div>
</body>
</html>
HTML;

        return self::send($toEmail, $subject, $htmlBody, $fullName);
    }

    /**
     * Gửi email HTML qua SMTP hoặc PHPMailer (tự động ghi log vào storage/logs/mail.log ở môi trường local)
     */
    public static function send(string $toEmail, string $subject, string $htmlBody, string $toName = ''): bool
    {
        $host       = (string) env('SMTP_HOST', 'smtp.gmail.com');
        $port       = (int) env('SMTP_PORT', 587);
        $username   = (string) env('SMTP_USERNAME', '');
        $password   = (string) env('SMTP_PASSWORD', '');
        $encryption = strtolower((string) env('SMTP_ENCRYPTION', 'tls'));
        $fromEmail  = (string) env('SMTP_FROM_ADDRESS', 'no-reply@lms.local');
        $fromName   = (string) env('SMTP_FROM_NAME', (string) env('APP_NAME', 'LMS System'));

        // Ghi log email vào storage/logs/mail.log để dễ dàng kiểm tra link kích hoạt ở môi trường local
        self::logMail($toEmail, $subject, $htmlBody);

        // 1. Nếu dự án có cài PHPMailer qua Composer thì ưu tiên sử dụng
        if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            try {
                $class = 'PHPMailer\PHPMailer\PHPMailer';
                $mail  = new $class(true);
                $mail->CharSet = 'UTF-8';
                $mail->isSMTP();
                $mail->Host       = $host;
                $mail->SMTPAuth   = ($username !== '' && $password !== '');
                $mail->Username   = $username;
                $mail->Password   = $password;
                $mail->SMTPSecure = $encryption;
                $mail->Port       = $port;
                $mail->setFrom($fromEmail, $fromName);
                $mail->addAddress($toEmail, $toName);
                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body    = $htmlBody;

                return (bool) $mail->send();
            } catch (Throwable $e) {
                self::logMail($toEmail, '[ERROR PHPMailer] ' . $subject, $e->getMessage());
                return false;
            }
        }

        // 2. Nếu chưa cấu hình tài khoản SMTP thực tế (môi trường local/dev), coi như gửi thành công qua mail.log
        if ($username === '' || $password === '' || $username === 'your_email@gmail.com') {
            return true;
        }

        // 3. Kết nối SMTP trực tiếp qua Socket (hỗ trợ STARTTLS / TLS)
        try {
            return self::sendViaSmtpSocket(
                $host,
                $port,
                $encryption,
                $username,
                $password,
                $fromEmail,
                $fromName,
                $toEmail,
                $toName,
                $subject,
                $htmlBody
            );
        } catch (Throwable $e) {
            self::logMail($toEmail, '[ERROR SMTP] ' . $subject, $e->getMessage());
            return false;
        }
    }

    /**
     * Gửi email qua giao thức SMTP Socket thuần (không phụ thuộc thư viện ngoài)
     */
    private static function sendViaSmtpSocket(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody
    ): bool {
        $remote = ($encryption === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new RuntimeException("Không thể kết nối SMTP {$remote}: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 10);
        self::expectSmtpCode($socket, [220]);

        $ehloHost = $_SERVER['SERVER_NAME'] ?? 'localhost';
        self::sendSmtpCommand($socket, "EHLO {$ehloHost}", [250]);

        if ($encryption === 'tls') {
            self::sendSmtpCommand($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                throw new RuntimeException('Không thể khởi tạo mã hóa STARTTLS với máy chủ SMTP.');
            }
            self::sendSmtpCommand($socket, "EHLO {$ehloHost}", [250]);
        }

        self::sendSmtpCommand($socket, 'AUTH LOGIN', [334]);
        self::sendSmtpCommand($socket, base64_encode($username), [334]);
        self::sendSmtpCommand($socket, base64_encode($password), [235]);

        self::sendSmtpCommand($socket, "MAIL FROM:<{$fromEmail}>", [250]);
        self::sendSmtpCommand($socket, "RCPT TO:<{$toEmail}>", [250, 251]);
        self::sendSmtpCommand($socket, 'DATA', [354]);

        $encodedSubject  = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedToName   = $toName !== '' ? '=?UTF-8?B?' . base64_encode($toName) . '?= ' : '';

        $headers = [
            'Date: ' . date(DATE_RFC2822),
            "From: {$encodedFromName} <{$fromEmail}>",
            "To: {$encodedToName}<{$toEmail}>",
            "Subject: {$encodedSubject}",
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        $message = implode("\r\n", $headers) . "\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n.";

        self::sendSmtpCommand($socket, $message, [250]);
        self::sendSmtpCommand($socket, 'QUIT', [221]);
        fclose($socket);

        return true;
    }

    /**
     * Gửi lệnh SMTP và kiểm tra mã phản hồi
     */
    private static function sendSmtpCommand($socket, string $command, array $expectedCodes): string
    {
        fwrite($socket, $command . "\r\n");
        return self::expectSmtpCode($socket, $expectedCodes);
    }

    /**
     * Đọc phản hồi từ SMTP Server và đối chiếu mã trạng thái
     */
    private static function expectSmtpCode($socket, array $expectedCodes): string
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException("Phản hồi SMTP không hợp lệ ({$code}): " . trim($response));
        }

        return $response;
    }

    /**
     * Lưu nhật ký email vào storage/logs/mail.log để phục vụ kiểm thử local
     */
    private static function logMail(string $toEmail, string $subject, string $body): void
    {
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        $entry = sprintf(
            "[%s] TO: %s | SUBJECT: %s\n%s\n%s\n",
            date('Y-m-d H:i:s'),
            $toEmail,
            $subject,
            $body,
            str_repeat('-', 80)
        );

        @file_put_contents($logDir . '/mail.log', $entry, FILE_APPEND);
    }
}

if (!class_exists('App\Core\MailService', false)) {
    class_alias(MailService::class, 'App\Core\MailService');
}
if (!class_exists('Api\Core\MailService', false)) {
    class_alias(MailService::class, 'Api\Core\MailService');
}

