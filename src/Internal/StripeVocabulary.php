<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

/**
 * Stable provider tokens shared by requests, responses and webhooks.
 *
 * @internal
 */
final class StripeVocabulary
{
    public const string PAYMENT_METHOD = 'payment_method';
    public const string PAYMENT_INTENT = 'payment_intent';
    public const string REFUND = 'refund';

    public const string PAYMENT_METHOD_ID_PREFIX = 'pm_';
    public const string PAYMENT_INTENT_ID_PREFIX = 'pi_';
    public const string REFUND_ID_PREFIX = 're_';
    public const string CUSTOMER_ID_PREFIX = 'cus_';
    public const string EVENT_ID_PREFIX = 'evt_';

    public const string STATUS_CANCELED = 'canceled';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_PROCESSING = 'processing';
    public const string STATUS_REQUIRES_ACTION = 'requires_action';
    public const string STATUS_REQUIRES_CAPTURE = 'requires_capture';
    public const string STATUS_REQUIRES_PAYMENT_METHOD = 'requires_payment_method';
    public const string STATUS_SUCCEEDED = 'succeeded';

    private function __construct() {}
}
