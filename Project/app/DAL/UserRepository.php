<?php
// DAL: the ONLY place with SQL for the USER table.
// "?" = parameter. PDO sends the value separately from the SQL, so it can never
// change the query (this is what protects us from SQL injection).
class UserRepository
{
    public static function findByEmail(string $email): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM `USER` WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        return $user ?: null; // fetch() returns false when nothing found -> we return null
    }

    public static function findById(int $userId): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM `USER` WHERE user_id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        return $user ?: null;
    }

    // Runs $work inside one transaction (all or nothing).
    public static function transaction(callable $work)
    {
        $db = Database::get();
        $db->beginTransaction();
        try {
            $result = $work();
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    // New account from the register form. The email is also the username.
    public static function create(string $email, string $hash, string $name, string $phone,
                                  string $nif, string $role, string $status): int
    {
        $db = Database::get();
        $db->prepare(
            'INSERT INTO `USER` (username, password_hash, email, name, phone, nif, role, account_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$email, $hash, $email, $name, $phone, $nif, $role, $status]);
        return (int) $db->lastInsertId();
    }

    // A document a courier sent with the register form, waiting for staff.
    public static function addDocument(int $userId, string $docType, string $filePath): void
    {
        Database::get()->prepare(
            "INSERT INTO COURIER_DOCUMENT (user_id, doc_type, file_path, status) VALUES (?, ?, ?, 'pending')"
        )->execute([$userId, $docType, $filePath]);
    }

    // Used only by dev-login.php
    public static function findFirstApprovedByRole(string $role): ?array
    {
        $stmt = Database::get()->prepare(
            "SELECT * FROM `USER` WHERE role = ? AND account_status = 'approved' ORDER BY user_id LIMIT 1"
        );
        $stmt->execute([$role]);
        $user = $stmt->fetch();
        return $user ?: null;
    }
}
