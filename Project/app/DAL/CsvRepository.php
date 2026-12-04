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
}


