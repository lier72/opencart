<?php

namespace Tests\Unit\Model\Api;

use PHPUnit\Framework\TestCase;

require_once DIR_APPLICATION . 'model/api/ycp.php';

class YcpCdekDeliveryTest extends TestCase
{
    private function model($cities)
    {
        $registry = new \Registry();
        $db = new YcpCdekFakeDb();
        $loader = new YcpCdekFakeLoader($registry, $cities);

        $registry->set('db', $db);
        $registry->set('load', $loader);

        return array(new \ModelApiYcp($registry), $db);
    }

    private function invoke($model, $order_id, array $delivery)
    {
        $method = new \ReflectionMethod($model, 'persistCdekYcpDelivery');
        $method->setAccessible(true);
        $method->invoke($model, $order_id, $delivery);
    }

    public function testPickupPointWithResolvableCityWritesBothTables()
    {
        list($model, $db) = $this->model(array(array('code' => 44, 'full_name' => 'Москва')));

        $this->invoke($model, 123, array(
            'delivery_method' => 'pickup_point',
            'address' => array(
                'locality' => 'Москва',
                'address' => 'Тестовая, 1',
                'apartment' => '5',
                'pickup_point_id' => 'MSK123',
            ),
        ));

        $this->assertCount(2, $db->queries);
        $this->assertStringContainsString('order_to_sdek', $db->queries[0]);
        $this->assertStringContainsString("'44'", $db->queries[0]);
        $this->assertStringContainsString('MSK123', $db->queries[0]);
        $this->assertStringContainsString("'123'", $db->queries[0]);

        $this->assertStringContainsString('SET pvz_cdek', $db->queries[1]);
        $this->assertStringContainsString('Москва', $db->queries[1]);
        $this->assertStringContainsString('кв. 5', $db->queries[1]);
        $this->assertStringContainsString('MSK123', $db->queries[1]);
    }

    public function testPickupPointWithUnresolvableCitySkipsOrderToSdekButKeepsPvzText()
    {
        list($model, $db) = $this->model(array());

        $this->invoke($model, 124, array(
            'delivery_method' => 'pickup_point',
            'address' => array(
                'locality' => 'Неизвестный город',
                'address' => 'Тестовая, 2',
                'pickup_point_id' => 'XXX1',
            ),
        ));

        $this->assertCount(1, $db->queries);
        $this->assertStringContainsString('SET pvz_cdek', $db->queries[0]);
        $this->assertStringContainsString('XXX1', $db->queries[0]);
    }

    public function testCourierDeliveryIsNoOp()
    {
        list($model, $db) = $this->model(array(array('code' => 44)));

        $this->invoke($model, 125, array(
            'delivery_method' => 'courier',
            'address' => array('locality' => 'Москва', 'address' => 'Тестовая, 3'),
        ));

        $this->assertCount(0, $db->queries);
    }

    public function testMissingPickupPointIdIsNoOp()
    {
        list($model, $db) = $this->model(array(array('code' => 44)));

        $this->invoke($model, 126, array(
            'delivery_method' => 'pickup_point',
            'address' => array('locality' => 'Москва', 'address' => 'Тестовая, 4'),
        ));

        $this->assertCount(0, $db->queries);
    }
}

class YcpCdekFakeDb
{
    public $queries = array();

    public function escape($value)
    {
        return addslashes($value);
    }

    public function query($sql)
    {
        $this->queries[] = $sql;
        return new \stdClass();
    }
}

class YcpCdekFakeCdekInfo
{
    private $cities;

    public function __construct(array $cities)
    {
        $this->cities = $cities;
    }

    public function getCityByName($name)
    {
        return $this->cities;
    }
}

class YcpCdekFakeShippingModel
{
    private $info;

    public function __construct(array $cities)
    {
        $this->info = new YcpCdekFakeCdekInfo($cities);
    }

    public function getInfo()
    {
        return $this->info;
    }
}

class YcpCdekFakeLoader
{
    private $registry;
    private $cities;

    public function __construct(\Registry $registry, array $cities)
    {
        $this->registry = $registry;
        $this->cities = $cities;
    }

    public function model($route)
    {
        if ($route === 'extension/shipping/cdek') {
            $this->registry->set('model_extension_shipping_cdek', new YcpCdekFakeShippingModel($this->cities));
        }
    }
}
