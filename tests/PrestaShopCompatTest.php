<?php

/**
 * Core APIs removed in PrestaShop 9 must not come back: calling one is a fatal
 * error on 9.x stores, which the 1.7/8 dev stores never show.
 *
 * @author    Paypercut <support@paypercut.io>
 * @copyright Paypercut
 * @license   https://mit-license.org ( MIT )
 */

Assert::suite('PrestaShopCompat');

$removedInPs9 = array(
    'Order::getOrderByCartId(' => 'Order::getIdByCartId(',
);

$root = realpath(dirname(__FILE__) . '/..');
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    $path = $file->getPathname();

    if (substr($path, -4) !== '.php' || strpos($path, '/.git/') !== false || strpos($path, '/tests/') !== false) {
        continue;
    }

    $code = file_get_contents($path);

    foreach ($removedInPs9 as $removed => $replacement) {
        Assert::false(
            strpos($code, $removed) !== false,
            substr($path, strlen($root) + 1) . ' calls ' . rtrim($removed, '(') . ', removed in PrestaShop 9 — use ' . rtrim($replacement, '(')
        );
    }
}
