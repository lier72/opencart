<?php
/** Isolated MySQL integration test. Never connects to an application database. */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
define('DB_PREFIX', 'bridge_test_');
require_once __DIR__ . '/../system/library/orangedata/FiscalBridge.php';
require_once __DIR__ . '/../system/library/orangedata/OrangeDataRepository.php';
class BridgeTestDb {
    public $connection;
    public $failOnQuery;
    public function __construct() {
        $this->connection=new mysqli('localhost','root','');
        $this->connection->query('CREATE DATABASE IF NOT EXISTS codex_fiscal_bridge_test');
        $this->connection->select_db('codex_fiscal_bridge_test');
        $this->connection->set_charset('utf8mb4');
    }
    public function query($sql) {
        // COMPACT enforces the legacy 767-byte InnoDB index limit even on
        // servers whose default row format permits larger indexes.
        if (strpos($sql, 'CREATE TABLE IF NOT EXISTS `bridge_test_fiscal_bridge_event`') === 0) {
            $sql .= ' ROW_FORMAT=COMPACT';
        }
        if ($sql===$this->failOnQuery) {
            $this->failOnQuery=null;
            throw new RuntimeException('Injected transaction failure');
        }
        $r=$this->connection->query($sql);
        if (!is_object($r)) return true;
        $rows=$r->fetch_all(MYSQLI_ASSOC);
        return (object)array('num_rows'=>count($rows),'row'=>$rows ? $rows[0]:array(),'rows'=>$rows);
    }
    public function escape($v) { return $this->connection->real_escape_string((string)$v); }
}
function check($value,$message) { if (!$value) throw new RuntimeException($message); }
$db=new BridgeTestDb();
// All destructive setup is confined to our dedicated database and prefix.
foreach ($db->query("SELECT table_name AS name FROM information_schema.tables WHERE table_schema='codex_fiscal_bridge_test' AND table_name LIKE 'bridge_test_%'")->rows as $row) $db->query('DROP TABLE `'.$row['name'].'`');
$db->query('CREATE TABLE bridge_test_order (order_id int PRIMARY KEY,date_added datetime,currency_code varchar(3),total decimal(15,2),order_status_id int DEFAULT 0,date_modified datetime NULL) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_order_product (order_product_id int PRIMARY KEY,order_id int,product_id int,quantity int,price decimal(15,2)) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_order_voucher (order_voucher_id int PRIMARY KEY,order_id int,amount decimal(15,2)) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_order_option (order_id int,order_product_id int,product_option_id int,product_option_value_id int) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_product_option (product_option_id int,required int) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_odoo_product_variant_map (opencart_product_id int,opencart_product_option_id int,odoo_product_id int) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_order_total (order_total_id int,order_id int,code varchar(32),title varchar(100),value decimal(15,2),sort_order int) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_odoo_order_total_map (id int,opencart_total_code varchar(32),is_active int,priority int,odoo_product_id int,title_include_pattern varchar(100),title_exclude_pattern varchar(100)) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_api (api_id int PRIMARY KEY,username varchar(64),`key` varchar(255),status int) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_api_ip (api_id int,ip varchar(64)) ENGINE=InnoDB');
$db->query('CREATE TABLE bridge_test_alfabank_order (gateway_order_id int PRIMARY KEY,order_id int,gateway_order_reference varchar(100),order_amount decimal(15,4),order_amount_deposited decimal(15,4),order_amount_refunded decimal(15,4) DEFAULT 0,status_deposited tinyint DEFAULT 2,status_refunded tinyint DEFAULT 0,status_reversed tinyint DEFAULT 0,date_updated datetime NULL) ENGINE=MyISAM');
(new OrangeDataRepository($db))->install();
check(strtolower($db->query("SHOW TABLE STATUS LIKE 'bridge_test_fiscal_bridge_event'")->row['Row_format'])==='compact','legacy index-limit test did not use COMPACT');
// Full identities must remain unique beyond character 191, including UTF-8.
// These components have the maximum byte lengths accepted by validate().
$keyPrefix=str_repeat('К',80).'|production|'.str_repeat('7',160).'|'.str_repeat('d',159);
$keyA=$keyPrefix.'A';$keyB=$keyPrefix.'B';
$db->query('START TRANSACTION');
try {
    foreach (array('1'=>$keyA,'2'=>$keyB) as $id=>$key) {
        $db->query("INSERT INTO bridge_test_fiscal_bridge_event SET event_id='".str_repeat((string)$id,64)."',receipt_key='".$db->escape($key)."',order_id=1,issuer='odoo',payload='{}',next_attempt=NOW(),created_at=NOW()");
    }
    check($db->query("SELECT receipt_key FROM bridge_test_fiscal_bridge_event WHERE event_id='".str_repeat('1',64)."'")->row['receipt_key']===$keyA,'receipt identity was changed or truncated');
    try {
        $db->query("INSERT INTO bridge_test_fiscal_bridge_event SET event_id='".str_repeat('3',64)."',receipt_key='".$db->escape($keyA)."',order_id=1,issuer='odoo',payload='{}',next_attempt=NOW(),created_at=NOW()");
        throw new LogicException('duplicate receipt identity accepted');
    } catch (mysqli_sql_exception $expected) {
        check($expected->getCode()===1062,'unexpected duplicate-key failure');
    }
} finally { $db->query('ROLLBACK'); }
$bridge=new FiscalBridge($db);
check(!$db->query("SHOW TABLES LIKE 'bridge_test_fiscal_bridge_code'")->num_rows,'redundant code index was created');
$db->query("INSERT INTO bridge_test_api VALUES (1,'Default','shared-api-key',1)");
$db->query("INSERT INTO bridge_test_api_ip VALUES (1,'127.0.0.1')");
check($bridge->apiSecret('Default','127.0.0.1')==='shared-api-key','existing API key not available for signed bridge request');
try {$bridge->apiSecret('Default','192.0.2.1');throw new LogicException('unlisted IP accepted');} catch (RuntimeException $expected) {}
putenv('UNIQSPORT_BRIDGE_SINCE=2026-12-01');
$db->query("INSERT INTO bridge_test_order (order_id,date_added,currency_code,total) VALUES (7,'2026-12-03','RUB',200),(8,'2026-12-03','RUB',100),(10,'2026-12-03','RUB',100)");
$db->query('INSERT INTO bridge_test_order_product VALUES (11,7,21,2,100),(12,8,21,1,100),(13,10,21,1,100)');
$db->query('INSERT INTO bridge_test_odoo_product_variant_map VALUES (21,-1,101)');
$bridge->captureLine(7,'product:11',301);
list($snapshot,$revision)=$bridge->offer(7,201);
$bridge->lock(7);
try { check($bridge->claim(7,$revision,201)['issuer']==='odoo','claim failed'); }
finally { $bridge->unlock(7); }
$doc=array('id'=>'test-invoice-1','content'=>array('type'=>1,'positions'=>array(array('text'=>'Shoe','quantity'=>1,'price'=>100,'itemCode'=>"CODE\x1dONE",'tax'=>6,'paymentSubjectType'=>33,'paymentMethodType'=>4)), 'checkClose'=>array('payments'=>array(array('type'=>14,'amount'=>100)),'taxationSystem'=>1)));
$provider=new class { public function getDocumentStatus($id) { return array('http_code'=>202,'body'=>array()); } };
$bridge->reserveOdoo(7,$doc,array('product:11'),$provider);
$event=array('version'=>1,'event_id'=>str_repeat('a',64),'issuer'=>'odoo','provider'=>'orangedata','kind'=>'sale','environment'=>'test','inn'=>'7701234567',
    'store_key'=>'main','order_id'=>7,'document_id'=>$doc['id'],'fp'=>'123','currency'=>'RUB','amount_minor'=>10000,'source_keys'=>array('product:11'),'content'=>$doc['content']);
$status=array('fp'=>'123','content'=>$doc['content']);
$bridge->storeReceipt($event,$status,true);
$bridge->storeReceipt($event,$status,true); // lost acknowledgment
check((int)$db->query('SELECT COUNT(*) n FROM bridge_test_order_fiscal_receipt')->row['n']===1,'duplicate receipt');
check((int)$db->query('SELECT COUNT(*) n FROM bridge_test_order_marking_code WHERE fiscalized=1')->row['n']===1,'wrong code count');
check((int)$db->query('SELECT COUNT(*) n FROM bridge_test_fiscal_bridge_event')->row['n']===1,'duplicate inbox');
$blocked=$doc;$blocked['id']='blocked-before-return';
try {$bridge->reserve(8,'opencart',$blocked,array('product:12'));throw new LogicException('sold code reused before return');}
catch (RuntimeException $expected) { check(strpos($expected->getMessage(),'Маркировочный код')!==false,'duplicate code did not report a business error'); }
$returnContent=array('type'=>2,'positions'=>array(array('text'=>'Shoe','quantity'=>1,'price'=>100,'itemCode'=>"CODE\x1dONE",
    'tax'=>6,'paymentSubjectType'=>33,'paymentMethodType'=>4,'plannedStatus'=>3)),
    'checkClose'=>array('payments'=>array(array('type'=>14,'amount'=>100))));
$returnEvent=$event;
$returnEvent['event_id']=str_repeat('c',64);$returnEvent['document_id']='odoo-return-7';$returnEvent['kind']='return';
$returnEvent['sale_document_id']=$doc['id'];$returnEvent['sale_position_refs']=array('km:' . sha1("CODE\x1dONE"));
$returnEvent['content']=$returnContent;
$bridge->storeReceipt($returnEvent,array('fp'=>'123','content'=>$returnContent),true);
$bridge->storeReceipt($returnEvent,array('fp'=>'123','content'=>$returnContent),true);
check((int)$db->query("SELECT COUNT(*) n FROM bridge_test_order_return_code WHERE document_id='odoo-return-7' AND fiscalized=1")->row['n']===1,'return receipt was duplicated');
check($bridge->returnHistory(7)['positions'][0]['item_code']==="CODE\x1dONE",'return history lost the exact marking code');
check((int)$db->query("SELECT COUNT(*) n FROM bridge_test_order_marking_code WHERE document_id='test-invoice-1' AND fiscalized=1")->row['n']===1,'sale marking was changed by return');
$codeHash=hash('sha256',"CODE\x1dONE");
check(!$db->query("SELECT * FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->num_rows,'confirmed return did not release the code');
$duplicateReturn=$returnEvent;$duplicateReturn['event_id']=str_repeat('d',64);$duplicateReturn['document_id']='odoo-return-8';
try {$bridge->storeReceipt($duplicateReturn,array('fp'=>'123','content'=>$returnContent),true);throw new LogicException('same code returned twice');} catch (RuntimeException $expected) {}
check((int)$db->query("SELECT COUNT(*) n FROM bridge_test_order_fiscal_receipt WHERE document_id='odoo-return-8'")->row['n']===0,'duplicate return receipt survived rollback');
$db->query("INSERT INTO bridge_test_alfabank_order (gateway_order_id,order_id,gateway_order_reference,order_amount,order_amount_deposited,order_amount_refunded) VALUES (1,7,'gateway-7',10000,10000,0)");
$config=new class { public function get($key) { return $key==='payment_alfabank_mode' ? 'test' : null; } };
$refundBridge=new FiscalBridge($db,$config);
$refund=array('version'=>1,'kind'=>'refund_confirmed','issuer'=>'odoo','event_id'=>str_repeat('e',64),
    'store_key'=>'main','order_id'=>7,'document_id'=>'odoo-return-7','fp'=>'123',
    'gateway_reference'=>'gateway-7','refund_key'=>'refund-7','amount_minor'=>10000,'environment'=>'test');
check($refundBridge->acceptRefundEvent($refund)['state']==='pending','refund inbox not persisted');
check($refundBridge->acceptRefundEvent($refund)['state']==='pending','duplicate refund changed inbox');
check((int)$db->query('SELECT COUNT(*) n FROM bridge_test_fiscal_bridge_refund_event')->row['n']===1,'refund event duplicated');
$statusStub=new class($db,$config) extends FiscalBridge {
    protected function bankStatus($reference) { throw new LogicException('Odoo refund must never query the bank'); }
};
check($statusStub->processRefundEvents()===0,'missing history table should keep the refund pending');
check((int)$db->query("SELECT order_amount_refunded FROM bridge_test_alfabank_order WHERE gateway_order_id=1")->row['order_amount_refunded']===10000,'bank total should be repaired before InnoDB retry');
check((int)$db->query('SELECT order_status_id FROM bridge_test_order WHERE order_id=7')->row['order_status_id']===0,'order status survived an InnoDB rollback');
$db->query('CREATE TABLE bridge_test_order_history (order_history_id int AUTO_INCREMENT PRIMARY KEY,order_id int,order_status_id int,notify tinyint,comment text,date_added datetime) ENGINE=InnoDB');
$db->query("UPDATE bridge_test_fiscal_bridge_refund_event SET next_attempt=NOW() WHERE event_id='".str_repeat('e',64)."'");
check($statusStub->processRefundEvents()===1,'confirmed bank refund was not applied after retry');
check($statusStub->processRefundEvents()===0,'completed bank feedback was reprocessed');
check((int)$db->query('SELECT order_status_id FROM bridge_test_order WHERE order_id=7')->row['order_status_id']===13,'full refund order status missing');
check((int)$db->query('SELECT COUNT(*) n FROM bridge_test_order_history')->row['n']===1,'refund history duplicated');
// Confirmations are authoritative only for the owning Odoo issuer and matching receipt/payment.
$bad=$refund;$bad['event_id']=str_repeat('1',64);$bad['refund_key']='second-key-same-receipt';
try {$refundBridge->acceptRefundEvent($bad);throw new LogicException('same receipt allocated twice');} catch (RuntimeException $expected) {}
foreach (array('environment'=>'production','gateway_reference'=>'other-payment','amount_minor'=>9999,'store_key'=>'other-store','issuer'=>'opencart') as $field=>$value) {
    $bad=$refund;$bad['event_id']=str_repeat('2',64);$bad['refund_key']='invalid-refund';$bad[$field]=$value;
    try {$refundBridge->acceptRefundEvent($bad);throw new LogicException('invalid refund confirmation accepted');} catch (RuntimeException $expected) {}
}
// Two partial confirmations use absolute cumulative totals and survive replay/out-of-order delivery.
$db->query("INSERT INTO bridge_test_order (order_id,date_added,currency_code,total) VALUES (20,'2026-12-03','RUB',200)");
$db->query("INSERT INTO bridge_test_fiscal_bridge_order SET order_id=20,issuer='odoo',sale_order_id=220");
$db->query("INSERT INTO bridge_test_alfabank_order (gateway_order_id,order_id,gateway_order_reference,order_amount,order_amount_deposited,order_amount_refunded) VALUES (20,20,'gateway-20',20000,20000,0)");
$repo=new OrangeDataRepository($db);
foreach (array('partial-a'=>60,'partial-b'=>140,'excess'=>1) as $document=>$amount) {
    $repo->recordReceipt(array('order_id'=>20,'document_id'=>$document,'kind'=>'return','return_leg'=>1,
        'fiscalized'=>1,'fp'=>'456','amount'=>$amount,'payment_type'=>14));
}
$partial=$refund;$partial['order_id']=20;$partial['gateway_reference']='gateway-20';$partial['fp']='456';
$partial['event_id']=str_repeat('3',64);$partial['document_id']='partial-a';$partial['refund_key']='partial-key-a';$partial['amount_minor']=6000;
$refundBridge->acceptRefundEvent($partial);
check($statusStub->processRefundEvents()===1,'partial confirmation was not applied');
check((int)$db->query('SELECT order_status_id FROM bridge_test_order WHERE order_id=20')->row['order_status_id']===8,'partial refund status missing');
check((int)$db->query('SELECT order_amount_refunded FROM bridge_test_alfabank_order WHERE gateway_order_id=20')->row['order_amount_refunded']===6000,'wrong partial refunded total');
check($refundBridge->acceptRefundEvent($partial)['state']==='done','lost acknowledgment changed completed event');
$rest=$partial;$rest['event_id']=str_repeat('4',64);$rest['document_id']='partial-b';$rest['refund_key']='partial-key-b';$rest['amount_minor']=14000;
$refundBridge->acceptRefundEvent($rest);
$over=$partial;$over['event_id']=str_repeat('5',64);$over['document_id']='excess';$over['refund_key']='excess-key';$over['amount_minor']=100;
try {$refundBridge->acceptRefundEvent($over);throw new LogicException('refunds exceeded original capture');} catch (RuntimeException $expected) {}
// Requeue the earlier event as a simulated rollback/lost acknowledgment; it must not add its amount again.
$db->query("UPDATE bridge_test_fiscal_bridge_refund_event SET state='pending',next_attempt=NOW() WHERE event_id='".$partial['event_id']."'");
check($statusStub->processRefundEvents()===2,'replayed and remaining confirmations were not applied');
check($statusStub->processRefundEvents()===0,'completed confirmations ran twice');
check((int)$db->query('SELECT order_amount_refunded FROM bridge_test_alfabank_order WHERE gateway_order_id=20')->row['order_amount_refunded']===20000,'cumulative refund counted an event twice');
check((int)$db->query('SELECT order_status_id FROM bridge_test_order WHERE order_id=20')->row['order_status_id']===13,'cumulative full refund status missing');
check((int)$db->query('SELECT COUNT(*) n FROM bridge_test_order_history WHERE order_id=20')->row['n']===2,'status history was duplicated');
// New confirmations on an OpenCart-owned order remain forbidden.
$db->query("UPDATE bridge_test_fiscal_bridge_order SET issuer='opencart' WHERE order_id=20");
try {$refundBridge->acceptRefundEvent($rest);throw new LogicException('OpenCart-owned refund accepted');} catch (RuntimeException $expected) {}
$changed=$event;$changed['fp']='999';
try {$bridge->storeReceipt($changed,array('fp'=>'999','content'=>$doc['content']),true);throw new LogicException('conflict accepted');} catch (RuntimeException $expected) {}
// Pending attempts reserve quantities and codes before a provider POST.
$second=$doc;$second['id']='test-invoice-2';$second['content']['positions'][0]['itemCode']="CODE\x1dTWO";
$bridge->reserveOdoo(7,$second,array('product:11'),$provider);
$third=$second;$third['id']='test-invoice-3';$third['content']['positions'][0]['itemCode']="CODE\x1dTHREE";
try {$bridge->reserveOdoo(7,$third,array('product:11'),$provider);throw new LogicException('over-allocation accepted');} catch (RuntimeException $expected) {}
// Receipt storage must roll back its bookkeeping when applying a code fails.
$db->query("INSERT INTO bridge_test_order_marking_code SET order_id=7,order_product_id=11,product_id=21,unit_index=1,km_raw='CONFLICT',date_added=NOW(),date_modified=NOW()");
$secondEvent=$event;$secondEvent['event_id']=str_repeat('b',64);$secondEvent['document_id']=$second['id'];$secondEvent['content']=$second['content'];
try {$bridge->storeReceipt($secondEvent,array('fp'=>'123','content'=>$second['content']),true);throw new LogicException('scan conflict accepted');} catch (RuntimeException $expected) {}
check((int)$db->query("SELECT COUNT(*) n FROM bridge_test_order_fiscal_receipt WHERE document_id='test-invoice-2'")->row['n']===0,'receipt write survived failed transaction');
check((int)$db->query("SELECT COUNT(*) n FROM bridge_test_fiscal_bridge_event WHERE event_id='".str_repeat('b',64)."'")->row['n']===0,'event write survived failed transaction');
$db->query("DELETE FROM bridge_test_order_marking_code WHERE km_raw='CONFLICT' AND fiscalized=0");
$bridge->storeReceipt($secondEvent,array('fp'=>'123','content'=>$second['content']),true);
$secondReturn=$returnEvent;
$secondReturn['event_id']=str_repeat('f',64);$secondReturn['document_id']='odoo-return-second-invoice';
$secondReturn['sale_document_id']=$second['id'];
$secondReturn['sale_position_refs']=array('km:' . sha1("CODE\x1dTWO"));
$secondReturn['content']['positions'][0]['itemCode']="CODE\x1dTWO";
$bridge->storeReceipt($secondReturn,array('fp'=>'123','content'=>$secondReturn['content']),true);
check(count($bridge->returnHistory(7)['positions'])===2,'partial invoices did not retain both return histories');
// Returned codes may be sold again on another order; active claims remain global.
foreach (array(30=>2,31=>1,32=>1) as $orderId=>$quantity) {
    $db->query("INSERT INTO bridge_test_order (order_id,date_added,currency_code,total) VALUES (".$orderId.",'2026-12-03','RUB',".($quantity*100).")");
    $db->query("INSERT INTO bridge_test_order_product VALUES (".$orderId.",".$orderId.",21,".$quantity.",100)");
    $bridge->captureLine($orderId,'product:'.$orderId,300+$orderId);
    list($resaleSnapshot,$resaleRevision)=$bridge->offer($orderId,200+$orderId);
    $bridge->claim($orderId,$resaleRevision,200+$orderId);
}
$busy=$doc;$busy['id']='pending-busy-31';$busy['content']['positions'][0]['itemCode']='BUSY-CODE';
$bridge->reserveOdoo(31,$busy,array('product:31'),$provider);
// Simulate a stale reservation from an already synchronized pre-upgrade return.
$db->query("INSERT INTO bridge_test_fiscal_bridge_reservation VALUES ('".$codeHash."','".$doc['id']."')");
$resale=$doc;$resale['id']='resale-30';
$resale['content']['positions'][]=$busy['content']['positions'][0];
$resale['content']['checkClose']['payments'][0]['amount']=200;
try {$bridge->reserveOdoo(30,$resale,array('product:30','product:30'),$provider);throw new LogicException('pending code reused');} catch (RuntimeException $expected) {}
check($db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->row['document_id']===$doc['id'],'stale reservation repair survived failed new reservation');
check(!$bridge->attempt($resale['id']),'failed multi-code attempt survived rollback');
$resale['content']['positions'][1]['itemCode']='FRESH-CODE';
$bridge->reserveOdoo(30,$resale,array('product:30','product:30'),$provider);
$bridge->reserveOdoo(30,$resale,array('product:30','product:30'),$provider);
check($db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->row['document_id']===$resale['id'],'confirmed historical return did not permit resale');
$resaleEvent=$event;$resaleEvent['event_id']=hash('sha256','resale-30');$resaleEvent['order_id']=30;
$resaleEvent['document_id']=$resale['id'];$resaleEvent['amount_minor']=20000;
$resaleEvent['source_keys']=array('product:30','product:30');$resaleEvent['content']=$resale['content'];
$bridge->storeReceipt($resaleEvent,array('fp'=>'123','content'=>$resale['content']),true);
$bridge->storeReceipt($resaleEvent,array('fp'=>'123','content'=>$resale['content']),true);
$bridge->storeReceipt($returnEvent,array('fp'=>'123','content'=>$returnContent),true);
$bridge->storeReceipt($event,$status,true);
check($db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->row['document_id']===$resale['id'],'old receipt replay released or restored the new reservation');
$next=$doc;$next['id']='resale-32';
try {$bridge->reserveOdoo(32,$next,array('product:32'),$provider);throw new LogicException('resold code reused without another return');} catch (RuntimeException $expected) {}
$resaleReturn=$returnEvent;$resaleReturn['event_id']=hash('sha256','resale-return-30');
$resaleReturn['order_id']=30;$resaleReturn['document_id']='return-resale-30';
$resaleReturn['sale_document_id']=$resale['id'];$resaleReturn['source_keys']=array('product:30');
$db->failOnQuery='COMMIT';
try {$bridge->storeReceipt($resaleReturn,array('fp'=>'123','content'=>$returnContent),true);throw new LogicException('injected failure ignored');}
catch (RuntimeException $expected) { check($expected->getMessage()==='Injected transaction failure','return failed for another reason'); }
check($db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->row['document_id']===$resale['id'],'code release survived return rollback');
check(!$db->query("SELECT * FROM bridge_test_fiscal_bridge_event WHERE event_id='".$resaleReturn['event_id']."'")->num_rows,'return event survived rollback');
$bridge->storeReceipt($resaleReturn,array('fp'=>'123','content'=>$returnContent),true);
check(!$db->query("SELECT * FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->num_rows,'second confirmed return did not release the code');
$freshHash=hash('sha256','FRESH-CODE');
check($db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$freshHash."'")->row['document_id']===$resale['id'],'partial return released an unreturned code');
$bridge->reserveOdoo(32,$next,array('product:32'),$provider);
$nextEvent=$event;$nextEvent['event_id']=hash('sha256','resale-32');$nextEvent['order_id']=32;
$nextEvent['document_id']=$next['id'];$nextEvent['source_keys']=array('product:32');
$bridge->storeReceipt($nextEvent,array('fp'=>'123','content'=>$next['content']),true);
$bridge->storeReceipt($returnEvent,array('fp'=>'123','content'=>$returnContent),true);
$bridge->storeReceipt($resaleReturn,array('fp'=>'123','content'=>$returnContent),true);
check($db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."'")->row['document_id']===$next['id'],'late return replay released the third sale');
check((int)$db->query("SELECT COUNT(*) n FROM bridge_test_order_marking_code WHERE km_raw='".$db->escape("CODE\x1dONE")."' AND fiscalized=1")->row['n']===3,'sale/return/resale history was overwritten');
// A reserved OpenCart attempt prevents an ownership transfer, including after a timeout.
list($other,$otherRevision)=$bridge->offer(8,202);
$ocDoc=$doc;$ocDoc['id']='oc-8-ship';$ocDoc['content']['positions'][0]['itemCode']='OTHER-CODE';
$bridge->reserve(8,'opencart',$ocDoc,array('product:12'),array('inn'=>'7701234567','environment'=>'test'));
try {$bridge->claim(8,$otherRevision,202);throw new LogicException('claim stole pending receipt');} catch (RuntimeException $expected) {}
list($refundedOrder,$refundedRevision)=$bridge->offer(10,203);
$db->query("INSERT INTO bridge_test_alfabank_order (gateway_order_id,order_id,gateway_order_reference,order_amount,order_amount_deposited,order_amount_refunded) VALUES (2,10,'gateway-10',10000,10000,1000)");
try {$bridge->claim(10,$refundedRevision,203);throw new LogicException('claim stole refunded payment');}
catch (RuntimeException $expected) { check(strpos($expected->getMessage(),'Bank refund')!==false,'claim failed for another reason'); }
// Separate connections cannot enter the same ownership/issuance critical section.
$db2=new BridgeTestDb();
$db->query('START TRANSACTION');
$db->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."' FOR UPDATE");
$db2->query('SET SESSION innodb_lock_wait_timeout=1');
try {$db2->query("SELECT document_id FROM bridge_test_fiscal_bridge_reservation WHERE code_hash='".$codeHash."' FOR UPDATE");throw new LogicException('concurrent code lock admitted');}
catch (mysqli_sql_exception $expected) { check($expected->getCode()===1205,'unexpected concurrent code lock error'); }
finally {$db2->query('ROLLBACK');$db->query('ROLLBACK');}
$bridge->lock(7);
check((int)$db2->query("SELECT GET_LOCK('bridge_test_fiscal:7',0) acquired")->row['acquired']===0,'concurrent lock admitted');
$bridge->unlock(7);
check((int)$db2->query("SELECT GET_LOCK('bridge_test_fiscal:7',0) acquired")->row['acquired']===1,'lock not released');
$db2->query("SELECT RELEASE_LOCK('bridge_test_fiscal:7')");
// Original payment treatment is immutable and independent of subsequent configuration.
$args=array('orderNumber'=>'8_1234567890','amount'=>10000,'currency'=>'643','orderBundle'=>json_encode(array('cartItems'=>array('items'=>array(array('itemAttributes'=>array('attributes'=>array(array('name'=>'paymentMethod','value'=>1)))))))));
$bridge->capturePayment(8,$args,array('orderId'=>'gateway-8'),'test');
check($bridge->payments(8)[0]['treatment']==='prepayment','prepayment evidence lost');
$mixed=$args;
$mixed['orderNumber']='8_1234567891';
$mixed['orderBundle']=json_encode(array('cartItems'=>array('items'=>array(
    array('positionId'=>12,'itemAttributes'=>array('attributes'=>array(array('name'=>'paymentMethod','value'=>1)))),
    array('positionId'=>'delivery','itemAttributes'=>array('attributes'=>array(array('name'=>'paymentMethod','value'=>4))))))));
$bridge->capturePayment(8,$mixed,array('orderId'=>'gateway-8-delivery'),'test');
check($bridge->payments(8)[1]['treatment']==='prepayment','delivery full-settlement incorrectly blocks prepaid goods');
// Compact evidence is immutable on fiscal values, rather than on copied customer details.
$originalProof=$bridge->payments(8)[0];
check($originalProof['evidence_version']===2 && !isset($originalProof['bundle']),'full customer bundle is still exchanged');
$stored=json_decode($db->query("SELECT payload FROM bridge_test_fiscal_bridge_payment WHERE gateway_reference='gateway-8'")->row['payload'],true);
check(!isset($stored['bundle']) && $stored['positions'][0]['payment_method']==='1','full bundle is still stored');
$retryArgs=$args;$bundle=json_decode($retryArgs['orderBundle'],true);
$bundle['customerDetails']=array('email'=>'private@example.com');$retryArgs['orderBundle']=json_encode($bundle);
$bridge->capturePayment(8,$retryArgs,array('orderId'=>'gateway-8'),'test');
check($bridge->payments(8)[0]===$originalProof,'irrelevant callback details changed evidence');
$changedArgs=$retryArgs;$changedArgs['amount']=9999;
try {$bridge->capturePayment(8,$changedArgs,array('orderId'=>'gateway-8'),'test');throw new LogicException('changed payment amount accepted');} catch (RuntimeException $expected) {}
try {$bridge->capturePayment(8,$retryArgs,array('orderId'=>'gateway-8'),'production');throw new LogicException('changed payment environment accepted');} catch (RuntimeException $expected) {}
try {$bridge->capturePayment(7,$retryArgs,array('orderId'=>'gateway-8'),'test');throw new LogicException('payment reused for another order');} catch (RuntimeException $expected) {}
check($bridge->payments(8)[0]===$originalProof,'rejected callback replaced original evidence');
$legacy=array('provider'=>'alfabank','reference'=>'8_legacy','gateway_reference'=>'gateway-legacy',
    'amount_minor'=>10000,'currency'=>'RUB','treatment'=>'prepayment','environment'=>'test','bundle'=>$bundle);
$legacyJson=FiscalBridge::json($legacy);
$db->query("INSERT INTO bridge_test_fiscal_bridge_payment SET order_id=8,gateway_reference='gateway-legacy',payload='".$db->escape($legacyJson)."'");
$beforeMigration=$bridge->payments(8);
$db->failOnQuery='COMMIT';
try {$bridge->compactStoredPaymentEvidence();throw new LogicException('migration failure ignored');} catch (RuntimeException $expected) {}
check($db->query("SELECT payload FROM bridge_test_fiscal_bridge_payment WHERE gateway_reference='gateway-legacy'")->row['payload']===$legacyJson,'migration survived rollback');
check($bridge->compactStoredPaymentEvidence()===1,'legacy evidence was not migrated');
check($bridge->compactStoredPaymentEvidence()===0,'migration was not idempotent');
check($bridge->payments(8)===$beforeMigration,'migration changed payment meaning');
$bridge->capturePayment(8,array_merge($retryArgs,array('orderNumber'=>'8_legacy')),array('orderId'=>'gateway-legacy'),'test');
check($bridge->payments(8)===$beforeMigration,'legacy registration retry conflicted with migrated evidence');
echo "PASS: single code index, sale/return/resale, stale reservation recovery, partial return, rollback, late replay, cross-order code locking, claim, sale and return idempotency, return allocation, confirmed refund inbox without bank calls, partial/full totals, validation, MyISAM/InnoDB recovery, payment evidence\n";
