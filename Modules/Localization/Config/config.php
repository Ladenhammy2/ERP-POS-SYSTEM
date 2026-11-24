<?php

return [
    /*
    | Languages this module ships. Adding a language = one config entry,
    | one Resources/locales/{code}.json frontend dictionary and an
    | optional Resources/lang/{code}/ directory for backend lines.
    */
    'default' => 'en',

    'locales' => [
        'en' => [
            'name' => 'English',
            'native' => 'English',
            'dir' => 'ltr',
        ],
        'ar' => [
            'name' => 'Arabic',
            'native' => 'العربية',
            'dir' => 'rtl',
        ],
    ],

    /*
    | Locales that render right-to-left — the SPA flips
    | document.documentElement.dir for any code listed here.
    */
    'rtl_locales' => ['ar'],
];
