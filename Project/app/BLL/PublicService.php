<?php
// BLL: what an unregistered visitor may see (Sprint 2, "Single Sign-In Security"):
// routes made today, couriers and vehicles by type, plus the public order tracker.
class PublicService
{
    // Database status -> text shown to the visitor, and the step lit on the
    // timeline (0 Initiated, 1 In Progress, 2 Completed, -1 = not on the timeline).
    const STATUS = [
        'pending_payment' => ['Waiting for payment',          -1],
        'pending'         => ['Paid, waiting for a courier',  -1],
        'initiated'       => ['Initiated',                     0],
        'in_progress'     => ['In Progress',                   1],
        'completed'       => ['Completed',                     2],
        'cancelled'       => ['Cancelled',                    -1],
        'rto'             => ['On hold (Return to Origin)',   -1],
    ];

    public static function stats(): array
    {
        $vehicles = [];
        foreach (PublicRepository::vehiclesByType() as $row) {
            $vehicles[$row['type_name']] = (int) $row['total'];
        }
        return [
            'routes_today' => PublicRepository::routesCompletedToday(),
            'couriers'     => PublicRepository::approvedCouriers(),
            'vehicles'     => $vehicles,
        ];
    }

    // Anyone gets only the status. The client who owns the order is also told
    // where to see the full details; everyone else is told they can log in.
    // Names, addresses, coordinates and prices are never returned here.
    public static function track(int $orderId, ?int $userId): ?array
    {
        $order = PublicRepository::orderForTracking($orderId);
        if ($order === null) {
            return null;
        }

        [$label, $stage] = self::STATUS[$order['status']] ?? [$order['status'], -1];
        $isOwner = $userId !== null && (int) $order['client_id'] === $userId;

        return [
            'order_id' => (int) $order['order_id'],
            'status'   => $label,
            'stage'    => $stage,
            'is_owner' => $isOwner,
            'logged_in'=> $userId !== null,
        ];
    }
}
