<?php

declare(strict_types=1);

namespace Gaffer;

/**
 * Cloudflare Turnstile: the site key from theme config (public), the secret
 * from the TURNSTILE_SECRET_KEY constant in wp-config.php (per server). Gaffer
 * owns both ends: @gaffer/forms/meta.twig writes the widget, register() loads
 * Cloudflare's script and renders widgets (also after htmx swaps), and
 * Forms\Spam::check() checks the token (for Gaffer's Form action and a theme's own).
 */
final class Turnstile
{
    private const string SECRET = 'TURNSTILE_SECRET_KEY';

    private const string SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=gafferTurnstile';

    /**
     * Renders every widget not rendered yet: when the page has loaded, after each htmx swap (a
     * form re-rendered with errors brings a new widget: a token works once) and once Cloudflare's
     * script is there (its ?onload= callback). That script is only loaded when a widget is on the
     * page, also one an htmx swap brings later. htmx 4's event names.
     */
    private const string RENDER = <<<'JS'
        (() => {
            const render = () => {
                const widgets = document.querySelectorAll(".cf-turnstile:empty");
                if (widgets.length === 0) return;
                if (window.turnstile) return widgets.forEach((el) => window.turnstile.render(el));
                if (document.getElementById("gaffer-turnstile-api")) return; // loading: its onload renders
                const script = Object.assign(document.createElement("script"), { id: "gaffer-turnstile-api", src: __API__, async: true });
                document.head.appendChild(script);
            };
            window.gafferTurnstile = render;
            for (const name of ["htmx:after:process", "htmx:after:swap", "htmx:after:settle"]) {
                document.addEventListener(name, render);
            }
            render();
        })();
        JS;

    /**
     * A site key and a secret: forms check tokens (but those in turnstile.skip_forms).
     *
     * @internal Gaffer writes the widget (@gaffer/forms/meta.twig) and checks it (Spam::check()).
     */
    public static function enabled(): bool
    {
        return self::site_key() !== null;
    }

    /**
     * Whether this form checks tokens: Turnstile is on and the form isn't in turnstile.skip_forms.
     * The widget (meta.twig) and the check (Spam::check()) both ask this, so they always agree.
     *
     * @internal
     */
    public static function enabled_for(string $form): bool
    {
        $skip = Config::get('turnstile.skip_forms');

        return self::enabled() && !(is_array($skip) && in_array($form, $skip, true));
    }

    /**
     * The site key when forms check tokens, else null.
     *
     * @internal
     */
    public static function site_key(): ?string
    {
        $key = Config::get('turnstile.site_key');

        return is_string($key) && $key !== '' && defined(self::SECRET) ? $key : null;
    }

    /**
     * The widget rendering on every front-end page while enabled (a form can arrive later through
     * htmx); it loads Cloudflare's script only when the page has a widget.
     *
     * @internal
     */
    public static function register(): void
    {
        \add_action('wp_enqueue_scripts', static function (): void {
            if (!self::enabled()) {
                return;
            }
            \wp_register_script('gaffer-turnstile', false, [], null, ['in_footer' => true]);
            \wp_add_inline_script('gaffer-turnstile', str_replace('__API__', (string) \wp_json_encode(self::SCRIPT, JSON_UNESCAPED_SLASHES), self::RENDER));
            \wp_enqueue_script('gaffer-turnstile');
        });
    }

    /**
     * Cloudflare's answer for a token; true when Cloudflare can't be reached.
     *
     * @internal
     */
    public static function check(string $token): bool
    {
        if ($token === '') {
            return false; // no widget answer: nothing for Cloudflare to check
        }

        if (!defined(self::SECRET)) {
            error_log('Gaffer Turnstile: ' . self::SECRET . ' is not defined in wp-config.php');
            return false;
        }

        $response = \wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'body' => [
                'secret' => (string) constant(self::SECRET),
                'response' => $token,
                'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
            ],
        ]);

        if (\is_wp_error($response)) {
            return true; // Cloudflare unreachable: let people through rather than block every form
        }

        $data = json_decode(\wp_remote_retrieve_body($response), true);

        return is_array($data) && ($data['success'] ?? false) === true;
    }
}
