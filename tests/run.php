<?php

declare(strict_types=1);

// Plain test runner: no PHPUnit, so the test setup pulls in nothing but
// flightphp/core (itself dependency-free) for the integration part.
// Usage: php tests/run.php            (mock tests)
//        UNIRATE_API_KEY=... php tests/run.php --live

require __DIR__ . '/../vendor/autoload.php';

use UniRate\Flight\Client;
use UniRate\Flight\UniRate;
use UniRate\Flight\UniRateException;

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    if ($ok) {
        echo "ok   $name\n";
    } else {
        $failures++;
        echo "FAIL $name\n";
    }
}
function throws(callable $fn, int $code = -1): bool
{
    try {
        $fn();
    } catch (UniRateException $e) {
        return $code === -1 || $e->getCode() === $code;
    }

    return false;
}
function mock(array $routes, array &$calls = []): callable
{
    return static function (string $url) use ($routes, &$calls): array {
        $calls[] = $url;
        foreach ($routes as $prefix => $resp) {
            if (strpos($url, $prefix) === 0) {
                return $resp;
            }
        }

        return [404, '{"error":"not found"}'];
    };
}

$B = Client::BASE_URL;
$rates = [200, '{"base":"USD","rates":{"EUR":0.92,"GBP":"0.79","JPY":156.1,"BAD":"x","ZERO":0}}'];

// --- Client ---
$calls = [];
$c = new Client('k', 10, mock(["$B/api/rates" => $rates], $calls));
check('getRate number', abs($c->getRate('usd', 'EUR') - 0.92) < 1e-9);
check('getRate string value parsed', abs($c->getRate('USD', 'GBP') - 0.79) < 1e-9);
check('rates cached per base (1 call)', count($calls) === 1);
check('url carries key, base, path', strpos($calls[0], "$B/api/rates?api_key=k&from=USD") === 0);
check('bad + zero rates dropped', !isset($c->getRates('USD')['BAD']) && !isset($c->getRates('USD')['ZERO']));
check('same currency = 1', $c->getRate('EUR', 'EUR') === 1.0);
check('convert', abs($c->convert(100, 'USD', 'JPY') - 15610.0) < 1e-6);
check('unknown target -> 404', throws(function () use ($c) { $c->getRate('USD', 'XYZ'); }, 404));
check('invalid code -> 400', throws(function () use ($c) { $c->getRate('US D', 'EUR'); }, 400));
check('NaN amount rejected', throws(function () use ($c) { $c->convert(NAN, 'USD', 'EUR'); }));
check('no key -> 401 without request', throws(function () { (new Client(' ', 10, function () { throw new LogicException('called'); }))->getRates(); }, 401));

foreach ([400, 401, 403, 404, 429, 503, 500] as $status) {
    $e = null;
    try {
        (new Client('secret123', 10, mock(["$B/" => [$status, '{"error":"boom"}']])))->getRates('USD');
    } catch (UniRateException $x) {
        $e = $x;
    }
    check("HTTP $status mapped", $e !== null && $e->getCode() === $status && strpos($e->getMessage(), 'secret123') === false);
}
check('invalid JSON on 200', throws(function () use ($B) { (new Client('k', 10, mock(["$B/" => [200, '<html>']])))->getRates(); }));
check('missing rates key', throws(function () use ($B) { (new Client('k', 10, mock(["$B/" => [200, '{}']])))->getRates(); }));

$c2 = new Client('k', 10, mock([
    "$B/api/currencies" => [200, '{"currencies":["USD","EUR"]}'],
    "$B/api/vat/rates?api_key=k&country=DE" => [200, '{"country":"DE","vat_data":{"country_code":"DE","country_name":"Germany","vat_rate":19.0}}'],
    "$B/api/vat/rates" => [200, '{"total_countries":2,"vat_rates":{"DE":{"vat_rate":19.0},"FR":{"vat_rate":20.0}}}'],
]));
check('currencies', $c2->getCurrencies() === ['USD', 'EUR']);
check('vat one country', $c2->getVatRates('de')['vat_rate'] === 19.0);
check('vat all', count($c2->getVatRates()) === 2);
check('vat bad country', throws(function () use ($c2) { $c2->getVatRates('DEU'); }, 400));

// --- Flight integration ---
function request(string $uri, callable $transport): array
{
    $parts = parse_url($uri);
    parse_str($parts['query'] ?? '', $get);
    $_GET = $get;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $uri;
    $app = new flight\Engine();
    $app->register('unirate', Client::class, ['k', 10, $transport]);
    UniRate::routes($app, '/fx');
    ob_start();
    $app->start();
    $body = ob_get_clean();

    return [$app->response()->status(), json_decode($body, true), $app];
}
$t = mock(["$B/api/rates" => $rates, "$B/api/currencies" => [200, '{"currencies":["USD"]}'], "$B/api/vat/rates" => [200, '{"vat_rates":{"DE":{"vat_rate":19}}}']]);
[$s, $j] = request('/fx/rates?from=USD&to=EUR', $t);
check('route rates pair', $s === 200 && $j['rate'] === 0.92);
[$s, $j] = request('/fx/rates?from=USD', $t);
check('route rates all', $s === 200 && isset($j['rates']['GBP']));
[$s, $j] = request('/fx/convert?from=USD&to=EUR&amount=50', $t);
check('route convert', $s === 200 && abs($j['result'] - 46.0) < 1e-9);
[$s, $j] = request('/fx/convert?from=USD&to=EUR&amount=abc', $t);
check('route convert bad amount 400', $s === 400 && isset($j['error']));
[$s, $j] = request('/fx/convert?from=USD', $t);
check('route convert missing to 400', $s === 400);
[$s, $j] = request('/fx/currencies', $t);
check('route currencies', $s === 200 && $j['currencies'] === ['USD']);
[$s, $j] = request('/fx/vat', $t);
check('route vat', $s === 200 && isset($j['vat_rates']['DE']));
[$s, $j] = request('/fx/rates?from=USD&to=EUR', mock(["$B/" => [503, '']]));
check('route upstream 503 -> 502', $s === 502 && isset($j['error']));

$app = new flight\Engine();
UniRate::register($app, 'abc', ['timeout' => 3]);
check('register() exposes shared client', $app->unirate() instanceof Client && $app->unirate() === $app->unirate());

if (getenv('FORCE_FAIL') === '1') {
    check('forced failure (negative control)', false);
}

// --- live (free tier only) ---
if (in_array('--live', $argv, true)) {
    $key = (string) getenv('UNIRATE_API_KEY');
    $live = new Client($key, 20);
    $r = $live->getRate('USD', 'EUR');
    check('live rate USD/EUR', $r > 0.3 && $r < 3);
    check('live convert', $live->convert(10, 'EUR', 'GBP') > 1);
    check('live currencies', in_array('EUR', $live->getCurrencies(), true));
    check('live vat DE', (float) $live->getVatRates('DE')['vat_rate'] > 0);
    check('live bad key 401', throws(function () { (new Client('invalid-key-000', 20))->getRates(); }, 401));
}

echo "\n$count checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
