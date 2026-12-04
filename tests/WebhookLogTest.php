<?php

/**
 * The idempotency log must accept paycore's composite event IDs and survive a
 * failed-then-retried event, or every delivery ends in a 500 and is retried forever.
 *
 * @author    Paypercut <support@paypercut.io>
 * @copyright Paypercut
 * @license   https://mit-license.org ( MIT )
 */

if (!class_exists('ObjectModel')) {
    /** Records what PaypercutWebhookLog asks of PrestaShop's ObjectModel. */
    class ObjectModel
    {
        const TYPE_INT = 1;
        const TYPE_STRING = 3;
        const TYPE_DATE = 5;

        public static $calls = array();

        public $id;

        public function __construct($id = null)
        {
            $this->id = $id;
        }

        public function add()
        {
            self::$calls[] = array('add', $this->id, $this->event_id, $this->status);

            return true;
        }

        public function update()
        {
            self::$calls[] = array('update', $this->id, $this->event_id, $this->status);

            return true;
        }
    }
}

require_once dirname(__FILE__) . '/../classes/PaypercutWebhookLog.php';

Assert::suite('WebhookLog');

// Seen from DEV paycore, 105 chars.
$paycoreEventId = 'checkout_session.completed:v1:01M906HB2XBB3BMCS5RCMRY04T:checkout_confirmation:01M906HB2XBB3BMCS5RCMRY04T';

// ── The model accepts what the column holds ──
$definition = PaypercutWebhookLog::$definition['fields']['event_id'];
Assert::true($definition['size'] >= strlen($paycoreEventId), 'the event_id field accepts a paycore composite event id');

preg_match('/`event_id` VARCHAR\((\d+)\)/', file_get_contents(dirname(__FILE__) . '/../sql/install.php'), $column);
Assert::same((int) $column[1], $definition['size'], 'the event_id field size matches the database column');

// ── storageKey ──
Assert::same($paycoreEventId, PaypercutWebhookLog::storageKey($paycoreEventId), 'stores a paycore event id unchanged');
Assert::same('evt_1', PaypercutWebhookLog::storageKey('evt_1'), 'stores a short id unchanged');
$long = str_repeat('a', 256);
$key = PaypercutWebhookLog::storageKey($long);
Assert::same('sha256:' . hash('sha256', $long), $key, 'hashes an id longer than the column');
Assert::true(strlen($key) <= PaypercutWebhookLog::EVENT_ID_MAX_LENGTH, 'a hashed key fits the column');
Assert::same(str_repeat('b', 255), PaypercutWebhookLog::storageKey(str_repeat('b', 255)), 'keeps an id exactly at the column width');

// ── logEvent: first sight inserts ──
ObjectModel::$calls = array();
Db::$nextValue = false;
PaypercutWebhookLog::logEvent($paycoreEventId, 'checkout_session.completed', 'failed', 'boom', 1);
Assert::same(array(array('add', null, $paycoreEventId, 'failed')), ObjectModel::$calls, 'a new event is inserted');

// ── logEvent: a retry of a failed event updates the same row ──
ObjectModel::$calls = array();
Db::$nextValue = '42';
PaypercutWebhookLog::logEvent($paycoreEventId, 'checkout_session.completed', 'processed', null, 1);
Assert::same(array(array('update', 42, $paycoreEventId, 'processed')), ObjectModel::$calls, 'a retried event updates its existing row instead of violating the unique key');

// ── isProcessed looks up the stored key ──
Db::$queries = array();
Db::$nextValue = false;
PaypercutWebhookLog::isProcessed($long);
Assert::true(strpos(end(Db::$queries), 'sha256:') !== false, 'isProcessed looks up an over-long id by its stored hash');

Db::$nextValue = false;
Db::$queries = array();
ObjectModel::$calls = array();
