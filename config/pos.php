<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tax Rate
    |--------------------------------------------------------------------------
    |
    | The tax rate applied to order subtotals, expressed as a decimal
    | (e.g. 0.1 = 10%). Used by checkout, admin order creation, and
    | receipt printing so the rate only needs to change in one place.
    |
    */

    'tax_rate' => (float) env('POS_TAX_RATE', 0.1),

    /*
    |--------------------------------------------------------------------------
    | Public Registration
    |--------------------------------------------------------------------------
    |
    | Off by default: every account can reach the admin area only if it is
    | flagged is_admin, but there is no reason to let strangers sign up.
    |
    */

    'registration_enabled' => (bool) env('POS_REGISTRATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Receipt Printer & Store Details
    |--------------------------------------------------------------------------
    |
    | Printed on every receipt. Empty values are skipped.
    |
    */

    'printer' => [
        'device' => env('POS_PRINTER_DEVICE', '/dev/usb/lp0'),
    ],

    'store' => [
        'name' => env('POS_STORE_NAME', env('APP_NAME', 'Kasirku')),
        'address' => env('POS_STORE_ADDRESS'),
        'phone' => env('POS_STORE_PHONE'),
        'email' => env('POS_STORE_EMAIL'),
        'footer' => env('POS_STORE_FOOTER'),
    ],

];
