<?php

namespace craftunit\craftstripeexpresscheckout\eventhandlers;

use Craft;
use craft\base\Event;
use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\Transaction;
use craft\commerce\stripe\base\Gateway;
use craft\commerce\stripe\gateways\PaymentIntents;
use craft\elements\Address;
use craft\errors\ElementNotFoundException;
use craftunit\craftstripeexpresscheckout\enums\AddressType;
use craftunit\craftstripeexpresscheckout\events\UpdateOrderWithOrderDetails;
use craftunit\craftstripeexpresscheckout\events\ModifyOrderDetailsEvent;
use craftunit\craftstripeexpresscheckout\events\ReceiveStripeWebhookEvent;
use craftunit\craftstripeexpresscheckout\events\UpdateAddressEvent;
use craftunit\craftstripeexpresscheckout\events\UpdateOrderCustomerEvent;
use craftunit\craftstripeexpresscheckout\events\WebhookFailedEvent;
use craftunit\craftstripeexpresscheckout\helpers\StripeLogger;
use craftunit\craftstripeexpresscheckout\interfaces\EventHandlerInterface;
use craftunit\craftstripeexpresscheckout\Plugin as StripeExpressCheckout;
use JsonException;
use Throwable;
use yii\base\Exception;

class ProcessStripeWebhook implements EventHandlerInterface
{
    public const EVENT_MODIFY_ORDER_DETAILS = 'modifyOrderDetails';
    public const EVENT_BEFORE_SAVE_SHIPPING_ADDRESS = 'beforeSaveShippingAddress';
    public const EVENT_AFTER_SAVE_SHIPPING_ADDRESS = 'afterSaveShippingAddress';
    public const EVENT_BEFORE_SAVE_BILLING_ADDRESS = 'beforeSaveBillingAddress';
    public const EVENT_AFTER_SAVE_BILLING_ADDRESS = 'afterSaveBillingAddress';
    public const EVENT_BEFORE_SET_ORDER_CUSTOMER = 'beforeSetOrderCustomer';

    public const EVENT_BEFORE_UPDATE_ORDER_WITH_ORDER_DETAILS = 'beforeUpdateOrderWithOrderDetails';
    public const EVENT_WEBHOOK_FAILED = 'webhookFailed';
    public const EVENT_RECEIVED_WEBHOOK = 'receiveWebhook';

    public function triggers(): array
    {
        return [
            [PaymentIntents::class => Gateway::EVENT_RECEIVE_WEBHOOK],
        ];
    }

    /**
     * @param $event
     * @throws Throwable
     */
    public function handle($event): void
    {
        StripeLogger::create('stripe', 'stripe');

        Event::trigger(
            self::class,
            self::EVENT_RECEIVED_WEBHOOK,
            new ReceiveStripeWebhookEvent($event->webhookData)
        );

        // TODO: handle unsupported webhook types; use event hooks for supporting all types
        if ($event->webhookData['type'] !== 'charge.succeeded') {
            // Craft::error('Webhook type not supported: ' . $event->webhookData['type'], 'stripe');
            // RUN EVENT HOOKS
            return;
        }

        // TODO: Maybe better than name for orderDetails (e.g. stripeResponse? Or class with name OrderDetails?)
        $orderDetails = $event->webhookData['data']['object'];

        if (Event::hasHandlers(self::class, self::EVENT_MODIFY_ORDER_DETAILS)) {
            Event::trigger(self::class, self::EVENT_MODIFY_ORDER_DETAILS, new ModifyOrderDetailsEvent($orderDetails));
        }

        $metadata = $orderDetails['metadata'];

        if (empty($metadata[MarkExpressCheckoutPaymentIntent::METADATA_KEY])) {
            return;
        }

        try {
            $orderNumber = $metadata['order_number'];
            if (!$orderNumber) {
                Craft::error('Order number not found in metadata: ' . json_encode($metadata, JSON_THROW_ON_ERROR), 'stripe');
                return;
            }

            $order = Order::find()->number($orderNumber)->one();

            if (!$this->updateOrderCustomer($order, $orderDetails)) {
                $message = 'Error saving order customer: ' . json_encode($order->getErrors(), JSON_THROW_ON_ERROR);
                Event::trigger(self::class, self::EVENT_WEBHOOK_FAILED, new WebhookFailedEvent($order, $message));
                Craft::error($message, 'stripe');
                return;
            }

            if (!$this->updateOrderAddresses($order, $orderDetails)) {
                $message = 'Error saving order addresses: ' . json_encode($order->getErrors(), JSON_THROW_ON_ERROR);
                Event::trigger(self::class, self::EVENT_WEBHOOK_FAILED, new WebhookFailedEvent($order, $message));
                Craft::error($message, 'stripe');
                return;
            }

            if (!$this->updateOrderDetails($order, $orderDetails)) {
                $message = 'Error saving order details: ' . json_encode($order->getErrors(), JSON_THROW_ON_ERROR);
                Event::trigger(self::class, self::EVENT_WEBHOOK_FAILED, new WebhookFailedEvent($order, $message));
                Craft::error($message, 'stripe');
                return;
            }

            Commerce::getInstance()->orderHistories->createOrderHistoryFromOrder($order, null);

            $transaction = $order->lastTransaction;
            $transactionRecord = Transaction::findOne($transaction->id);
            $transactionRecord->response = $orderDetails;
            $transactionRecord->save(false);
        } catch (Throwable $e) {
            $message = 'Error processing Stripe webhook: ' . $e->getMessage();
            Event::trigger(self::class, self::EVENT_WEBHOOK_FAILED, new WebhookFailedEvent($order ?? null, $message, $e));
            Craft::error("Error processing Stripe webhook: {$e->getMessage()}", 'stripe');
        }
    }

    /**
     * @throws Exception
     * @throws Throwable
     */
    private function updateOrderCustomer(Order $order, array $orderDetails): bool
    {
        $email = $orderDetails['billing_details']['email'] ?? null;
        if (!$email) {
            return true;
        }

        $user = Craft::$app->getUsers()->ensureUserByEmail($email);

        if (Event::hasHandlers(self::class, self::EVENT_BEFORE_SET_ORDER_CUSTOMER)) {
            Event::trigger(
                self::class,
                self::EVENT_BEFORE_SET_ORDER_CUSTOMER,
                new UpdateOrderCustomerEvent($user)
            );
        }

        $order->setCustomer($user);
        // TODO: Don't validate here; address is probably not complete (e.g. line 1 missing; only gets added on confirm?)
        return Craft::$app->elements->saveElement($order, false);
    }

    /**
     * @throws Throwable
     * @throws ElementNotFoundException
     * @throws Exception
     */
    private function updateOrderDetails(Order $order, array $orderDetails): bool
    {
        if (Event::hasHandlers(self::class, self::EVENT_BEFORE_UPDATE_ORDER_WITH_ORDER_DETAILS)) {
            Event::trigger(self::class,
                self::EVENT_BEFORE_UPDATE_ORDER_WITH_ORDER_DETAILS,
                new UpdateOrderWithOrderDetails($order, $orderDetails)
            );
        }

        return Craft::$app->elements->saveElement($order);
    }

    /**
     * @throws ElementNotFoundException
     * @throws Exception
     * @throws JsonException
     * @throws Throwable
     */
    private function updateOrderAddresses(Order $order, array $orderDetails): bool
    {
        $settings = StripeExpressCheckout::getInstance()->settings;

        $billingDetails = $orderDetails['billing_details'];
        $billingDetails['title'] = 'Rechnungsadresse';

        $shippingDetails = $orderDetails['shipping'];
        $shippingDetails['title'] = 'Lieferadresse';

        if (empty($billingDetails['address']['line1']) && !empty($shippingDetails['address']['line1'])) {
            $billingDetails['address']['line1'] = $shippingDetails['address']['line1'];
        }

        if (empty($billingDetails['address']['line2']) && !empty($shippingDetails['address']['line2'])) {
            $billingDetails['address']['line2'] = $shippingDetails['address']['line2'];
        }

        if (empty($billingDetails['address']['state']) && !empty($shippingDetails['address']['state'])) {
            $billingDetails['address']['state'] = $shippingDetails['address']['state'];
        }

        if (empty($billingDetails['address']['postal_code']) && !empty($shippingDetails['address']['postal_code'])) {
            $billingDetails['address']['postal_code'] = $shippingDetails['address']['postal_code'];
        }

        if (empty($billingDetails['address']['city']) && !empty($shippingDetails['address']['city'])) {
            $billingDetails['address']['city'] = $shippingDetails['address']['city'];
        }

        if (empty($billingDetails['address']['country']) && !empty($shippingDetails['address']['country'])) {
            $billingDetails['address']['country'] = $shippingDetails['address']['country'];
        }

        $billingAddress = null;
        if ($this->isUsableAddress($billingDetails)) {
            $billingAddress = $this->updateAddress($order, $billingDetails, AddressType::Billing);
            if ($billingAddress === null) {
                return false;
            }
            $order->setBillingAddress($billingAddress);
        }

        if ($settings->shippingAddressRequired && !empty($shippingDetails['address'])) {
            $shippingAddress = $this->updateAddress($order, $shippingDetails, AddressType::Shipping);
            $order->setShippingAddress($shippingAddress);
        } elseif ($settings->shippingAddressRequired){
            $order->setShippingAddress($billingAddress);
        }

        if (!$this->ensureUsableBillingAddress($order, $shippingDetails)) {
            return false;
        }

        return Craft::$app->elements->saveElement($order);
    }

    private function isUsableAddress(array $addressDetails): bool
    {
        return !empty($addressDetails['address']['line1'])
            && !empty($addressDetails['address']['city'])
            && !empty($addressDetails['address']['postal_code']);
    }

    /**
     * @throws ElementNotFoundException
     * @throws Exception
     * @throws JsonException
     * @throws Throwable
     */
    private function ensureUsableBillingAddress(Order $order, array $shippingDetails): bool
    {
        $billingAddress = $order->getBillingAddress();

        if ($billingAddress === null || $order->validate(['billingAddress'])) {
            return true;
        }

        $errors = json_encode($order->getErrors('billingAddress'), JSON_THROW_ON_ERROR);

        if (!$this->isUsableAddress($shippingDetails)) {
            Craft::warning("Billing address rejected for order {$order->number} ({$errors}); no shipping address to fall back to", 'stripe');
            return false;
        }

        Craft::warning("Billing address rejected for order {$order->number} ({$errors}); using the shipping address instead", 'stripe');

        $billingAddress->setScenario(Address::SCENARIO_DEFAULT);

        $shippingDetails['title'] = 'Rechnungsadresse';
        $billingAddress = $this->updateAddress($order, $shippingDetails, AddressType::Billing);

        if ($billingAddress === null) {
            return false;
        }

        $order->setBillingAddress($billingAddress);

        return $order->validate(['billingAddress']);
    }

    /**
     * @throws ElementNotFoundException
     * @throws Exception
     * @throws Throwable
     */
    private function updateAddress(Order $order, array $addressData, AddressType $addressType): ?Address
    {
        $address = match ($addressType) {
            AddressType::Billing => $order->getBillingAddress(),
            AddressType::Shipping => $order->getShippingAddress(),
        };

        if ($address === null) {
            $address = new Address();
        }

        $address->title = $addressData['title'] ?? $address->title;
        $address->setAttributes([
            'fullName' => $addressData['name'] ?? $address->fullName,
            'addressLine1' => $addressData['address']['line1'] ?? $address->addressLine1,
            'addressLine2' => $addressData['address']['line2'] ?? null, // Set only if present
            'administrativeArea' => $addressData['address']['state'] ?? null, // Set only if present
            'postalCode' => $addressData['address']['postal_code'] ?? $address->postalCode,
            'locality' => $addressData['address']['city'] ?? $address->locality,
            'countryCode' => $addressData['address']['country'] ?? $address->countryCode,
        ]);

        $address->setOwner($order);

        $eventType = match ($addressType) {
            AddressType::Billing => self::EVENT_BEFORE_SAVE_BILLING_ADDRESS,
            AddressType::Shipping => self::EVENT_BEFORE_SAVE_SHIPPING_ADDRESS,
        };

        if (Event::hasHandlers(self::class, $eventType)) {
            Event::trigger(self::class, $eventType, new UpdateAddressEvent($address, $addressData));
        }

        if (!Craft::$app->elements->saveElement($address)) {
            return null;
        }

        $eventType = match ($addressType) {
            AddressType::Billing => self::EVENT_AFTER_SAVE_BILLING_ADDRESS,
            AddressType::Shipping => self::EVENT_AFTER_SAVE_SHIPPING_ADDRESS,
        };

        if (Event::hasHandlers(self::class, $eventType)) {
            Event::trigger(self::class, $eventType, new UpdateAddressEvent($address, $addressData));
        }

        return $address;
    }
}
