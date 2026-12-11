<?php
// DAL: a courier sends a new insurance or inspection certificate for one of their vehicles.
class VehicleDocumentRepository
{
    // Column names cannot be "?" parameters, so they come only from this fixed list.
    const COLUMNS = [
        'insurance'  => ['insurance_expiry_date',  'insurance_expiry_doc'],
        'inspection' => ['inspection_expiry_date', 'inspection_expiry_doc'],
    ];

    public static function save(int $vehicleId, int $courierId, string $doc, string $expiry, string $filePath): void
    {
        [$dateCol, $docCol] = self::COLUMNS[$doc];
        $stmt = Database::get()->prepare(
            "UPDATE VEHICLE SET $dateCol = ?, $docCol = ? WHERE vehicle_id = ? AND courier_id = ?"
        );
        $stmt->execute([$expiry, $filePath, $vehicleId, $courierId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Vehicle not found');
        }
    }
}
