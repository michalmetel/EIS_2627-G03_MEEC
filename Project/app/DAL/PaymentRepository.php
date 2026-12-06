<?php
// SQL for WP1. all changes are done in a transaction
class PaymentRepository
{
    public static function transaction(callable $work): array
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

    public static function order(int $orderId, int $clientId, bool $lock = false): ?array
    {
        $stmt = Database::get()->prepare('SELECT order_id, status, price FROM `ORDER` WHERE order_id = ? AND client_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$orderId, $clientId]);
        return $stmt->fetch() ?: null;
    }

    public static function latest(int $orderId): ?array
    {
        $stmt = Database::get()->prepare("SELECT payment_id, amount, gateway_ref, status FROM PAYMENT WHERE order_id = ? AND `type` = 'order' ORDER BY payment_id DESC LIMIT 1");
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
    }

    public static function insert(int $orderId, float $amount, string $ref): void
    {
        Database::get()->prepare("INSERT INTO PAYMENT (order_id, amount, `type`, gateway_ref, status) VALUES (?, ?, 'order', ?, 'pending')")
            ->execute([$orderId, $amount, $ref]);
    }

    public static function fail(int $paymentId): void
    {
        Database::get()->prepare("UPDATE PAYMENT SET status = 'failed' WHERE payment_id = ? AND status = 'pending'")
            ->execute([$paymentId]);
    }

    public static function succeed(int $paymentId, int $orderId, int $clientId): void
    {
        $db = Database::get();
        $stmt = $db->prepare("UPDATE PAYMENT SET status = 'success', paid_at = NOW() WHERE payment_id = ? AND status = 'pending'");
        $stmt->execute([$paymentId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Payment has already changed.');
        $stmt = $db->prepare("UPDATE `ORDER` SET status = 'pending' WHERE order_id = ? AND status = 'pending_payment'");
        $stmt->execute([$orderId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Order has already changed.');
        $db->prepare("INSERT INTO ORDER_STATUS_HISTORY (order_id, changed_by, old_status, new_status) VALUES (?, ?, 'pending_payment', 'pending')")
            ->execute([$orderId, $clientId]);
    }
}
