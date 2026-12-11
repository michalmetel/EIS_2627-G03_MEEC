<?php
// DAL: one-time password reset links (table PASSWORD_RESET).
// Times are compared with the database clock (NOW()), so PHP and MySQL time zones never disagree.
class PasswordResetRepository
{
    // How many links this user asked for in the last $minutes minutes (to limit the requests).
    public static function recentCount(int $userId, int $minutes): int
    {
        $stmt = Database::get()->prepare(
            'SELECT COUNT(*) FROM PASSWORD_RESET WHERE user_id = ? AND created_at > NOW() - INTERVAL ? MINUTE'
        );
        $stmt->execute([$userId, $minutes]);
        return (int) $stmt->fetchColumn();
    }

    // A new link replaces the older ones: only the latest email works.
    public static function create(int $userId, string $tokenHash, int $minutes): void
    {
        $db = Database::get();
        $db->prepare('UPDATE PASSWORD_RESET SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
           ->execute([$userId]);
        $db->prepare('INSERT INTO PASSWORD_RESET (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL ? MINUTE)')
           ->execute([$userId, $tokenHash, $minutes]);
    }

    // The link, only if it was not used and has not expired. Locked until the transaction ends.
    public static function findValid(string $tokenHash): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT reset_id, user_id FROM PASSWORD_RESET
              WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
              FOR UPDATE'
        );
        $stmt->execute([$tokenHash]);
        return $stmt->fetch() ?: null;
    }

    // New password saved and every open link of this user closed, in one transaction.
    public static function resetPassword(int $resetId, int $userId, string $passwordHash): void
    {
        $db = Database::get();
        $db->prepare('UPDATE `USER` SET password_hash = ? WHERE user_id = ?')->execute([$passwordHash, $userId]);
        $db->prepare('UPDATE PASSWORD_RESET SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
           ->execute([$userId]);
    }
}
