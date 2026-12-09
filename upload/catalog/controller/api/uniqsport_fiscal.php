<?php
/** Server-to-server API. Each action is idempotent; no browser/session authentication. */
class ControllerApiUniqsportFiscal extends Controller {
    public function index() {
        require_once DIR_SYSTEM . 'library/orangedata/FiscalBridge.php';
        $bridge = new FiscalBridge($this->db, $this->config);
        $this->response->addHeader('Content-Type: application/json');
        $locked = null;
        try {
            $raw = file_get_contents('php://input');
            $timestamp = $this->request->server['HTTP_X_BRIDGE_TIME'] ?? '';
            $signature = $this->request->server['HTTP_X_BRIDGE_SIGNATURE'] ?? '';
            if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || strlen($raw) > 2097152) {
                $this->response->addHeader('HTTP/1.1 401 Unauthorized');
                $this->response->setOutput('{"ok":false,"error":"Invalid bridge authentication"}');
                return;
            }
            $body=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            try { $secret = $bridge->apiSecret($body['api_username'] ?? '', $this->request->server['REMOTE_ADDR'] ?? ''); }
            catch (RuntimeException $error) {
                $this->response->addHeader('HTTP/1.1 401 Unauthorized');
                $this->response->setOutput('{"ok":false,"error":"Invalid bridge authentication"}');
                return;
            }
            if (!ctype_digit((string)$timestamp) || abs(time()-(int)$timestamp)>300 ||
                !hash_equals(hash_hmac('sha256', $timestamp . "\n" . $raw, $secret), $signature)) {
                $this->response->addHeader('HTTP/1.1 401 Unauthorized');
                $this->response->setOutput('{"ok":false,"error":"Invalid bridge authentication"}');
                return;
            }
            if (!$bridge->enabled()) throw new RuntimeException('Install the fiscal bridge schema first');
            if (($body['store_key'] ?? '')!==$bridge->setting('store_key','main')) throw new RuntimeException('Unknown store');
            $action=$body['action'] ?? '';
            $orderId=(int)($body['order_id'] ?? ($body['event']['order_id'] ?? 0));
            if ($orderId<=0) throw new RuntimeException('Invalid order');
            require_once DIR_SYSTEM . 'library/orangedata/OrangeDataService.php';
            $service=new OrangeDataService($this->registry);
            // Provider HTTP is outside the receipt database transaction.
            $answer=null;
            if ($action==='receipt') {
                $event=$body['event'];
                FiscalBridge::validate($event);
                $base=$this->config->get('module_orangedata_piot_base_url') ?: 'https://apip.orangedata.ru:12001/api/v2/';
                $environment=(strpos($base,'apip.')!==false || strpos($base,':12001')!==false)?'test':'production';
                if ($event['issuer']!=='odoo' || $event['store_key']!==$body['store_key'] || $event['inn']!==(string)$this->config->get('module_orangedata_piot_inn') || $event['environment']!==$environment) throw new RuntimeException('Wrong receipt issuer, merchant or environment');
                $answer=$service->getClient()->getDocumentStatus($event['document_id']);
                if ((int)$answer['http_code']!==200 || empty($answer['body']['fp'])) throw new RuntimeException('Provider has not confirmed this receipt');
                FiscalBridge::validate($event,$answer['body']);
            } elseif ($action==='refund_confirmed') {
                if (empty($body['event']) || !is_array($body['event']) ||
                    ($body['event']['order_id'] ?? null)!==$orderId ||
                    ($body['event']['store_key'] ?? null)!==$body['store_key'])
                    throw new RuntimeException('Invalid refund event envelope');
            }
            $bridge->lock($orderId); $locked=$orderId;
            if ($action==='claim') {
                $result=$bridge->claim($orderId,$body['revision'],$body['sale_order_id']);
            } elseif ($action==='reserve') {
                $bridge->checkRevision($orderId,$body['revision']);
                // Different document IDs may only use the quantities/payment left by other attempts.
                $bridge->reserveOdoo($orderId,$body['document'],$body['source_keys'],$service->getClient());
                $result=array('ok'=>true,'document_id'=>$body['document']['id']);
            } elseif ($action==='receipt') {
                $bridge->storeReceipt($event,$answer['body'],true);
                $result=array('ok'=>true,'event_id'=>$event['event_id']);
            } elseif ($action==='refund_confirmed') {
                $result=$bridge->acceptRefundEvent($body['event']);
            } else { throw new RuntimeException('Unknown bridge action'); }
            $this->response->setOutput(FiscalBridge::json($result));
        } catch (Throwable $error) {
            $this->response->addHeader('HTTP/1.1 409 Conflict');
            $this->response->setOutput(FiscalBridge::json(array('ok'=>false,'error'=>$error->getMessage())));
        } finally { if ($locked!==null) $bridge->unlock($locked); }
    }
}
