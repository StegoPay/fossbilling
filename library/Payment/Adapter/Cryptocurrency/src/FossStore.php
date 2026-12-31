<?php
/**
 * Store backed by FOSSBilling: its database, invoice and client services, and the transaction row FOSSBilling
 * made for the webhook being processed.
 */

namespace StegoPay\FOSSBilling;

final class FossStore implements Store
{
    const TABLE = 'stegopay_payment';

    /** @var \Pimple\Container|array */
    private $di;
    /** @var object|null  the Model_Transaction for the webhook being processed */
    private $tx;
    /** @var string[]  log lines for this request, written into the transaction's note */
    public $notes = [];

    public function __construct($di, $tx = null)
    {
        $this->di = $di;
        $this->tx = $tx;
        self::ensureTable($di['dbal']);
    }

    public static function ensureTable($dbal): void
    {
        // Portable SQL (MySQL and SQLite). The unique key doubles as the index for lookups by invoice.
        $dbal->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
            . 'payment_id VARCHAR(64) NOT NULL PRIMARY KEY, '
            . 'invoice_id INT NOT NULL, '
            . 'amount_usd DECIMAL(18,2) NULL, '
            . 'amount DECIMAL(18,2) NULL, '
            . 'currency VARCHAR(3) NULL, '
            . 'created_at INT NOT NULL, '
            . 'recorded_at INT NULL, '
            . 'UNIQUE (invoice_id, payment_id))');
    }

    public function source(): string
    {
        return 'fossbilling';
    }

    public function invoice(int $id): ?array
    {
        $inv = $this->di['db']->findOne('Invoice', 'id = :id', [':id' => $id]);
        if (!$inv) {
            return null;
        }
        $total = $this->di['mod_service']('Invoice')->getTotalWithTax($inv);
        return [
            'id' => (int) $inv->id,
            'client_id' => (int) $inv->client_id,
            'status' => (string) $inv->status,
            'payable' => $inv->status === 'unpaid',
            'due' => number_format(max(0, (float) $total), 2, '.', ''),
            'currency' => strtoupper((string) $inv->currency),
        ];
    }

    /** From the rates in System > Currencies, which are relative to the default currency. */
    public function usdRate(string $currency): ?string
    {
        $rate = function (string $code) {
            $r = $this->di['dbal']->fetchOne('SELECT conversion_rate FROM currency WHERE code = ?', [$code]);
            return ($r === false || $r === null || !is_numeric($r) || (float) $r <= 0) ? null : (string) $r;
        };
        $from = $rate($currency);
        $usd = $rate('USD');
        if ($from === null || $usd === null) {
            return null;
        }
        return bcdiv($usd, $from, 12);
    }

    public function lastPayment(int $invoiceId): ?array
    {
        $row = $this->di['dbal']->fetchAssociative('SELECT * FROM ' . self::TABLE
            . ' WHERE invoice_id = ? AND amount IS NOT NULL ORDER BY created_at DESC LIMIT 1', [$invoiceId]);
        if (!$row) {
            return null;
        }
        return ['payment_id' => (string) $row['payment_id'], 'amount_usd' => Money::norm($row['amount_usd']),
                'amount' => Money::norm($row['amount']), 'currency' => (string) $row['currency'],
                'created_at' => (int) $row['created_at']];
    }

    public function savePayment(int $invoiceId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $this->di['dbal']->executeStatement('INSERT INTO ' . self::TABLE
            . ' (payment_id, invoice_id, amount_usd, amount, currency, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$paymentId, $invoiceId, $amountUsd, $amount, $currency, $now]);
    }

    public function claim(string $paymentId, int $invoiceId, int $now): bool
    {
        $dbal = $this->di['dbal'];
        $n = $dbal->executeStatement('UPDATE ' . self::TABLE . ' SET recorded_at = ? WHERE payment_id = ? AND recorded_at IS NULL',
                                     [$now, $paymentId]);
        if ($n === 1) {
            return true;
        }
        if ($dbal->fetchOne('SELECT 1 FROM ' . self::TABLE . ' WHERE payment_id = ?', [$paymentId])) {
            return false;   // already recorded
        }
        try {   // a payment this install didn't save (e.g. lost row): the primary key lets only one caller in
            $dbal->executeStatement('INSERT INTO ' . self::TABLE . ' (payment_id, invoice_id, created_at, recorded_at) VALUES (?, ?, ?, ?)',
                                    [$paymentId, $invoiceId, $now, $now]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function unclaim(string $paymentId): void
    {
        $this->di['dbal']->executeStatement('UPDATE ' . self::TABLE . ' SET recorded_at = NULL WHERE payment_id = ?', [$paymentId]);
    }

    /**
     * Like FOSSBilling's own gateways: the money goes onto the client's balance, then the invoice is paid from it.
     * Once the money is on the balance this never throws, so a retry can't add it twice.
     */
    public function addPayment(int $invoiceId, string $paymentId, string $amount, string $currency): void
    {
        $invoice = $this->di['db']->findOne('Invoice', 'id = :id', [':id' => $invoiceId]);
        $this->fund((int) $invoice->client_id, $paymentId, $amount, $currency, 'Crypto payment ' . $paymentId, $invoiceId);
        try {
            $invoices = $this->di['mod_service']('Invoice');
            if ($invoices->isInvoiceTypeDeposit($invoice)) {
                $invoices->markAsPaid($invoice);
            } else {
                if (!$invoice->approved) {
                    $invoices->approveInvoice($invoice, ['use_credits' => false]);
                }
                $invoices->payInvoiceWithCredits($invoice);
            }
        } catch (\Throwable $e) {
            $this->log('error', 'payment ' . $paymentId . ' is on the client\'s balance but invoice #' . $invoiceId
                . ' could not be paid from it: ' . $e->getMessage() . '. Apply the credit to the invoice by hand.');
        }
    }

    public function addCredit(int $clientId, string $paymentId, string $amount, string $currency, string $description): void
    {
        $this->fund($clientId, $paymentId, $amount, $currency, $description, null);
    }

    private function fund(int $clientId, string $paymentId, string $amount, string $currency, string $description, ?int $invoiceId): void
    {
        $client = $this->di['db']->findOne('Client', 'id = :id', [':id' => $clientId]);
        if (!$client) {
            throw new \RuntimeException('client #' . $clientId . ' not found');
        }
        if (strtoupper((string) $client->currency) !== $currency) {
            // The balance is kept in the client's currency: adding euros to a dollar balance would be wrong.
            throw new \RuntimeException('client #' . $clientId . ' has a ' . $client->currency . ' balance but the payment was in ' . $currency);
        }
        $data = ['type' => 'transaction'];
        if ($this->tx) {
            $this->tx->txn_id = $paymentId;
            $this->tx->txn_status = 'paid';
            $this->tx->type = 'payment';
            $this->tx->amount = $amount;
            $this->tx->currency = $currency;
            if ($invoiceId !== null) {
                $this->tx->invoice_id = $invoiceId;
            }
            $data['rel_id'] = $this->tx->id;
        }
        $this->di['mod_service']('Client')->addFunds($client, $amount, $description, $data);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $line = $message . ($context ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES) : '');
        $this->notes[] = $line;
        $level = in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info';
        $this->di['logger']->$level('%s', 'Cryptocurrency gateway: ' . $line);
    }
}
