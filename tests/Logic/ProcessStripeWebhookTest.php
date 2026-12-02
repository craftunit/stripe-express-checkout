<?php

namespace Tests\Logic;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Order;
use craft\commerce\stripe\events\ReceiveWebhookEvent;
use craft\config\GeneralConfig;
use craftunit\craftstripeexpresscheckout\eventhandlers\ProcessStripeWebhook;
use ReflectionMethod;
use yii\base\Event;
use yii\log\Dispatcher;
use yii\log\Logger;

/**
 * Without a Craft installation, loading the order fails. A charge that the handler processes
 * therefore ends in EVENT_WEBHOOK_FAILED; a charge it ignores never gets that far.
 */
class ProcessStripeWebhookTest extends Unit
{
    private mixed $originalApp;

    private int $failedEvents = 0;

    protected function _before(): void
    {
        $this->originalApp = Craft::$app;
        Craft::$app = new class {
            public array $params = [];

            public function getConfig(): object
            {
                return new class {
                    public function getGeneral(): GeneralConfig
                    {
                        return new GeneralConfig();
                    }

                    public function getLoadingConfigFile(): ?string
                    {
                        return null;
                    }
                };
            }

            public function getTimeZone(): string
            {
                return 'UTC';
            }
        };
        Craft::setLogger(new Logger());
        new Dispatcher();

        $this->failedEvents = 0;
        Event::on(ProcessStripeWebhook::class, ProcessStripeWebhook::EVENT_WEBHOOK_FAILED, function() {
            $this->failedEvents++;
        });
    }

    protected function _after(): void
    {
        Craft::$app = $this->originalApp;
        Event::off(ProcessStripeWebhook::class, ProcessStripeWebhook::EVENT_WEBHOOK_FAILED);
    }

    public function testExpressChargeIsProcessedAndErrorsAreCaught(): void
    {
        $this->handle($this->webhook('charge.succeeded', ['express_checkout' => '1'], 'buyer@example.com'));

        $this->assertSame(1, $this->failedEvents);
    }

    public function testOtherEventTypesAreIgnored(): void
    {
        $this->handle($this->webhook('charge.refunded', ['express_checkout' => '1'], 'buyer@example.com'));

        $this->assertSame(0, $this->failedEvents);
    }

    public function testOnsiteChargeWithoutEmailIsIgnored(): void
    {
        $this->handle($this->webhook('charge.succeeded', [], null));

        $this->assertSame(0, $this->failedEvents);
    }

    public function testOnsiteChargeWithEmailIsIgnored(): void
    {
        $this->handle($this->webhook('charge.succeeded', [], 'buyer@example.com'));

        $this->assertSame(0, $this->failedEvents);
    }

    public function testCustomerIsKeptWhenBillingEmailIsMissing(): void
    {
        $order = $this->createMock(Order::class);
        $order->expects($this->never())->method('setCustomer');

        $method = new ReflectionMethod(ProcessStripeWebhook::class, 'updateOrderCustomer');
        $result = $method->invoke(new ProcessStripeWebhook(), $order, ['billing_details' => ['email' => null]]);

        $this->assertTrue($result);
    }

    public function testCustomerIsKeptWhenBillingDetailsHaveNoEmailKey(): void
    {
        $order = $this->createMock(Order::class);
        $order->expects($this->never())->method('setCustomer');

        $method = new ReflectionMethod(ProcessStripeWebhook::class, 'updateOrderCustomer');
        $result = $method->invoke(new ProcessStripeWebhook(), $order, ['billing_details' => []]);

        $this->assertTrue($result);
    }

    private function handle(ReceiveWebhookEvent $event): void
    {
        (new ProcessStripeWebhook())->handle($event);
    }

    private function webhook(string $type, array $extraMetadata, ?string $email): ReceiveWebhookEvent
    {
        return new ReceiveWebhookEvent([
            'webhookData' => [
                'type' => $type,
                'data' => [
                    'object' => [
                        'metadata' => ['order_number' => 'abc123'] + $extraMetadata,
                        'billing_details' => ['email' => $email, 'address' => ['country' => 'DE']],
                        'shipping' => null,
                    ],
                ],
            ],
        ]);
    }
}
