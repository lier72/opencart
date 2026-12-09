<?php
use PHPUnit\Framework\TestCase;
require_once DIR_SYSTEM . 'library/orangedata/FiscalBridge.php';
require_once DIR_SYSTEM . 'library/orangedata/OrangeDataService.php';
class FiscalBridgeTest extends TestCase {
    private function payment() {
        return array('provider'=>'alfabank','reference'=>'7_payment','gateway_reference'=>'gateway-7',
            'amount_minor'=>10000,'currency'=>'RUB','treatment'=>'prepayment','environment'=>'test',
            'bundle'=>array('customerDetails'=>array('email'=>'buyer@example.com'),
                'cartItems'=>array('items'=>array(array('positionId'=>11,'name'=>'Original goods',
                    'itemAttributes'=>array('attributes'=>array(array('name'=>'paymentMethod','value'=>1))))))));
    }
    public function testCompactPaymentPreservesOriginalEvidenceWithoutCustomerBundle() {
        $legacy=$this->payment();$compact=FiscalBridge::paymentEvidence($legacy,7);
        $this->assertSame(2,$compact['evidence_version']);
        $this->assertSame(array(array('payment_method'=>'1','position_id'=>'11')),$compact['positions']);
        $this->assertArrayNotHasKey('bundle',$compact);
        $this->assertSame($compact,FiscalBridge::paymentEvidence($compact,7));
        $legacy['bundle']['customerDetails']['email']='changed@example.com';
        $this->assertSame($compact,FiscalBridge::paymentEvidence($legacy,7));
    }
    public function testCompactPaymentRejectsTamperedEvidence() {
        $compact=FiscalBridge::paymentEvidence($this->payment(),7);
        $compact['positions'][0]['payment_method']='4';
        $this->expectException(RuntimeException::class);
        FiscalBridge::paymentEvidence($compact,7);
    }
    public function testCompactPaymentRejectsWrongOrder() {
        $compact=FiscalBridge::paymentEvidence($this->payment(),7);
        $this->expectException(RuntimeException::class);
        FiscalBridge::paymentEvidence($compact,8);
    }
    public function testOriginalMissingPaymentMethodRemainsUnknown() {
        $legacy=$this->payment();$legacy['treatment']='unknown';
        $legacy['bundle']['cartItems']['items'][0]['itemAttributes']['attributes']=array();
        $compact=FiscalBridge::paymentEvidence($legacy,7);
        $this->assertNull($compact['positions'][0]['payment_method']);
        $this->assertSame('unknown',$compact['treatment']);
    }
    private function event() {
        return array('version'=>1,'issuer'=>'odoo','kind'=>'sale','provider'=>'orangedata','store_key'=>'main','order_id'=>7,'environment'=>'test','inn'=>'7701234567','document_id'=>'doc-7','fp'=>'123','currency'=>'RUB','event_id'=>str_repeat('a',64),'amount_minor'=>10000,'source_keys'=>array('product:11'),
            'content'=>array('type'=>1,'positions'=>array(array('text'=>'Shoe','price'=>100,'quantity'=>1,'itemCode'=>"CODE\x1dONE")),'checkClose'=>array('payments'=>array(array('type'=>14,'amount'=>100)))));
    }
    public function testProviderConfirmationMustMatchFiscalContent() {
        $e=$this->event();FiscalBridge::validate($e,array('fp'=>'123','content'=>$e['content']));
        $this->expectException(RuntimeException::class);
        $status=array('fp'=>'123','content'=>$e['content']);$status['content']['positions'][0]['itemCode']='OTHER';
        FiscalBridge::validate($e,$status);
    }
    public function testReturnRequiresOriginalPositionAndConfirmedProviderContent() {
        $e=$this->event();$e['kind']='return';$e['content']['type']=2;
        $e['sale_document_id']='sale-7';$e['sale_position_refs']=array('km:' . sha1("CODE\x1dONE"));
        FiscalBridge::validate($e,array('fp'=>'123','content'=>$e['content']));
        $e['sale_position_refs']=array();
        $this->expectException(RuntimeException::class);
        FiscalBridge::validate($e,array('fp'=>'123','content'=>$e['content']));
    }
    public function testDuplicateCodeIsRejected() {
        $e=$this->event();$e['source_keys'][]='product:11';$e['content']['positions'][]=$e['content']['positions'][0];
        $this->expectException(RuntimeException::class);FiscalBridge::validate($e);
    }
    public function testPartialReceiptDoesNotMarkWholeOrderFiscalized() {
        $state=OrangeDataRepository::applyBridgeState(array('code'=>'fiscalized'),200,100);
        $this->assertSame('pending',$state['code']);$this->assertSame('odoo',$state['source']);
        $state=OrangeDataRepository::applyBridgeState(array('code'=>'fiscalized'),200,200);
        $this->assertSame('fiscalized',$state['code']);
    }
    public function testSplitPositionsKeepSourceKeys() {
        $items=array(
            array('name'=>'A','itemPrice'=>3333,'quantity'=>array('value'=>1),'_op'=>array('opId'=>11,'marked'=>false)),
            array('name'=>'A','itemPrice'=>3334,'quantity'=>array('value'=>1),'_op'=>array('opId'=>11,'marked'=>false)),
            array('name'=>'Delivery','itemPrice'=>100,'quantity'=>array('value'=>1),'_service'=>true,'_source_key'=>'total:8'));
        $keys=array();$result=OrangeDataService::expandDistributed($items,$keys);
        $this->assertNull($result['error']);$this->assertSame(array('product:11','product:11','total:8'),$keys);
    }
}
