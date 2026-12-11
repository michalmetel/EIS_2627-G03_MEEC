<?php
// BLL for WP4: re-weighting at pickup and the Return to Origin (RTO) workflow.
//
//   1. The courier weighs the parcel while the order is 'initiated' or 'in_progress'.
//   2. Real weight <= declared weight: the weight is saved, nothing else changes.
//   3. Real weight  > declared weight:
//        new price  = PricingService::calculate(distance, real weight, declared volume)
//        extra fee  = (new price - price already paid) + distance_km * rate_km (trip back to origin)
//      The order goes to 'rto' (the courier must stop) and a pending 'rto_fee' payment is created.
//   4. The client pays the extra fee through MockGateway; the order goes back to the status it
//      had before the hold and the courier can continue.
class ReweighService
{
    const MAX_WEIGHT_KG = 99999.99;

    public static function reweigh(int $courierId, int $orderId, float $realKg): array
    {
        if (!($realKg > 0) || $realKg > self::MAX_WEIGHT_KG) {
            Response::error('Enter the real weight in kg (more than 0)', 422);
        }
        $realKg = round($realKg, 2);

        // the order must be on an open route of this courier
        if (CourierRepository::assignedOrder($courierId, $orderId) === null) {
            Response::error('This order is not assigned to you', 404);
        }

        try {
            return ReweighRepository::transaction(function () use ($courierId, $orderId, $realKg) {
                $order = ReweighRepository::lockOrder($orderId);
                if (!$order || !in_array($order['status'], ['initiated', 'in_progress'], true)) {
                    throw new RuntimeException('The parcel can only be weighed while the order is Initiated or In Progress.');
                }

                $declared   = ReweighRepository::declaredLoad($orderId);
                $declaredKg = round((float) $declared['weight_kg'], 2);
                $volumeM3   = (float) $declared['volume_m3'];

                if ($realKg <= $declaredKg) {
                    ReweighRepository::saveWeight($orderId, $realKg);
                    return ['rto' => false, 'declared_kg' => $declaredKg, 'real_kg' => $realKg];
                }

                $rates     = PricingRepository::get();
                $distance  = (float) $order['distance_km'];
                $paid      = (float) $order['price'];
                $newPrice  = PricingService::calculate($distance, $realKg, $volumeM3, $rates);
                $weightDiff = max(0, round($newPrice['total'] - $paid, 2));
                $returnCost = round($distance * (float) $rates['rate_km'], 2);
                $fee        = round($weightDiff + $returnCost, 2);

                $reason = sprintf('Real weight (%.2f kg) is higher than declared (%.2f kg)', $realKg, $declaredKg);

                if ($fee <= 0) {
                    // nothing to charge (e.g. zero distance and volume already billed): just keep the weight
                    ReweighRepository::saveWeight($orderId, $realKg);
                    return ['rto' => false, 'declared_kg' => $declaredKg, 'real_kg' => $realKg];
                }

                ReweighRepository::startRto($orderId, $courierId, $order['status'], $realKg,
                                            $newPrice['total'], $reason, $fee);
                return [
                    'rto'          => true,
                    'declared_kg'  => $declaredKg,
                    'real_kg'      => $realKg,
                    'reason'       => $reason,
                    'old_price'    => $paid,
                    'new_price'    => $newPrice['total'],
                    'weight_diff'  => $weightDiff,
                    'return_cost'  => $returnCost,
                    'amount_due'   => $fee,
                ];
            });
        } catch (PDOException $e) {
            throw $e;   // database error: generic message from bootstrap.php
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    // Client: open the MockGateway checkout for the pending extra fee.
    public static function startPayment(int $clientId, int $orderId): array
    {
        return ReweighRepository::transaction(function () use ($clientId, $orderId) {
            $order = ReweighRepository::clientOrder($orderId, $clientId, true);
            if (!$order) return ['error' => 'Order not found', 'http' => 404];
            if ($order['status'] !== 'rto') return ['error' => 'This order is not on hold', 'http' => 409];

            $fee = ReweighRepository::latestFee($orderId);
            if (!$fee || $fee['status'] !== 'pending') return ['error' => 'There is no fee to pay', 'http' => 409];
            if ($fee['gateway_ref']) {
                return ['url' => MockGatewayService::checkout($fee['gateway_ref'])];
            }
            $checkout = MockGatewayService::start((int) round((float) $fee['amount'] * 100), $orderId);
            ReweighRepository::setFeeRef((int) $fee['payment_id'], $checkout['ref']);
            return ['url' => $checkout['url']];
        });
    }

    // Client: ask the gateway (never the browser) whether the fee was paid, then release the order.
    public static function verifyPayment(int $clientId, int $orderId): array
    {
        $order = ReweighRepository::clientOrder($orderId, $clientId);
        if (!$order) return ['error' => 'Order not found', 'http' => 404];
        $fee = ReweighRepository::latestFee($orderId);
        if (!$fee || !$fee['gateway_ref']) return ['error' => 'Start the payment first', 'http' => 409];
        if ($fee['status'] === 'success') return ['status' => 'success'];
        if ($order['status'] !== 'rto') return ['error' => 'This order is not on hold', 'http' => 409];

        $status = MockGatewayService::verify($fee['gateway_ref'], (int) round((float) $fee['amount'] * 100));

        return ReweighRepository::transaction(function () use ($clientId, $orderId, $fee, $status) {
            $order  = ReweighRepository::clientOrder($orderId, $clientId, true);
            $latest = ReweighRepository::latestFee($orderId);
            if (!$order || !$latest || $latest['payment_id'] !== $fee['payment_id']) {
                return ['error' => 'Payment changed. Reload the page.', 'http' => 409];
            }
            if ($latest['status'] !== 'pending') return ['status' => $latest['status']];
            if ($status === 'failed') {
                ReweighRepository::failFee((int) $fee['payment_id'], $orderId, (float) $fee['amount']);
            }
            if ($status === 'success') {
                $backTo = ReweighRepository::statusBeforeRto($orderId);
                ReweighRepository::releaseOrder((int) $fee['payment_id'], $orderId, $clientId, $backTo);
            }
            return ['status' => $status];
        });
    }
}
