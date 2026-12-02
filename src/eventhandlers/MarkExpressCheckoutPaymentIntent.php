<?php

namespace craftunit\craftstripeexpresscheckout\eventhandlers;

use Craft;
use craft\commerce\stripe\base\Gateway;
use craft\commerce\stripe\events\BuildGatewayRequestEvent;
use craft\commerce\stripe\gateways\PaymentIntents;
use craftunit\craftstripeexpresscheckout\interfaces\EventHandlerInterface;

class MarkExpressCheckoutPaymentIntent implements EventHandlerInterface
{
    public const METADATA_KEY = 'express_checkout';

    public function triggers(): array
    {
        return [
            [PaymentIntents::class => Gateway::EVENT_BUILD_GATEWAY_REQUEST],
        ];
    }

    /**
     * @param BuildGatewayRequestEvent $event
     */
    public function handle($event): void
    {
        if ($event->type !== 'payment_intent' || empty(Craft::$app->params['stripeExpressCheckout'])) {
            return;
        }

        $event->request['metadata'][self::METADATA_KEY] = '1';
    }
}
