<?php

declare(strict_types=1);

namespace UniRate\Flight;

/**
 * Small UniRate API client (https://unirateapi.com). Uses only ext-curl and
 * ext-json, so it adds no third-party packages to your app.
 */
class Client
{
    public const BASE_URL = 'https://api.unirateapi.com';
    public const VERSION = '0.1.0';

    /** @var string */
    private $apiKey;

    /** @var int */
    private $timeout;

    /** @var callable */
    private $transport;

    /** @var array<string,array<string,float>> rates per base, kept for the life of this object */
    private $rateCache = [];

    /**
     * @param callable|null $transport fn(string $url): array{0:int,1:string} (status, body); for tests
     */
    public function __construct(string $apiKey, int $timeout = 10, ?callable $transport = null)
    {
        $this->apiKey = trim($apiKey);
        $this->timeout = max(1, $timeout);
        $this->transport = $transport ?? [$this, 'curlGet'];
    }

    /**
     * Rate for one pair, e.g. getRate('USD', 'EUR') => 0.92.
     */
    public function getRate(string $from, string $to): float
    {
        $from = self::code($from);
        $to = self::code($to);
        if ($from === $to) {
            return 1.0;
        }
        $rates = $this->getRates($from);
        if (!isset($rates[$to])) {
            throw new UniRateException('No rate for ' . $from . ' to ' . $to, 404);
        }

        return $rates[$to];
    }

    /**
     * All rates for one base currency: ['EUR' => 0.92, 'GBP' => 0.79, ...].
     *
     * @return array<string,float>
     */
    public function getRates(string $base = 'USD'): array
    {
        $base = self::code($base);
        if (isset($this->rateCache[$base])) {
            return $this->rateCache[$base];
        }
        $data = $this->get('/api/rates', ['from' => $base]);
        if (!isset($data['rates']) || !is_array($data['rates'])) {
            throw new UniRateException('UniRate returned an unexpected response');
        }
        $rates = [];
        foreach ($data['rates'] as $code => $rate) {
            $value = self::number($rate);
            if ($value !== null && $value > 0) {
                $rates[strtoupper((string) $code)] = $value;
            }
        }
        if ($rates === []) {
            throw new UniRateException('UniRate returned no rates for ' . $base, 404);
        }

        return $this->rateCache[$base] = $rates;
    }

    /**
     * Convert an amount, e.g. convert(100, 'USD', 'EUR') => 92.0.
     * Uses the cached base rates, so many conversions cost one API call.
     */
    public function convert(float $amount, string $from, string $to): float
    {
        if (!is_finite($amount)) {
            throw new UniRateException('Amount must be a finite number');
        }

        return $amount * $this->getRate($from, $to);
    }

    /**
     * Supported currency codes.
     *
     * @return list<string>
     */
    public function getCurrencies(): array
    {
        $data = $this->get('/api/currencies', []);
        if (!isset($data['currencies']) || !is_array($data['currencies'])) {
            throw new UniRateException('UniRate returned an unexpected response');
        }

        return array_values(array_map('strval', $data['currencies']));
    }

    /**
     * VAT rates. Without a country: ['DE' => ['country_code' => 'DE', 'country_name' => 'Germany', 'vat_rate' => 19.0], ...].
     * With a country (ISO 3166 alpha-2): that one entry.
     *
     * @return array<string,mixed>
     */
    public function getVatRates(?string $country = null)
    {
        if ($country !== null) {
            $country = strtoupper(trim($country));
            if (!preg_match('/^[A-Z]{2}$/', $country)) {
                throw new UniRateException('Country must be a two-letter ISO code', 400);
            }
            $data = $this->get('/api/vat/rates', ['country' => $country]);
            if (!isset($data['vat_data']) || !is_array($data['vat_data'])) {
                throw new UniRateException('UniRate returned an unexpected response');
            }

            return $data['vat_data'];
        }
        $data = $this->get('/api/vat/rates', []);
        if (!isset($data['vat_rates']) || !is_array($data['vat_rates'])) {
            throw new UniRateException('UniRate returned an unexpected response');
        }

        return $data['vat_rates'];
    }

    /**
     * @param array<string,string> $params
     *
     * @return array<string,mixed>
     */
    private function get(string $path, array $params): array
    {
        if ($this->apiKey === '') {
            throw new UniRateException('No UniRate API key set. Get a free key at https://unirateapi.com', 401);
        }
        $url = self::BASE_URL . $path . '?' . http_build_query(['api_key' => $this->apiKey] + $params);
        $result = ($this->transport)($url);
        $status = (int) $result[0];
        $data = json_decode((string) $result[1], true);

        if ($status >= 200 && $status < 300) {
            if (!is_array($data)) {
                throw new UniRateException('UniRate returned invalid JSON', $status);
            }

            return $data;
        }
        $messages = [
            400 => 'Invalid request parameters',
            401 => 'Missing or invalid UniRate API key',
            403 => 'This endpoint needs a UniRate Pro plan',
            404 => 'Currency not found or no data available',
            429 => 'UniRate rate limit exceeded, try again later',
            503 => 'UniRate is temporarily unavailable',
        ];
        $msg = $messages[$status] ?? 'UniRate request failed';
        if (!isset($messages[$status]) && is_array($data) && isset($data['error']) && is_string($data['error'])) {
            $msg .= ': ' . substr($data['error'], 0, 200);
        }

        throw new UniRateException($msg . ' (HTTP ' . $status . ')', $status);
    }

    private static function code(string $code): string
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9]{2,10}$/', $code)) {
            throw new UniRateException('Invalid currency code', 400);
        }

        return $code;
    }

    /**
     * @param mixed $value
     */
    private static function number($value): ?float
    {
        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value;
        }
        if ((is_float($value) || is_int($value)) && is_finite((float) $value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * @return array{0:int,1:string}
     */
    public function curlGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'flight-unirate/' . self::VERSION,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($body === false || $errno !== 0) {
            // Never put the URL in the message: it carries the API key.
            throw new UniRateException('Could not reach UniRate (cURL error ' . $errno . ')', 0);
        }

        return [$status, (string) $body];
    }
}
