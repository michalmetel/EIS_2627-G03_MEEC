<?php
// BLL: WP2 – Route Pooling & Merging (1 route : N orders).
//
// How it works:
//  1. Every order a courier accepts (WP3) starts on its own route, status 'initiated'.
//  2. The courier picks several of those orders and a vehicle. The backend:
//       - checks the orders are really theirs and still open,
//       - adds up weight (kg) and volume (m³) of everything that will be on the route,
//       - rejects the pool if it exceeds the vehicle's limits,
//       - builds the itinerary (order of the pickups and drop-offs),
//       - asks OSRM for the multi-stop road route.
//  3. preview() returns all of that without saving; pool() saves it.
//
// A route that already started ('in_progress') can still receive new orders, but keeps its
// vehicle: the parcels already picked up are inside it.
class RouteService
{
    const MAX_ORDERS = 10; // keeps the OSRM request small (start + 2 stops per order)

    // Everything the page needs: vehicles, open orders, and the pooled routes with their map.
    public static function overview(int $courierId): array
    {
        $orders = RouteRepository::openOrdersOf($courierId);

        // Group the orders by route and keep only routes with 2+ orders (the pooled ones).
        $byRoute = [];
        foreach ($orders as $o) {
            $byRoute[(int) $o['route_id']][] = $o;
        }
        $vehicles = self::vehicles($courierId);
        $start    = DispatchService::courierLocation($courierId);

        $routes = [];
        foreach ($byRoute as $routeId => $list) {
            if (count($list) < 2) {
                continue;
            }
            $vehicle  = self::findVehicle($vehicles, (int) $list[0]['vehicle_id']);
            $routes[] = self::describe($routeId, $list[0]['route_status'], $vehicle, $list, $start);
        }

        return [
            'start'    => $start,
            'vehicles' => $vehicles,
            'orders'   => array_map([self::class, 'orderView'], $orders),
            'routes'   => $routes,
            'max_orders' => self::MAX_ORDERS,
        ];
    }

    // Validates and plans the pool, without saving anything.
    public static function preview(int $courierId, $orderIds, $vehicleId): array
    {
        return self::plan($courierId, $orderIds, $vehicleId)['route'];
    }

    // Validates, plans and saves the pool.
    public static function pool(int $courierId, $orderIds, $vehicleId): array
    {
        $plan = self::plan($courierId, $orderIds, $vehicleId);
        try {
            RouteRepository::savePool(
                $courierId,
                $plan['route']['route_id'],
                $plan['route']['vehicle']['vehicle_id'],
                $plan['sequence'],
                $plan['old_routes']
            );
        } catch (PDOException $e) {
            throw $e;   // database error: generic message from bootstrap.php
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
        return $plan['route'];
    }

    // Undo: the orders not picked up yet go back to one route each.
    public static function split(int $courierId, $routeId): array
    {
        $routeId = filter_var($routeId, FILTER_VALIDATE_INT);
        if ($routeId === false || $routeId < 1) {
            Response::error('Invalid route', 400);
        }
        try {
            $moved = RouteRepository::split($courierId, $routeId);
        } catch (PDOException $e) {
            throw $e;   // database error: generic message from bootstrap.php
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
        return ['moved_orders' => $moved];
    }

    // -----------------------------------------------------------------------------------------

    // Shared by preview() and pool(): all the checks, then the itinerary and the road route.
    private static function plan(int $courierId, $orderIds, $vehicleId): array
    {
        $orderIds = self::validIds($orderIds);

        // 1. The orders must be open orders of THIS courier (never trust ids sent by the browser).
        $open = [];
        foreach (RouteRepository::openOrdersOf($courierId) as $o) {
            $open[(int) $o['order_id']] = $o;
        }
        foreach ($orderIds as $id) {
            if (!isset($open[$id])) {
                Response::error("Order #$id is not one of your open orders", 404);
            }
        }

        // 2. Which route receives the orders. At most one of them may already be in progress.
        $involved = [];
        $started  = [];
        foreach ($orderIds as $id) {
            $routeId = (int) $open[$id]['route_id'];
            $involved[$routeId] = true;
            if ($open[$id]['route_status'] === 'in_progress') {
                $started[$routeId] = true;
            }
        }
        if (count($started) > 1) {
            Response::error('Only one of the chosen orders can be on a route that already started', 409);
        }
        $target = $started ? array_key_first($started) : min(array_keys($involved));

        // 3. Final list: the chosen orders + the open orders already on the target route.
        $final = [];
        foreach ($open as $id => $o) {
            if (in_array($id, $orderIds, true) || (int) $o['route_id'] === $target) {
                $final[$id] = $o;
            }
        }
        if (count($final) < 2) {
            Response::error('Choose at least 2 orders to combine', 422);
        }
        if (count($final) > self::MAX_ORDERS) {
            Response::error('A route can have at most ' . self::MAX_ORDERS . ' orders', 422);
        }

        // 4. The vehicle. A started route keeps its vehicle: the parcels are already inside it.
        $vehicles = self::vehicles($courierId);
        if ($started) {
            $routeVehicle = null;
            foreach ($final as $o) {
                if ((int) $o['route_id'] === $target) {
                    $routeVehicle = (int) $o['vehicle_id'];
                    break;
                }
            }
            if ($vehicleId !== null && $vehicleId !== '' && (int) $vehicleId !== $routeVehicle) {
                Response::error('This route already started, so it keeps its vehicle', 409);
            }
            $vehicleId = $routeVehicle;
        }
        $vehicleId = filter_var($vehicleId, FILTER_VALIDATE_INT);
        if ($vehicleId === false) {
            Response::error('Choose a vehicle', 422);
        }
        $vehicle = self::findVehicle($vehicles, $vehicleId);
        if ($vehicle === null) {
            Response::error('Vehicle not found', 404);
        }
        if (!$vehicle['usable']) {
            Response::error('This vehicle is not approved or its documents expired', 409);
        }

        // 5. Capacity check – the main rule of WP2 (spec 4.2).
        $load = self::load($final);
        if ($load['weight_kg'] > $vehicle['max_kg']) {
            Response::error(sprintf(
                'Too heavy for the %s: %.2f kg of %.2f kg allowed. Remove an order or pick a larger vehicle.',
                $vehicle['model'], $load['weight_kg'], $vehicle['max_kg']
            ), 409);
        }
        if ($load['volume_m3'] > $vehicle['max_m3']) {
            Response::error(sprintf(
                'Too bulky for the %s: %.3f m³ of %.3f m³ allowed. Remove an order or pick a larger vehicle.',
                $vehicle['model'], $load['volume_m3'], $vehicle['max_m3']
            ), 409);
        }

        // 6. Itinerary + road route.
        $start = DispatchService::courierLocation($courierId);
        $route = self::describe($target, $started ? 'in_progress' : 'initiated', $vehicle, array_values($final), $start);

        // Old routes = every route the final orders come from (the target is one of them).
        $old = [];
        foreach ($final as $o) {
            $old[(int) $o['route_id']] = true;
        }

        return [
            'route'      => $route,
            'sequence'   => $route['sequence'],
            'old_routes' => array_keys($old),
        ];
    }

    // Itinerary, distance and map line for a list of orders on one route.
    private static function describe(int $routeId, string $status, ?array $vehicle, array $orders, array $start): array
    {
        $stops = self::itinerary($orders, $start);

        $points = [['lat' => $start['lat'], 'lng' => $start['lng']]];
        foreach ($stops as $s) {
            $points[] = ['lat' => $s['lat'], 'lng' => $s['lng']];
        }
        $road = RoadDistanceService::route($points);

        // stop_sequence saved in ROUTE_ORDER = position of the order's drop-off (1st delivery = 1).
        $sequence = [];
        foreach ($stops as $s) {
            if ($s['type'] === 'dropoff') {
                $sequence[$s['order_id']] = count($sequence) + 1;
            }
        }

        return [
            'route_id' => $routeId,
            'status'   => $status,
            'vehicle'  => $vehicle,
            'load'     => self::load($orders),
            'orders'   => array_map(fn($o) => (int) $o['order_id'], $orders),
            'stops'    => $stops,
            'sequence' => $sequence,
            'km'       => $road['km'],
            'minutes'  => $road['minutes'],
            'geometry' => $road['geometry'],
            'road'     => $road['road'],
        ];
    }

    // Nearest-neighbour itinerary: from where the courier is, always go to the CLOSEST stop
    // that is allowed. A drop-off is only allowed after the pickup of the same order.
    // Orders already picked up ('in_progress') only need their drop-off.
    // Simple and easy to follow; not always the shortest possible route, but close for few stops.
    private static function itinerary(array $orders, array $start): array
    {
        $todo = [];
        foreach ($orders as $o) {
            $id = (int) $o['order_id'];
            if ($o['status'] === 'initiated') {
                $todo[] = ['type' => 'pickup', 'order_id' => $id,
                           'lat' => (float) $o['origin_lat'], 'lng' => (float) $o['origin_long']];
            }
            $todo[] = ['type' => 'dropoff', 'order_id' => $id,
                       'lat' => (float) $o['dest_lat'], 'lng' => (float) $o['dest_long'],
                       'needs_pickup' => $o['status'] === 'initiated'];
        }

        $pickedUp = [];
        $here  = $start;
        $stops = [];
        while ($todo) {
            $best = null;
            $bestKm = INF;
            foreach ($todo as $i => $s) {
                if ($s['type'] === 'dropoff' && $s['needs_pickup'] && !isset($pickedUp[$s['order_id']])) {
                    continue; // cannot deliver what is not in the vehicle yet
                }
                $km = DispatchService::distanceKm($here['lat'], $here['lng'], $s['lat'], $s['lng']);
                if ($km < $bestKm) {
                    $bestKm = $km;
                    $best = $i;
                }
            }
            $stop = $todo[$best];
            unset($todo[$best]);
            if ($stop['type'] === 'pickup') {
                $pickedUp[$stop['order_id']] = true;
            }
            unset($stop['needs_pickup']);
            $stop['n'] = count($stops) + 1;
            $stops[] = $stop;
            $here = $stop;
        }
        return $stops;
    }

    private static function load(array $orders): array
    {
        $kg = 0.0;
        $m3 = 0.0;
        foreach ($orders as $o) {
            $kg += (float) $o['weight_kg'];
            $m3 += (float) $o['volume_m3'];
        }
        return ['weight_kg' => round($kg, 2), 'volume_m3' => round($m3, 4)];
    }

    private static function vehicles(int $courierId): array
    {
        return array_map(fn($v) => [
            'vehicle_id' => (int) $v['vehicle_id'],
            'model'      => $v['model'],
            'plate'      => $v['license_plate'],
            'type'       => $v['type_name'],
            'max_kg'     => (float) $v['max_weight_kg'],
            'max_m3'     => (float) $v['max_vol_m3'],
            'usable'     => (bool) $v['usable'],
        ], RouteRepository::vehiclesOf($courierId));
    }

    private static function findVehicle(array $vehicles, int $id): ?array
    {
        foreach ($vehicles as $v) {
            if ($v['vehicle_id'] === $id) {
                return $v;
            }
        }
        return null;
    }

    private static function orderView(array $o): array
    {
        return [
            'order_id'     => (int) $o['order_id'],
            'status'       => $o['status'],
            'route_id'     => (int) $o['route_id'],
            'route_status' => $o['route_status'],
            'vehicle_id'   => (int) $o['vehicle_id'],
            'origin'     => [(float) $o['origin_lat'], (float) $o['origin_long']],
            'dest'         => [(float) $o['dest_lat'], (float) $o['dest_long']],
            'weight_kg'    => round((float) $o['weight_kg'], 2),
            'volume_m3'    => round((float) $o['volume_m3'], 4),
            'distance_km'  => (float) $o['distance_km'],
        ];
    }

    // order_ids must be a list of positive whole numbers, without repeats.
    private static function validIds($ids): array
    {
        if (!is_array($ids) || count($ids) === 0) {
            Response::error('Choose the orders to combine', 422);
        }
        $clean = [];
        foreach ($ids as $id) {
            $n = filter_var($id, FILTER_VALIDATE_INT);
            if ($n === false || $n < 1) {
                Response::error('Invalid order id', 400);
            }
            $clean[$n] = $n;
        }
        if (count($clean) > self::MAX_ORDERS) {
            Response::error('A route can have at most ' . self::MAX_ORDERS . ' orders', 422);
        }
        return array_values($clean);
    }
}
