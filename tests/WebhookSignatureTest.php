<?php

/**
 * Webhook signatures verify exactly what Paypercut sends: the Paypercut-Signature
 * header, `t=<ts>,v1=<hex>`, HMAC-SHA256 over "<ts>.<raw body>".
 *
 * @author    Paypercut <support@paypercut.io>
 * @copyright Paypercut
 * @license   https://mit-license.org ( MIT )
 */

require_once dirname(__FILE__) . '/../classes/PaypercutWebhookSignature.php';

Assert::suite('WebhookSignature');

// Produced by paycore's own signer (internal/webhooks/internal/webhooks/signing_service.go)
// so a drift on either side fails here rather than in a merchant's store.
$secret = 'whsec_test_secret';
$body = '{"id":"evt_1","type":"checkout_session.completed","data":{"object":{"id":"cs_1","client_reference_id":"1283"}}}';
$ts = 1768991448;
$v1 = 'e957459c9d8a88067904653f0eb0e247c5bff0b466aebcb21a20f1d943cf4e52';
$header = 't=' . $ts . ',v1=' . $v1;

$sign = function ($timestamp, $payload, $key) {
    return hash_hmac('sha256', $timestamp . '.' . $payload, $key);
};

// ── Accepts what Paypercut sends ──
Assert::same('', PaypercutWebhookSignature::failure($body, $header, $secret, $ts), 'accepts the paycore-generated vector');
Assert::same($v1, $sign($ts, $body, $secret), 'the local signer agrees with paycore');
Assert::same('', PaypercutWebhookSignature::failure($body, 'v1=' . $v1 . ',t=' . $ts, $secret, $ts), 'accepts parts in any order');
Assert::same('', PaypercutWebhookSignature::failure($body, ' t=' . $ts . ' , v1=' . $v1 . ' ', $secret, $ts), 'tolerates whitespace around parts');
Assert::same('', PaypercutWebhookSignature::failure($body, 't=' . $ts . ',v1=' . strtoupper($v1), $secret, $ts), 'accepts upper-case hex');
Assert::same('', PaypercutWebhookSignature::failure($body, 't=' . $ts . ',v1=' . str_repeat('0', 64) . ',v1=' . $v1, $secret, $ts), 'accepts any matching v1 (secret rotation)');
Assert::same('', PaypercutWebhookSignature::failure($body, 't=' . $ts . ',v0=deadbeef,v1=' . $v1, $secret, $ts), 'ignores unknown schemes');

// ── The 1.3.1 regression: a body-only HMAC must not pass ──
Assert::same(
    'invalid_signature_structure',
    PaypercutWebhookSignature::failure($body, hash_hmac('sha256', $body, $secret), $secret, $ts),
    'rejects a bare body-only HMAC'
);
Assert::same(
    'invalid_signature',
    PaypercutWebhookSignature::failure($body, 't=' . $ts . ',v1=' . hash_hmac('sha256', $body, $secret), $secret, $ts),
    'rejects a body-only HMAC even when framed as v1'
);

// ── Integrity ──
Assert::same('invalid_signature', PaypercutWebhookSignature::failure($body . ' ', $header, $secret, $ts), 'rejects a modified body');
Assert::same('invalid_signature', PaypercutWebhookSignature::failure($body, $header, 'whsec_other', $ts), 'rejects the wrong secret');
Assert::same('invalid_signature', PaypercutWebhookSignature::failure($body, 't=' . ($ts + 1) . ',v1=' . $v1, $secret, $ts), 'rejects a re-stamped timestamp');
Assert::same('invalid_signature', PaypercutWebhookSignature::failure($body, 't=' . $ts . ',v1=' . substr($v1, 0, 63), $secret, $ts), 'rejects a truncated signature');

// ── Replay window ──
Assert::same('', PaypercutWebhookSignature::failure($body, $header, $secret, $ts + 300), 'accepts exactly at the tolerance edge (late)');
Assert::same('', PaypercutWebhookSignature::failure($body, $header, $secret, $ts - 300), 'accepts exactly at the tolerance edge (early)');
Assert::same('timestamp_out_of_tolerance', PaypercutWebhookSignature::failure($body, $header, $secret, $ts + 301), 'rejects a stale delivery');
Assert::same('timestamp_out_of_tolerance', PaypercutWebhookSignature::failure($body, $header, $secret, $ts - 301), 'rejects a delivery from the future');

$now = time();
Assert::same('', PaypercutWebhookSignature::failure($body, 't=' . $now . ',v1=' . $sign($now, $body, $secret), $secret), 'defaults to the current time');

// ── Malformed headers ──
foreach (array(
    'v1=' . $v1 => 'missing t',
    't=' . $ts => 'missing v1',
    't=' . $ts . ',v1=' => 'empty v1',
    't=abc,v1=' . $v1 => 'non-numeric t',
    't=-' . $ts . ',v1=' . $v1 => 'negative t',
    't=' . $ts . ',t=' . $ts . ',v1=' . $v1 => 'duplicate t',
    't=' . $ts . ',v1=zz' . substr($v1, 2) => 'non-hex v1',
    'sha256=' . $v1 => 'foreign format',
    ',,,' => 'only separators',
) as $malformed => $label) {
    Assert::same(
        'invalid_signature_structure',
        PaypercutWebhookSignature::failure($body, $malformed, $secret, $ts),
        'rejects a header with ' . $label
    );
}

// ── Missing inputs ──
Assert::same('missing_signature', PaypercutWebhookSignature::failure($body, '', $secret, $ts), 'rejects a missing header');
Assert::same('missing_signature', PaypercutWebhookSignature::failure($body, '   ', $secret, $ts), 'rejects a blank header');
Assert::same('missing_signature', PaypercutWebhookSignature::failure($body, null, $secret, $ts), 'rejects a null header');
Assert::same('empty_body', PaypercutWebhookSignature::failure('', $header, $secret, $ts), 'rejects an empty body');
Assert::same('empty_body', PaypercutWebhookSignature::failure(false, $header, $secret, $ts), 'rejects an unreadable body');
Assert::same('webhook_secret_not_configured', PaypercutWebhookSignature::failure($body, $header, '', $ts), 'refuses to verify without a secret');
Assert::same('webhook_secret_not_configured', PaypercutWebhookSignature::failure($body, $header, false, $ts), 'treats an unset Configuration value as no secret');

// ── Header source: Paypercut-Signature, never the legacy X- name ──
Assert::same($header, PaypercutWebhookSignature::headerFromServer(array('HTTP_PAYPERCUT_SIGNATURE' => $header)), 'reads Paypercut-Signature');
Assert::same('', PaypercutWebhookSignature::headerFromServer(array('HTTP_X_PAYPERCUT_SIGNATURE' => $header)), 'ignores X-Paypercut-Signature');
Assert::same('', PaypercutWebhookSignature::headerFromServer(array()), 'returns empty when the header is absent');
Assert::same('', PaypercutWebhookSignature::headerFromServer(array('HTTP_PAYPERCUT_SIGNATURE' => array('x'))), 'ignores a non-string header value');

// ── The controller is wired to the verifier, not to its own HMAC ──
$controller = file_get_contents(dirname(__FILE__) . '/../controllers/front/webhook.php');
Assert::false(strpos($controller, 'HTTP_X_PAYPERCUT_SIGNATURE') !== false, 'the webhook controller no longer reads X-Paypercut-Signature');
Assert::true(strpos($controller, 'PaypercutWebhookSignature::headerFromServer($_SERVER)') !== false, 'the webhook controller reads the header through the verifier');
Assert::true(strpos($controller, 'PaypercutWebhookSignature::failure(') !== false, 'the webhook controller verifies through the verifier');
Assert::false(strpos($controller, 'hash_hmac(') !== false, 'the webhook controller computes no HMAC of its own');

// ── No secret, no processing ──
Assert::false(strpos($controller, 'skipping signature verification') !== false, 'the webhook controller no longer skips verification without a secret');
Assert::true(strpos($controller, "'webhook_secret_not_configured' ? 500 : 401") !== false, 'a missing secret answers 500 so Paypercut retries until the store is fixed');
