<?php

declare(strict_types=1);

namespace UniRate\Flight;

use flight\Engine;

/**
 * Wires UniRate into a Flight app.
 *
 *     UniRate::register(Flight::app(), getenv('UNIRATE_API_KEY'));
 *     $eur = Flight::unirate()->convert(100, 'USD', 'EUR');
 *
 *     UniRate::routes(Flight::app(), '/fx');   // optional JSON endpoints
 */
final class UniRate
{
    /**
     * Registers a shared Client as $app->unirate() / Flight::unirate().
     *
     * @param array{timeout?:int,name?:string} $options
     */
    public static function register(Engine $app, string $apiKey, array $options = []): void
    {
        $name = $options['name'] ?? 'unirate';
        $timeout = (int) ($options['timeout'] ?? 10);
        $app->register($name, Client::class, [$apiKey, $timeout]);
    }

    /**
     * Adds read-only JSON routes under $prefix (call register() first):
     *   GET {prefix}/rates?from=USD[&to=EUR]
     *   GET {prefix}/convert?from=USD&to=EUR&amount=100
     *   GET {prefix}/currencies
     *   GET {prefix}/vat[?country=DE]
     */
    public static function routes(Engine $app, string $prefix = '/unirate', string $name = 'unirate'): void
    {
        $prefix = '/' . trim($prefix, '/');
        $client = static function () use ($app, $name): Client {
            return $app->$name();
        };
        $query = static function (string $key, string $default = '') use ($app): string {
            $value = $app->request()->query[$key] ?? $default;

            return is_string($value) ? $value : $default;
        };
        $run = static function (callable $fn) use ($app): void {
            try {
                $app->json($fn());
            } catch (UniRateException $e) {
                $code = $e->getCode();
                $status = in_array($code, [400, 401, 403, 404, 429], true) ? $code : 502;
                $app->json(['error' => $e->getMessage()], $status);
            }
        };

        $app->route('GET ' . $prefix . '/rates', static function () use ($run, $client, $query): void {
            $run(static function () use ($client, $query): array {
                $from = $query('from', 'USD');
                $to = $query('to');
                if ($to !== '') {
                    return ['from' => strtoupper($from), 'to' => strtoupper($to), 'rate' => $client()->getRate($from, $to)];
                }

                return ['from' => strtoupper($from), 'rates' => $client()->getRates($from)];
            });
        });

        $app->route('GET ' . $prefix . '/convert', static function () use ($run, $client, $query): void {
            $run(static function () use ($client, $query): array {
                $amount = $query('amount', '1');
                if (!is_numeric($amount)) {
                    throw new UniRateException('amount must be a number', 400);
                }
                $from = $query('from', 'USD');
                $to = $query('to');
                if ($to === '') {
                    throw new UniRateException('to is required', 400);
                }

                return [
                    'from' => strtoupper($from),
                    'to' => strtoupper($to),
                    'amount' => (float) $amount,
                    'result' => $client()->convert((float) $amount, $from, $to),
                ];
            });
        });

        $app->route('GET ' . $prefix . '/currencies', static function () use ($run, $client): void {
            $run(static function () use ($client): array {
                return ['currencies' => $client()->getCurrencies()];
            });
        });

        $app->route('GET ' . $prefix . '/vat', static function () use ($run, $client, $query): void {
            $run(static function () use ($client, $query): array {
                $country = $query('country');

                return $country !== ''
                    ? ['country' => strtoupper($country), 'vat' => $client()->getVatRates($country)]
                    : ['vat_rates' => $client()->getVatRates()];
            });
        });
    }
}
