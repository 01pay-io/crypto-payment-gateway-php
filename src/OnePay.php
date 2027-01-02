<?php
declare(strict_types=1);

namespace OnePay;

/**
 * 01Pay API client for PHP 7.4+ (curl + json).
 *
 * Safe by default: HTTPS only (except localhost), no redirects, TLS verified,
 * 20 s timeout, responses capped at 1 MB, ids checked before they go into a
 * URL, webhook signatures compared with hash_equals and a 5-minute window.
 */
final class OnePayException extends \RuntimeException
{
    /** @var string|null */
    public $errorCode;
    public function __construct(string $message, int $status = 0, ?string $errorCode = null)
    {
        parent::__construct($message, $status);
        $this->errorCode = $errorCode;
    }
}

final class Client
{
    const VERSION = '1.0.1';
    const MAX_BYTES = 1048576;

    /** @var string */ private $key;
    /** @var string */ private $base;
    /** @var int */ private $timeout;

    public function __construct(string $apiKey, string $baseUrl, int $timeout = 20)
    {
        if (!preg_match('/^(?:01p|cg)_(live|test)_[A-Za-z0-9_-]{40}$/', $apiKey)) {
            throw new OnePayException('Malformed API key: expected 01p_live_… or 01p_test_….');
        }
        $u = parse_url($baseUrl);
        if (!$u || empty($u['scheme']) || empty($u['host'])) throw new OnePayException('base_url is not a URL.');
        $local = in_array($u['host'], ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        if ($u['scheme'] !== 'https' && !($local && $u['scheme'] === 'http')) throw new OnePayException('base_url must be https://');
        if (isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment']) || (isset($u['path']) && $u['path'] !== '/' && $u['path'] !== '')) {
            throw new OnePayException('base_url must be a plain origin.');
        }
        $this->key = $apiKey;
        $this->base = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $this->timeout = $timeout;
    }

    /* ── coins ── */
    public function coins(): array { return $this->call('GET', '/v1/coins')['items']; }
    /** The currencies a price may be in now, and the dollars for one unit of each. */
    public function currencies(): array { return $this->call('GET', '/v1/currencies')['items']; }
    /** Dollars (amount_usd), or a price in another currency (price_amount and price_currency): one of the two. */
    private static function price(array $p): array
    {
        if (!isset($p['price_amount']) && !isset($p['price_currency'])) return ['amount_usd' => number_format((float)$p['amount_usd'], 2, '.', '')];
        if (isset($p['amount_usd']) || !is_numeric($p['price_amount'] ?? null) || empty($p['price_currency'])) throw new OnePayException('Send amount_usd, or price_amount with price_currency.');
        return ['price_amount' => (float)$p['price_amount'], 'price_currency' => strtoupper(trim((string)$p['price_currency']))];
    }

    /* ── hosted checkout: send the buyer to pay_url ── */
    public function createCheckout(array $p): array
    {
        return $this->call('POST', '/v1/checkouts', self::clean(['order_id' => (string)$p['order_id']] + self::price($p) + [
            'description' => $p['description'] ?? null, 'coins' => $p['coins'] ?? null,
            'success_url' => $p['success_url'] ?? null, 'cancel_url' => $p['cancel_url'] ?? null, 'callback_url' => $p['callback_url'] ?? null,
        ]));
    }
    public function getCheckout(string $id): array { return $this->call('GET', '/v1/checkouts/' . self::id($id)); }
    /** H2H: open the invoice for the coin the buyer picked on your own page. */
    public function pickCoin(string $checkoutId, string $network, string $coin): array
    {
        return $this->call('POST', '/v1/checkouts/' . self::id($checkoutId) . '/coin', ['network' => $network, 'coin' => $coin]);
    }

    /* ── invoices (H2H with the coin chosen up front) ── */
    public function createInvoice(array $p): array
    {
        return $this->call('POST', '/v1/invoices', self::clean(['order_id' => (string)$p['order_id']] + self::price($p) + [
            'network' => (string)$p['network'], 'coin' => (string)$p['coin'],
            'description' => $p['description'] ?? null, 'success_url' => $p['success_url'] ?? null, 'callback_url' => $p['callback_url'] ?? null,
        ]));
    }
    public function getInvoice(string $id): array { return $this->call('GET', '/v1/invoices/' . self::id($id)); }
    /* ── permanent deposit addresses: one per customer, every deposit credited ── */
    /** The customer's address on a network (tron, or evm for all EVM networks); always the same for the same customer. */
    public function staticWallet(string $customerId, string $network): array
    {
        return $this->call('POST', '/v1/static-wallets', ['customer_id' => $customerId, 'network' => $network]);
    }
    public function getStaticWallet(string $customerId): array
    {
        return $this->call('GET', '/v1/static-wallets?' . http_build_query(['customer_id' => $customerId]));
    }
    public function staticDeposits(array $q = []): array
    {
        $qs = http_build_query(self::clean(['customer_id' => $q['customer_id'] ?? null, 'limit' => $q['limit'] ?? null, 'before' => $q['before'] ?? null]));
        return $this->call('GET', '/v1/static-wallets/deposits' . ($qs ? '?' . $qs : ''))['items'];
    }

    public function listInvoices(array $q = []): array
    {
        $qs = http_build_query(self::clean(['order_id' => $q['order_id'] ?? null, 'status' => $q['status'] ?? null, 'limit' => $q['limit'] ?? null]));
        return $this->call('GET', '/v1/invoices' . ($qs ? '?' . $qs : ''))['items'];
    }

    /* ── balance and withdrawals ── */
    public function balances(): array { return $this->call('GET', '/v1/balances'); }
    public function addresses(): array { return $this->call('GET', '/v1/addresses')['items']; }
    /** Withdraw to one of your whitelisted addresses. Reuse $idempotencyKey on retries. */
    public function createPayout(string $addressId, string $amountUsd, string $idempotencyKey, ?string $coin = null): array
    {
        if (!preg_match('/^[\w-]{8,64}$/', $idempotencyKey)) throw new OnePayException('idempotencyKey: 8–64 letters, digits, - or _.');
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $amountUsd)) throw new OnePayException('amountUsd: a string like "125.50".');
        return $this->call('POST', '/v1/payouts', self::clean(['address_id' => $addressId, 'amount_usd' => $amountUsd, 'coin' => $coin]), ['Idempotency-Key: ' . $idempotencyKey]);
    }
    public function getPayout(string $id): array { return $this->call('GET', '/v1/payouts/' . self::id($id)); }

    /**
     * Check a webhook and return its event. Pass the RAW body: file_get_contents('php://input').
     * Also store $event['id'] and ignore an id you have already handled.
     * @param array<string,string> $headers e.g. getallheaders()
     */
    public static function verifyWebhook(string $rawBody, array $headers, string $secret, int $tolerance = 300): array
    {
        if ($secret === '') throw new OnePayException('Webhook: the secret is empty.');
        $h = array_change_key_case($headers, CASE_LOWER);
        $ts = (string)($h['x-01pay-timestamp'] ?? '');
        $sig = (string)($h['x-01pay-signature'] ?? '');
        if (!preg_match('/^\d{9,12}$/', $ts) || strpos($sig, 'v1=') !== 0) throw new OnePayException('Webhook: missing signature headers.');
        if (abs(time() - (int)$ts) > $tolerance) throw new OnePayException('Webhook: timestamp outside the allowed window.');
        $want = 'v1=' . hash_hmac('sha256', $ts . '.' . $rawBody, $secret);
        if (!hash_equals($want, $sig)) throw new OnePayException('Webhook: bad signature.');
        $ev = json_decode($rawBody, true);
        if (!is_array($ev) || ($ev['id'] ?? null) !== ($h['x-01pay-event-id'] ?? '')) throw new OnePayException('Webhook: event id mismatch.');
        return $ev;
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^(?:(?:inv|chk|po|pay|wl)_[A-Za-z0-9]{6,40}|c[a-z0-9]{20,30})$/', $id)) throw new OnePayException('Malformed id.');
        return rawurlencode($id);
    }
    private static function clean(array $a): array { return array_filter($a, function ($v) { return $v !== null; }); }

    private function call(string $method, string $path, ?array $body = null, array $extra = []): array
    {
        $ch = curl_init($this->base . $path);
        $buf = '';
        $tooBig = false;
        $headers = array_merge(['Authorization: Bearer ' . $this->key, 'Accept: application/json', 'User-Agent: 01pay-php/' . self::VERSION], $extra);
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$buf, &$tooBig) {
                $buf .= $chunk;
                if (strlen($buf) > self::MAX_BYTES) { $tooBig = true; return 0; }
                return strlen($chunk);
            },
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        if (PHP_VERSION_ID < 80000) curl_close($ch);
        if ($tooBig) throw new OnePayException('Response too large.', $status);
        if ($ok === false) throw new OnePayException('Network error: ' . $err);
        $data = $buf === '' ? null : json_decode($buf, true);
        if ($status >= 400) throw new OnePayException((string)($data['message'] ?? ('HTTP ' . $status)), $status, isset($data['error']) ? (string)$data['error'] : null);
        if ($status >= 300) throw new OnePayException('Redirects are not followed.', $status);
        if (!is_array($data)) throw new OnePayException('Response is not JSON.', $status);
        return $data;
    }
}
