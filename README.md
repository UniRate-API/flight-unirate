# flight-unirate

A [Flight PHP](https://docs.flightphp.com/) plugin for the [UniRate API](https://unirateapi.com): live currency exchange rates, currency conversion, the list of supported currencies, and VAT rates by country.

- No third-party packages: the client uses only `ext-curl` and `ext-json`.
- Works with Flight v3 on PHP 7.4 to 8.4.
- Registers a shared client as `Flight::unirate()`.
- Optional read-only JSON routes (`/rates`, `/convert`, `/currencies`, `/vat`).
- Rates are cached per base currency for the life of the request, so converting many prices costs one API call.

You need a free API key from [unirateapi.com](https://unirateapi.com).

## Install

```bash
composer require unirate/flight-unirate
```

## Use it

```php
require 'vendor/autoload.php';

use UniRate\Flight\UniRate;

UniRate::register(Flight::app(), getenv('UNIRATE_API_KEY'));

Flight::route('GET /pricing', function () {
    $usd = 49.00;
    $eur = Flight::unirate()->convert($usd, 'USD', 'EUR');
    $gbp = Flight::unirate()->convert($usd, 'USD', 'GBP');   // same cached rates, no second call

    Flight::render('pricing', ['usd' => $usd, 'eur' => $eur, 'gbp' => $gbp]);
});

Flight::start();
```

Client methods:

| Method | Returns |
|---|---|
| `getRate('USD', 'EUR')` | `float` rate for one pair |
| `getRates('USD')` | `['EUR' => 0.92, ...]` for one base |
| `convert(100, 'USD', 'EUR')` | `float` converted amount |
| `getCurrencies()` | list of supported codes |
| `getVatRates()` / `getVatRates('DE')` | VAT table, or one country |

Every failure throws `UniRate\Flight\UniRateException`. Its code is the HTTP status (401 bad key, 404 unknown currency, 429 rate limit, ...), or 0 for a network error. Messages never contain the request URL, because the URL carries your API key.

Options: `UniRate::register($app, $key, ['timeout' => 5, 'name' => 'fx'])` registers it as `Flight::fx()` with a 5 second timeout.

## JSON routes

```php
UniRate::register(Flight::app(), getenv('UNIRATE_API_KEY'));
UniRate::routes(Flight::app(), '/fx');
```

| Route | Example response |
|---|---|
| `GET /fx/rates?from=USD&to=EUR` | `{"from":"USD","to":"EUR","rate":0.92}` |
| `GET /fx/rates?from=USD` | `{"from":"USD","rates":{...}}` |
| `GET /fx/convert?from=USD&to=EUR&amount=100` | `{"from":"USD","to":"EUR","amount":100,"result":92}` |
| `GET /fx/currencies` | `{"currencies":["USD","EUR",...]}` |
| `GET /fx/vat?country=DE` | `{"country":"DE","vat":{...}}` |

Bad input answers 400; an upstream outage answers 502 with `{"error": "..."}`. These routes call the API with your key, so put them behind your own auth or rate limiting if the app is public.

Historical rates and time series are Pro features of the API and are not wrapped here.

## Tests

```bash
composer install          # dev only: flightphp/core
php tests/run.php         # offline mock + Flight routing tests
UNIRATE_API_KEY=... php tests/run.php --live
```

## License

MIT. Made by [UniRate API](https://unirateapi.com).
