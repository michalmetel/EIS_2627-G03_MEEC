<?php
// BLL: real driving distances from the public OSRM server (OpenStreetMap routing).
// Uses the OSRM "table" service: ONE request returns the road distance from every
// courier to the pickup point. If OSRM is slow or down, returns null and the
// caller keeps the straight-line distance, so dispatch never stops working.
class RoadDistanceService
{
    const OSRM_URL = 'https://router.project-osrm.org/table/v1/driving/';
    const TIMEOUT_SECONDS = 3;

    // $from: list of ['lat' => .., 'lng' => ..] (the couriers)
    // $to:   ['lat' => .., 'lng' => ..]          (the pickup)
    // Returns road distance in km for each $from point (same order), or null on failure.
    public static function kmToPoint(array $from, array $to): ?array
    {
        if (count($from) === 0) {
            return [];
        }

        // OSRM wants "lng,lat" pairs separated by ";". Point 0 = pickup, 1..n = couriers.
        $points = [sprintf('%F,%F', $to['lng'], $to['lat'])];
        foreach ($from as $p) {
            $points[] = sprintf('%F,%F', $p['lng'], $p['lat']);
        }
        $sources = implode(';', range(1, count($from)));
        $url = self::OSRM_URL . implode(';', $points)
             . '?sources=' . $sources . '&destinations=0&annotations=distance';

        $context = stream_context_create(['http' => [
            'timeout'       => self::TIMEOUT_SECONDS,
            'ignore_errors' => true,
            'header'        => "User-Agent: CMS-student-project/1.0\r\n", // OSRM refuses requests without one
        ]]);

        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return null; // no internet / timeout
        }
        $data = json_decode($body, true);
        if (!is_array($data) || ($data['code'] ?? '') !== 'Ok' || !isset($data['distances'])) {
            return null; // OSRM error or rate limit
        }

        $km = [];
        foreach ($data['distances'] as $row) {
            // null = OSRM found no road between the points
            $km[] = $row[0] === null ? null : $row[0] / 1000;
        }
        return $km;
    }

    // ---------------------------------------------------------------------------------------
    // WP2 (route pooling) – road route that passes through several points IN THIS ORDER.
    // Uses the OSRM "route" service. Also works with 2 points (origin -> destination),
    // so pricing can use it for the order distance.
    //
    // $points: list of ['lat' => .., 'lng' => ..] (at least 2)
    // Returns ['km' => .., 'minutes' => .., 'geometry' => [[lat, lng], ...], 'road' => true|false].
    // If OSRM is slow or down: straight lines between the points ('road' => false), so the
    // courier still gets the stops and an estimate instead of an error.
    // ---------------------------------------------------------------------------------------
    const OSRM_ROUTE_URL   = 'https://router.project-osrm.org/route/v1/driving/';
    const AVG_SPEED_KMH    = 30; // only for the estimate when OSRM is unavailable

    public static function route(array $points): array
    {
        if (count($points) < 2) {
            return ['km' => 0.0, 'minutes' => 0, 'geometry' => self::latLngList($points), 'road' => false];
        }

        $coords = [];
        foreach ($points as $p) {
            $coords[] = sprintf('%F,%F', $p['lng'], $p['lat']); // OSRM wants "lng,lat"
        }
        $url = self::OSRM_ROUTE_URL . implode(';', $coords) . '?overview=full&geometries=geojson';

        $context = stream_context_create(['http' => [
            'timeout'       => self::TIMEOUT_SECONDS,
            'ignore_errors' => true,
            'header'        => "User-Agent: CMS-student-project/1.0\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        $data = $body === false ? null : json_decode($body, true);

        if (is_array($data) && ($data['code'] ?? '') === 'Ok' && isset($data['routes'][0])) {
            $r = $data['routes'][0];
            $geometry = [];
            foreach ($r['geometry']['coordinates'] as $c) {
                $geometry[] = [$c[1], $c[0]]; // GeoJSON is [lng, lat]; Leaflet wants [lat, lng]
            }
            return [
                'km'       => round($r['distance'] / 1000, 2),
                'minutes'  => (int) round($r['duration'] / 60),
                'geometry' => $geometry,
                'road'     => true,
            ];
        }

        // Fallback: sum of the straight-line distances between consecutive points.
        $km = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $km += DispatchService::distanceKm(
                $points[$i - 1]['lat'], $points[$i - 1]['lng'], $points[$i]['lat'], $points[$i]['lng']
            );
        }
        return [
            'km'       => round($km, 2),
            'minutes'  => (int) round($km / self::AVG_SPEED_KMH * 60),
            'geometry' => self::latLngList($points),
            'road'     => false,
        ];
    }

    private static function latLngList(array $points): array
    {
        return array_map(fn($p) => [$p['lat'], $p['lng']], $points);
    }
}
