<?php
class DeliveryCodeRepository
{
    public static function exists(string $code): bool
    {
        $stmt = Database::get()->prepare('SELECT 1 FROM `ORDER` WHERE delivery_code = ?');
        $stmt->execute([$code]);
        return $stmt->fetchColumn() !== false;
    }
}
