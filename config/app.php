<?php

declare(strict_types=1);

return [
    /*
    | Comma separated proxy addresses whose "X-Forwarded-*" headers are trusted ("*" trusts the calling address).
    | No default: proxies are trusted only when TRUSTED_PROXIES is set. The application's own config/app.php wins.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    | The default locale is the language translated content falls back to. It never changes during a
    | request, while 'locale' is the language of the request: App::setLocale() rewrites it to the
    | language of the current user. Read it through LocaleContext::getDefault().
    */
    'default_locale' => env('APP_LOCALE', 'en'),

    // The Laraplate icon from the brand repository (CC BY-ND 4.0, used unmodified): the admin brand logo and the welcome page.
    'logo' => env('APP_LOGO', 'https://raw.githubusercontent.com/getlaraplate/brand/master/logos/blueprint/laraplate.svg'),
    // Where the module icons of the Welcome page come from: `<base>/<module>.svg`, unmodified brand files.
    'brand_icons' => 'https://raw.githubusercontent.com/getlaraplate/brand/master/logos/blueprint',
    // The same icon for the browser tab.
    'favicon' => env('APP_FAVICON', 'https://raw.githubusercontent.com/getlaraplate/brand/master/logos/blueprint/laraplate.svg'),
];
