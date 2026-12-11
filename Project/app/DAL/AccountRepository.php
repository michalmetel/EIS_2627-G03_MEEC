<?php
// DAL: the logged-in user's own account (My Account page) and email change links (EMAIL_CHANGE).
// Times are compared with the database clock (NOW()), like PasswordResetRepository.
class AccountRepository
{
    public static function updateProfile(int $userId, string $name, string $phone, string $nif): void
    {
        Database::get()->prepare('UPDATE `USER` SET name = ?, phone = ?, nif = ? WHERE user_id = ?')
            ->execute([$name, $phone, $nif, $userId]);
    }

    public static function updatePassword(int $userId, string $hash): void
    {
        Database::get()->prepare('UPDATE `USER` SET password_hash = ? WHERE user_id = ?')->execute([$hash, $userId]);
    }

    // Is this email already the email of another account?
    public static function emailTaken(string $email, int $exceptUserId): bool
    {
        $stmt = Database::get()->prepare('SELECT 1 FROM `USER` WHERE (email = ? OR username = ?) AND user_id <> ?');
        $stmt->execute([$email, $email, $exceptUserId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function recentEmailChanges(int $userId, int $minutes): int
    {
        $stmt = Database::get()->prepare(
            'SELECT COUNT(*) FROM EMAIL_CHANGE WHERE user_id = ? AND created_at > NOW() - INTERVAL ? MINUTE'
        );
        $stmt->execute([$userId, $minutes]);
        return (int) $stmt->fetchColumn();
    }

    // A new request replaces any older one: only the newest link works.
    public static function createEmailChange(int $userId, string $newEmail, string $tokenHash, int $minutes): void
    {
        $db = Database::get();
        $db->prepare('UPDATE EMAIL_CHANGE SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
        $db->prepare('INSERT INTO EMAIL_CHANGE (user_id, new_email, token_hash, expires_at) VALUES (?, ?, ?, NOW() + INTERVAL ? MINUTE)')
           ->execute([$userId, $newEmail, $tokenHash, $minutes]);
    }

    // The email waiting for confirmation, if any (shown on the My Account page).
    public static function pendingEmail(int $userId): ?string
    {
        $stmt = Database::get()->prepare(
            'SELECT new_email FROM EMAIL_CHANGE WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW()
              ORDER BY change_id DESC LIMIT 1'
        );
        $stmt->execute([$userId]);
        $email = $stmt->fetchColumn();
        return $email === false ? null : $email;
    }

    public static function cancelEmailChange(int $userId): void
    {
        Database::get()->prepare('UPDATE EMAIL_CHANGE SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
    }

    // Valid link (not used, not expired), locked until the transaction ends.
    public static function findValidEmailChange(string $tokenHash): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT change_id, user_id, new_email FROM EMAIL_CHANGE
              WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() FOR UPDATE'
        );
        $stmt->execute([$tokenHash]);
        return $stmt->fetch() ?: null;
    }

    // The new email becomes the login email too (username = email in this system).
    public static function applyEmailChange(int $changeId, int $userId, string $newEmail): void
    {
        $db = Database::get();
        $db->prepare('UPDATE `USER` SET email = ?, username = ? WHERE user_id = ?')->execute([$newEmail, $newEmail, $userId]);
        $db->prepare('UPDATE EMAIL_CHANGE SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
    }
}
