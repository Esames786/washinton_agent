<?php

/*
|--------------------------------------------------------------------------
| Brand definitions
|--------------------------------------------------------------------------
| Per-user branding source of truth. CrazyRays-originated users
| (user.is_crazyrays = 1) see the "crazyrays" brand; everyone else sees
| the default "hellotransport" brand.
|
| Resolve via App\Support\Brand::for($user) or App\Support\Brand::current().
*/

return [

    'default' => 'hellotransport',

    // Deployment-wide brand override. Set PORTAL_BRAND=crazyrays on the florida portal so the
    // whole domain (login page + inside the portal) renders CrazyRays branding for every user.
    // Leave empty on the Hello landing so its per-user branding logic applies.
    'force' => env('PORTAL_BRAND'),

    // #9: customer-facing payment accounts shown on the booking form per selected method.
    // Customer orders are ALWAYS Hello's, so these are Hello Transport's accounts.
    // TODO(client): fill cashapp / venmo / paypal when provided — empty entries are hidden.
    'payment_accounts' => [
        'zelle'   => ['label' => 'Zelle',   'details' => 'hellotransport26@gmail.com'],
        'cashapp' => ['label' => 'CashApp', 'details' => env('PAY_CASHAPP', '')],
        'venmo'   => ['label' => 'Venmo',   'details' => env('PAY_VENMO', '')],
        'paypal'  => ['label' => 'PayPal',  'details' => env('PAY_PAYPAL', '')],
    ],

    'brands' => [

        'hellotransport' => [
            'name'      => 'Hello Transport',
            'legal'     => 'Hello Transport LLC',
            'address'   => '6340 Security Blvd Ste 100, Baltimore, MD 21207', // NDA [COMPANY ADDRESS]; site footer
            'site'      => 'https://www.hellotransport.com',
            'login_url' => 'https://hellotransport.com/loginn',
            'hr_login_url'  => 'https://hr.hellotransport.com/subcontractor/login',
            'email'         => 'support@hellotransport.com',
            'contact_email' => 'info@hellotransport.com',
            'phone'     => '1 (844) 474-4721',
            // Numbers customers see on the printed order summary (client, 27 Dec 2026).
            'customer_phones' => ['(904) 914-7339', '(310) 697-3710'],
            'footer'    => 'Hello Transport. All Rights Reserved.',
            'logo'      => 'frontend/img/logo/hello_transport.svg',
        ],

        'crazyrays' => [
            'name'      => 'Crazy Rays Solutions',
            'legal'     => 'Crazy Rays Solutions',
            'site'      => 'https://crazyrayssolutions.com.pk',
            'login_url' => 'https://florida.crazyrayssolutions.com.pk/loginn',
            'hr_login_url'  => 'https://hr.crazyrayssolutions.com.pk/subcontractor/login',
            'email'         => 'info@crazyrayssolutions.com.pk',
            'contact_email' => 'info@crazyrayssolutions.com.pk',
            'phone'     => '0313-8432343',
            'footer'    => 'Crazy Rays Solutions. All Rights Reserved.',
            'logo'      => 'frontend/img/logo/crazyrays.svg',
        ],

    ],
];
