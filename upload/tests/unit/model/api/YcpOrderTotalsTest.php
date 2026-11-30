<?php

namespace Tests\Unit\Model\Api;

use PHPUnit\Framework\TestCase;

require_once DIR_APPLICATION . 'model/api/ycp.php';

class YcpOrderTotalsTest extends TestCase
{
    private function model()
    {
        return new \ModelApiYcp(new \Registry());
    }

    private function build($order_total, array $delivery, $service_name = 'Яндекс Доставка')
    {
        $method = new \ReflectionMethod($this->model(), 'buildOrderTotals');
        $method->setAccessible(true);
        return $method->invoke($this->model(), $order_total, $delivery, $service_name);
    }

    public function testShippingPriceIsAddedAsItsOwnLineAndFoldedIntoGrandTotal()
    {
        $result = $this->build(1000.0, array('price' => 300), 'СДЭК, пункт выдачи');

        $this->assertSame(1300.0, $result['total']);
        $this->assertSame(
            array(
                array('code' => 'sub_total', 'title' => 'Subtotal', 'value' => 1000.0, 'sort_order' => 1),
                array('code' => 'shipping', 'title' => 'СДЭК, пункт выдачи', 'value' => 300.0, 'sort_order' => 3),
                array('code' => 'total', 'title' => 'Total', 'value' => 1300.0, 'sort_order' => 9),
            ),
            $result['totals']
        );
    }

    public function testZeroOrMissingDeliveryPriceOmitsShippingLine()
    {
        foreach (array(array(), array('price' => 0)) as $delivery) {
            $result = $this->build(1000.0, $delivery);

            $this->assertSame(1000.0, $result['total']);
            $this->assertSame(
                array(
                    array('code' => 'sub_total', 'title' => 'Subtotal', 'value' => 1000.0, 'sort_order' => 1),
                    array('code' => 'total', 'title' => 'Total', 'value' => 1000.0, 'sort_order' => 9),
                ),
                $result['totals']
            );
        }
    }
}
