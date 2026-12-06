<?php
class OrderRepository
{
    public static function insert(int $clientId, array $origin, array $dest, array $items, float $km, float $price): int
    {
        $db = Database::get();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO `ORDER` (client_id, origin_lat, origin_long, dest_lat, dest_long, status, distance_km, price)
                VALUES (?, ?, ?, ?, ?, 'pending_payment', ?, ?)");
            $stmt->execute([$clientId, $origin[0], $origin[1], $dest[0], $dest[1], $km, $price]);
            $orderId = (int)$db->lastInsertId();
            $product = $db->prepare('INSERT INTO PRODUCT (client_id, description, category, weight_kg, volume_m3) VALUES (?, ?, ?, ?, ?)');
            $item = $db->prepare('INSERT INTO ORDER_ITEM (order_id, product_id, quantity) VALUES (?, ?, 1)');
            foreach ($items as $p) {
                $product->execute([$clientId, $p['description'], $p['category'], $p['weight'], $p['volume']]);
                $item->execute([$orderId, (int)$db->lastInsertId()]);
            }
            $db->prepare("INSERT INTO ORDER_STATUS_HISTORY (order_id, changed_by, old_status, new_status) VALUES (?, ?, NULL, 'pending_payment')")
                ->execute([$orderId, $clientId]);
            $db->commit();
            return $orderId;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
