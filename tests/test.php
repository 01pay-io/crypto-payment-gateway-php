<?php
// Offline: no account, no network.
require __DIR__ . '/../src/OnePay.php';
use OnePay\Client;
use OnePay\OnePayException;

$n = 0;
$ok = function (string $name, bool $c) use (&$n) { if (!$c) { fwrite(STDERR, "FAIL $name\n"); exit(1); } $n++; };
$secret = 'test-secret-not-real'; $now = time();
$body = json_encode(['id' => 'evt_1', 'type' => 'invoice.paid', 'data' => ['order_id' => 'A-1']]);
$sig = function (int $ts) use ($body, $secret) { return 'v1=' . hash_hmac('sha256', $ts . '.' . $body, $secret); };

$refused = function (callable $f): bool { try { $f(); return false; } catch (OnePayException $e) { return true; } };
$key = '01p_test_' . str_repeat('x', 40);
$h = function (int $ts) use ($sig) { return ['X-01Pay-Timestamp' => (string)$ts, 'X-01Pay-Signature' => $sig($ts), 'X-01Pay-Event-Id' => 'evt_1']; };
$ok('a good webhook', Client::verifyWebhook($body, $h($now), $secret)['type'] === 'invoice.paid');
$ok('a changed body', $refused(function () use ($body, $h, $now, $secret) { Client::verifyWebhook($body . ' ', $h($now), $secret); }));
$ok('an old webhook', $refused(function () use ($body, $h, $now, $secret) { Client::verifyWebhook($body, $h($now - 900), $secret); }));
$ok('https only', $refused(function () use ($key) { new Client($key, 'http://pay.example.com'); }));
$ok('a path in an id', $refused(function () use ($key) { (new Client($key, 'https://pay.example.com'))->getInvoice('../../admin'); }));
echo "$n passed\n";
