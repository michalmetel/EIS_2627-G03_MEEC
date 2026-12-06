<?php
// WP1: start a payment and confirm it with the gateway before dispatch
class PaymentService
{
    public static function start(int $clientId, int $orderId): array
    {
        // lock the order to avoid creating two payment attempts at the same time
        return PaymentRepository::transaction(function () use ($clientId, $orderId) {
            $order = PaymentRepository::order($orderId, $clientId, true);
            if (!$order) return ['error' => 'Order not found', 'http' => 404];
            if ($order['status'] !== 'pending_payment') return ['error' => 'Order is not waiting for payment', 'http' => 409];
            $payment = PaymentRepository::latest($orderId);
            if ($payment && $payment['status'] === 'success') return ['error' => 'Order payment already exists', 'http' => 409];
            if ($payment && $payment['status'] === 'pending' && $payment['gateway_ref']) {
                return ['url' => MockGatewayService::checkout($payment['gateway_ref'])];
            }
            $amount = (float)$order['price'];
            if ($amount <= 0) return ['error' => 'Invalid order price', 'http' => 422];
            $checkout = MockGatewayService::start((int)round($amount * 100), $orderId);
            PaymentRepository::insert($orderId, $amount, $checkout['ref']);
            return ['url' => $checkout['url']];
        });
    }

    public static function verify(int $clientId, int $orderId): array
    {
        $order = PaymentRepository::order($orderId, $clientId);
        if (!$order) return ['error' => 'Order not found', 'http' => 404];
        $payment = PaymentRepository::latest($orderId);
        if (!$payment || !$payment['gateway_ref']) return ['error' => 'Start the payment first', 'http' => 409];
        if ($payment['status'] === 'success') return ['status' => 'success'];
        if ($payment['status'] === 'failed') return ['status' => 'failed'];
        if ($order['status'] !== 'pending_payment') return ['error' => 'Order is not waiting for payment', 'http' => 409];

        // never trust the payment result sent by the browser
        $status = MockGatewayService::verify($payment['gateway_ref'], (int)round((float)$payment['amount'] * 100));
        $result = PaymentRepository::transaction(function () use ($clientId, $orderId, $payment, $status) {
            $order = PaymentRepository::order($orderId, $clientId, true);
            $latest = PaymentRepository::latest($orderId);
            if (!$order || !$latest || $latest['payment_id'] !== $payment['payment_id']) {
                return ['error' => 'Payment changed. Reload the page.', 'http' => 409];
            }
            if ($latest['status'] !== 'pending') return ['status' => $latest['status']];
            if ($order['status'] !== 'pending_payment' || (float)$order['price'] !== (float)$payment['amount']) {
                return ['error' => 'Order changed. Reload the page.', 'http' => 409];
            }
            if ($status === 'failed') PaymentRepository::fail((int)$payment['payment_id']);
            if ($status === 'success') {
                PaymentRepository::succeed((int)$payment['payment_id'], $orderId, $clientId);
            }
            return ['status' => $status];
        });
        // run dispatch only after the payment transaction has committed
        if (($result['status'] ?? '') === 'success') {
            try { DispatchService::run(); }
            catch (Throwable $e) { error_log('Dispatch after payment: ' . $e->getMessage()); }
        }
        return $result;
    }
}
