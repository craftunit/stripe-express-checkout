<?php

namespace craftunit\craftstripeexpresscheckout\events;

use craft\commerce\elements\Order;
use Throwable;
use yii\base\Event;

class WebhookFailedEvent extends Event
{
    // TODO: Find a better solution for handling errors;
    public function __construct(
        public Order| null $order,
        public string $errorMessage,
        public ?Throwable $exception = null,
        $config = [],
    ) {
        parent::__construct($config);
    }
}
