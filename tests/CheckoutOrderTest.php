<?php

/**
 * The return path and the webhook create orders through one routine, from the
 * API-verified checkout session.
 *
 * @author    Paypercut <support@paypercut.io>
 * @copyright Paypercut
 * @license   https://mit-license.org ( MIT )
 */

// ── Minimal stand-ins for the PrestaShop objects the routine touches ──
class Cart
{
    const BOTH = 3;

    public $id;
    public $id_currency = 2;

    public function __construct($id = null)
    {
        $this->id = $id;
    }

    public function getOrderTotal($withTaxes = true, $type = self::BOTH)
    {
        return 54.84;
    }
}

class Customer
{
    public $secure_key = 'sk_customer';
}

class Currency
{
    public $id;

    public function __construct($id = null)
    {
        $this->id = $id;
    }
}

class Order
{
    /** @var array<int, int> cart id => order id */
    public static $byCart = array();

    public static function getIdByCartId($idCart)
    {
        return isset(self::$byCart[$idCart]) ? self::$byCart[$idCart] : false;
    }
}

class PaypercutTransaction
{
    public $id;
    public $id_cart;
    public $id_order;
    public $checkout_id;
    public $payment_id;
    public $payment_intent_id;
    public $payment_status;
    public $payment_method;
    public $currency;
    public $amount;
    public $calls = array();

    public function add()
    {
        $this->id = 99;
        $this->calls[] = 'add';
    }

    public function update()
    {
        $this->calls[] = 'update';
    }
}

class CheckoutOrderTestModule
{
    public $currentOrder;
    public $validated = array();

    public function getOrderStatusForPaymentStatus($status)
    {
        return $status === 'succeeded' ? 2 : 0;
    }

    public function validateOrder($idCart, $idOrderState, $amountPaid, $paymentMethod, $message, $extraVars, $currencyId, $dontTouchAmount, $secureKey)
    {
        $this->validated[] = func_get_args();
        $this->currentOrder = 501;

        return true;
    }
}

require_once dirname(__FILE__) . '/../classes/PaypercutCheckoutOrder.php';

Assert::suite('CheckoutOrder');

$session = array(
    'id' => 'cs_1',
    'status' => 'complete',
    'payment_status' => 'paid',
    'client_reference_id' => '1283',
    'payment_intent' => 'pi_1',
    'payment_method_types' => array('google_pay', 'card'),
    'currency' => 'czk',
    'amount_total' => 75500,
);

// ── paymentFields ──
$fields = PaypercutCheckoutOrder::paymentFields($session);
Assert::same('pi_1', $fields['payment_id'], 'the payment id is the payment intent');
Assert::same('pi_1', $fields['payment_intent_id'], 'reads the payment intent');
Assert::same('google_pay', $fields['payment_method'], 'takes the first payment method type');
Assert::same('CZK', $fields['currency'], 'upper-cases a string currency');
Assert::same(75500, $fields['amount'], 'reads amount_total in minor units');

$bare = PaypercutCheckoutOrder::paymentFields(array('id' => 'cs_2'));
Assert::same('cs_2', $bare['payment_id'], 'falls back to the session id without a payment intent');
Assert::same('', $bare['payment_intent_id'], 'no payment intent stays empty');
Assert::same('', $bare['payment_method'], 'no payment method types stays empty');
Assert::same('', $bare['currency'], 'no currency stays empty');
Assert::same(null, $bare['amount'], 'no amount_total stays null');

$objectCurrency = PaypercutCheckoutOrder::paymentFields(array('id' => 'cs_3', 'currency' => array('iso' => 'eur')));
Assert::same('EUR', $objectCurrency['currency'], 'reads an object currency by iso');
Assert::same(2, $objectCurrency['scale'], 'defaults the scale to 2 when the API omits it');
Assert::same(2, $fields['scale'], 'a string currency keeps the default scale');

// Shape of GET /v1/checkouts/{id} (paycore CheckoutSessionResponse): currency is {iso, scale}
$apiShape = PaypercutCheckoutOrder::paymentFields(array(
    'id' => 'cs_5',
    'status' => 'complete',
    'client_reference_id' => null,
    'payment_intent' => 'pi_5',
    'currency' => array('iso' => 'huf', 'scale' => 0),
    'amount_total' => 75500,
));
Assert::same('HUF', $apiShape['currency'], 'reads the iso of the API currency object');
Assert::same(0, $apiShape['scale'], 'reads the API currency scale');
Assert::same(
    'Payment completed via Paypercut (Webhook)' . PHP_EOL . 'Checkout ID: cs_5' . PHP_EOL . 'Payment ID: pi_5' . PHP_EOL . 'Amount: 75,500 HUF',
    PaypercutCheckoutOrder::comment('Webhook', 'cs_5', $apiShape),
    'formats the amount with the currency scale'
);
$nullIntent = PaypercutCheckoutOrder::paymentFields(array('id' => 'cs_6', 'payment_intent' => null));
Assert::same('cs_6', $nullIntent['payment_id'], 'a null payment intent falls back to the session id');

$expandedIntent = PaypercutCheckoutOrder::paymentFields(array('id' => 'cs_4', 'payment_intent' => array('id' => 'pi_x')));
Assert::same('cs_4', $expandedIntent['payment_id'], 'an expanded payment intent object is not mistaken for an id');

// ── comment & displayName ──
Assert::same(
    'Payment completed via Paypercut (Webhook)' . PHP_EOL . 'Checkout ID: cs_1' . PHP_EOL . 'Payment ID: pi_1' . PHP_EOL . 'Amount: 755.00 CZK',
    PaypercutCheckoutOrder::comment('Webhook', 'cs_1', $fields),
    'the order comment names the source, ids and amount'
);
Assert::same(
    'Payment completed via Paypercut (Hosted Checkout)' . PHP_EOL . 'Checkout ID: cs_2' . PHP_EOL . 'Payment ID: cs_2' . PHP_EOL,
    PaypercutCheckoutOrder::comment('Hosted Checkout', 'cs_2', $bare),
    'the comment omits the amount when currency or amount is unknown'
);
Assert::same('Paypercut', PaypercutCheckoutOrder::displayName(''), 'plain name without a payment method');
Assert::same('Paypercut (Google pay)', PaypercutCheckoutOrder::displayName('google_pay'), 'names the payment method');

// ── createFromVerifiedCheckout: creates the order ──
Order::$byCart = array();
$module = new CheckoutOrderTestModule();
$transaction = new PaypercutTransaction();
$transaction->checkout_id = 'cs_1';

$result = PaypercutCheckoutOrder::createFromVerifiedCheckout($module, new Cart(1283), new Customer(), $transaction, $session, 'Webhook');

Assert::true($result['created'], 'creates an order when the cart has none');
Assert::same(501, $result['order_id'], 'returns the new order id');
Assert::same(2, $result['order_status'], 'uses the succeeded order status');
Assert::same(1, count($module->validated), 'validates exactly one order');
Assert::same(1283, $module->validated[0][0], 'validates the verified cart');
Assert::same(54.84, $module->validated[0][2], 'passes the cart total to validateOrder');
Assert::same('Paypercut (Google pay)', $module->validated[0][3], 'passes the payment method name');
Assert::same(array('transaction_id' => 'pi_1'), $module->validated[0][5], 'records the payment id as transaction id');
Assert::same('sk_customer', $module->validated[0][8], 'passes the customer secure key');
Assert::same(501, $transaction->id_order, 'links the transaction to the order');
Assert::same('succeeded', $transaction->payment_status, 'marks the transaction succeeded');
Assert::same(75500, $transaction->amount, 'stores the verified amount');
Assert::same('CZK', $transaction->currency, 'stores the verified currency');
Assert::same(array('add', 'update'), $transaction->calls, 'inserts a new transaction, then links it');

// ── createFromVerifiedCheckout: an order already exists ──
Order::$byCart = array(1283 => 777);
$module = new CheckoutOrderTestModule();
$transaction = new PaypercutTransaction();
$transaction->id = 5;
$transaction->checkout_id = 'cs_1';

$result = PaypercutCheckoutOrder::createFromVerifiedCheckout($module, new Cart(1283), new Customer(), $transaction, $session, 'Hosted Checkout');

Assert::false($result['created'], 'does not create a second order for the cart');
Assert::same(777, $result['order_id'], 'returns the existing order id');
Assert::same(0, count($module->validated), 'never calls validateOrder when the order exists');
Assert::same(777, $transaction->id_order, 'links the transaction to the existing order');
Assert::same(array('update', 'update'), $transaction->calls, 'updates an existing transaction');

// ── Both entry points go through the routine; neither creates orders on its own ──
foreach (array('controllers/front/validation.php', 'controllers/front/webhook.php') as $path) {
    $code = file_get_contents(dirname(__FILE__) . '/../' . $path);
    Assert::true(strpos($code, 'PaypercutCheckoutOrder::createFromVerifiedCheckout(') !== false, $path . ' creates orders through PaypercutCheckoutOrder');
    Assert::false(strpos($code, '->validateOrder(') !== false, $path . ' does not call validateOrder directly');
}

$webhook = file_get_contents(dirname(__FILE__) . '/../controllers/front/webhook.php');
Assert::true(strpos($webhook, '$api->getCheckout($checkoutId)') !== false, 'the webhook re-fetches the session from the API');
Assert::true(strpos($webhook, '$verified,') !== false, 'the webhook creates the order from the verified session, not the payload');
