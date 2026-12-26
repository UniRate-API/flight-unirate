<?php

// php -S localhost:8000 examples/index.php   (with UNIRATE_API_KEY set)
require __DIR__ . '/../vendor/autoload.php';

use UniRate\Flight\UniRate;

UniRate::register(Flight::app(), (string) getenv('UNIRATE_API_KEY'));
UniRate::routes(Flight::app(), '/fx');

Flight::route('GET /', function () {
    $price = 49.00;
    $eur = Flight::unirate()->convert($price, 'USD', 'EUR');
    echo sprintf('Plan price: $%.2f (about €%.2f)', $price, $eur);
});

Flight::start();
