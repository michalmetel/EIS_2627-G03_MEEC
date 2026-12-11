<?php
// DAL: SQL for the Staff page – courier accounts, vehicles and document alerts.
class StaffRepository
{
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

    // Couriers waiting for approval, oldest request first.
    public static function pendingCouriers(): array
    {
        return Database::get()->query(
            "SELECT user_id, name, email, phone, created_at
               FROM `USER`
              WHERE role = 'courier' AND account_status = 'pending'
              ORDER BY created_at, user_id"
        )->fetchAll();
    }

    public static function documentsOf(int $userId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT document_id, doc_type, status, uploaded_at FROM COURIER_DOCUMENT
              WHERE user_id = ? ORDER BY document_id'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    public static function document(int $documentId): ?array
    {
        $stmt = Database::get()->prepare('SELECT document_id, user_id, doc_type, file_path FROM COURIER_DOCUMENT WHERE document_id = ?');
        $stmt->execute([$documentId]);
        return $stmt->fetch() ?: null;
    }

    // approved | rejected. Only a courier that is still pending can be decided.
    public static function decideCourier(int $staffId, int $userId, string $status): void
    {
        $db = Database::get();
        $stmt = $db->prepare(
            "UPDATE `USER` SET account_status = ?, approved_by = ?, approved_at = NOW()
              WHERE user_id = ? AND role = 'courier' AND account_status = 'pending'"
        );
        $stmt->execute([$status, $staffId, $userId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('This courier is not waiting for approval (already decided). Reload the page.');
        }
        $db->prepare("UPDATE COURIER_DOCUMENT SET status = ?, reviewed_by = ?, reviewed_at = NOW()
                       WHERE user_id = ? AND status = 'pending'")
           ->execute([$status, $staffId, $userId]);
    }

    // Vehicles waiting for approval, with their owner and type.
    public static function pendingVehicles(): array
    {
        return Database::get()->query(
            "SELECT v.vehicle_id, v.license_plate, v.model, v.insurance_expiry_date, v.inspection_expiry_date,
                    v.created_at, t.type_name, u.name AS courier_name
               FROM VEHICLE v
               JOIN VEHICLE_TYPE t ON t.vehicle_type_id = v.vehicle_type_id
               JOIN `USER` u       ON u.user_id = v.courier_id
              WHERE v.approval_status = 'pending'
              ORDER BY v.created_at, v.vehicle_id"
        )->fetchAll();
    }

    public static function vehicle(int $vehicleId): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT vehicle_id, approval_status, insurance_expiry_date, inspection_expiry_date FROM VEHICLE WHERE vehicle_id = ?'
        );
        $stmt->execute([$vehicleId]);
        return $stmt->fetch() ?: null;
    }

    public static function decideVehicle(int $staffId, int $vehicleId, string $status): void
    {
        $stmt = Database::get()->prepare(
            "UPDATE VEHICLE SET approval_status = ?, approved_by = ?, approved_at = NOW()
              WHERE vehicle_id = ? AND approval_status = 'pending'"
        );
        $stmt->execute([$status, $staffId, $vehicleId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('This vehicle is not waiting for approval (already decided). Reload the page.');
        }
    }

    // Vehicles (not rejected) whose insurance or inspection is expired or ends within $days days.
    public static function expiringVehicles(int $days): array
    {
        $stmt = Database::get()->prepare(
            "SELECT v.vehicle_id, v.license_plate, v.model, v.insurance_expiry_date, v.inspection_expiry_date,
                    u.name AS courier_name
               FROM VEHICLE v
               JOIN `USER` u ON u.user_id = v.courier_id
              WHERE v.approval_status <> 'rejected'
                AND (v.insurance_expiry_date  <= CURDATE() + INTERVAL ? DAY
                  OR v.inspection_expiry_date <= CURDATE() + INTERVAL ? DAY)
              ORDER BY v.vehicle_id"
        );
        $stmt->execute([$days, $days]);
        return $stmt->fetchAll();
    }

    // New-certificate alerts for this staff member that were not dismissed yet.
    public static function openUploadAlerts(int $staffId): array
    {
        $stmt = Database::get()->prepare(
            "SELECT notification_id, message, created_at FROM NOTIFICATION
              WHERE recipient_id = ? AND `type` = 'doc_uploaded' AND resolved_at IS NULL
              ORDER BY created_at DESC"
        );
        $stmt->execute([$staffId]);
        return $stmt->fetchAll();
    }

    public static function dismissAlert(int $staffId, int $notificationId): bool
    {
        $stmt = Database::get()->prepare(
            'UPDATE NOTIFICATION SET is_read = 1, resolved_by = ?, resolved_at = NOW()
              WHERE notification_id = ? AND recipient_id = ? AND resolved_at IS NULL'
        );
        $stmt->execute([$staffId, $notificationId, $staffId]);
        return $stmt->rowCount() === 1;
    }

    // Every approved staff member gets the alert (used when a courier sends a new certificate).
    public static function notifyStaff(int $vehicleId, string $type, string $message): void
    {
        Database::get()->prepare(
            "INSERT INTO NOTIFICATION (recipient_id, vehicle_id, `type`, message)
             SELECT user_id, ?, ?, ? FROM `USER` WHERE role = 'staff' AND account_status = 'approved'"
        )->execute([$vehicleId, $type, $message]);
    }
}
