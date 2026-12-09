<?php
/** Durable fiscal ownership, attempt journal and receipt inbox/outbox. No order import. */
class FiscalBridge {
    private $db;
    private $config;
    private $available;

    public function __construct($db, $config = null) { $this->db = $db; $this->config = $config; }
    private function q($s) { return "'" . $this->db->escape((string)$s) . "'"; }
    public function setting($name, $default = '') {
        $value = $this->config ? $this->config->get('module_orangedata_piot_bridge_' . $name) : null;
        if ($value === null || $value === '') $value = getenv('UNIQSPORT_BRIDGE_' . strtoupper($name));
        return ($value === false || $value === null || $value === '') ? $default : $value;
    }
    public function apiSecret($username, $ip) {
        if (!is_string($username) || !$username || strlen($username) > 64 || !is_string($ip) || !$ip || strlen($ip) > 64) {
            throw new RuntimeException('Invalid bridge API identity');
        }
        $result = $this->db->query("SELECT a.`key` FROM `" . DB_PREFIX . "api` a JOIN `" . DB_PREFIX . "api_ip` i ON i.api_id=a.api_id WHERE a.username=" . $this->q($username) . " AND a.status=1 AND i.ip=" . $this->q($ip) . " LIMIT 1");
        if (!$result->num_rows || empty($result->row['key'])) throw new RuntimeException('Bridge API account or allowed IP not found');
        return $result->row['key'];
    }
    public function enabled() {
        if ($this->available === null) {
            $result = $this->db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=" . $this->q(DB_PREFIX . 'fiscal_bridge_order'));
            $this->available = is_object($result) && !empty($result->num_rows);
        }
        return $this->available;
    }
    public function install() {
        $tables = array(
            'order' => "order_id int NOT NULL PRIMARY KEY, issuer varchar(16) NOT NULL DEFAULT 'opencart', sale_order_id int NOT NULL DEFAULT 0,
                revision char(64) NOT NULL DEFAULT '', snapshot mediumtext, last_error text, checked_at datetime NULL",
            'line' => "order_id int NOT NULL, source_key varchar(100) NOT NULL, sale_line_id int NOT NULL, PRIMARY KEY(order_id,source_key)",
            'payment' => "gateway_reference varchar(100) NOT NULL PRIMARY KEY, order_id int NOT NULL, payload mediumtext NOT NULL",
            'attempt' => "document_id varchar(80) NOT NULL PRIMARY KEY, order_id int NOT NULL, issuer varchar(16) NOT NULL,
                payload mediumtext NOT NULL, source_keys mediumtext NOT NULL, metadata mediumtext NOT NULL, state varchar(16) NOT NULL DEFAULT 'pending', KEY(order_id)",
            // Identity components are byte-limited by validate() (493 bytes total).
            // Keep their full UTF-8 bytes within legacy InnoDB's 767-byte index limit.
            'event' => "event_id char(64) NOT NULL PRIMARY KEY, receipt_key varbinary(767) NOT NULL, order_id int NOT NULL,
                issuer varchar(16) NOT NULL, payload mediumtext NOT NULL, state varchar(16) NOT NULL DEFAULT 'pending',
                attempts int NOT NULL DEFAULT 0, next_attempt datetime NOT NULL, last_error text, created_at datetime NOT NULL,
                UNIQUE KEY(receipt_key), KEY(state,next_attempt)",
            'reservation' => "code_hash char(64) NOT NULL PRIMARY KEY, document_id varchar(80) NOT NULL, KEY(document_id)"
        );
        foreach ($tables as $name => $columns) {
            $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "fiscal_bridge_" . $name . "` (" . $columns . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        }
        $this->ensureRefundSchema();
        $this->available = true;
        $this->compactStoredPaymentEvidence();
    }
    private function ensureRefundSchema() {
        // Existing bridge installations gain this inbox without reinstalling the connector.
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "fiscal_bridge_refund_event` (
            event_id char(64) NOT NULL PRIMARY KEY, refund_key varchar(100) NOT NULL, order_id int NOT NULL,
            payload mediumtext NOT NULL, state varchar(16) NOT NULL DEFAULT 'pending', attempts int NOT NULL DEFAULT 0,
            next_attempt datetime NOT NULL, last_error text, created_at datetime NOT NULL,
            UNIQUE KEY(refund_key), KEY(state,next_attempt)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }
    public function lock($orderId) {
        $row = $this->db->query("SELECT GET_LOCK(" . $this->q(DB_PREFIX . 'fiscal:' . (int)$orderId) . ", 10) AS acquired")->row;
        if (empty($row['acquired'])) throw new RuntimeException('Fiscal order is busy; retry.');
    }
    public function unlock($orderId) {
        $this->db->query("SELECT RELEASE_LOCK(" . $this->q(DB_PREFIX . 'fiscal:' . (int)$orderId) . ")");
    }
    private function ensureOrder($orderId) {
        $this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "fiscal_bridge_order` SET order_id=" . (int)$orderId);
    }
    public function order($orderId) {
        $this->ensureOrder($orderId);
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_order` WHERE order_id=" . (int)$orderId)->row;
    }
    public function issuer($orderId) {
        $row=$this->db->query("SELECT issuer FROM `" . DB_PREFIX . "fiscal_bridge_order` WHERE order_id=" . (int)$orderId)->row;
        return $row ? $row['issuer'] : 'opencart';
    }
    public function captureLine($orderId, $key, $saleLineId) {
        if (!$this->enabled()) return;
        $old = $this->db->query("SELECT sale_line_id FROM `" . DB_PREFIX . "fiscal_bridge_line` WHERE order_id=" . (int)$orderId . " AND source_key=" . $this->q($key));
        if ($old->num_rows && (int)$old->row['sale_line_id'] !== (int)$saleLineId) throw new RuntimeException('Source line already belongs to another Odoo line');
        $this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "fiscal_bridge_line` SET order_id=" . (int)$orderId . ",source_key=" . $this->q($key) . ",sale_line_id=" . (int)$saleLineId);
    }
    public static function json($value) {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return $json;
    }
    /** Same projection/hash as Odoo protocol.payment_evidence; never retain customer details. */
    public static function paymentEvidence(array $proof, $orderId) {
        $orderId=(int)$orderId;
        $version=$proof['evidence_version'] ?? null;
        if ($orderId<=0 || ($version!==null && $version!==2)) throw new RuntimeException('Unsupported payment evidence version or order');
        if (!isset($proof['amount_minor']) || !is_int($proof['amount_minor']) || $proof['amount_minor']<0)
            throw new RuntimeException('Invalid original payment amount');
        foreach (array('provider','reference','gateway_reference','currency') as $key)
            if (!isset($proof[$key]) || !is_string($proof[$key]) || $proof[$key]==='') throw new RuntimeException('Missing original payment identity: ' . $key);
        if (!in_array($proof['environment'] ?? '',array('test','production'),true) ||
            !in_array($proof['treatment'] ?? '',array('prepayment','full_settlement','unknown'),true))
            throw new RuntimeException('Invalid original payment environment or treatment');
        if ($version===2) {
            if (!isset($proof['order_id']) || !is_int($proof['order_id']) || $proof['order_id']!==$orderId)
                throw new RuntimeException('Payment evidence belongs to another order');
            $positions=$proof['positions'] ?? null;
        } else {
            $positions=array();
            foreach ($proof['bundle']['cartItems']['items'] ?? array() as $item) {
                $method=null;
                foreach ($item['itemAttributes']['attributes'] ?? array() as $attribute) {
                    if (($attribute['name'] ?? '')==='paymentMethod') { $method=$attribute['value'] ?? null; break; }
                }
                $id=array_key_exists('positionId',$item) ? $item['positionId'] : '';
                if ((!is_string($id) && !is_int($id)) || ($method!==null && !is_string($method) && !is_int($method)))
                    throw new RuntimeException('Invalid original payment position');
                $positions[]=array('position_id'=>(string)$id,'payment_method'=>$method===null ? null : (string)$method);
            }
        }
        if (!is_array($positions) || count($positions)>1000 || ($positions && array_keys($positions)!==range(0,count($positions)-1)))
            throw new RuntimeException('Invalid original payment positions');
        foreach ($positions as &$position) {
            if (!is_array($position)) throw new RuntimeException('Invalid original payment position');
            ksort($position,SORT_STRING);
            if (array_keys($position)!==array('payment_method','position_id') || !is_string($position['position_id']) ||
                ($position['payment_method']!==null && !is_string($position['payment_method'])))
                throw new RuntimeException('Invalid original payment position');
        }
        unset($position);
        $compact=array_intersect_key($proof,array_flip(array('provider','reference','gateway_reference','amount_minor','currency','treatment','environment')));
        $compact['evidence_version']=2;$compact['order_id']=$orderId;$compact['positions']=$positions;
        ksort($compact,SORT_STRING);
        $hash=hash('sha256',json_encode($compact,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        if ($version===2 && ($proof['evidence_hash'] ?? '')!==$hash) throw new RuntimeException('Original payment evidence hash mismatch');
        $compact['evidence_hash']=$hash;
        return $compact;
    }
    /** Transactional data-only migration, also safe to repeat during module updates. */
    public function compactStoredPaymentEvidence() {
        $changed=0;
        $this->db->query('START TRANSACTION');
        try {
            $rows=$this->db->query("SELECT gateway_reference,order_id,payload FROM `" . DB_PREFIX . "fiscal_bridge_payment` FOR UPDATE")->rows;
            foreach ($rows as $row) {
                $proof=self::paymentEvidence(json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR),$row['order_id']);
                if ($proof['gateway_reference']!==$row['gateway_reference']) throw new RuntimeException('Stored payment reference mismatch');
                $payload=self::json($proof);
                if ($payload!==$row['payload']) {
                    $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_payment` SET payload=" . $this->q($payload) . " WHERE gateway_reference=" . $this->q($row['gateway_reference']));
                    $changed++;
                }
            }
            $this->db->query('COMMIT');
        } catch (Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
        return $changed;
    }
    /** Snapshot actual registration arguments, before payment history can trigger fiscalization. */
    public function capturePayment($orderId, array $args, array $response, $environment) {
        if (!$this->enabled() || empty($response['orderId'])) return;
        $bundle = isset($args['orderBundle']) ? json_decode($args['orderBundle'], true) : array();
        $methods = array();
        $goods = 0;
        foreach (isset($bundle['cartItems']['items']) ? $bundle['cartItems']['items'] : array() as $item) {
            $method = null;
            foreach (isset($item['itemAttributes']['attributes']) ? $item['itemAttributes']['attributes'] : array() as $attribute) {
                if ($attribute['name'] === 'paymentMethod') $method = (string)$attribute['value'];
            }
            $delivery = in_array((string)($item['positionId'] ?? ''), array('delivery', 'shipping'), true);
            $methods[] = $delivery ? (in_array($method, array('1', '4'), true) ? 'delivery' : 'unknown') : $method;
            if (!$delivery) $goods++;
        }
        $treatment = $goods && !array_diff($methods, array('1', 'delivery')) && in_array('1', $methods, true) ? 'prepayment' : 'unknown';
        if ($goods && !array_diff($methods, array('4', 'delivery')) && in_array('4', $methods, true)) $treatment = 'full_settlement';
        $proof = array('provider'=>'alfabank', 'reference'=>(string)$args['orderNumber'], 'gateway_reference'=>(string)$response['orderId'],
            'amount_minor'=>(int)$args['amount'], 'currency'=>(isset($args['currency']) && (string)$args['currency'] !== '643') ? 'unsupported' : 'RUB', 'treatment'=>$treatment, 'environment'=>$environment, 'bundle'=>$bundle);
        $proof=self::paymentEvidence($proof,$orderId);
        $payload=self::json($proof);
        $this->db->query('START TRANSACTION');
        try {
            $this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "fiscal_bridge_payment` SET order_id=" . (int)$orderId . ",gateway_reference=" . $this->q($response['orderId']) . ",payload=" . $this->q($payload));
            $existing=$this->db->query("SELECT order_id,payload FROM `" . DB_PREFIX . "fiscal_bridge_payment` WHERE gateway_reference=" . $this->q($response['orderId']) . " FOR UPDATE")->row;
            if ((int)$existing['order_id']!==(int)$orderId || self::paymentEvidence(json_decode($existing['payload'],true,512,JSON_THROW_ON_ERROR),$orderId)!=$proof)
                throw new RuntimeException('Payment evidence is immutable');
            if ($existing['payload']!==$payload) $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_payment` SET payload=" . $this->q($payload) . " WHERE gateway_reference=" . $this->q($response['orderId']));
            $this->db->query('COMMIT');
        } catch (Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
    }
    public function payments($orderId) {
        $rows = $this->db->query("SELECT payload FROM `" . DB_PREFIX . "fiscal_bridge_payment` WHERE order_id=" . (int)$orderId . " ORDER BY gateway_reference")->rows;
        return array_map(function($row) use ($orderId) {
            return self::paymentEvidence(json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR),$orderId);
        }, $rows);
    }
    /** Reconstruct using the same variant/total rules as the existing importer. */
    public function snapshot($orderId, $saleOrderId) {
        $order = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order` WHERE order_id=" . (int)$orderId)->row;
        if (!$order) throw new RuntimeException('Order not found');
        $lines = array();
        foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "order_product` WHERE order_id=" . (int)$orderId . " ORDER BY order_product_id")->rows as $p) {
            $options = $this->db->query("SELECT a.product_option_value_id,b.required FROM `" . DB_PREFIX . "order_option` a LEFT JOIN `" . DB_PREFIX . "product_option` b ON a.product_option_id=b.product_option_id WHERE a.order_id=" . (int)$orderId . " AND a.order_product_id=" . (int)$p['order_product_id'])->rows;
            $where = '';
            if ($options) $where = ' AND opencart_product_option_id=' . (!empty($options[0]['required']) ? (int)$options[0]['product_option_value_id'] : -1);
            $variants = $this->db->query("SELECT odoo_product_id FROM `" . DB_PREFIX . "odoo_product_variant_map` WHERE opencart_product_id=" . (int)$p['product_id'] . $where)->rows;
            $lines[] = array('source_key'=>'product:' . $p['order_product_id'], 'kind'=>'product',
                'odoo_product_id'=>count($variants) === 1 ? (int)$variants[0]['odoo_product_id'] : 0,
                'quantity'=>(float)$p['quantity'], 'price_minor'=>(int)round($p['price'] * 100));
        }
        foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "order_voucher` WHERE order_id=" . (int)$orderId . " ORDER BY order_voucher_id")->rows as $v) {
            $lines[] = array('source_key'=>'voucher:' . $v['order_voucher_id'], 'kind'=>'gift_certificate', 'quantity'=>1, 'price_minor'=>(int)round($v['amount'] * 100));
        }
        foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "order_total` WHERE order_id=" . (int)$orderId . " ORDER BY sort_order,order_total_id")->rows as $total) {
            if ((float)$total['value'] == 0) continue;
            $maps = $this->db->query("SELECT * FROM `" . DB_PREFIX . "odoo_order_total_map` WHERE opencart_total_code=" . $this->q($total['code']) . " AND is_active=1 ORDER BY priority DESC,id ASC")->rows;
            foreach ($maps as $map) {
                if (!(int)$map['odoo_product_id']) continue;
                if (trim($map['title_include_pattern']) !== '' && stripos($total['title'], trim($map['title_include_pattern'])) === false) continue;
                if (trim($map['title_exclude_pattern']) !== '' && stripos($total['title'], trim($map['title_exclude_pattern'])) !== false) continue;
                $lines[] = array('source_key'=>'total:' . $total['order_total_id'], 'kind'=>'service', 'odoo_product_id'=>(int)$map['odoo_product_id'], 'quantity'=>1, 'price_minor'=>(int)round($total['value'] * 100));
                break;
            }
        }
        $ids = array();
        foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_line` WHERE order_id=" . (int)$orderId)->rows as $row) $ids[$row['source_key']] = (int)$row['sale_line_id'];
        foreach ($lines as &$line) if (isset($ids[$line['source_key']])) $line['sale_line_id'] = $ids[$line['source_key']];
        unset($line);
        return array('store_key'=>$this->setting('store_key', 'main'), 'order_id'=>(int)$orderId, 'sale_order_id'=>(int)$saleOrderId,
            'currency'=>$order['currency_code'], 'total_minor'=>(int)round($order['total'] * 100), 'lines'=>$lines);
    }
    public function offer($orderId, $saleOrderId) {
        $snapshot = $this->snapshot($orderId, $saleOrderId);
        $json = self::json($snapshot);
        $revision = hash('sha256', $json);
        $this->ensureOrder($orderId);
        // Once offered, changing a snapshot requires review. Never silently replace fiscal identities.
        $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_order` SET revision=IF(revision=''," . $this->q($revision) . ",revision),snapshot=IF(snapshot IS NULL," . $this->q($json) . ",snapshot),sale_order_id=" . (int)$saleOrderId . " WHERE order_id=" . (int)$orderId);
        return array($snapshot, $revision, $this->payments($orderId));
    }
    public function checkRevision($orderId, $revision) {
        $row = $this->order($orderId);
        if (!$revision || $row['revision'] !== $revision || hash('sha256', self::json($this->snapshot($orderId, $row['sale_order_id']))) !== $revision) {
            throw new RuntimeException('Order changed or has no registered mapping; review required');
        }
        return $row;
    }
    /** Caller holds the advisory lock; the ownership change itself is a short InnoDB transaction. */
    public function claim($orderId, $revision, $saleOrderId) {
        $row = $this->checkRevision($orderId, $revision);
        if ((int)$row['sale_order_id'] !== (int)$saleOrderId) throw new RuntimeException('Wrong Odoo order');
        if ($row['issuer'] === 'odoo') return array('ok'=>true,'issuer'=>'odoo');
        $since = $this->setting('since');
        $order = $this->db->query("SELECT date_added,currency_code FROM `" . DB_PREFIX . "order` WHERE order_id=" . (int)$orderId)->row;
        if (!$since || $order['date_added'] < $since || $order['currency_code'] !== 'RUB') throw new RuntimeException('Order is outside the configured rollout');
        $used = $this->db->query("SELECT document_id FROM `" . DB_PREFIX . "fiscal_bridge_attempt` WHERE order_id=" . (int)$orderId . " UNION SELECT document_id FROM `" . DB_PREFIX . "order_fiscal_receipt` WHERE kind='sale' AND order_id=" . (int)$orderId . " UNION SELECT document_id FROM `" . DB_PREFIX . "order_marking_code` WHERE order_id=" . (int)$orderId . " AND (document_id<>'' OR km_raw<>'')")->num_rows;
        if ($used) throw new RuntimeException('Receipt attempt or OpenCart marking already exists');
        $refunded=$this->db->query("SELECT gateway_order_id FROM `" . DB_PREFIX . "alfabank_order` WHERE order_id=" . (int)$orderId . " AND (order_amount_refunded>0 OR status_reversed=1)")->num_rows;
        if ($refunded) throw new RuntimeException('Bank refund or reversal already exists');
        $this->db->query('START TRANSACTION');
        try {
            $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_order` SET issuer='odoo',last_error='' WHERE order_id=" . (int)$orderId);
            $this->db->query('COMMIT');
        } catch (Throwable $e) { $this->db->query('ROLLBACK'); throw $e; }
        return array('ok'=>true,'issuer'=>'odoo');
    }
    public function attempt($documentId) {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_attempt` WHERE document_id=" . $this->q($documentId))->row;
    }
    public function latestAttempt($orderId) {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_attempt` WHERE order_id=" . (int)$orderId . " AND issuer='opencart' ORDER BY LENGTH(document_id) DESC,document_id DESC LIMIT 1")->row;
    }
    /** Release only this sale's claim. Replaying an old return cannot release a resale. */
    private function releaseCodeReservation($code, $saleDocumentId) {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "fiscal_bridge_reservation` WHERE code_hash=" . $this->q(hash('sha256',$code)) . " AND document_id=" . $this->q($saleDocumentId));
    }
    /** Repair reservations left by returns synchronized before return-aware release existed. */
    private function releasePreviouslyReturnedCode($code, $saleDocumentId) {
        $sale=$this->attempt($saleDocumentId);
        if (!$sale || $sale['state']!=='confirmed') return false;
        $events=$this->db->query("SELECT payload FROM `" . DB_PREFIX . "fiscal_bridge_event` WHERE order_id=" . (int)$sale['order_id'] . " AND issuer='odoo' AND state='done'")->rows;
        foreach ($events as $row) {
            $event=json_decode($row['payload'],true);
            if (($event['kind'] ?? '')!=='return' || ($event['sale_document_id'] ?? '')!==$saleDocumentId) continue;
            // These inbox events were provider-verified and matched to the original sale.
            self::validate($event);
            foreach ($event['content']['positions'] as $index=>$position) {
                if (($position['itemCode'] ?? '')===$code && (float)$position['quantity']===1.0 &&
                    $event['sale_position_refs'][$index]==='km:' . sha1($code)) {
                    $this->releaseCodeReservation($code,$saleDocumentId);
                    return true;
                }
            }
        }
        return false;
    }
    public function reserve($orderId, $issuer, array $document, array $keys, array $metadata = array()) {
        if ($this->issuer($orderId) !== $issuer) throw new RuntimeException('The other system owns fiscalization');
        if (empty($document['id']) || count($document['content']['positions']) !== count($keys)) throw new RuntimeException('Missing fiscal position mapping');
        $prior = $this->attempt($document['id']);
        if ($prior) {
            if ((int)$prior['order_id'] !== (int)$orderId || $prior['issuer'] !== $issuer || json_decode($prior['payload'], true) != $document || json_decode($prior['source_keys'], true) !== $keys) {
                throw new RuntimeException('An existing attempt has different immutable data');
            }
            return;
        }
        $this->db->query('START TRANSACTION');
        try {
            foreach ($document['content']['positions'] as $position) {
                if (empty($position['itemCode'])) continue;
                $hash=hash('sha256',$position['itemCode']);
                $reserved=$this->db->query("SELECT document_id FROM `" . DB_PREFIX . "fiscal_bridge_reservation` WHERE code_hash=" . $this->q($hash) . " FOR UPDATE")->row;
                if ($reserved && !$this->releasePreviouslyReturnedCode($position['itemCode'],$reserved['document_id']))
                    throw new RuntimeException('Маркировочный код уже закреплён за другим чеком без подтверждённого возврата.');
                try {
                    $this->db->query("INSERT INTO `" . DB_PREFIX . "fiscal_bridge_reservation` SET code_hash=" . $this->q($hash) . ",document_id=" . $this->q($document['id']));
                } catch (Throwable $error) {
                    if ((int)$error->getCode()===1062 || strpos($error->getMessage(),'Error No: 1062')!==false)
                        throw new RuntimeException('Маркировочный код уже закреплён за другим чеком. Обновите данные и проверьте историю кода.',0,$error);
                    throw $error;
                }
            }
        $this->db->query("INSERT INTO `" . DB_PREFIX . "fiscal_bridge_attempt` SET document_id=" . $this->q($document['id']) . ",order_id=" . (int)$orderId . ",issuer=" . $this->q($issuer) . ",payload=" . $this->q(self::json($document)) . ",source_keys=" . $this->q(self::json($keys)) . ",metadata=" . $this->q(self::json($metadata)));
            $this->db->query('COMMIT');
        } catch (Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
    }
    public function rejectAttempt($documentId) {
        $this->db->query('START TRANSACTION');
        try {
            $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_attempt` SET state='rejected' WHERE document_id=" . $this->q($documentId) . " AND state<>'confirmed'");
            $this->db->query("DELETE r FROM `" . DB_PREFIX . "fiscal_bridge_reservation` r JOIN `" . DB_PREFIX . "fiscal_bridge_attempt` a ON a.document_id=r.document_id WHERE a.state='rejected' AND a.document_id=" . $this->q($documentId));
            $this->db->query('COMMIT');
        } catch (Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
    }

    public function reserveOdoo($orderId, array $document, array $keys, $client) {
        if ($this->issuer($orderId)!=='odoo') throw new RuntimeException('OpenCart is the fiscal issuer');
        $existing=$this->attempt($document['id']);
        if ($existing) { $this->reserve($orderId,'odoo',$document,$keys); return; }
        $order=$this->order($orderId); $snapshot=json_decode($order['snapshot'],true);
        $remaining=array();
        foreach ($snapshot['lines'] as $line) $remaining[$line['source_key']]=$line['quantity'];
        $funds=$snapshot['total_minor']; $codes=array();
        foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_attempt` WHERE order_id=" . (int)$orderId . " AND state<>'rejected'")->rows as $attempt) {
            if ($attempt['state']!=='confirmed') {
                $answer=$client->getDocumentStatus($attempt['document_id']);
                if ((int)$answer['http_code']===422 || ((int)$answer['http_code']===200 && (isset($answer['body']['errorCode']) || !empty($answer['body']['errors'])))) {
                    $this->rejectAttempt($attempt['document_id']);
                    continue;
                }
            }
            $used=json_decode($attempt['payload'],true); $sources=json_decode($attempt['source_keys'],true);
            foreach ($used['content']['positions'] as $i=>$position) {
                $remaining[$sources[$i]]-= $position['quantity'];
                $funds-=(int)round($position['price']*$position['quantity']*100);
                if (!empty($position['itemCode'])) $codes[$position['itemCode']]=true;
            }
        }
        if (empty($document['content']['positions']) || count($document['content']['positions'])!==count($keys) || $document['content']['type']!==1) throw new RuntimeException('Invalid sale receipt positions');
        foreach ($document['content']['positions'] as $i=>$position) {
            $key=$keys[$i];
            if (!isset($remaining[$key]) || $position['quantity']<=0 || $position['price']<0 || $position['quantity']>$remaining[$key]+0.000001) throw new RuntimeException('Receipt exceeds available source quantity');
            $remaining[$key]-=$position['quantity'];
            $funds-=(int)round($position['price']*$position['quantity']*100);
            if (!empty($position['itemCode'])) {
                if (isset($codes[$position['itemCode']]) || $position['quantity']!=1 || strpos($key,'product:')!==0) throw new RuntimeException('Marking code is already reserved or misplaced');
                $codes[$position['itemCode']]=true;
            }
        }
        if ($funds<0) throw new RuntimeException('Receipt exceeds available order payment');
        $this->reserve($orderId,'odoo',$document,$keys);
    }

    public static function validate(array $event, array $status = null) {
        foreach (array('event_id','store_key','inn','document_id','fp') as $key) if (empty($event[$key]) || !is_string($event[$key]) || strlen($event[$key]) > 160) throw new RuntimeException('Invalid receipt identity');
        if ($event['version'] !== 1 || !in_array($event['kind'],array('sale','return'),true) || $event['provider'] !== 'orangedata' || !in_array($event['issuer'],array('odoo','opencart'),true) || $event['currency'] !== 'RUB' || !in_array($event['environment'],array('production','test'),true)) throw new RuntimeException('Unsupported receipt');
        $positions = $event['content']['positions'];
        if ($event['content']['type'] !== ($event['kind']==='sale' ? 1 : 2) || !$positions || count($positions) > 1000 || count($positions) !== count($event['source_keys'])) throw new RuntimeException('Missing position mapping');
        if ($event['kind']==='return') {
            if ($event['issuer']!=='odoo' || empty($event['sale_document_id']) || !is_string($event['sale_document_id']) ||
                !isset($event['sale_position_refs']) || !is_array($event['sale_position_refs']) || count($event['sale_position_refs'])!==count($positions) ||
                count(array_unique($event['sale_position_refs']))!==count($positions)) throw new RuntimeException('Invalid original return positions');
            foreach ($event['sale_position_refs'] as $ref) if (!is_string($ref) || !preg_match('/^(km:[a-f0-9]{40}|pos:[0-9]+)$/',$ref)) throw new RuntimeException('Invalid original position reference');
        }
        $codes=array(); $total=0;
        foreach ($positions as $i=>$p) {
            if (!is_numeric($p['price']) || !is_numeric($p['quantity']) || $p['price'] < 0 || $p['quantity'] <= 0) throw new RuntimeException('Invalid fiscal quantities');
            $key=$event['source_keys'][$i];
            if (!is_string($key) || !$key || strlen($key)>100) throw new RuntimeException('Invalid source key');
            $total += (int)round($p['price']*$p['quantity']*100);
            if (!empty($p['itemCode'])) {
                if ($p['quantity'] != 1 || isset($codes[$p['itemCode']]) || strpos($key,'product:') !== 0) throw new RuntimeException('Duplicate or misplaced marking code');
                $codes[$p['itemCode']]=true;
            }
        }
        $paid=0;
        foreach ($event['content']['checkClose']['payments'] as $payment) $paid += (int)round($payment['amount']*100);
        if (!is_int($event['amount_minor']) || $event['amount_minor']!==$total || $paid!==$total) throw new RuntimeException('Receipt amount mismatch');
        if ($status !== null && ((string)($status['fp'] ?? '') !== $event['fp'] || !self::contains($event['content'], $status['content'] ?? array()))) throw new RuntimeException('Provider confirmation differs from receipt');
    }
    private static function contains($expected, $actual) {
        if (!is_array($expected)) return $expected == $actual;
        if (!is_array($actual)) return false;
        foreach ($expected as $key=>$value) if (!array_key_exists($key,$actual) || !self::contains($value,$actual[$key])) return false;
        if (array_keys($expected) === range(0,count($expected)-1) && count($expected)!==count($actual)) return false;
        return true;
    }
    public function localEvent($orderId, $documentId, array $status) {
        $attempt = $this->attempt($documentId);
        if (!$attempt) throw new RuntimeException('Confirmed receipt has no immutable attempt mapping');
        $document=json_decode($attempt['payload'],true); $meta=json_decode($attempt['metadata'],true);
        $event=array_merge($meta,array('version'=>1,'issuer'=>'opencart','kind'=>'sale','provider'=>'orangedata',
            'store_key'=>$this->setting('store_key','main'),'order_id'=>(int)$orderId,'document_id'=>$documentId,
            'fp'=>(string)$status['fp'],'currency'=>'RUB','content'=>$document['content'],'source_keys'=>json_decode($attempt['source_keys'],true)));
        $event['amount_minor']=0;
        foreach ($event['content']['positions'] as $p) $event['amount_minor']+=(int)round($p['price']*$p['quantity']*100);
        $event['event_id']=hash('sha256',implode('|',array($event['store_key'],$event['environment'],$event['inn'],$documentId)));
        return $event;
    }
    /** Caller has verified provider status outside this transaction. */
    public function storeReceipt(array $event, array $status, $incoming) {
        self::validate($event,$status);
        if ($event['kind']==='return') return $this->storeReturnReceipt($event,$status,$incoming);
        $orderId=$event['order_id'];
        if ($this->issuer($orderId)!==$event['issuer']) throw new RuntimeException('Receipt issuer conflicts with order ownership');
        $attempt=$this->attempt($event['document_id']);
        if (!$attempt || json_decode($attempt['source_keys'],true)!==$event['source_keys'] || json_decode($attempt['payload'],true)['content']!=$event['content']) throw new RuntimeException('Receipt does not match reserved attempt');
        $key=implode('|',array($event['store_key'],$event['environment'],$event['inn'],$event['document_id']));
        $old=$this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_event` WHERE event_id=" . $this->q($event['event_id']) . " OR receipt_key=" . $this->q($key));
        if ($old->num_rows) {
            if ($old->num_rows!==1 || json_decode($old->row['payload'],true)!=$event) throw new RuntimeException('Receipt identity conflict');
            return;
        }
        $this->db->query('START TRANSACTION');
        try {
            require_once __DIR__ . '/OrangeDataRepository.php';
            $repo=new OrangeDataRepository($this->db);
            $repo->recordReceipt(array('order_id'=>$orderId,'document_id'=>$event['document_id'],'kind'=>'sale','fiscalized'=>1,'fp'=>$event['fp'],
                'document_number'=>$status['documentNumber'] ?? '', 'amount'=>$event['amount_minor']/100,'payment_type'=>$event['content']['checkClose']['payments'][0]['type']));
            foreach ($event['content']['positions'] as $i=>$position) {
                if (empty($position['itemCode'])) continue;
                $source=$event['source_keys'][$i]; $productId=(int)substr($source,8);
                $product=$this->db->query("SELECT product_id,quantity FROM `" . DB_PREFIX . "order_product` WHERE order_id=" . (int)$orderId . " AND order_product_id=" . $productId)->row;
                if (!$product) throw new RuntimeException('Receipt references another order product');
                $reserved=$this->db->query("SELECT document_id FROM `" . DB_PREFIX . "fiscal_bridge_reservation` WHERE code_hash=" . $this->q(hash('sha256',$position['itemCode'])) . " FOR UPDATE")->row;
                if (!$reserved || $reserved['document_id']!==$event['document_id'])
                    throw new RuntimeException('Маркировочный код не закреплён за этим чеком. Проверьте историю продажи и возврата.');
                $rows=$this->db->query("SELECT * FROM `" . DB_PREFIX . "order_marking_code` WHERE order_product_id=" . $productId . " ORDER BY unit_index FOR UPDATE")->rows;
                $match=null; $index=0;
                foreach ($rows as $row) {
                    $index=max($index,(int)$row['unit_index']+1);
                    if ($row['km_raw']===$position['itemCode']) $match=$row;
                }
                if ($match && $match['fiscalized'] && $match['document_id']!==$event['document_id']) throw new RuntimeException('Marking code is already fiscalized');
                if ($match) {
                    $this->db->query("UPDATE `" . DB_PREFIX . "order_marking_code` SET fiscalized=1,document_id=" . $this->q($event['document_id']) . ",date_modified=NOW() WHERE marking_code_id=" . (int)$match['marking_code_id']);
                } else {
                    if (count($rows)>=(int)$product['quantity']) throw new RuntimeException('Existing scans conflict with imported receipt');
                    $this->db->query("INSERT INTO `" . DB_PREFIX . "order_marking_code` SET order_id=" . (int)$orderId . ",order_product_id=" . $productId . ",product_id=" . (int)$product['product_id'] . ",unit_index=" . $index . ",km_raw=" . $this->q($position['itemCode']) . ",km_base64=" . $this->q(base64_encode($position['itemCode'])) . ",document_id=" . $this->q($event['document_id']) . ",fiscalized=1,tag1265=" . $this->q($position['industryAttribute']['value'] ?? '') . ",date_added=NOW(),date_modified=NOW()");
                }
            }
            $this->db->query("INSERT INTO `" . DB_PREFIX . "fiscal_bridge_event` SET event_id=" . $this->q($event['event_id']) . ",receipt_key=" . $this->q($key) . ",order_id=" . (int)$orderId . ",issuer=" . $this->q($event['issuer']) . ",payload=" . $this->q(self::json($event)) . ",state=" . $this->q($incoming?'done':'pending') . ",next_attempt=NOW(),created_at=NOW()");
            $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_attempt` SET state='confirmed' WHERE document_id=" . $this->q($event['document_id']));
            $this->db->query('COMMIT');
        } catch (Throwable $e) { $this->db->query('ROLLBACK'); throw $e; }
    }

    /** Store only the exact confirmed Odoo return positions, preserving the sale's code rows. */
    private function storeReturnReceipt(array $event, array $status, $incoming) {
        if (!$incoming || $event['issuer']!=='odoo') throw new RuntimeException('Only Odoo return feedback is supported');
        $orderId=(int)$event['order_id'];
        if ($this->issuer($orderId)!=='odoo') throw new RuntimeException('OpenCart owns this order');
        $key=implode('|',array($event['store_key'],$event['environment'],$event['inn'],$event['document_id']));
        $old=$this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_event` WHERE event_id=" . $this->q($event['event_id']) . " OR receipt_key=" . $this->q($key));
        if ($old->num_rows) {
            if ($old->num_rows!==1 || json_decode($old->row['payload'],true)!==$event) throw new RuntimeException('Return receipt identity conflict');
            return;
        }
        $saleKey=implode('|',array($event['store_key'],$event['environment'],$event['inn'],$event['sale_document_id']));
        $saleRow=$this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_event` WHERE receipt_key=" . $this->q($saleKey) . " AND order_id=" . $orderId);
        $registered=$this->db->query("SELECT * FROM `" . DB_PREFIX . "order_fiscal_receipt` WHERE order_id=" . $orderId . " AND document_id=" . $this->q($event['sale_document_id']) . " AND kind='sale' AND fiscalized=1");
        if (!$saleRow->num_rows || !$registered->num_rows) throw new RuntimeException('Original sale receipt is not synchronized');
        $sale=json_decode($saleRow->row['payload'],true);
        if (!$sale || $sale['kind']!=='sale' || $sale['issuer']!=='odoo' || count($sale['content']['positions'])!==count($sale['source_keys'])) throw new RuntimeException('Invalid original sale mapping');
        $originals=array();
        foreach ($sale['content']['positions'] as $index=>$position) {
            $ref=!empty($position['itemCode']) ? 'km:' . sha1($position['itemCode']) : 'pos:' . $index;
            if (isset($originals[$ref])) throw new RuntimeException('Duplicate original marking code');
            $originals[$ref]=array('position'=>$position,'source_key'=>$sale['source_keys'][$index]);
        }
        $this->db->query('START TRANSACTION');
        try {
            require_once __DIR__ . '/OrangeDataRepository.php';
            $repo=new OrangeDataRepository($this->db);
            $used=array();
            foreach ($repo->getReturnCodes($orderId) as $row) {
                if ($row['sale_document_id']===$event['sale_document_id'] && ((int)$row['fiscalized'] || $row['document_id']!==''))
                    $used[$row['pos_ref']]=($used[$row['pos_ref']] ?? 0)+(float)$row['quantity'];
            }
            $items=array();
            foreach ($event['content']['positions'] as $index=>$position) {
                $ref=$event['sale_position_refs'][$index];
                if (!isset($originals[$ref]) || $event['source_keys'][$index]!==$originals[$ref]['source_key']) throw new RuntimeException('Return source position does not match sale');
                $original=$originals[$ref]['position'];
                $quantity=(float)$position['quantity'];
                if (abs($quantity-round($quantity,3))>0.0000001 || $quantity+(float)($used[$ref] ?? 0)>(float)$original['quantity']+0.0000001 ||
                    (float)$position['price']!==(float)$original['price'] ||
                    (string)($position['itemCode'] ?? '')!==(string)($original['itemCode'] ?? '') ||
                    (!empty($original['itemCode']) && $quantity!=1)) throw new RuntimeException('Return exceeds or changes original sale position');
                foreach (array('tax','paymentSubjectType','paymentMethodType') as $field)
                    if (($position[$field] ?? null)!==($original[$field] ?? null)) throw new RuntimeException('Return fiscal attributes differ from original sale');
                if (!empty($original['itemCode']) && (int)($position['plannedStatus'] ?? 0)!==3)
                    throw new RuntimeException('Returned marking code has wrong planned status');
                $items[]=array('order_id'=>$orderId,'sale_document_id'=>$event['sale_document_id'],
                    'pos_ref'=>$ref,'item_code'=>$position['itemCode'] ?? '',
                    'text'=>$position['text'],'price'=>$position['price'],'quantity'=>$quantity);
            }
            $leg=$repo->getNextReturnLeg($orderId);
            foreach ($items as $item) $repo->saveReturnItem(array('return_leg'=>$leg)+$item);
            $repo->markReturnFiscalized($orderId,$leg,$event['document_id'],$event['fp']);
            $repo->recordReceipt(array('order_id'=>$orderId,'document_id'=>$event['document_id'],
                'kind'=>'return','return_leg'=>$leg,'fiscalized'=>1,'fp'=>$event['fp'],
                'document_number'=>$status['documentNumber'] ?? '',
                'amount'=>$event['amount_minor']/100,
                'payment_type'=>$event['content']['checkClose']['payments'][0]['type']));
            $this->db->query("INSERT INTO `" . DB_PREFIX . "fiscal_bridge_event` SET event_id=" . $this->q($event['event_id']) . ",receipt_key=" . $this->q($key) . ",order_id=" . $orderId . ",issuer='odoo',payload=" . $this->q(self::json($event)) . ",state='done',next_attempt=NOW(),created_at=NOW()");
            foreach ($items as $item) {
                if ($item['item_code']!=='') $this->releaseCodeReservation($item['item_code'],$event['sale_document_id']);
            }
            $this->db->query('COMMIT');
        } catch (Throwable $e) { $this->db->query('ROLLBACK'); throw $e; }
    }

    /** Odoo-owned orders may have several sale invoices; show local return history without assuming one sale receipt. */
    public function returnHistory($orderId) {
        $rows=$this->db->query("SELECT return_leg,document_id,fp FROM `" . DB_PREFIX . "order_fiscal_receipt` WHERE order_id=" . (int)$orderId . " AND kind='return' AND fiscalized=1 ORDER BY return_leg")->rows;
        $legs=array();
        foreach ($rows as $row) $legs[(int)$row['return_leg']]=array('document_id'=>$row['document_id'],'fp'=>$row['fp'],'pending'=>false);
        $positions=$this->db->query("SELECT sale_document_id,document_id,text,price,quantity,item_code FROM `" . DB_PREFIX . "order_return_code` WHERE order_id=" . (int)$orderId . " AND fiscalized=1 ORDER BY return_leg,return_code_id")->rows;
        return array('ok'=>true,'message'=>'','sale_document_id'=>'','positions'=>$positions,'legs'=>$legs);
    }

    /** Validate the Odoo-confirmed refund against locally synchronized evidence. */
    private function refundPayment(array $event) {
        foreach (array('event_id','store_key','document_id','fp','gateway_reference','refund_key','environment') as $field)
            if (empty($event[$field]) || !is_string($event[$field]) || strlen($event[$field])>160) throw new RuntimeException('Invalid refund identity');
        if (($event['version'] ?? null)!==1 || ($event['kind'] ?? '')!=='refund_confirmed' || ($event['issuer'] ?? '')!=='odoo' ||
            !preg_match('/^[a-f0-9]{64}$/',$event['event_id']) || !isset($event['order_id']) || !is_int($event['order_id']) || $event['order_id']<=0 ||
            !isset($event['amount_minor']) || !is_int($event['amount_minor']) || $event['amount_minor']<=0 ||
            !in_array($event['environment'],array('test','production'),true)) throw new RuntimeException('Invalid refund event');
        $orderId=$event['order_id'];
        if ($event['store_key']!==$this->setting('store_key','main')) throw new RuntimeException('Unknown store');
        if ($this->issuer($orderId)!=='odoo') throw new RuntimeException('OpenCart owns this order');
        $environment=$this->config && $this->config->get('payment_alfabank_mode')==='test' ? 'test' : 'production';
        if ($event['environment']!==$environment) throw new RuntimeException('Wrong bank environment');
        $receipt=$this->db->query("SELECT fiscal_receipt_id,amount FROM `" . DB_PREFIX . "order_fiscal_receipt` WHERE order_id=" . $orderId . " AND document_id=" . $this->q($event['document_id']) . " AND fp=" . $this->q($event['fp']) . " AND kind='return' AND fiscalized=1");
        $payment=$this->db->query("SELECT * FROM `" . DB_PREFIX . "alfabank_order` WHERE order_id=" . $orderId . " AND gateway_order_reference=" . $this->q($event['gateway_reference']));
        if ($receipt->num_rows!==1 || $payment->num_rows!==1 || (int)round((float)$receipt->row['amount']*100)!==$event['amount_minor'])
            throw new RuntimeException('Return receipt or original bank payment is missing or differs in amount');
        return $payment->row;
    }

    /** Acknowledgment means durable inbox storage; the worker applies order status. */
    public function acceptRefundEvent(array $event) {
        $this->ensureRefundSchema();
        $payment=$this->refundPayment($event);
        $old=$this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_refund_event` WHERE event_id=" . $this->q($event['event_id']) . " OR refund_key=" . $this->q($event['refund_key']));
        if ($old->num_rows) {
            if ($old->num_rows!==1 || json_decode($old->row['payload'],true)!==$event) throw new RuntimeException('Refund identity conflict');
            return array('ok'=>true,'event_id'=>$event['event_id'],'state'=>$old->row['state']);
        }
        $this->confirmedRefundTotal($event,$payment);
        $this->db->query("INSERT INTO `" . DB_PREFIX . "fiscal_bridge_refund_event` SET event_id=" . $this->q($event['event_id']) . ",refund_key=" . $this->q($event['refund_key']) . ",order_id=" . $event['order_id'] . ",payload=" . $this->q(self::json($event)) . ",state='pending',next_attempt=NOW(),created_at=NOW()");
        return array('ok'=>true,'event_id'=>$event['event_id'],'state'=>'pending');
    }

    private static function bankMinor($value) {
        if (!is_numeric($value) || !is_finite((float)$value) || (float)$value<0 || (float)$value!==(float)(int)$value)
            throw new RuntimeException('Invalid bank amount');
        return (int)$value;
    }

    /** All inbox events are confirmed by Odoo; include pending rows for safe replay. */
    private function confirmedRefundTotal(array $event, array $payment) {
        $amount=self::bankMinor($payment['order_amount']);
        $captured=self::bankMinor($payment['order_amount_deposited']);
        if ($captured<=0 || $captured>$amount) throw new RuntimeException('Original captured payment is not confirmed');
        $rows=$this->db->query("SELECT payload FROM `" . DB_PREFIX . "fiscal_bridge_refund_event` WHERE order_id=" . $event['order_id'])->rows;
        $events=array(); $included=false;
        foreach ($rows as $row) {
            $stored=json_decode($row['payload'],true);
            if (!is_array($stored)) throw new RuntimeException('Invalid stored refund event');
            if (($stored['gateway_reference'] ?? '')!==$event['gateway_reference']) continue;
            $this->refundPayment($stored);
            if ($stored['event_id']===$event['event_id']) {
                if ($stored!==$event) throw new RuntimeException('Refund identity conflict');
                $included=true;
            }
            $events[]=$stored;
        }
        if (!$included) $events[]=$event;
        $total=0; $documents=array(); $keys=array();
        foreach ($events as $confirmed) {
            if (isset($documents[$confirmed['document_id']]) || isset($keys[$confirmed['refund_key']]))
                throw new RuntimeException('Return receipt or refund has already been allocated');
            $documents[$confirmed['document_id']]=true; $keys[$confirmed['refund_key']]=true;
            if ($confirmed['amount_minor']>$captured-$total) throw new RuntimeException('Confirmed refunds exceed the captured payment');
            $total+=$confirmed['amount_minor'];
        }
        if (self::bankMinor($payment['order_amount_refunded'])>$total)
            throw new RuntimeException('Local refunded total exceeds Odoo confirmations');
        return array($captured,$total);
    }

    public function processRefundEvents() {
        $this->ensureRefundSchema();
        $done=0;
        $rows=$this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_refund_event` WHERE state='pending' AND next_attempt<=NOW() ORDER BY created_at LIMIT 30")->rows;
        foreach ($rows as $row) {
            $event=json_decode($row['payload'],true);
            $orderId=(int)$row['order_id'];
            try {
                $this->lock($orderId);
                try {
                    $payment=$this->refundPayment($event);
                    list($captured,$refunded)=$this->confirmedRefundTotal($event,$payment);
                    require_once __DIR__ . '/../alfabank/AlfabankRefundStatus.php';
                    $statusId=AlfabankRefundStatus::resolve($this->config,$captured,$refunded);
                    if (!$statusId) throw new RuntimeException('Configure partial and full refund order statuses');
                    // alfabank_order is MyISAM. Write the confirmed absolute total first; replay repairs any later InnoDB rollback.
                    $this->db->query("UPDATE `" . DB_PREFIX . "alfabank_order` SET order_amount_refunded=GREATEST(order_amount_refunded," . $refunded . "),status_deposited=4,status_refunded=1,status_reversed=0,date_updated=NOW() WHERE gateway_order_id=" . (int)$payment['gateway_order_id']);
                    $this->db->query('START TRANSACTION');
                    try {
                        $current=$this->db->query("SELECT state FROM `" . DB_PREFIX . "fiscal_bridge_refund_event` WHERE event_id=" . $this->q($event['event_id']) . " FOR UPDATE")->row;
                        if (!$current || $current['state']!=='pending') { $this->db->query('COMMIT'); continue; }
                        $order=$this->db->query("SELECT order_status_id FROM `" . DB_PREFIX . "order` WHERE order_id=" . $orderId . " FOR UPDATE")->row;
                        if (!$order) throw new RuntimeException('Order is missing');
                        if ((int)$order['order_status_id']!==(int)$statusId) {
                            $this->db->query("UPDATE `" . DB_PREFIX . "order` SET order_status_id=" . (int)$statusId . ",date_modified=NOW() WHERE order_id=" . $orderId);
                            $this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET order_id=" . $orderId . ",order_status_id=" . (int)$statusId . ",notify=0,comment=" . $this->q('Odoo confirmed AlfaBank refund ' . $event['refund_key']) . ",date_added=NOW()");
                        }
                        $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_refund_event` SET state='done',last_error='' WHERE event_id=" . $this->q($event['event_id']));
                        $this->db->query('COMMIT');
                        $done++;
                    } catch (Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
                } finally { $this->unlock($orderId); }
            } catch (Throwable $error) {
                $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_refund_event` SET attempts=attempts+1,last_error=" . $this->q(substr($error->getMessage(),0,2000)) . ",next_attempt=DATE_ADD(NOW(),INTERVAL LEAST(3600,30*POW(2,LEAST(attempts,7))) SECOND) WHERE event_id=" . $this->q($row['event_id']) . " AND state='pending'");
            }
        }
        return $done;
    }
    public function pendingEvents() {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "fiscal_bridge_event` WHERE issuer='opencart' AND state='pending' AND next_attempt<=NOW() ORDER BY next_attempt LIMIT 50")->rows;
    }
    public function delivered($eventId) {
        $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_event` SET state='done',last_error='' WHERE event_id=" . $this->q($eventId));
    }
    public function failed($eventId, $message) {
        $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_event` SET attempts=attempts+1,last_error=" . $this->q(substr($message,0,2000)) . ",next_attempt=DATE_ADD(NOW(),INTERVAL LEAST(3600,30*POW(2,LEAST(attempts,7))) SECOND) WHERE event_id=" . $this->q($eventId));
    }
    public function reportOrder($orderId, $error) {
        $this->ensureOrder($orderId);
        $this->db->query("UPDATE `" . DB_PREFIX . "fiscal_bridge_order` SET last_error=" . $this->q(substr($error,0,2000)) . ",checked_at=NOW() WHERE order_id=" . (int)$orderId);
    }
}
