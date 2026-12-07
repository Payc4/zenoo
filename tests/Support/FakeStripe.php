<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Answers every outgoing HTTP request in the test environment (wired as the HTTP client's
 * mock_response_factory): api.stripe.com here, and the Claude API via FakeClaude.
 * Records every Stripe request so tests can check what was sent.
 */
final class FakeStripe
{
    /** @var list<array{method: string, url: string, body: string, idempotencyKey: ?string}> */
    public static array $requests = [];
    /** @var array<string, array> Checkout Sessions returned by GET checkout/sessions/{id} */
    public static array $sessions = [];
    /** @var array<string, array> Subscriptions returned by GET subscriptions/{id} */
    public static array $subscriptions = [];
    public static bool $down = false;
    /** @var list<array{url: string, headers: array, body: string}> requests to Klaviyo's server API */
    public static array $klaviyo = [];
    public static bool $klaviyoDown = false;
    /** @var list<array{url: string, headers: array, body: array}> ElevenLabs text-to-speech calls */
    public static array $elevenlabs = [];
    /** What the fake Shopify store's /products.json returns (see FakeShop). */
    public static array $shopProducts = [];
    public static ?string $elevenlabsError = null;

    public static function reset(): void
    {
        self::$requests = [];
        self::$sessions = [];
        self::$subscriptions = [];
        self::$down = false;
        self::$klaviyo = [];
        self::$klaviyoDown = false;
        self::$elevenlabs = [];
        self::$shopProducts = [];
        self::$elevenlabsError = null;
    }

    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        if (str_ends_with($url, '/v1/messages')) {
            return FakeClaude::respond($options);
        }
        if (str_contains($url, '/products.json')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            return new MockResponse(json_encode(['products' => (int) ($q['page'] ?? 1) === 1 ? self::$shopProducts : []]));
        }
        if (str_contains($url, 'api.elevenlabs.io/')) {
            self::$elevenlabs[] = ['url' => $url, 'headers' => $options['headers'] ?? [], 'body' => json_decode((string) ($options['body'] ?? ''), true) ?? []];
            return self::$elevenlabsError !== null
                ? new MockResponse(json_encode(['detail' => ['status' => 'invalid_api_key', 'message' => self::$elevenlabsError]]), ['http_code' => 401])
                : new MockResponse('ID3fake-mp3-bytes', ['http_code' => 200, 'response_headers' => ['content-type' => 'audio/mpeg']]);
        }
        if (str_contains($url, 'a.klaviyo.com/')) {
            self::$klaviyo[] = ['url' => $url, 'headers' => $options['headers'] ?? [], 'body' => (string) ($options['body'] ?? '')];
            return new MockResponse(self::$klaviyoDown ? '{"errors":[]}' : '{"data":{}}', ['http_code' => self::$klaviyoDown ? 500 : 202]);
        }
        $body = (string) ($options['body'] ?? '');
        $key = null;
        foreach ($options['headers'] ?? [] as $h) {
            if (is_string($h) && stripos($h, 'Idempotency-Key:') === 0) {
                $key = trim(substr($h, 16));
            }
        }
        self::$requests[] = ['method' => $method, 'url' => $url, 'body' => $body, 'idempotencyKey' => $key];

        if (self::$down) {
            return new MockResponse('', ['error' => 'Could not resolve host: api.stripe.com']);
        }
        if ($method === 'POST' && str_ends_with($url, '/v1/checkout/sessions')) {
            $id = 'cs_test_' . substr(sha1($body), 0, 16);

            return new MockResponse(json_encode(['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/' . $id]));
        }
        if ($method === 'GET' && preg_match('#/v1/checkout/sessions/(cs_[A-Za-z0-9_]+)$#', $url, $m)) {
            $session = self::$sessions[$m[1]] ?? null;

            return $session
                ? new MockResponse(json_encode($session))
                : new MockResponse(json_encode(['error' => ['message' => 'No such checkout.session']]), ['http_code' => 404]);
        }

        if ($method === 'GET' && preg_match('#/v1/subscriptions/(sub_[A-Za-z0-9_]+)$#', $url, $m)) {
            $sub = self::$subscriptions[$m[1]] ?? null;

            return $sub
                ? new MockResponse(json_encode($sub))
                : new MockResponse(json_encode(['error' => ['message' => 'No such subscription']]), ['http_code' => 404]);
        }
        if ($method === 'GET' && preg_match('#/v1/coupons/([A-Za-z0-9_-]+)(\?.*)?$#', $url, $m)) {
            // Like Stripe: the other-currency amounts only come back when expanded.
            // A coupon whose id ends in USD is made in dollars; the others in euros.
            $coupon = ['id' => $m[1], 'object' => 'coupon', 'valid' => true, 'duration' => 'once',
                'amount_off' => 1000, 'currency' => str_ends_with($m[1], 'USD') ? 'usd' : 'eur', 'percent_off' => null];
            if (str_contains(urldecode($m[2] ?? ''), 'expand[0]=currency_options') || str_contains(urldecode($m[2] ?? ''), 'expand[]=currency_options')) {
                $coupon['currency_options'] = ['usd' => ['amount_off' => 1000]];
            }

            return new MockResponse(json_encode($coupon));
        }
        if ($method === 'GET' && preg_match('#/v1/prices/(price_[A-Za-z0-9_]+)$#', $url, $m)) {
            return new MockResponse(json_encode(['id' => $m[1], 'object' => 'price', 'currency' => 'eur', 'product' => 'prod_test_coach']));
        }
        if ($method === 'POST' && str_ends_with($url, '/v1/billing_portal/sessions')) {
            return new MockResponse(json_encode(['id' => 'bps_test_1', 'url' => 'https://billing.stripe.com/p/session/test_1']));
        }

        return new MockResponse(json_encode(['error' => ['message' => 'Unexpected request in test: ' . $method . ' ' . $url]]), ['http_code' => 500]);
    }

    /** Decodes the form body of the last Checkout Session request. */
    public static function lastCheckoutParams(): array
    {
        foreach (array_reverse(self::$requests) as $r) {
            if ($r['method'] === 'POST' && str_ends_with($r['url'], '/v1/checkout/sessions')) {
                parse_str($r['body'], $params);

                return $params;
            }
        }

        return [];
    }
}
