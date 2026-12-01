<?php

namespace Tests\Unit\Library\Orangedata;

use PHPUnit\Framework\TestCase;

require_once DIR_SYSTEM . 'library/orangedata/OrangeDataRepository.php';

class FiscalizationStatusTest extends TestCase
{
    private function order(array $over = array())
    {
        return array_merge(array('payment_code' => 'alfabank', 'alfabank_paid' => 1,
            'order_status_id' => 5, 'date_added' => '2026-11-01 10:00:00'), $over);
    }

    public function testConfirmedReceiptIsAuthoritative()
    {
        $r = \OrangeDataRepository::resolveFiscalizationState($this->order(), array(
            'fiscalized' => 1, 'document_id' => 'oc-7-ship', 'fp' => '123', 'last_error' => 'old error'
        ));
        $this->assertSame('fiscalized', $r['code']);
        $this->assertSame('receipt', $r['source']);
        $this->assertSame('123', $r['fp']);
    }

    public function testUnconfirmedReceiptIsPendingOrFailed()
    {
        $pending = \OrangeDataRepository::resolveFiscalizationState($this->order(), array(
            'fiscalized' => 0, 'document_id' => 'oc-7-ship', 'last_error' => ''
        ));
        $failed = \OrangeDataRepository::resolveFiscalizationState($this->order(), array(
            'fiscalized' => 0, 'document_id' => 'oc-7-ship', 'last_error' => 'OrangeData rejected it'
        ));
        $this->assertSame('pending', $pending['code']);
        $this->assertSame('failed', $failed['code']);
    }

    public function testLegacyFallbackRequiresEveryCodeAndDocumentId()
    {
        $complete = array('marking_rows' => 2, 'fiscalized_rows' => 2, 'rows_without_document' => 0, 'document_count' => 1,
            'document_id' => 'oc-7-ship', 'date_modified' => '2026-11-01 12:00:00');
        $partial = $complete; $partial['fiscalized_rows'] = 1;
        $this->assertSame('legacy_fiscalized',
            \OrangeDataRepository::resolveFiscalizationState($this->order(), null, $complete)['code']);
        $this->assertSame('missing',
            \OrangeDataRepository::resolveFiscalizationState($this->order(), null, $partial, '2026-10-29', array(5))['code']);
    }

    public function testMissingOnlyMeansPaidPostStartAndShipmentOrLater()
    {
        $this->assertSame('missing',
            \OrangeDataRepository::resolveFiscalizationState($this->order(), null, null, '2026-10-29', array(5))['code']);
        $this->assertSame('not_recorded',
            \OrangeDataRepository::resolveFiscalizationState($this->order(array('order_status_id' => 14)), null, null, '2026-10-29', array(5))['code']);
        $this->assertSame('not_applicable',
            \OrangeDataRepository::resolveFiscalizationState($this->order(array('payment_code' => 'cod_cdek', 'alfabank_paid' => 0)), null,
                array('marking_rows' => 2, 'fiscalized_rows' => 0, 'rows_without_document' => 2, 'document_id' => ''),
                '2026-10-29', array(5))['code']);
    }

    public function testVoucherOnlyOrderNeedsNoOrangeDataReceiptUnlessOneWasAlreadyIssued()
    {
        $order = $this->order(array('voucher_only' => 1));
        $this->assertSame('voucher_not_required',
            \OrangeDataRepository::resolveFiscalizationState($order, null, null, '2026-10-29', array(5))['code']);
        $this->assertSame('fiscalized',
            \OrangeDataRepository::resolveFiscalizationState($order, array('fiscalized' => 1, 'fp' => '123'))['code']);
        $this->assertSame('missing',
            \OrangeDataRepository::resolveFiscalizationState($this->order(array('voucher_only' => 0)), null, null,
                '2026-10-29', array(5))['code']);
    }
}
