<?php
/**
 * Just enough of FOSSBilling for the adapter tests: the DI container, its database wrappers (Doctrine DBAL over
 * SQLite, RedBean-style models as plain objects), the invoice and client services and the logger.
 */

namespace Pimple {
    if (!class_exists(Container::class)) {
        class Container extends \ArrayObject {}
    }
}

namespace {
    if (!class_exists('Payment_Exception')) {
        class Payment_Exception extends Exception
        {
            public function __construct(string $message, ?array $variables = null, int $code = 0)
            {
                parent::__construct(is_array($variables) ? strtr($message, $variables) : $message, $code);
            }
        }
    }

    /** Doctrine DBAL's Connection, the three calls the adapter makes, on SQLite. */
    final class FakeDbal
    {
        public $pdo;
        public $sql = [];

        public function __construct()
        {
            $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->pdo->exec('CREATE TABLE currency (code VARCHAR(3) PRIMARY KEY, conversion_rate DECIMAL(13,6))');
        }
        public function executeStatement(string $sql, array $params = []): int
        {
            $this->sql[] = $sql;
            $st = $this->pdo->prepare($sql);
            $st->execute(array_values($params));
            return $st->rowCount();
        }
        public function fetchOne(string $sql, array $params = [])
        {
            $st = $this->pdo->prepare($sql);
            $st->execute(array_values($params));
            return $st->fetchColumn();
        }
        public function fetchAssociative(string $sql, array $params = [])
        {
            $st = $this->pdo->prepare($sql);
            $st->execute(array_values($params));
            return $st->fetch(PDO::FETCH_ASSOC);
        }
        public function setRate(string $code, string $rate): void
        {
            $this->pdo->prepare('INSERT OR REPLACE INTO currency VALUES (?, ?)')->execute([$code, $rate]);
        }
    }

    /** Box_Database (RedBean) as the adapter uses it. Models are plain objects. */
    final class FakeDb
    {
        public $rows = ['Invoice' => [], 'Client' => [], 'Transaction' => []];
        public $stored = 0;

        public function findOne(string $type, string $where, array $params)
        {
            return $this->rows[$type][(int) reset($params)] ?? null;
        }
        public function getExistingModelById(string $type, $id)
        {
            if (!isset($this->rows[$type][(int) $id])) {
                throw new Exception("$type #$id not found");
            }
            return $this->rows[$type][(int) $id];
        }
        public function store($model)
        {
            $this->stored++;
            return $model->id;
        }
        /** ipn.php's part: a received transaction holding the request. */
        public function newTransaction(string $raw, array $headers, string $createdAt): object
        {
            $id = count($this->rows['Transaction']) + 1;
            $server = [];
            foreach ($headers as $k => $v) {
                $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
            }
            $tx = (object) ['id' => $id, 'status' => 'received', 'invoice_id' => null, 'txn_id' => null, 'txn_status' => null,
                            'type' => null, 'amount' => null, 'currency' => null, 'note' => null, 'error' => null, 'error_code' => null,
                            'created_at' => $createdAt, 'updated_at' => $createdAt,
                            'ipn' => ['source' => 'ipn', 'get' => ['gateway_id' => '1'], 'post' => [], 'http_raw_post_data' => $raw, 'server' => $server]];
            return $this->rows['Transaction'][$id] = $tx;
        }
    }

    final class FakeInvoiceService
    {
        public $db;
        public $clients;
        public $calls = [];
        public $failPay = false;

        public function getTotalWithTax($inv): float { return (float) $inv->total; }
        public function isInvoiceTypeDeposit($inv): bool { return !empty($inv->deposit); }
        public function approveInvoice($inv, array $data): bool { $this->calls[] = ['approve', $inv->id]; $inv->approved = 1; return true; }
        public function markAsPaid($inv, $charge = true, $execute = false): bool
        {
            $this->calls[] = ['markAsPaid', $inv->id];
            $inv->status = 'paid';
            return true;
        }
        /** Like tryPayWithCredits: pays the invoice from the balance when it covers the total. */
        public function payInvoiceWithCredits($inv): bool
        {
            $this->calls[] = ['payWithCredits', $inv->id];
            if ($this->failPay) {
                throw new Exception('lock timeout');
            }
            if ($inv->approved && $inv->status !== 'paid' && $this->clients->balance((int) $inv->client_id) >= (float) $inv->total) {
                $this->clients->entries[] = ['client' => (int) $inv->client_id, 'amount' => -(float) $inv->total,
                                             'description' => 'Payment for invoice #' . $inv->id . ' using account credit.', 'type' => 'invoice', 'rel_id' => $inv->id];
                $inv->status = 'paid';
            }
            return true;
        }
    }

    final class FakeClientService
    {
        public $entries = [];

        public function addFunds($client, $amount, $description, array $data = []): bool
        {
            if (!is_numeric($amount) || $description === '') {
                throw new Exception('bad funds');
            }
            $this->entries[] = ['client' => (int) $client->id, 'amount' => (float) $amount, 'description' => $description,
                                'type' => $data['type'] ?? 'gift', 'rel_id' => $data['rel_id'] ?? null];
            return true;
        }
        public function balance(int $client): float
        {
            $sum = 0.0;
            foreach ($this->entries as $e) {
                if ($e['client'] === $client) { $sum += $e['amount']; }
            }
            return round($sum, 2);
        }
    }

    final class FakeLogger
    {
        public $lines = [];
        public function __call($level, $args)
        {
            $msg = array_shift($args);
            $this->lines[] = [$level, $args ? vsprintf($msg, $args) : $msg];
        }
    }

    /** A FOSSBilling-like world: client 7 (EUR), invoice 42 (EUR 46.00, unpaid), EUR the default currency. */
    function fb_world(): array
    {
        $dbal = new FakeDbal();
        $dbal->setRate('EUR', '1.000000');
        $dbal->setRate('USD', '1.087000');
        $db = new FakeDb();
        $db->rows['Client'][7] = (object) ['id' => 7, 'currency' => 'EUR'];
        $db->rows['Client'][8] = (object) ['id' => 8, 'currency' => 'USD'];
        $db->rows['Invoice'][42] = (object) ['id' => 42, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'currency' => 'EUR',
                                             'total' => 46.0, 'deposit' => false];
        $clients = new FakeClientService();
        $invoices = new FakeInvoiceService();
        $invoices->db = $db;
        $invoices->clients = $clients;
        $logger = new FakeLogger();
        $di = new Pimple\Container([
            'db' => $db, 'dbal' => $dbal, 'logger' => $logger,
            'mod_service' => function (string $name) use ($invoices, $clients) {
                return ['invoice' => $invoices, 'client' => $clients][strtolower($name)];
            },
        ]);
        return [$di, $db, $dbal, $invoices, $clients, $logger];
    }
}
