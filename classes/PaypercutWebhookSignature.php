<?php

/**
 * Paypercut webhook signature verification
 *
 * Paypercut sends `Paypercut-Signature: t=<unix seconds>,v1=<hex>`, where v1 is
 * HMAC-SHA256 of "<t>.<raw body>" keyed with the webhook endpoint secret.
 *
 * @author    Paypercut <support@paypercut.io>
 * @copyright Paypercut
 * @license   https://mit-license.org ( MIT )
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaypercutWebhookSignature
{
    /** $_SERVER key PHP exposes the `Paypercut-Signature` header under */
    const SERVER_KEY = 'HTTP_PAYPERCUT_SIGNATURE';

    /** Maximum allowed clock skew between Paypercut and the store, in seconds */
    const TOLERANCE_SECONDS = 300;

    /**
     * Verify a delivery and say why it failed.
     *
     * @param string   $payload raw request body, exactly as received
     * @param string   $header  value of the Paypercut-Signature header
     * @param string   $secret  webhook endpoint secret
     * @param int|null $now     unix seconds; defaults to time()
     *
     * @return string '' when the signature is valid, otherwise a failure code:
     *                webhook_secret_not_configured, empty_body, missing_signature,
     *                invalid_signature_structure, timestamp_out_of_tolerance, invalid_signature
     */
    public static function failure($payload, $header, $secret, $now = null)
    {
        if (!is_string($secret) || $secret === '') {
            return 'webhook_secret_not_configured';
        }

        if (!is_string($payload) || $payload === '') {
            return 'empty_body';
        }

        if (!is_string($header) || trim($header) === '') {
            return 'missing_signature';
        }

        $parsed = self::parseHeader($header);

        if ($parsed === null) {
            return 'invalid_signature_structure';
        }

        $now = $now === null ? time() : (int) $now;

        if (abs($now - $parsed['timestamp']) > self::TOLERANCE_SECONDS) {
            return 'timestamp_out_of_tolerance';
        }

        $expected = hash_hmac('sha256', $parsed['timestamp'] . '.' . $payload, $secret);

        // Several v1 values may be present while a secret is being rotated.
        foreach ($parsed['signatures'] as $signature) {
            if (hash_equals($expected, $signature)) {
                return '';
            }
        }

        return 'invalid_signature';
    }

    /**
     * Read the signature header from the current request.
     *
     * @param array $server usually $_SERVER
     *
     * @return string
     */
    public static function headerFromServer(array $server)
    {
        return isset($server[self::SERVER_KEY]) && is_string($server[self::SERVER_KEY])
            ? $server[self::SERVER_KEY]
            : '';
    }

    /**
     * Parse `t=...,v1=...` (order-independent, unknown schemes ignored).
     *
     * @param string $header
     *
     * @return array{timestamp: int, signatures: string[]}|null
     */
    private static function parseHeader($header)
    {
        $timestamp = null;
        $signatures = array();

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            list($key, $value) = $pair;

            if ($key === 't') {
                if ($timestamp !== null || !ctype_digit($value)) {
                    return null;
                }

                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '' && ctype_xdigit($value)) {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || empty($signatures)) {
            return null;
        }

        return array('timestamp' => $timestamp, 'signatures' => $signatures);
    }
}
