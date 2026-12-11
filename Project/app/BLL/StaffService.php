<?php
// BLL: Staff page – approve or reject couriers and vehicles, and the document alerts.
//   A courier can log in only after staff approve them (checked in AuthService::login).
//   A vehicle can be used only when approved AND its insurance and inspection are still valid.
class StaffService
{
    const DOC_LABEL   = ['id_card' => 'ID card', 'criminal_record' => 'Criminal record', 'driving_licence' => 'Driving licence'];
    const SOON_DAYS   = 30;  // documents ending within 30 days give a warning
    const DECISIONS   = ['approve' => 'approved', 'reject' => 'rejected'];

    public static function couriers(): array
    {
        return array_map(fn($c) => [
            'user_id'   => (int) $c['user_id'],
            'name'      => $c['name'],
            'email'     => $c['email'],
            'phone'     => $c['phone'],
            'requested' => substr($c['created_at'], 0, 10),
            'documents' => array_map(fn($d) => [
                'document_id' => (int) $d['document_id'],
                'label'       => self::DOC_LABEL[$d['doc_type']] ?? $d['doc_type'],
            ], StaffRepository::documentsOf((int) $c['user_id'])),
        ], StaffRepository::pendingCouriers());
    }

    public static function decideCourier(int $staffId, int $userId, string $action): string
    {
        $status = self::status($action);
        self::run(fn() => StaffRepository::decideCourier($staffId, $userId, $status));
        return $status;
    }

    public static function vehicles(): array
    {
        return array_map(fn($v) => [
            'vehicle_id' => (int) $v['vehicle_id'],
            'plate'      => $v['license_plate'],
            'model'      => $v['model'],
            'type'       => $v['type_name'],
            'courier'    => $v['courier_name'],
            'insurance'  => $v['insurance_expiry_date'],
            'inspection' => $v['inspection_expiry_date'],
        ], StaffRepository::pendingVehicles());
    }

    public static function decideVehicle(int $staffId, int $vehicleId, string $action): string
    {
        $status = self::status($action);
        if ($status === 'approved') {
            $v = StaffRepository::vehicle($vehicleId);
            if ($v === null) {
                Response::error('Vehicle not found', 404);
            }
            if (self::expired($v['insurance_expiry_date']) || self::expired($v['inspection_expiry_date'])) {
                Response::error("This vehicle has an expired document and can't be approved", 409);
            }
        }
        self::run(fn() => StaffRepository::decideVehicle($staffId, $vehicleId, $status));
        return $status;
    }

    // Alerts: new certificates sent by couriers + documents expired or ending soon.
    public static function alerts(int $staffId): array
    {
        $list = [];
        foreach (StaffRepository::openUploadAlerts($staffId) as $n) {
            $list[] = ['kind' => 'new', 'id' => (int) $n['notification_id'], 'text' => $n['message']];
        }
        $soon = date('Y-m-d', strtotime('+' . self::SOON_DAYS . ' days'));
        foreach (StaffRepository::expiringVehicles(self::SOON_DAYS) as $v) {
            foreach (['insurance' => $v['insurance_expiry_date'], 'inspection' => $v['inspection_expiry_date']] as $doc => $date) {
                if ($date === null || $date > $soon) continue;
                $who = "{$v['model']} {$v['license_plate']} ({$v['courier_name']})";
                $list[] = self::expired($date)
                    ? ['kind' => 'expired', 'text' => "$who: $doc expired on $date."]
                    : ['kind' => 'soon',    'text' => "$who: $doc expires on $date."];
            }
        }
        return $list;
    }

    public static function dismissAlert(int $staffId, int $notificationId): void
    {
        if (!StaffRepository::dismissAlert($staffId, $notificationId)) {
            Response::error('Alert not found', 404);
        }
    }

    // Sends a courier document to staff (only staff/admin reach this).
    public static function sendDocument(int $documentId): void
    {
        $doc = StaffRepository::document($documentId);
        $base = realpath(__DIR__ . '/../../');
        $path = $doc ? realpath($base . '/' . $doc['file_path']) : false;
        // the file must exist and stay inside the uploads folder
        if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR) || !is_file($path)) {
            Response::error('The file of this document was not found', 404);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'], true)) {
            Response::error('Unsupported file type', 415);
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="' . $doc['doc_type'] . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    private static function status(string $action): string
    {
        if (!isset(self::DECISIONS[$action])) {
            Response::error('Action must be approve or reject', 400);
        }
        return self::DECISIONS[$action];
    }

    private static function expired(?string $date): bool
    {
        return $date !== null && $date < date('Y-m-d');
    }

    private static function run(callable $step): void
    {
        try {
            $step();
        } catch (PDOException $e) {
            throw $e;   // database error: generic message from bootstrap.php
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }
}
