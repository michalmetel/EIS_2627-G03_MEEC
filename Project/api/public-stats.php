<?php
// GET api/public-stats.php -> public numbers for the home page (no login):
// { routes_today, couriers, vehicles: { Bike, Moto, Van, Truck } }
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('GET');

Response::ok(PublicService::stats());
