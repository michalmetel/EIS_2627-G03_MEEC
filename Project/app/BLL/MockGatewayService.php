<?php
// connects to the MockGateway Stripe sandbox (no real money)
class MockGatewayService
{
    const BASE = 'https://mockgateway.com';

    private static function settings(): array
    {
        $config = require __DIR__ . '/../../config/config.php';
        if (empty($config['mockgateway_slug']) || empty($config['mockgateway_key'])) {
            throw new RuntimeException('Configure MockGateway in config.php first.');
        }
        return [$config['mockgateway_slug'], $config['mockgateway_key']];
    }

    public static function start(int $cents, int $orderId): array
    {
        [$slug] = self::settings();
        $reply = self::request('POST', '/api/base/' . rawurlencode($slug) . '/v1/payment_intents', [
            'amount' => $cents,
            'currency' => 'eur',
            'description' => 'CMS order #' . $orderId,
        ]);
        $url = $reply['next_action']['redirect_to_url']['url'] ?? '';
        $paymentId = $reply['id'] ?? '';
        // keep the checkout identifier and the payment intent id
        if (!is_string($url) || !preg_match('~^https://mockgateway\.com/pg/pay/([A-Za-z0-9_-]{1,100})$~D', $url, $match)) {
            throw new RuntimeException('MockGateway did not return a valid checkout link.');
        }
        if (!is_string($paymentId) || !preg_match('/^pi_[A-Za-z0-9_-]+$/D', $paymentId)) {
            throw new RuntimeException('MockGateway did not return a valid payment id.');
        }
        $ref = $paymentId . '|' . $match[1];
        if (strlen($ref) > 100) {
            throw new RuntimeException('MockGateway reference is too long.');
        }
        return ['ref' => $ref, 'url' => $url];
    }

    public static function checkout(string $ref): string
    {
        $parts = explode('|', $ref, 2);
        return self::BASE . '/pg/pay/' . rawurlencode($parts[1] ?? $parts[0]);
    }

    public static function verify(string $ref, int $cents): string
    {
        [$slug] = self::settings();
        $paymentId = explode('|', $ref, 2)[0];
        $reply = self::request('GET', '/api/base/' . rawurlencode($slug) . '/v1/payment_intents/' . rawurlencode($paymentId));
        $status = strtolower((string)($reply['status'] ?? ''));
        if ($status === 'succeeded') {
            // only accept a confirmed payment of the exact order amount
            if (!is_numeric($reply['amount'] ?? null) || (float)$reply['amount'] !== (float)$cents
                || !is_numeric($reply['amount_received'] ?? null)
                || (float)$reply['amount_received'] !== (float)$cents
                || strtolower((string)($reply['currency'] ?? '')) !== 'eur') {
                throw new RuntimeException('MockGateway amount or currency does not match the order.');
            }
            return 'success';
        }
        if (in_array($status, ['failed', 'failure', 'payment_failed', 'declined', 'canceled', 'cancelled', 'expired'], true)) {
            return 'failed';
        }
        return 'pending';
    }

    private static function request(string $method, string $path, ?array $body = null): array
    {
        [, $key] = self::settings();
        $options = ['method' => $method, 'timeout' => 12, 'ignore_errors' => true,
            'follow_location' => 0,
            'header' => "Authorization: Bearer " . $key . "\r\nAccept: application/json\r\nContent-Type: application/json\r\n"];
        if ($body !== null) $options['content'] = json_encode($body);
        $raw = @file_get_contents(self::BASE . $path, false, stream_context_create(['http' => $options]));
        $http = $http_response_header[0] ?? '';
        $data = $raw === false ? null : json_decode($raw, true);
        if (!preg_match('~^HTTP/\S+ 2\d\d\b~', $http) || !is_array($data)) {
            throw new RuntimeException('MockGateway is unavailable or rejected the request. ' . $http);
        }
        return $data;
    }
}
