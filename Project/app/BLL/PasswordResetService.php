<?php
// BLL: "Forgot password?" on the login page.
//   1. request(): the user types their email. If an account exists, a random one-time link is
//      emailed (MailService). The answer is the same either way, so nobody can find out which
//      emails have an account.
//   2. reset(): the link opens reset.html; the new password is saved with password_hash and the
//      link stops working. Links expire after 30 minutes and only the newest one works.
class PasswordResetService
{
    const VALID_MINUTES = 30;
    const MAX_PER_HOUR  = 3;   // links per account per hour
    const SESSION_LIMIT = 5;   // requests per browser session per 15 minutes

    public static function request(string $email): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Please enter a valid email address', 422);
        }
        self::sessionLimit();
        SchemaRepository::ensurePasswordReset();

        $answer = ['message' => 'If an account exists for this email, we sent a link to reset the password. It is valid for '
                               . self::VALID_MINUTES . ' minutes.'];
        // No mail server configured (e.g. XAMPP): say where the emails are kept. Same text for
        // every email address, so it still reveals nothing about which accounts exist.
        $config = require __DIR__ . '/../../config/config.php';
        if (empty($config['smtp_host']) && empty($config['brevo_key'])) {
            $answer['message'] .= ' (Test mode: no mail server is set up, so emails are saved in the folder Project/uploads/emails/.)';
        }

        $user = UserRepository::findByEmail($email);
        if ($user === null || $user['account_status'] === 'rejected'
            || PasswordResetRepository::recentCount((int) $user['user_id'], 60) >= self::MAX_PER_HOUR) {
            return $answer;   // same answer: nothing is revealed
        }

        // 32 random bytes = 64 hex characters. Only the hash goes to the database.
        $token = bin2hex(random_bytes(32));
        PasswordResetRepository::create((int) $user['user_id'], hash('sha256', $token), self::VALID_MINUTES);

        $link = MailService::pagesUrl() . 'reset.html?token=' . $token;
        $name = explode(' ', trim($user['name']))[0];
        $body = "Hello $name,\n\n"
              . "Someone (hopefully you) asked to reset the password of your CMS account.\n"
              . "Open this link to choose a new password:\n\n$link\n\n"
              . 'The link works once and expires in ' . self::VALID_MINUTES . " minutes.\n"
              . "If you did not ask for this, ignore this email: your password stays the same.\n\n"
              . "CMS – Courier Management System";
        MailService::send($email, 'Reset your CMS password', $body);

        return $answer;
    }

    public static function reset(string $token, string $password): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            Response::error('This link is not valid. Ask for a new one.', 400);
        }
        if (strlen($password) < 6 || strlen($password) > 72) {
            Response::error('Password must contain 6 to 72 characters', 422);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        SchemaRepository::ensurePasswordReset();

        $ok = UserRepository::transaction(function () use ($token, $hash) {
            $reset = PasswordResetRepository::findValid(hash('sha256', $token));
            if ($reset === null) {
                return false;
            }
            PasswordResetRepository::resetPassword((int) $reset['reset_id'], (int) $reset['user_id'], $hash);
            return true;
        });
        if (!$ok) {
            Response::error('This link has expired or was already used. Ask for a new one.', 400);
        }
    }

    // At most SESSION_LIMIT requests per 15 minutes from the same browser session.
    private static function sessionLimit(): void
    {
        $now = time();
        $times = array_filter($_SESSION['reset_requests'] ?? [], fn($t) => $t > $now - 900);
        if (count($times) >= self::SESSION_LIMIT) {
            Response::error('Too many requests. Wait a few minutes and try again.', 429);
        }
        $times[] = $now;
        $_SESSION['reset_requests'] = array_values($times);
    }
}
