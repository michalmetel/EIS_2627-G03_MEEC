<?php
// app/BLL/CsvService.php – business rules for CSV import/export
class CsvService
{
    private const ROLES    = ['client', 'courier', 'staff', 'admin'];
    private const STATUSES = ['pending', 'approved', 'rejected', 'suspended'];

    public static function usersForExport(): array
    {
        return CsvRepository::allUsers();
    }

    // Returns ['imported' => n] or throws InvalidArgumentException with the list of errors
    public static function importUsers(string $tmpFile): array
    {
        $handle = fopen($tmpFile, 'r');
        if (!$handle) {
            throw new InvalidArgumentException('Cannot read file');
        }

        $header = fgetcsv($handle, 0, ';');
        if ($header) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // remove BOM
            $header = array_map('trim', $header);
        }
        $required = ['username', 'name', 'email', 'password', 'role'];
        if (!$header || array_diff($required, $header)) {
            throw new InvalidArgumentException('Missing columns. Required: ' . implode(', ', $required));
        }

        $rows = [];
        $errors = [];
        $seenEmail = [];
        $seenUser = [];
        $line = 1;

        while (($cols = fgetcsv($handle, 0, ';')) !== false) {
            $line++;
            if ($cols === [null]) {
                continue; // empty line
            }
            if (count($cols) !== count($header)) {
                $errors[] = "Line $line: wrong number of columns";
                continue;
            }
            $r = array_combine($header, array_map('trim', $cols));

            $phone  = ($r['phone'] ?? '') !== '' ? $r['phone'] : null;
            $nif    = ($r['nif'] ?? '') !== '' ? $r['nif'] : null;
            $status = ($r['account_status'] ?? '') !== '' ? $r['account_status'] : 'approved';

            if ($r['username'] === '' || $r['name'] === '' || $r['password'] === '') {
                $errors[] = "Line $line: username, name and password are required";
            } elseif (!filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = "Line $line: invalid email";
            } elseif (!in_array($r['role'], self::ROLES, true)) {
                $errors[] = "Line $line: invalid role";
            } elseif (!in_array($status, self::STATUSES, true)) {
                $errors[] = "Line $line: invalid account_status";
            } elseif ($nif !== null && !preg_match('/^\d{9}$/', $nif)) {
                $errors[] = "Line $line: NIF must have 9 digits";
            } elseif (strlen($r['username']) > 100 || strlen($r['name']) > 100 || strlen($r['email']) > 100) {
                $errors[] = "Line $line: username, name or email too long (max 100)";
            } elseif ($phone !== null && strlen($phone) > 20) {
                $errors[] = "Line $line: phone too long (max 20)";
            } elseif (isset($seenEmail[$r['email']]) || CsvRepository::emailExists($r['email'])) {
                $errors[] = "Line $line: email already exists";
            } elseif (isset($seenUser[$r['username']]) || CsvRepository::usernameExists($r['username'])) {
                $errors[] = "Line $line: username already exists";
            } else {
                $seenEmail[$r['email']] = true;
                $seenUser[$r['username']] = true;
                $rows[] = [
                    'username'       => $r['username'],
                    'name'           => $r['name'],
                    'email'          => $r['email'],
                    'password_hash'  => password_hash($r['password'], PASSWORD_DEFAULT),
                    'phone'          => $phone,
                    'nif'            => $nif,
                    'role'           => $r['role'],
                    'account_status' => $status,
                ];
            }
        }
        fclose($handle);

        if ($errors) {
            throw new InvalidArgumentException(implode(' | ', $errors));
        }
        if (!$rows) {
            throw new InvalidArgumentException('File has no data rows');
        }

        CsvRepository::insertUsers($rows);
        return ['imported' => count($rows)];
    }

    // ---------- VEHICLES ----------

    public static function vehiclesForExport(): array
    {
        return CsvRepository::allVehicles();
    }

    // CSV columns: courier_email;type_name;license_plate;model;max_weight_kg;max_vol_m3;
    //              insurance_expiry_date;inspection_expiry_date;approval_status
    // Returns ['imported' => n] or throws InvalidArgumentException with the list of errors
    public static function importVehicles(string $tmpFile): array
    {
        $handle = fopen($tmpFile, 'r');
        if (!$handle) {
            throw new InvalidArgumentException('Cannot read file');
        }

        $header = fgetcsv($handle, 0, ';');
        if ($header) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // remove BOM
            $header = array_map('trim', $header);
        }
        $required = ['courier_email', 'type_name', 'license_plate', 'model'];
        if (!$header || array_diff($required, $header)) {
            throw new InvalidArgumentException('Missing columns. Required: ' . implode(', ', $required));
        }

        $rows = [];
        $errors = [];
        $seenPlate = [];
        $line = 1;

        while (($cols = fgetcsv($handle, 0, ';')) !== false) {
            $line++;
            if ($cols === [null]) {
                continue; // empty line
            }
            if (count($cols) !== count($header)) {
                $errors[] = "Line $line: wrong number of columns";
                continue;
            }
            $r = array_combine($header, array_map('trim', $cols));

            $status = ($r['approval_status'] ?? '') !== '' ? $r['approval_status'] : 'approved';
            $ins    = ($r['insurance_expiry_date'] ?? '') !== '' ? $r['insurance_expiry_date'] : null;
            $insp   = ($r['inspection_expiry_date'] ?? '') !== '' ? $r['inspection_expiry_date'] : null;

            if ($r['courier_email'] === '' || $r['type_name'] === '' || $r['license_plate'] === '' || $r['model'] === '') {
                $errors[] = "Line $line: courier_email, type_name, license_plate and model are required";
                continue;
            }

            $courierId = CsvRepository::courierIdByEmail($r['courier_email']);
            if ($courierId === null) {
                $errors[] = "Line $line: courier not found (" . $r['courier_email'] . ')';
                continue;
            }

            $type = CsvRepository::vehicleTypeByName($r['type_name']);
            if ($type === null) {
                $errors[] = "Line $line: invalid type (use Bike, Moto, Van or Truck)";
                continue;
            }

            // If weight/volume are empty, use the limits of the vehicle type
            $weight = ($r['max_weight_kg'] ?? '') !== '' ? $r['max_weight_kg'] : $type['max_weight_kg'];
            $volume = ($r['max_vol_m3'] ?? '') !== '' ? $r['max_vol_m3'] : $type['max_vol_m3'];

            if (!is_numeric($weight) || $weight <= 0 || !is_numeric($volume) || $volume <= 0) {
                $errors[] = "Line $line: max_weight_kg and max_vol_m3 must be positive numbers";
            } elseif (strlen($r['license_plate']) > 15 || strlen($r['model']) > 100) {
                $errors[] = "Line $line: license_plate (max 15) or model (max 100) too long";
            } elseif (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
                $errors[] = "Line $line: invalid approval_status";
            } elseif (($ins !== null && !self::validDate($ins)) || ($insp !== null && !self::validDate($insp))) {
                $errors[] = "Line $line: dates must use the format YYYY-MM-DD";
            } elseif (isset($seenPlate[$r['license_plate']]) || CsvRepository::plateExists($r['license_plate'])) {
                $errors[] = "Line $line: license plate already exists";
            } else {
                $seenPlate[$r['license_plate']] = true;
                $rows[] = [
                    'courier_id'             => $courierId,
                    'vehicle_type_id'        => $type['vehicle_type_id'],
                    'license_plate'          => $r['license_plate'],
                    'model'                  => $r['model'],
                    'max_weight_kg'          => $weight,
                    'max_vol_m3'             => $volume,
                    'insurance_expiry_date'  => $ins,
                    'inspection_expiry_date' => $insp,
                    'approval_status'        => $status,
                ];
            }
        }
        fclose($handle);

        if ($errors) {
            throw new InvalidArgumentException(implode(' | ', $errors));
        }
        if (!$rows) {
            throw new InvalidArgumentException('File has no data rows');
        }

        CsvRepository::insertVehicles($rows);
        return ['imported' => count($rows)];
    }

    // True if $d is a real date in the format YYYY-MM-DD
    private static function validDate(string $d): bool
    {
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    }
}