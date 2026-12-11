<?php
// DAL for WP4 (re-weighting and Return to Origin). Every query is a PDO prepared statement.
class ReweighRepository
{
    // Runs $work inside one database transaction (all or nothing).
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

    // The order row, locked until the transaction ends, so two requests cannot change it together.
    public static function lockOrder(int $orderId): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT order_id, client_id, status, distance_km, price, actual_weight_kg
               FROM `ORDER` WHERE order_id = ? FOR UPDATE'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
    }

    // What the client declared: total weight and volume of all products of the order.
    public static function declaredLoad(int $orderId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT COALESCE(SUM(p.weight_kg * oi.quantity), 0) AS weight_kg,
                    COALESCE(SUM(p.volume_m3 * oi.quantity), 0) AS volume_m3
               FROM ORDER_ITEM oi
               JOIN PRODUCT p ON p.product_id = oi.product_id
              WHERE oi.order_id = ?'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetch();
    }

    // Weight is fine: only keep the measured value.
    public static function saveWeight(int $orderId, float $weightKg): void
    {
        Database::get()->prepare('UPDATE `ORDER` SET actual_weight_kg = ? WHERE order_id = ?')
            ->execute([$weightKg, $orderId]);
    }

    // Weight too high: new price, order on hold (rto) and a pending extra fee for the client.
    public static function startRto(int $orderId, int $courierId, string $fromStatus, float $weightKg,
                                    float $newPrice, string $reason, float $fee): void
    {
        $db = Database::get();
        $stmt = $db->prepare(
            "UPDATE `ORDER`
                SET actual_weight_kg = ?, price = ?, status = 'rto', rto_reason = ?, rto_at = NOW()
              WHERE order_id = ? AND status = ?"
        );
        $stmt->execute([$weightKg, $newPrice, $reason, $orderId, $fromStatus]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('The order status changed meanwhile. Reload the page.');
        }
        $db->prepare("INSERT INTO ORDER_STATUS_HISTORY (order_id, changed_by, old_status, new_status) VALUES (?, ?, ?, 'rto')")
           ->execute([$orderId, $courierId, $fromStatus]);
        $db->prepare("INSERT INTO PAYMENT (order_id, amount, `type`, status) VALUES (?, ?, 'rto_fee', 'pending')")
           ->execute([$orderId, $fee]);
    }

    // The client's order (checks ownership), optionally locked.
    public static function clientOrder(int $orderId, int $clientId, bool $lock = false): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT order_id, status FROM `ORDER` WHERE order_id = ? AND client_id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$orderId, $clientId]);
        return $stmt->fetch() ?: null;
    }

    // The latest extra-fee payment of the order.
    public static function latestFee(int $orderId): ?array
    {
        $stmt = Database::get()->prepare(
            "SELECT payment_id, amount, gateway_ref, status FROM PAYMENT
              WHERE order_id = ? AND `type` = 'rto_fee' ORDER BY payment_id DESC LIMIT 1"
        );
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
    }

    public static function setFeeRef(int $paymentId, string $ref): void
    {
        Database::get()->prepare("UPDATE PAYMENT SET gateway_ref = ? WHERE payment_id = ? AND status = 'pending'")
            ->execute([$ref, $paymentId]);
    }

    // A failed attempt is closed and a new pending fee is opened, so the client can try again.
    public static function failFee(int $paymentId, int $orderId, float $amount): void
    {
        $db = Database::get();
        $db->prepare("UPDATE PAYMENT SET status = 'failed' WHERE payment_id = ? AND status = 'pending'")
           ->execute([$paymentId]);
        $db->prepare("INSERT INTO PAYMENT (order_id, amount, `type`, status) VALUES (?, ?, 'rto_fee', 'pending')")
           ->execute([$orderId, $amount]);
    }

    // The status the order had before it went on hold (initiated or in_progress).
    public static function statusBeforeRto(int $orderId): string
    {
        $stmt = Database::get()->prepare(
            "SELECT old_status FROM ORDER_STATUS_HISTORY
              WHERE order_id = ? AND new_status = 'rto' ORDER BY history_id DESC LIMIT 1"
        );
        $stmt->execute([$orderId]);
        $old = $stmt->fetchColumn();
        return in_array($old, ['initiated', 'in_progress'], true) ? $old : 'in_progress';
    }

    // Fee paid: payment confirmed and the order is released back to the courier.
    public static function releaseOrder(int $paymentId, int $orderId, int $clientId, string $backTo): void
    {
        $db = Database::get();
        $stmt = $db->prepare("UPDATE PAYMENT SET status = 'success', paid_at = NOW() WHERE payment_id = ? AND status = 'pending'");
        $stmt->execute([$paymentId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Payment has already changed.');
        $stmt = $db->prepare("UPDATE `ORDER` SET status = ? WHERE order_id = ? AND status = 'rto'");
        $stmt->execute([$backTo, $orderId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Order has already changed.');
        $db->prepare("INSERT INTO ORDER_STATUS_HISTORY (order_id, changed_by, old_status, new_status) VALUES (?, ?, 'rto', ?)")
           ->execute([$orderId, $clientId, $backTo]);
    }
}
