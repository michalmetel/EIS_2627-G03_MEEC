<?php
class OrderService
{
    public static function create(int $clientId, array $data): array
    {
        $origin = self::point($data['origin'] ?? null);
        $dest = self::point($data['dest'] ?? null);
        if ($origin === $dest) Response::error('Origin and destination must be different', 422);
        $products = $data['products'] ?? null;
        if (!is_array($products) || count($products) < 1 || count($products) > 100) {
            Response::error('Add between 1 and 100 products', 422);
        }
        $items = [];
        $weight = 0.0;
        $volume = 0.0;
        foreach ($products as $p) {
            if (!is_array($p)) Response::error('Invalid product', 422);
            $desc = is_string($p['description'] ?? null) ? trim($p['description']) : '';
            $cat = is_string($p['category'] ?? null) ? trim($p['category']) : '';
            $kg = self::number($p['weight'] ?? null, 0.01, 99999999.99, 2);
            $m3 = self::number($p['volume'] ?? null, 0.0001, 999999.9999, 4);
            if (!preg_match('/^.{1,255}$/us', $desc) || !preg_match('/^.{1,50}$/us', $cat)) {
                Response::error('Invalid product description or category', 422);
            }
            $items[] = ['description' => $desc, 'category' => $cat, 'weight' => $kg, 'volume' => $m3];
            $weight += $kg;
            $volume += $m3;
        }
        // get the driving distance on the server, not from the browser
        $distances = RoadDistanceService::kmToPoint([['lat' => $origin[0], 'lng' => $origin[1]]],
            ['lat' => $dest[0], 'lng' => $dest[1]]);
        $km = $distances[0] ?? null;
        if (!is_numeric($km) || !is_finite((float)$km) || $km < 0 || $km > 999999.99) {
            Response::error('Road distance unavailable. Check the addresses and try again.', 503);
        }
        $km = round((float)$km, 2);
        $price = PricingService::calculate($km, $weight, $volume);
        $total = (float)$price['total'];
        if (!is_finite($total) || $total <= 0 || $total > 99999999.99) {
            Response::error('Invalid order price', 422);
        }
        // the order cannot be dispatched until its payment succeeds
        $id = OrderRepository::insert($clientId, $origin, $dest, $items, $km, $total);
        return ['order_id' => $id, 'status' => 'pending_payment', 'price' => $total,
                'distance_km' => $km, 'breakdown' => $price];
    }

    private static function point($point): array
    {
        if (!is_array($point) || count($point) !== 2 || !isset($point[0], $point[1])) {
            Response::error('Invalid GPS coordinates', 422);
        }
        return [self::number($point[0], -90, 90, 6), self::number($point[1], -180, 180, 6)];
    }

    private static function number($value, float $min, float $max, int $decimals): float
    {
        if (!is_numeric($value)) Response::error('Invalid numeric value', 422);
        $n = (float)$value;
        if (!is_finite($n) || $n < $min || $n > $max) Response::error('Numeric value out of range', 422);
        return round($n, $decimals);
    }
}
