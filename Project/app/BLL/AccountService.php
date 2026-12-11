<?php
// BLL: My Account – every logged-in user (client, courier, staff, admin) manages their own data.
//   profile()        name, email, phone, NIF, role, member since, email waiting for confirmation
//   updateProfile()  name, phone, NIF (checked like on the register form)
//   changePassword() needs the current password; an email tells the user it was changed
//   requestEmail()   needs the current password; the new email only becomes the account email
//                    after the user opens the confirmation link sent TO the new address.
//                    The old address gets a notice, so a stolen session cannot quietly take
//                    over the account.
//   confirmEmail()   the link from that email
class AccountService
{
    const LINK_MINUTES = 60;
    const MAX_EMAIL_CHANGES_PER_HOUR = 3;
    const ROLE_LABEL = ['client' => 'Client', 'courier' => 'Courier', 'staff' => 'Staff', 'admin' => 'Admin'];

    public static function profile(int $userId): array
    {
        SchemaRepository::ensureEmailChange();
        $u = self::user($userId);
        return [
            'name'          => $u['name'],
            'email'         => $u['email'],
            'phone'         => $u['phone'] ?? '',
            'nif'           => $u['nif'] ?? '',
            'role'          => $u['role'],
            'role_label'    => self::ROLE_LABEL[$u['role']] ?? $u['role'],
            'member_since'  => substr($u['created_at'], 0, 10),
            'pending_email' => AccountRepository::pendingEmail($userId),
        ];
    }

    public static function updateProfile(int $userId, array $data): array
    {
        $name  = trim((string) ($data['name'] ?? ''));
        $phone = preg_replace('/[\s\-().]/', '', (string) ($data['phone'] ?? ''));
        $nif   = trim((string) ($data['nif'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            Response::error('Enter your name (2 to 100 characters)', 422);
        }
        if (!preg_match('/^\+?\d{6,19}$/', $phone)) {
            Response::error('Please enter a valid phone number', 422);
        }
        if (!AdminService::isValidNif($nif)) {
            Response::error('The NIF is not valid (9 digits with a correct check digit)', 422);
        }
        AccountRepository::updateProfile($userId, $name, $phone, $nif);
        $_SESSION['name'] = $name;   // the greeting in the header uses the new name
        return self::profile($userId);
    }

    public static function changePassword(int $userId, string $current, string $new): void
    {
        $u = self::user($userId);
        if (!password_verify($current, $u['password_hash'])) {
            Response::error('Your current password is not correct', 403);
        }
        if (strlen($new) < 6 || strlen($new) > 72) {
            Response::error('The new password must contain 6 to 72 characters', 422);
        }
        if (password_verify($new, $u['password_hash'])) {
            Response::error('The new password must be different from the current one', 422);
        }
        AccountRepository::updatePassword($userId, password_hash($new, PASSWORD_DEFAULT));

        self::mail($u['email'], 'Your CMS password was changed', self::hello($u)
            . "The password of your CMS account was just changed.\n\n"
            . "If this was you, there is nothing else to do.\n"
            . "If it was not you, use \"Forgot password?\" on the login page right away:\n"
            . MailService::pagesUrl() . "login.html\n\n"
            . "CMS – Courier Management System");
    }

    public static function requestEmail(int $userId, string $newEmail, string $current): array
    {
        SchemaRepository::ensureEmailChange();
        $u = self::user($userId);
        $newEmail = strtolower(trim($newEmail));

        if (!password_verify($current, $u['password_hash'])) {
            Response::error('Your current password is not correct', 403);
        }
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 100) {
            Response::error('Please enter a valid email address', 422);
        }
        if ($newEmail === strtolower($u['email'])) {
            Response::error('This is already your email', 422);
        }
        if (AccountRepository::emailTaken($newEmail, $userId)) {
            Response::error('This email is already used by another account', 409);
        }
        if (AccountRepository::recentEmailChanges($userId, 60) >= self::MAX_EMAIL_CHANGES_PER_HOUR) {
            Response::error('Too many requests. Wait a while and try again.', 429);
        }

        $token = bin2hex(random_bytes(32));
        AccountRepository::createEmailChange($userId, $newEmail, hash('sha256', $token), self::LINK_MINUTES);

        self::mail($newEmail, 'Confirm your new CMS email', self::hello($u)
            . "You asked to use this address for your CMS account.\n"
            . "Open this link to confirm it:\n\n"
            . MailService::pagesUrl() . 'confirm-email.html?token=' . $token . "\n\n"
            . 'The link works once and expires in ' . self::LINK_MINUTES . " minutes.\n"
            . "Until then you keep logging in with {$u['email']}.\n\n"
            . "CMS – Courier Management System");

        self::mail($u['email'], 'Your CMS email is about to change', self::hello($u)
            . "Someone logged in to your account asked to change its email to $newEmail.\n"
            . "Nothing changes unless the link sent to that address is opened.\n"
            . "If this was not you, change your password on the My Account page or use\n"
            . "\"Forgot password?\" on the login page.\n\n"
            . "CMS – Courier Management System");

        return ['pending_email' => $newEmail];
    }

    public static function cancelEmail(int $userId): void
    {
        SchemaRepository::ensureEmailChange();
        AccountRepository::cancelEmailChange($userId);
    }

    public static function confirmEmail(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            Response::error('This link is not valid.', 400);
        }
        SchemaRepository::ensureEmailChange();
        try {
            $email = UserRepository::transaction(function () use ($token) {
                $change = AccountRepository::findValidEmailChange(hash('sha256', $token));
                if ($change === null) {
                    return null;
                }
                // someone may have registered with that email after the request
                if (AccountRepository::emailTaken($change['new_email'], (int) $change['user_id'])) {
                    throw new DomainException('This email is now used by another account.');
                }
                AccountRepository::applyEmailChange((int) $change['change_id'], (int) $change['user_id'], $change['new_email']);
                return $change['new_email'];
            });
        } catch (DomainException $e) {
            Response::error($e->getMessage(), 409);
        }
        if ($email === null) {
            Response::error('This link has expired or was already used. Ask for a new one on the My Account page.', 400);
        }
        return ['email' => $email];
    }

    private static function user(int $userId): array
    {
        $u = UserRepository::findById($userId);
        if ($u === null) {
            Response::error('Your account was not found. Please log in again.', 401);
        }
        return $u;
    }

    private static function hello(array $u): string
    {
        return 'Hello ' . explode(' ', trim($u['name']))[0] . ",\n\n";
    }

    // A notice that cannot be sent must not undo the change the user just made.
    private static function mail(string $to, string $subject, string $body): void
    {
        try {
            MailService::send($to, $subject, $body);
        } catch (Throwable $e) {
            error_log('[CMS] email not sent: ' . $e->getMessage());
        }
    }
}
