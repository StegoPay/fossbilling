<?php

declare(strict_types=1);
/**
 * Crypto payments for FOSSBilling through StegoPay (non-custodial: the money goes straight to the merchant's own
 * wallets, the merchant's signer holds the keys).
 *
 * Customers pick "Cryptocurrency" on an invoice and pay on a hosted checkout. Invoices are paid only from signed
 * webhooks to ipn.php, after the payment is read back through the API.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

require_once __DIR__ . '/core/Money.php';
require_once __DIR__ . '/core/Client.php';
require_once __DIR__ . '/core/Store.php';
require_once __DIR__ . '/core/Logic.php';
require_once __DIR__ . '/src/FossStore.php';

use StegoPay\FOSSBilling\Client;
use StegoPay\FOSSBilling\FossStore;
use StegoPay\FOSSBilling\Logic;

class Payment_Adapter_Cryptocurrency
{
    protected ?Pimple\Container $di = null;

    /** @var callable|null  HTTP transport for tests: fn(method, url, headers, body): [status, body] */
    public $transport = null;

    /** @var callable  the clock, for tests */
    public $clock = 'time';

    public function __construct(private $config)
    {
        $s = Logic::settings((array) $this->config);
        if ($s['key'] === '' || $s['secret'] === '') {
            throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing',
                [':pay_gateway' => 'Cryptocurrency', ':missing' => ($s['test'] ? 'test' : 'live') . ' API key and webhook secret'], 4001);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        $secret = function (string $label, bool $test, string $description = '') {
            return ['password', ['label' => $label, 'description' => $description, 'secret' => true,
                                 'required_when' => ['enabled' => true, 'test_mode' => $test]]];
        };
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Crypto payments through StegoPay. Customers pay on a hosted checkout; the money goes straight to your '
                . 'own wallets. Set your StegoPay webhook URL to this gateway\'s callback URL (shown below), e.g. '
                . '`https://your-billing/ipn.php?gateway_id=N`. Invoices are priced in US dollars using the rates in '
                . 'System > Currencies, so USD must be set up there.',
            'form' => [
                'live_api_key' => $secret('Live API key', false, 'stego_live_… from the StegoPay dashboard.'),
                'live_webhook_secret' => $secret('Live webhook signing secret', false),
                'test_api_key' => $secret('Test API key', true, 'stego_test_… Used while "Test mode" is on. No real money moves.'),
                'test_webhook_secret' => $secret('Test webhook signing secret', true),
                'accept_late' => ['radio', [
                    'label' => 'Accept late payments',
                    'description' => 'Pay the invoice when the full amount arrives after the 30-minute price quote ran out. '
                        . 'No: such payments are only logged, for you to check.',
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                ]],
                'powered_by' => ['radio', [
                    'label' => 'Powered by',
                    'description' => 'Show a small "Powered by StegoPay" line under the pay button. On until you choose No.',
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                ]],
            ],
        ];
    }

    /**
     * The invoice's payment page: starts (or reuses) the checkout and sends the customer there. Under the button, a
     * small "Powered by StegoPay" line unless the merchant switched it off.
     */
    public function getHtml($api_admin, int $invoice_id, bool $subscription): string
    {
        $h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $s = Logic::settings((array) $this->config);
        try {
            $url = Logic::startPayment($invoice_id, ['success' => $this->config['return_url'] ?? '', 'cancel' => $this->config['cancel_url'] ?? ''],
                                       $s, $this->client($s), new FossStore($this->di), ($this->clock)());
        } catch (\RuntimeException $e) {
            return '<div class="alert alert-warning">' . $h($e->getMessage()) . '</div>';
        }
        $js = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        return '<p>You will be taken to a secure page to pay this invoice in cryptocurrency.</p>'
            . '<p><a class="btn btn-primary" href="' . $h($url) . '">Pay with cryptocurrency</a></p>'
            . Logic::poweredBy($s)   // fixed HTML, or ''
            . (empty($this->config['auto_redirect']) ? '' : '<script>window.location.href = ' . $js . ';</script>');
    }

    /**
     * A webhook that came in through ipn.php. FOSSBilling stored it as transaction $id; the signature is checked
     * against the time it arrived, so an admin can re-run a failed one from Invoices > Transactions.
     */
    public function processTransaction($api_admin, int $id, array $data, int $gateway_id): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        if ($tx->status === 'processed') {
            return;
        }
        $raw = is_string($data['http_raw_post_data'] ?? null) ? $data['http_raw_post_data'] : '';
        $server = is_array($data['server'] ?? null) ? $data['server'] : [];
        $ts = isset($server['HTTP_X_STEGO_TIMESTAMP']) ? (string) $server['HTTP_X_STEGO_TIMESTAMP'] : null;
        $sig = isset($server['HTTP_X_STEGO_SIGNATURE']) ? (string) $server['HTTP_X_STEGO_SIGNATURE'] : null;
        $received = $tx->created_at ? (int) strtotime((string) $tx->created_at) : ($this->clock)();

        $store = new FossStore($this->di, $tx);
        $s = Logic::webhookMode((array) $this->config, $raw, $ts, $sig, $received);   // live and test webhooks share the URL
        [$code, $text] = $s === null ? [401, 'bad signature']
            : Logic::webhook($raw, $ts, $sig, $s, $this->client($s), $store, $received);

        $tx->note = trim($text . ($store->notes ? "\n" . implode("\n", $store->notes) : ''));
        $tx->updated_at = date('Y-m-d H:i:s');
        if ($code >= 300) {
            $tx->status = 'error';
            $tx->error = $text;
            $tx->error_code = $code;
            $this->di['db']->store($tx);
            throw new Payment_Exception($text, [], $code);   // FOSSBilling answers with this HTTP status
        }
        $tx->status = 'processed';
        $tx->error = null;
        $tx->error_code = null;
        $this->di['db']->store($tx);
    }

    /** ipn.php asks this before processing; the invoice comes from the payment itself, never from the request. */
    public function getInvoiceId($data)
    {
        return null;
    }

    private function client(array $s): Client
    {
        return new Client($s['api'], $s['key'], $this->transport);
    }
}
