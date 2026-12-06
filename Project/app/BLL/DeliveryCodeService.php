<?php
class DeliveryCodeService
{
    private static function folder(): string
    {
        // store the txt outside the public web folder
        return sys_get_temp_dir() . '/cms_codes_' . substr(hash('sha256', __DIR__), 0, 16);
    }

    public static function create(int $orderId): array
    {
        $code = (string) random_int(100000, 999999);
        while (DeliveryCodeRepository::exists($code)) {
            $code = (string) random_int(100000, 999999);
        }

        $folder = self::folder();
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new RuntimeException('Could not create the delivery code folder');
        }
        $name = 'order_' . $orderId . '_' . bin2hex(random_bytes(8)) . '.txt';
        if (file_put_contents($folder . '/' . $name, self::text($orderId, $code)) === false) {
            throw new RuntimeException('Could not save the delivery code');
        }
        return ['code' => $code, 'path' => $name];
    }

    public static function remove(string $name): void
    {
        if (preg_match('/^order_[0-9]+_[a-f0-9]{16}\.txt$/D', $name)) {
            $file = self::folder() . '/' . $name;
            if (is_file($file)) unlink($file);
        }
    }

    public static function available(array $order): bool
    {
        return !empty($order['delivery_code']) &&
            in_array($order['status'], ['initiated', 'in_progress', 'rto', 'completed'], true);
    }

    public static function download(int $orderId, int $clientId): string
    {
        $order = ClientOrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            Response::error('Order not found', 404);
        }
        if (!self::available($order)) {
            Response::error('Delivery code is not available yet', 409);
        }
        $name = (string) $order['code_file_path'];
        if (preg_match('/^order_[0-9]+_[a-f0-9]{16}\.txt$/D', $name)) {
            $file = self::folder() . '/' . $name;
            if (is_file($file)) {
                $content = file_get_contents($file);
                if ($content === self::text($orderId, $order['delivery_code'])) return $content;
            }
        }
        // seed orders or a server restart: rebuild the txt from the saved code
        return self::text($orderId, $order['delivery_code']);
    }

    private static function text(int $orderId, string $code): string
    {
        return "CMS order #$orderId\nDelivery code: $code\nGive this code to the courier only when the parcel arrives.\n";
    }

    public static function check(?string $expected, string $code): void
    {
        if ($expected === null || !preg_match('/^[0-9]{6}$/D', $code) || !hash_equals($expected, $code)) {
            Response::error('Incorrect delivery code', 422);
        }
    }
}
