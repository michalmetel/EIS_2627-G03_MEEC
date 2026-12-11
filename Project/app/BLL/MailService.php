<?php
// BLL: sends the emails of the system (password reset, email change, notices).
//
//   1. Real emails with Brevo (free plan): set 'brevo_key' and 'brevo_sender' in config.php
//      (Docker: BREVO_API_KEY and BREVO_SENDER in .env). The sender must be an email address
//      verified in the Brevo account. One HTTPS request per email, no library.
//   2. No Brevo key: if 'smtp_host' is set and answers (Mailpit in Docker), the email goes to
//      that test inbox -> http://localhost:8025
//   3. Otherwise (or if Brevo/Mailpit fail) the email is saved as a text file in
//      Project/uploads/emails/, so the reset still works on any computer.
class MailService
{
    const MAIL_DIR  = __DIR__ . '/../../uploads/emails/'; // Project/uploads/ (not in git)
    const TIMEOUT   = 3;
    const BREVO_URL = 'https://api.brevo.com/v3/smtp/email';

    // Returns 'brevo', 'smtp' or 'file' (how the email was delivered).
    public static function send(string $to, string $subject, string $body): string
    {
        $config = require __DIR__ . '/../../config/config.php';
        $key    = (string) ($config['brevo_key'] ?? '');
        $sender = (string) ($config['brevo_sender'] ?? '');
        $from   = (string) ($config['mail_from'] ?? 'no-reply@cms.local');
        $host   = (string) ($config['smtp_host'] ?? '');

        if ($key !== '' && $sender !== '') {
            $error = self::brevo($key, $sender, $to, $subject, $body);
            if ($error === null) {
                return 'brevo';
            }
            error_log("[CMS] Brevo did not send the email to $to: $error");
        }
        if ($host !== '' && self::smtp($host, (int) ($config['smtp_port'] ?? 1025), $from, $to, $subject, $body)) {
            return 'smtp';
        }
        self::saveToFile($from, $to, $subject, $body);
        return 'file';
    }

    // Brevo transactional email API. null = accepted (HTTP 201), otherwise the reason (log only).
    private static function brevo(string $key, string $sender, string $to, string $subject, string $body): ?string
    {
        $payload = json_encode([
            'sender'      => ['name' => 'CMS – Courier Management System', 'email' => $sender],
            'to'          => [['email' => $to]],
            'subject'     => $subject,
            'textContent' => $body,
        ]);
        $context = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "api-key: $key\r\nContent-Type: application/json\r\nAccept: application/json\r\n",
            'content'       => $payload,
            'timeout'       => 10,
            'ignore_errors' => true,   // read Brevo's error message instead of a PHP warning
        ]]);
        $raw  = @file_get_contents(self::BREVO_URL, false, $context);
        $http = $http_response_header[0] ?? '';
        if ($raw === false || $http === '') {
            return 'Brevo not reachable';
        }
        if (preg_match('~^HTTP/\S+ 20[12]\b~', $http)) {
            return null;
        }
        $reply = json_decode($raw, true);
        return trim($http . ' ' . ($reply['code'] ?? '') . ' ' . ($reply['message'] ?? ''));
    }

    // The whole message: headers, empty line, body. Lines end with CRLF as SMTP requires.
    private static function message(string $from, string $to, string $subject, string $body): string
    {
        $headers = [
            'From: CMS – Courier Management System <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Date: ' . date(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        return implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $body);
    }

    // true = the server accepted the email. Any problem -> false, and the caller saves a file.
    private static function smtp(string $host, int $port, string $from, string $to, string $subject, string $body): bool
    {
        $socket = @fsockopen($host, $port, $errno, $errstr, self::TIMEOUT);
        if (!$socket) {
            return false;
        }
        stream_set_timeout($socket, self::TIMEOUT);

        // each step: what we send, and the reply code the server must answer with
        $data = self::message($from, $to, $subject, $body);
        $data = preg_replace('/^\./m', '..', $data);   // a line with only "." would end the message
        $steps = [
            [null, 220],
            ['EHLO cms.local', 250],
            ['MAIL FROM:<' . $from . '>', 250],
            ['RCPT TO:<' . $to . '>', 250],
            ['DATA', 354],
            [$data . "\r\n.", 250],
            ['QUIT', 221],
        ];
        foreach ($steps as [$command, $expected]) {
            if ($command !== null) {
                fwrite($socket, $command . "\r\n");
            }
            if (self::replyCode($socket) !== $expected) {
                fclose($socket);
                return false;
            }
        }
        fclose($socket);
        return true;
    }

    // Reads the reply (it can span several lines: "250-..." then "250 ...") and returns its code.
    private static function replyCode($socket): int
    {
        while (($line = fgets($socket, 1024)) !== false) {
            if (strlen($line) < 4 || $line[3] !== '-') {
                return (int) substr($line, 0, 3);
            }
        }
        return 0;
    }

    private static function saveToFile(string $from, string $to, string $subject, string $body): void
    {
        if (!is_dir(self::MAIL_DIR) && !mkdir(self::MAIL_DIR, 0775, true)) {
            throw new RuntimeException('Could not create the email folder');
        }
        $text = "From: $from\nTo: $to\nSubject: $subject\nDate: " . date('Y-m-d H:i:s') . "\n\n$body\n";
        $name = date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.txt';
        if (file_put_contents(self::MAIL_DIR . $name, $text) === false) {
            throw new RuntimeException('Could not save the email');
        }
    }

    // Address of the Pages folder for the link in the email.
    // 'app_url' in config.php wins (e.g. http://localhost/EIS_2627-G03_MEEC/Project/Pages/).
    // Otherwise it is worked out from this request, so it works on XAMPP (localhost) and
    // Docker (localhost:8080). Only local host names are trusted: a fake "Host" header must
    // never send someone's reset link to another website.
    public static function pagesUrl(): string
    {
        $config = require __DIR__ . '/../../config/config.php';
        if (!empty($config['app_url'])) {
            return rtrim($config['app_url'], '/') . '/';
        }
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        if (!preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/', $host)) {
            $host = 'localhost';
        }
        $apiDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x.php')), '/');
        return 'http://' . $host . dirname($apiDir) . '/Pages/';
    }
}
