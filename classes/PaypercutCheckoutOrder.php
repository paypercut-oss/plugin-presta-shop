<?php

/**
 * Turns a checkout session Paypercut has confirmed into a PrestaShop order.
 *
 * Shared by the return path (validation controller) and the webhook, so both
 * create the order from the same API-verified data in the same way.
 *
 * @author    Paypercut <support@paypercut.io>
 * @copyright Paypercut
 * @license   https://mit-license.org ( MIT )
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaypercutCheckoutOrder
{
    /**
     * Payment identifiers and amounts read from a checkout session.
     *
     * @param array $checkoutData checkout session as returned by GET /v1/checkouts/{id}
     *
     * @return array{payment_id: string, payment_intent_id: string, payment_method: string, currency: string, scale: int, amount: int|null}
     */
    public static function paymentFields(array $checkoutData)
    {
        $paymentIntentId = isset($checkoutData['payment_intent']) && is_string($checkoutData['payment_intent'])
            ? $checkoutData['payment_intent']
            : '';

        $paymentId = $paymentIntentId !== ''
            ? $paymentIntentId
            : (isset($checkoutData['id']) ? (string) $checkoutData['id'] : '');

        $paymentMethod = '';
        if (!empty($checkoutData['payment_method_types']) && is_array($checkoutData['payment_method_types'])) {
            $paymentMethod = (string) reset($checkoutData['payment_method_types']);
        }

        // The API returns currency as {iso, scale}; amounts are in minor units of that scale.
        $currency = '';
        $scale = 2;
        if (isset($checkoutData['currency'])) {
            if (is_string($checkoutData['currency'])) {
                $currency = strtoupper($checkoutData['currency']);
            } elseif (is_array($checkoutData['currency']) && isset($checkoutData['currency']['iso'])) {
                $currency = strtoupper($checkoutData['currency']['iso']);
                if (isset($checkoutData['currency']['scale']) && is_numeric($checkoutData['currency']['scale'])) {
                    $scale = max(0, (int) $checkoutData['currency']['scale']);
                }
            }
        }

        return array(
            'payment_id' => $paymentId,
            'payment_intent_id' => $paymentIntentId,
            'payment_method' => $paymentMethod,
            'currency' => $currency,
            'scale' => $scale,
            'amount' => isset($checkoutData['amount_total']) ? (int) $checkoutData['amount_total'] : null,
        );
    }

    /**
     * Order history comment for a completed checkout.
     *
     * @param string $source       e.g. "Hosted Checkout", "Embedded Checkout", "Webhook"
     * @param string $checkoutId
     * @param array  $fields       result of paymentFields()
     *
     * @return string
     */
    public static function comment($source, $checkoutId, array $fields)
    {
        $comment = 'Payment completed via Paypercut (' . $source . ')' . PHP_EOL;
        $comment .= 'Checkout ID: ' . $checkoutId . PHP_EOL;

        if ($fields['payment_id'] !== '') {
            $comment .= 'Payment ID: ' . $fields['payment_id'] . PHP_EOL;
        }

        if ($fields['amount'] !== null && $fields['currency'] !== '') {
            $comment .= 'Amount: ' . number_format($fields['amount'] / pow(10, $fields['scale']), $fields['scale']) . ' ' . $fields['currency'];
        }

        return $comment;
    }

    /**
     * Payment method name shown on the order.
     *
     * @param string $paymentMethod
     *
     * @return string
     */
    public static function displayName($paymentMethod)
    {
        return $paymentMethod === ''
            ? 'Paypercut'
            : 'Paypercut (' . ucfirst(str_replace('_', ' ', $paymentMethod)) . ')';
    }

    /**
     * Record the verified payment on the transaction and create the order,
     * unless one already exists for the cart.
     *
     * The caller must have verified $checkoutData with the Paypercut API and
     * checked that its status is "complete".
     *
     * @param Paypercut            $module
     * @param Cart                 $cart
     * @param Customer             $customer
     * @param PaypercutTransaction $transaction saved or new
     * @param array                $checkoutData
     * @param string               $source      see comment()
     *
     * @return array{order_id: int, created: bool, order_status: int, fields: array}
     */
    public static function createFromVerifiedCheckout(
        $module,
        Cart $cart,
        Customer $customer,
        PaypercutTransaction $transaction,
        array $checkoutData,
        $source
    ) {
        $fields = self::paymentFields($checkoutData);

        $transaction->payment_id = $fields['payment_id'];
        $transaction->payment_intent_id = $fields['payment_intent_id'];
        $transaction->payment_status = 'succeeded';
        $transaction->payment_method = $fields['payment_method'];
        if ($fields['currency'] !== '') {
            $transaction->currency = $fields['currency'];
        }
        if ($fields['amount'] !== null) {
            $transaction->amount = $fields['amount'];
        }
        self::save($transaction);

        $orderStatusId = (int) $module->getOrderStatusForPaymentStatus('succeeded');

        $existingOrderId = (int) Order::getIdByCartId((int) $cart->id);
        if ($existingOrderId) {
            $transaction->id_order = $existingOrderId;
            self::save($transaction);

            return array('order_id' => $existingOrderId, 'created' => false, 'order_status' => $orderStatusId, 'fields' => $fields);
        }

        $currencyObj = new Currency($cart->id_currency);

        $module->validateOrder(
            (int) $cart->id,
            $orderStatusId,
            $cart->getOrderTotal(true, Cart::BOTH),
            self::displayName($fields['payment_method']),
            self::comment($source, (string) $transaction->checkout_id, $fields),
            array('transaction_id' => $fields['payment_id']),
            (int) $currencyObj->id,
            false,
            $customer->secure_key
        );

        $orderId = (int) $module->currentOrder;
        $transaction->id_order = $orderId;
        self::save($transaction);

        return array('order_id' => $orderId, 'created' => true, 'order_status' => $orderStatusId, 'fields' => $fields);
    }

    /**
     * @param PaypercutTransaction $transaction
     */
    private static function save(PaypercutTransaction $transaction)
    {
        if ($transaction->id) {
            $transaction->update();
        } else {
            $transaction->add();
        }
    }
}
