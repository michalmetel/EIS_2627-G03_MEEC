<?php
// BLL: creating an account from the register form (login.html).
//   client           -> approved at once, can log in right away
//   courier          -> pending until staff check the ID card and criminal record (Staff page)
//   staff / admin    -> pending until an admin approves them (Admin page)
// Passwords are stored only as a bcrypt hash (password_hash), never in plain text.
class RegisterService
{
    const ROLES         = ['client', 'courier', 'staff', 'admin'];
    const DOC_MAX_BYTES = 5 * 1024 * 1024;
    const DOC_TYPES     = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    const UPLOAD_DIR    = __DIR__ . '/../../uploads/couriers/'; // Project/uploads/ (not in git)

    // $files: ['id_card' => $_FILES entry|null, 'criminal_record' => $_FILES entry|null]
    public static function register(array $data, array $files, ?string $ip): array
    {
        $role     = (string) ($data['role'] ?? '');
        $name     = trim((string) ($data['name'] ?? ''));
        $email    = strtolower(trim((string) ($data['email'] ?? '')));
        $phone    = preg_replace('/[\s\-().]/', '', (string) ($data['phone'] ?? ''));
        $nif      = trim((string) ($data['nif'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $token    = (string) ($data['captcha_token'] ?? '');

        if (!in_array($role, self::ROLES, true)) {
            Response::error('Choose a valid account type', 422);
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            Response::error('Enter your name (2 to 100 characters)', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            Response::error('Please enter a valid email address', 422);
        }
        if (!preg_match('/^\+?\d{6,19}$/', $phone)) {
            Response::error('Please enter a valid phone number', 422);
        }
        if (!AdminService::isValidNif($nif)) {
            Response::error('The NIF is not valid (9 digits with a correct check digit)', 422);
        }
        if (strlen($password) < 6 || strlen($password) > 72) {
            Response::error('Password must contain 6 to 72 characters', 422);
        }

        $docs = [];
        if ($role === 'courier') {
            foreach (['id_card' => 'ID card', 'criminal_record' => 'criminal record'] as $type => $label) {
                $docs[$type] = self::checkDocument($files[$type] ?? null, $label);
            }
        }

        // The captcha is checked here, on the server, so it cannot be skipped from the browser.
        // Only in debug mode an empty token is accepted (tests without the Cloudflare widget).
        $config = require __DIR__ . '/../../config/config.php';
        $skipCaptcha = !empty($config['debug']) && $token === '';
        if (!$skipCaptcha && !CaptchaService::verify($token, $ip)) {
            Response::error("Please confirm you're not a robot and try again.", 400);
        }

        // Checked before the insert for a clear message; the UNIQUE key is the real guard.
        if (UserRepository::findByEmail($email) !== null) {
            Response::error('There is already an account with this email.', 409);
        }

        $status = $role === 'client' ? 'approved' : 'pending';
        $hash   = password_hash($password, PASSWORD_DEFAULT);
        $saved  = [];

        try {
            $userId = UserRepository::transaction(function () use ($email, $hash, $name, $phone, $nif, $role, $status, $docs, &$saved) {
                $userId = UserRepository::create($email, $hash, $name, $phone, $nif, $role, $status);
                if ($docs) {
                    $dir = self::UPLOAD_DIR . $userId . '/';
                    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
                        throw new RuntimeException('Could not create the upload folder');
                    }
                    foreach ($docs as $type => $doc) {
                        $file = $dir . $type . '.' . $doc['ext'];
                        if (!move_uploaded_file($doc['tmp'], $file)) {
                            throw new RuntimeException('Could not save the uploaded document');
                        }
                        $saved[] = $file;
                        UserRepository::addDocument($userId, $type, 'uploads/couriers/' . $userId . '/' . $type . '.' . $doc['ext']);
                    }
                }
                return $userId;
            });
        } catch (PDOException $e) {
            foreach ($saved as $f) @unlink($f);
            if ($e->getCode() === '23000') { // two requests with the same email at the same time
                Response::error('There is already an account with this email.', 409);
            }
            throw $e;
        } catch (Throwable $e) {
            foreach ($saved as $f) @unlink($f);
            throw $e;
        }

        return ['user_id' => $userId, 'role' => $role, 'status' => $status];
    }

    // Checks one uploaded document and returns where it is and its extension.
    private static function checkDocument(?array $file, string $label): array
    {
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            Response::error('Please add your ID card and criminal record.', 422);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > self::DOC_MAX_BYTES) {
            Response::error("The $label must be a file of at most 5 MB", 400);
        }
        // the real content decides the type, not the name the browser sent
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset(self::DOC_TYPES[$mime])) {
            Response::error("The $label must be a PDF, PNG, JPG or WEBP file", 400);
        }
        return ['tmp' => $file['tmp_name'], 'ext' => self::DOC_TYPES[$mime]];
    }
}
