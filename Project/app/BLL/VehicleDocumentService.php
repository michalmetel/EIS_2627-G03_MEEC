<?php
// BLL: a courier renews the insurance or inspection of a vehicle (Courier page, "Update document").
// The file is saved, the new expiry date replaces the old one and every staff member gets an alert.
class VehicleDocumentService
{
    const MAX_BYTES  = 5 * 1024 * 1024;
    const FILE_TYPES = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    const UPLOAD_DIR = __DIR__ . '/../../uploads/vehicles/'; // Project/uploads/ (not in git)

    public static function upload(int $courierId, int $vehicleId, string $doc, string $expiry, ?array $file): array
    {
        if (!isset(VehicleDocumentRepository::COLUMNS[$doc])) {
            Response::error('The document must be insurance or inspection', 400);
        }
        $d = DateTime::createFromFormat('!Y-m-d', $expiry);
        if (!$d || $d->format('Y-m-d') !== $expiry) {
            Response::error('Choose a valid expiry date', 422);
        }
        if ($expiry <= date('Y-m-d')) {
            Response::error('The new document must still be valid after today', 422);
        }
        $vehicle = CourierRepository::vehicleOf($courierId, $vehicleId);
        if ($vehicle === null) {
            Response::error('Vehicle not found', 404);
        }
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Response::error('Choose the certificate file', 422);
        }
        if ($file['size'] > self::MAX_BYTES) {
            Response::error('The file is larger than 5 MB', 400);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset(self::FILE_TYPES[$mime])) {
            Response::error('The certificate must be a PDF, PNG, JPG or WEBP file', 400);
        }

        $dir = self::UPLOAD_DIR . $vehicleId . '/';
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new RuntimeException('Could not create the upload folder');
        }
        $name = $doc . '_' . time() . '.' . self::FILE_TYPES[$mime];
        if (!move_uploaded_file($file['tmp_name'], $dir . $name)) {
            throw new RuntimeException('Could not save the certificate');
        }

        $message = "{$vehicle['model']} {$vehicle['license_plate']}: new $doc certificate uploaded, valid until $expiry.";
        try {
            StaffRepository::transaction(function () use ($vehicleId, $courierId, $doc, $expiry, $name, $message) {
                VehicleDocumentRepository::save($vehicleId, $courierId, $doc, $expiry, 'uploads/vehicles/' . $vehicleId . '/' . $name);
                StaffRepository::notifyStaff($vehicleId, 'doc_uploaded', $message);
            });
        } catch (Throwable $e) {
            @unlink($dir . $name);
            throw $e;
        }
        return ['vehicle_id' => $vehicleId, 'document' => $doc, 'expiry' => $expiry];
    }
}
