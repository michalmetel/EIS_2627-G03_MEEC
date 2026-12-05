<?php
// app/DAL/CsvRepository.php – the only place with SQL for CSV operations
class CsvRepository
{
    public static function allUsers(): array
    {
        // NEVER select password_hash for export
        $stmt = Database::get()->prepare(
            'SELECT user_id, username, name, email, phone, nif, role, account_status, created_at
             FROM `USER` ORDER BY user_id'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function emailExists(string $email): bool
    {
        $stmt = Database::get()->prepare('SELECT 1 FROM `USER` WHERE email = ?');
        $stmt->execute([$email]);
        return (bool) $stmt->fetchColumn();
    }

    public static function usernameExists(string $username): bool
    {
        $stmt = Database::get()->prepare('SELECT 1 FROM `USER` WHERE username = ?');
        $stmt->execute([$username]);
        return (bool) $stmt->fetchColumn();
    }

    // Inserts all rows or none (transaction)
    public static function insertUsers(array $rows): void
    {
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO `USER` (username, name, email, password_hash, phone, nif, role, account_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($rows as $r) {
                $stmt->execute([
                    $r['username'], $r['name'], $r['email'], $r['password_hash'],
                    $r['phone'], $r['nif'], $r['role'], $r['account_status'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }


    // ---------- VEHICLES ----------

    public static function allVehicles(): array
    {
        $stmt = Database::get()->prepare(
            'SELECT v.vehicle_id, u.email AS courier_email, t.type_name, v.license_plate, v.model,
                    v.max_weight_kg, v.max_vol_m3, v.insurance_expiry_date,
                    v.inspection_expiry_date, v.approval_status
             FROM VEHICLE v
             JOIN `USER` u ON u.user_id = v.courier_id
             JOIN VEHICLE_TYPE t ON t.vehicle_type_id = v.vehicle_type_id
             ORDER BY v.vehicle_id'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Returns the user_id of a courier with this email, or null
    public static function courierIdByEmail(string $email): ?int
    {
        $stmt = Database::get()->prepare(
            "SELECT user_id FROM `USER` WHERE email = ? AND role = 'courier'"
        );
        $stmt->execute([$email]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    // Returns [vehicle_type_id, max_weight_kg, max_vol_m3] or null
    public static function vehicleTypeByName(string $name): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT vehicle_type_id, max_weight_kg, max_vol_m3 FROM VEHICLE_TYPE WHERE type_name = ?'
        );
        $stmt->execute([$name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function plateExists(string $plate): bool
    {
        $stmt = Database::get()->prepare('SELECT 1 FROM VEHICLE WHERE license_plate = ?');
        $stmt->execute([$plate]);
        return (bool) $stmt->fetchColumn();
    }

    // Inserts all rows or none (transaction)
    public static function insertVehicles(array $rows): void
    {
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO VEHICLE (courier_id, vehicle_type_id, license_plate, model, max_weight_kg,
                                      max_vol_m3, insurance_expiry_date, inspection_expiry_date, approval_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($rows as $r) {
                $stmt->execute([
                    $r['courier_id'], $r['vehicle_type_id'], $r['license_plate'], $r['model'],
                    $r['max_weight_kg'], $r['max_vol_m3'], $r['insurance_expiry_date'],
                    $r['inspection_expiry_date'], $r['approval_status'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }


    // ---------- ORDERS ----------

    // One row per order item (an order with 2 products appears in 2 rows)
    public static function allOrders(): array
    {
        $stmt = Database::get()->prepare(
            'SELECT o.order_id, u.email AS client_email, o.origin_lat, o.origin_long,
                    o.dest_lat, o.dest_long, o.distance_km, o.price, o.status,
                    p.description AS product_description, p.weight_kg, p.volume_m3,
                    i.quantity, o.created_at
             FROM `ORDER` o
             JOIN `USER` u ON u.user_id = o.client_id
             LEFT JOIN ORDER_ITEM i ON i.order_id = o.order_id
             LEFT JOIN PRODUCT p ON p.product_id = i.product_id
             ORDER BY o.order_id, p.product_id'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Returns the user_id of a client with this email, or null
    public static function clientIdByEmail(string $email): ?int
    {
        $stmt = Database::get()->prepare(
            "SELECT user_id FROM `USER` WHERE email = ? AND role = 'client'"
        );
        $stmt->execute([$email]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    // For each row: creates the PRODUCT, the ORDER and the ORDER_ITEM
    // (and a successful PAYMENT if the row says so). All rows or none.
    public static function insertOrders(array $rows): void
    {
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            $insProduct = $pdo->prepare(
                'INSERT INTO PRODUCT (client_id, description, weight_kg, volume_m3) VALUES (?, ?, ?, ?)'
            );
            $insOrder = $pdo->prepare(
                'INSERT INTO `ORDER` (client_id, origin_lat, origin_long, dest_lat, dest_long,
                                      status, distance_km, price, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insItem = $pdo->prepare(
                'INSERT INTO ORDER_ITEM (order_id, product_id, quantity) VALUES (?, ?, ?)'
            );
            $insPayment = $pdo->prepare(
                "INSERT INTO PAYMENT (order_id, amount, `type`, gateway_ref, status, created_at, paid_at)
                 VALUES (?, ?, 'order', 'CSV-IMPORT', 'success', ?, ?)"
            );

            foreach ($rows as $r) {
                $insProduct->execute([
                    $r['client_id'], $r['product_description'], $r['weight_kg'], $r['volume_m3'],
                ]);
                $productId = (int) $pdo->lastInsertId();

                $insOrder->execute([
                    $r['client_id'], $r['origin_lat'], $r['origin_long'], $r['dest_lat'], $r['dest_long'],
                    $r['status'], $r['distance_km'], $r['price'], $r['created_at'],
                ]);
                $orderId = (int) $pdo->lastInsertId();

                $insItem->execute([$orderId, $productId, $r['quantity']]);

                if ($r['paid']) {
                    $insPayment->execute([$orderId, $r['price'], $r['created_at'], $r['created_at']]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }


    // ---------- STAFF (users with role = 'staff') ----------

    public static function allStaff(): array
    {
        // NEVER select password_hash for export
        $stmt = Database::get()->prepare(
            "SELECT user_id, username, name, email, phone, nif, role, account_status, created_at
             FROM `USER` WHERE role = 'staff' ORDER BY user_id"
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}


