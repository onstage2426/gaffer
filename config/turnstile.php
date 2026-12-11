<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Site Key
    |--------------------------------------------------------------------------
    |
    | Public Cloudflare Turnstile site key, rendered into the widget's
    | data-sitekey by @gaffer/forms/meta.twig. Safe to commit. Unset means
    | Turnstile is off. The secret is the TURNSTILE_SECRET_KEY constant in
    | wp-config.php.
    |
    */

    // 'site_key' => '',

    /*
    |--------------------------------------------------------------------------
    | Forms Without Turnstile
    |--------------------------------------------------------------------------
    |
    | Form names (views/forms/{name}.twig, or the name a theme's own action
    | gives Spam::check()) that show no widget and aren't checked: only the
    | honeypot covers them. Cloudflare's script loads only on pages with a
    | widget, so a page whose forms are all listed here doesn't load it.
    |
    */

    // 'skip_forms' => ['nieuwsbrief'],

];
