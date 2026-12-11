<?php
// DAL: tables added after the first cms.sql was shared (forgot password, change of email).
// They are in database/cms.sql too, but a database imported before that would not have them.
// Creating them here, only if missing, means nobody has to re-import or lose their test data.
// The definitions must stay identical to the ones in cms.sql.
class SchemaRepository
{
    private static array $done = [];

    public static function ensurePasswordReset(): void
    {
        self::ensure('PASSWORD_RESET',
            "CREATE TABLE IF NOT EXISTS PASSWORD_RESET (
               reset_id     INT       NOT NULL AUTO_INCREMENT,
               user_id      INT       NOT NULL,
               token_hash   CHAR(64)  NOT NULL,
               expires_at   DATETIME  NOT NULL,
               used_at      DATETIME  NULL,
               created_at   DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
               PRIMARY KEY (reset_id),
               UNIQUE KEY uq_reset_token (token_hash),
               KEY idx_reset_user (user_id, created_at),
               CONSTRAINT fk_reset_user FOREIGN KEY (user_id)
                 REFERENCES `USER` (user_id) ON DELETE CASCADE ON UPDATE CASCADE
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function ensureEmailChange(): void
    {
        self::ensure('EMAIL_CHANGE',
            "CREATE TABLE IF NOT EXISTS EMAIL_CHANGE (
               change_id    INT          NOT NULL AUTO_INCREMENT,
               user_id      INT          NOT NULL,
               new_email    VARCHAR(100) NOT NULL,
               token_hash   CHAR(64)     NOT NULL,
               expires_at   DATETIME     NOT NULL,
               used_at      DATETIME     NULL,
               created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
               PRIMARY KEY (change_id),
               UNIQUE KEY uq_email_change_token (token_hash),
               KEY idx_email_change_user (user_id, created_at),
               CONSTRAINT fk_email_change_user FOREIGN KEY (user_id)
                 REFERENCES `USER` (user_id) ON DELETE CASCADE ON UPDATE CASCADE
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // Runs the CREATE only once per request. Must be called outside a transaction
    // (in MySQL a CREATE TABLE would commit an open transaction).
    private static function ensure(string $table, string $sql): void
    {
        if (isset(self::$done[$table])) {
            return;
        }
        Database::get()->exec($sql);
        self::$done[$table] = true;
    }
}
