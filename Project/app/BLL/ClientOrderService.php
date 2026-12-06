<?php
// BLL: a client's own orders ("registered users can manage their own data").
// Every method checks the order belongs to the logged-in client
// (staff and admin may look at any order).
class ClientOrderService
{
    public static function list(int $clientId): array
    {
        return array_map(fn($o) => [
            'order_id'   => (int) $o['order_id'],
            'status'     => $o['status'],
            'label'      => PublicService::STATUS[$o['status']][0] ?? $o['status'],
            'origin'     => [(float) $o['origin_lat'], (float) $o['origin_long']],
            'dest'       => [(float) $o['dest_lat'], (float) $o['dest_long']],
            'products'   => $o['products'] ?? '',
            'courier'    => self::firstName($o['courier_name']),
            'price'      => (float) $o['price'],
            'created_at' => $o['created_at'],
        ], ClientOrderRepository::ordersOf($clientId));
    }

    public static function details(int $orderId, int $userId, string $role): array
    {
        $order = ClientOrderRepository::find($orderId);

        // Same answer for "does not exist" and "not yours", so nobody can probe other orders.
        $allowed = $order !== null
            && ((int) $order['client_id'] === $userId || in_array($role, ['staff', 'admin'], true));
        if (!$allowed) {
            Response::error('Order not found', 404);
        }

        [$label, $stage] = PublicService::STATUS[$order['status']] ?? [$order['status'], -1];
        $origin = [(float) $order['origin_lat'], (float) $order['origin_long']];
        $dest   = [(float) $order['dest_lat'], (float) $order['dest_long']];
        $route  = ClientOrderRepository::currentRoute($orderId);
        $trail  = $route ? ClientOrderRepository::trackingPoints((int) $route['route_id']) : [];

        $payments = ClientOrderRepository::payments($orderId);
        $due = 0.0;
        foreach ($payments as $p) {
            if ($p['type'] === 'rto_fee' && $p['status'] === 'pending') {
                $due += (float) $p['amount'];
            }
        }

        return [
            'order_id'   => (int) $order['order_id'],
            'status'     => $order['status'],
            'label'      => $label,
            'stage'      => $stage,
            'created_at' => $order['created_at'],
            'origin'     => $origin,
            'dest'       => $dest,
            'distance_km'=> (float) $order['distance_km'],
            'price'      => (float) $order['price'],
            'items'      => array_map(fn($i) => [
                'description' => $i['description'],
                'category'    => $i['category'],
                'weight_kg'   => (float) $i['weight_kg'],
                'volume_m3'   => (float) $i['volume_m3'],
                'quantity'    => (int) $i['quantity'],
            ], ClientOrderRepository::items($orderId)),
            'courier'    => $route ? [
                'name'    => self::firstName($route['courier_name']),
                'vehicle' => $route['vehicle_type'] . ' – ' . $route['vehicle_model'],
            ] : null,
            'location'   => self::whereIsIt($order['status'], $origin, $dest, $trail),
            'trail'      => array_map(fn($t) => [(float) $t['latitude'], (float) $t['longitude']], $trail),
            'history'    => ClientOrderRepository::history($orderId),
            'delivery_code_available' => $role === 'client' && DeliveryCodeService::available($order),
            'rto'        => $order['status'] === 'rto' ? [
                'reason'     => $order['rto_reason'],
                'amount_due' => round($due, 2),
            ] : null,
        ];
    }

    // Where the parcel is, from its status:
    //   not picked up yet -> at the origin
    //   on the way / on hold -> last GPS point of the courier's route (origin if none yet)
    //   completed -> at the destination ; cancelled -> nowhere
    private static function whereIsIt(string $status, array $origin, array $dest, array $trail): ?array
    {
        $last = $trail ? [(float) end($trail)['latitude'], (float) end($trail)['longitude']] : null;
        $lastAt = $trail ? end($trail)['recorded_at'] : null;

        switch ($status) {
            case 'pending_payment':
            case 'pending':
            case 'initiated':
                return ['point' => $origin, 'text' => 'Waiting to be picked up at the origin', 'at' => null];
            case 'in_progress':
                return $last
                    ? ['point' => $last,   'text' => 'On the way with the courier', 'at' => $lastAt]
                    : ['point' => $origin, 'text' => 'Picked up, on the way',        'at' => null];
            case 'rto':
                return ['point' => $last ?? $origin, 'text' => 'Stopped – on hold until the extra fee is paid', 'at' => $lastAt];
            case 'completed':
                return ['point' => $dest, 'text' => 'Delivered at the destination', 'at' => null];
            default:
                return null;
        }
    }

    // Only the first name of the courier is shown to clients.
    private static function firstName(?string $name): ?string
    {
        return $name ? explode(' ', trim($name))[0] : null;
    }
}
