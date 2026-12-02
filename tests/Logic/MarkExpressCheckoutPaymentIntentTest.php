<?php

namespace Tests\Logic;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\stripe\events\BuildGatewayRequestEvent;
use craftunit\craftstripeexpresscheckout\eventhandlers\MarkExpressCheckoutPaymentIntent;
use stdClass;

class MarkExpressCheckoutPaymentIntentTest extends Unit
{
    private mixed $originalApp;

    protected function _before(): void
    {
        $this->originalApp = Craft::$app;
        Craft::$app = new stdClass();
        Craft::$app->params = [];
    }

    protected function _after(): void
    {
        Craft::$app = $this->originalApp;
    }

    public function testExpressPaymentIntentIsFlagged(): void
    {
        Craft::$app->params['stripeExpressCheckout'] = true;

        $event = $this->handle('payment_intent');

        $this->assertSame('1', $event->request['metadata'][MarkExpressCheckoutPaymentIntent::METADATA_KEY]);
    }

    public function testExistingMetadataIsKept(): void
    {
        Craft::$app->params['stripeExpressCheckout'] = true;

        $event = $this->handle('payment_intent');

        $this->assertSame('abc123', $event->request['metadata']['order_number']);
    }

    public function testOnsitePaymentIntentIsNotFlagged(): void
    {
        $event = $this->handle('payment_intent');

        $this->assertArrayNotHasKey(MarkExpressCheckoutPaymentIntent::METADATA_KEY, $event->request['metadata']);
    }

    public function testOtherRequestTypesAreNotFlagged(): void
    {
        Craft::$app->params['stripeExpressCheckout'] = true;

        $event = $this->handle('checkout_session');

        $this->assertArrayNotHasKey(MarkExpressCheckoutPaymentIntent::METADATA_KEY, $event->request['metadata']);
    }

    private function handle(string $type): BuildGatewayRequestEvent
    {
        $event = new BuildGatewayRequestEvent([
            'type' => $type,
            'request' => ['metadata' => ['order_number' => 'abc123']],
        ]);

        (new MarkExpressCheckoutPaymentIntent())->handle($event);

        return $event;
    }
}
