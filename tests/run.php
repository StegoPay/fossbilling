<?php
/**
 * Tests without FOSSBilling: the shared core against a fake store and API, then the adapter against a stand-in
 * FOSSBilling (tests/fakes.php). Run: php tests/run.php
 */

require __DIR__ . '/fakes.php';
require __DIR__ . '/../library/Payment/Adapter/Cryptocurrency/Cryptocurrency.php';

foreach (['Client', 'Logic', 'Money', 'Store', 'ApiError'] as $c) {
    class_alias('StegoPay\\FOSSBilling\\' . $c, $c);
}

$tests = [];
$t = function (string $name, callable $f) use (&$tests) { $tests[$name] = $f; };
function ok($cond, string $msg = '') { if (!$cond) { throw new Exception('assert failed ' . $msg); } }
function eq($a, $b, string $msg = '') { if ($a !== $b) { throw new Exception("expected " . var_export($b, true) . ", got " . var_export($a, true) . " $msg"); } }
function throwsMsg(callable $f): string { try { $f(); } catch (RuntimeException $e) { return $e->getMessage(); } throw new Exception('did not throw'); }

require __DIR__ . '/core_tests.php';

// ================================================================ the FOSSBilling adapter

const FB_CONFIG = ['test_mode' => 1, 'test_api_key' => 'stego_test_k', 'test_webhook_secret' => 'whsec_test',
                   'live_api_key' => 'stego_live_k', 'live_webhook_secret' => 'whsec_live', 'accept_late' => '1',
                   'gateway_id' => 1, 'return_url' => 'https://bill.example/invoice/payment-return?status=ok&hash=abc',
                   'cancel_url' => 'https://bill.example/invoice/payment-return?status=cancel&hash=abc'];

/** The adapter the way FOSSBilling builds it, with the fake API behind it and a fixed clock. */
function fb_adapter($di, FakeApi $api, array $over = []): Payment_Adapter_Cryptocurrency
{
    $a = new Payment_Adapter_Cryptocurrency(array_merge(FB_CONFIG, $over));
    $a->setDi($di);
    $a->transport = $api;
    $a->clock = function () { return NOW; };
    return $a;
}

/** ipn.php's part, then FOSSBilling's processTransaction call. Returns [tx, exception code or 200]. */
function fb_hook($di, $db, Payment_Adapter_Cryptocurrency $a, array $event, string $secret = 'whsec_test', int $ts = NOW, ?int $arrived = null): array
{
    $raw = json_encode($event);
    $tx = $db->newTransaction($raw, ['X-Stego-Timestamp' => (string) $ts, 'X-Stego-Signature' => hash_hmac('sha256', $ts . '.' . $raw, $secret)],
                              date('Y-m-d H:i:s', $arrived ?? $ts));
    return [$tx, fb_process($a, $tx)];
}

function fb_process(Payment_Adapter_Cryptocurrency $a, $tx): int
{
    try {
        $a->processTransaction(null, $tx->id, $tx->ipn, 1);
        return 200;
    } catch (Payment_Exception $e) {
        return $e->getCode();
    }
}

/** World + adapter + a started payment for invoice 42 that the fake API now reports as $status. */
function fb_paid(string $status = 'paid'): array
{
    [$di, $db, $dbal, $invoices, $clients, $logger] = fb_world();
    $api = new FakeApi();
    $a = fb_adapter($di, $api, ['auto_redirect' => true]);
    $a->getHtml(null, 42, false);
    $api->payments['pay_000001']['status'] = $status;
    return [$di, $db, $dbal, $invoices, $clients, $logger, $api, $a];
}

$t('fb config: keys are secret, one-time payments only, required per mode', function () {
    $c = Payment_Adapter_Cryptocurrency::getConfig();
    eq($c['supports_one_time_payments'], true);
    eq($c['supports_subscriptions'], false);
    foreach (['live_api_key', 'live_webhook_secret', 'test_api_key', 'test_webhook_secret'] as $f) {
        eq($c['form'][$f][0], 'password', $f);
        eq($c['form'][$f][1]['secret'], true, $f);
        eq($c['form'][$f][1]['required_when']['test_mode'], strpos($f, 'test_') === 0, $f);
    }
    eq(array_keys($c['form']['accept_late'][1]['multiOptions']), [1, 0]);
    eq(array_keys($c['form']['powered_by'][1]['multiOptions']), [1, 0]);
    eq(stripos($c['form']['powered_by'][1]['label'] . $c['form']['powered_by'][1]['description'], 'Powered by StegoPay') !== false, true);
});

$t('fb constructor: refuses to build without the active mode\'s keys', function () {
    foreach ([['test_api_key' => ''], ['test_webhook_secret' => ' ']] as $over) {
        try { new Payment_Adapter_Cryptocurrency(array_merge(FB_CONFIG, $over)); throw new Exception('built'); } catch (Payment_Exception $e) {}
    }
    try { new Payment_Adapter_Cryptocurrency(['test_mode' => 0, 'live_api_key' => ''] + FB_CONFIG); throw new Exception('built'); } catch (Payment_Exception $e) {}
    new Payment_Adapter_Cryptocurrency(['test_mode' => 0, 'test_api_key' => '', 'test_webhook_secret' => ''] + FB_CONFIG);   // live keys are enough in live mode
});

$t('fb pay page: EUR 46.00 invoice -> USD 50.00 payment with FOSSBilling\'s rates, redirect, no brand with "Powered by" off', function () {
    [$di, $db, $dbal] = fb_world();
    $api = new FakeApi();
    $html = fb_adapter($di, $api, ['auto_redirect' => true, 'powered_by' => '0'])->getHtml(null, 42, false);
    $body = $api->calls[0][2];
    eq($body['amount_usd'], '50.00');
    eq($body['metadata'], ['source' => 'fossbilling', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']);
    eq($body['success_url'], FB_CONFIG['return_url']);
    eq($body['cancel_url'], FB_CONFIG['cancel_url']);
    ok(strpos($html, 'href="https://pay.example/checkout/pay_000001"') !== false, $html);
    ok(strpos($html, 'window.location.href = "https://pay.example/checkout/pay_000001"') !== false, $html);
    ok(stripos($html, 'stego') === false, 'brand visible');
    eq((new StegoPay\FOSSBilling\FossStore($di))->lastPayment(42)['amount_usd'], '50.00');
    $again = fb_adapter($di, $api)->getHtml(null, 42, false);
    ok(strpos($again, 'pay_000001') !== false && strpos($again, '<script') === false, 'reuse / no auto redirect');
    eq(count($api->calls), 2);   // one create, one re-read
});

$t('fb pay page: the small "Powered by StegoPay" line under the button, on by default (also when never saved)', function () {
    $line = Logic::poweredBy(['powered_by' => true]);
    foreach ([[], ['powered_by' => '1']] as $over) {
        [$di] = fb_world();
        $html = fb_adapter($di, new FakeApi(), $over)->getHtml(null, 42, false);
        ok(strpos($html, 'Pay with cryptocurrency</a></p>' . $line) !== false, $html);
    }
    [$di] = fb_world();
    ok(strpos(fb_adapter($di, new FakeApi(), ['powered_by' => '0'])->getHtml(null, 42, false), 'Powered by') === false, 'switched off');
});

$t('fb pay page: rates relative to another default currency; no USD currency -> message, logged', function () {
    [$di, $db, $dbal, , , $logger] = fb_world();
    $dbal->setRate('USD', '1.000000');
    $dbal->setRate('EUR', '0.920000');
    $db->rows['Invoice'][42]->total = 92.0;
    $api = new FakeApi();
    fb_adapter($di, $api)->getHtml(null, 42, false);
    eq($api->calls[0][2]['amount_usd'], '100.00');
    $dbal->pdo->exec("DELETE FROM currency WHERE code = 'USD'");
    $db->rows['Invoice'][42]->total = 10.0;
    $html = fb_adapter($di, $api)->getHtml(null, 42, false);
    ok(strpos($html, 'alert') !== false && strpos($html, 'not available') !== false, $html);
    ok(strpos(json_encode($logger->lines), 'no exchange rate from EUR') !== false);
    eq(count($api->calls), 1);
});

$t('fb pay page: paid, cancelled or refunded invoices get no checkout', function () {
    foreach (['paid', 'canceled', 'refunded'] as $status) {
        [$di, $db] = fb_world();
        $db->rows['Invoice'][42]->status = $status;
        $api = new FakeApi();
        $html = fb_adapter($di, $api)->getHtml(null, 42, false);
        ok(strpos($html, 'not awaiting payment') !== false, $status . ': ' . $html);
        eq($api->calls, [], $status);
    }
});

$t('fb webhook: invoice cancelled before the payment landed -> credit, invoice stays cancelled', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    $db->rows['Invoice'][42]->status = 'canceled';
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq([$code, $tx->status, $tx->txn_id], [200, 'processed', 'pay_000001']);
    eq($db->rows['Invoice'][42]->status, 'canceled');
    eq($clients->balance(7), 46.0);
    eq($invoices->calls, []);
});

$t('fb webhook: paid -> funds added and invoice paid from them, transaction id = payment id, once', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq($code, 200);
    eq($db->rows['Invoice'][42]->status, 'paid');
    eq([$tx->status, $tx->txn_id, $tx->amount, $tx->currency, $tx->invoice_id, $tx->type], ['processed', 'pay_000001', '46.00', 'EUR', 42, 'payment']);
    eq($clients->entries[0], ['client' => 7, 'amount' => 46.0, 'description' => 'Crypto payment pay_000001', 'type' => 'transaction', 'rel_id' => $tx->id]);
    eq($clients->balance(7), 0.0);
    // StegoPay retries: a new request, a new FOSSBilling transaction, nothing added
    [$tx2, $code2] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq($code2, 200);
    eq([$tx2->status, $tx2->txn_id], ['processed', null]);
    ok(strpos($tx2->note, 'already recorded') === 0, $tx2->note);
    eq(count($clients->entries), 2);   // the +46 and the -46 invoice payment
    eq(count(array_filter($invoices->calls, function ($c) { return $c[0] === 'payWithCredits'; })), 1);
});

$t('fb webhook: bad signature or other secret -> 401, nothing added', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'), 'wrong');
    eq([$code, $tx->status, $tx->error_code], [401, 'error', 401]);
    $raw = json_encode(paidEvent('pay_000001'));
    $tx = $db->newTransaction($raw, ['X-Stego-Timestamp' => (string) NOW], date('Y-m-d H:i:s', NOW));
    eq(fb_process($a, $tx), 401);
    $tx = $db->newTransaction($raw, [], date('Y-m-d H:i:s', NOW));
    eq(fb_process($a, $tx), 401);
    eq($clients->entries, []);
    eq($db->rows['Invoice'][42]->status, 'unpaid');
});

$t('fb webhook: signature age is checked against when FOSSBilling received it, so a stored one can be re-run', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    // a replay of an old signed body arrives ten minutes later: refused
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'), 'whsec_test', NOW - 600, NOW);
    eq($code, 401);
    // arrived on time but failed (API down); an admin re-runs it an hour later: accepted
    $api->down = true;
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'), 'whsec_test', NOW, NOW);
    eq([$code, $tx->status], [503, 'error']);
    $api->down = false;
    $a->clock = function () { return NOW + 3600; };
    eq(fb_process($a, $tx), 200);
    eq($tx->status, 'processed');
    eq($db->rows['Invoice'][42]->status, 'paid');
    $calls = count($api->calls);
    $note = $tx->note;
    eq(fb_process($a, $tx), 200);   // processed already: nothing happens, not even an API call
    eq(count($api->calls), $calls);
    eq($tx->note, $note);
    eq(count($clients->entries), 2);
});

$t('fb webhook: paid twice -> the second stays on the balance as credit', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    fb_hook($di, $db, $a, paidEvent('pay_000001'));
    $api->payments['pay_000002'] = ['payment_id' => 'pay_000002', 'status' => 'paid', 'amount_usd' => '50.00',
                                    'metadata' => ['source' => 'fossbilling', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']];
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000002'));
    eq([$code, $tx->status, $tx->txn_id], [200, 'processed', 'pay_000002']);
    eq($clients->balance(7), 46.0);
    ok(strpos(end($clients->entries)['description'], 'already paid') !== false);
});

$t('fb webhook: client balance in another currency -> 500, claim released, nothing added', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    $db->rows['Invoice'][42]->client_id = 8;   // a USD client
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq([$code, $tx->status], [500, 'error']);
    eq($clients->entries, []);
    eq($dbal->fetchOne('SELECT recorded_at FROM stegopay_payment WHERE payment_id = ?', ['pay_000001']), null);
    $db->rows['Invoice'][42]->client_id = 7;
    eq(fb_process($a, $tx), 200);
    eq($db->rows['Invoice'][42]->status, 'paid');
});

$t('fb webhook: paying from the balance fails -> money stays as credit, logged, never added twice', function () {
    [$di, $db, $dbal, $invoices, $clients, $logger, $api, $a] = fb_paid();
    $invoices->failPay = true;
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq([$code, $tx->status], [200, 'processed']);
    eq($clients->balance(7), 46.0);
    ok(strpos($tx->note, 'could not be paid from it') !== false, $tx->note);
    ok(strpos(json_encode($logger->lines), 'Apply the credit') !== false);
    [$tx2] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq($clients->balance(7), 46.0);
});

$t('fb webhook: unapproved invoice is approved first; deposit invoice is marked paid instead', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    $db->rows['Invoice'][42]->approved = 0;
    fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq(array_column($invoices->calls, 0), ['approve', 'payWithCredits']);
    eq($db->rows['Invoice'][42]->status, 'paid');

    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid();
    $db->rows['Invoice'][42]->deposit = true;
    fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq(array_column($invoices->calls, 0), ['markAsPaid']);
    eq($clients->balance(7), 46.0);
});

$t('fb webhook: unpaid status, other events and payments of other software are marked processed, nothing added', function () {
    [$di, $db, $dbal, $invoices, $clients, , $api, $a] = fb_paid('pending');
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq([$code, $tx->status, $tx->note === null], [200, 'processed', false]);
    ok(strpos($tx->note, 'ignored') === 0, $tx->note);
    [$tx, $code] = fb_hook($di, $db, $a, ['type' => 'payment.expired', 'data' => ['payment_id' => 'pay_000001']]);
    eq([$code, $tx->status], [200, 'processed']);
    $api->payments['pay_000001']['status'] = 'paid';
    $api->payments['pay_000001']['metadata']['source'] = 'whmcs';
    [$tx, $code] = fb_hook($di, $db, $a, paidEvent('pay_000001'));
    eq([$code, $tx->status], [200, 'processed']);
    eq($clients->entries, []);
    [$tx, $code] = fb_hook($di, $db, $a, ['type' => 1]);
    eq([$code, $tx->status], [400, 'error']);
});

$t('fb webhook: live-mode webhooks work while the gateway is in test mode (shared URL)', function () {
    [$di, $db, $dbal, $invoices, $clients] = fb_world();
    $api = new FakeApi();
    $a = fb_adapter($di, $api, ['test_mode' => 0]);
    $a->getHtml(null, 42, false);
    eq(strpos(json_encode($api->calls), 'stego_live_k'), false);   // the key isn't in the body
    $api->payments['pay_000001']['status'] = 'paid';
    [$tx, $code] = fb_hook($di, $db, fb_adapter($di, $api, ['test_mode' => 1]), paidEvent('pay_000001'), 'whsec_live');
    eq($code, 200);
    eq($db->rows['Invoice'][42]->status, 'paid');
});

$t('fb store: table creation is repeatable; a payment this install never saved can still be claimed once', function () {
    [$di, $db, $dbal] = fb_world();
    $s = new StegoPay\FOSSBilling\FossStore($di);
    StegoPay\FOSSBilling\FossStore::ensureTable($dbal);
    eq($s->claim('pay_x', 42, NOW), true);
    eq($s->claim('pay_x', 42, NOW), false);
    $s->unclaim('pay_x');
    eq($s->claim('pay_x', 42, NOW), true);
    eq($s->lastPayment(42), null);   // claim-only rows carry no amount
    $s->savePayment(42, 'pay_a', '50.00', '46.00', 'EUR', NOW);
    $s->savePayment(42, 'pay_b', '55.00', '50.60', 'EUR', NOW + 10);
    eq($s->lastPayment(42)['payment_id'], 'pay_b');
    eq($s->lastPayment(42)['amount'], '50.60');
    eq($s->usdRate('EUR'), '1.087000000000');
    eq($s->usdRate('JPY'), null);
});

$failed = 0;
foreach ($tests as $name => $f) {
    try {
        $f();
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}
echo count($tests) - $failed . " passed, $failed failed\n";
exit($failed ? 1 : 0);
