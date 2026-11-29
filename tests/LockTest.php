<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Lock;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class LockTest extends TestCase
{
    public function test_who_passes(): void
    {
        self::assertTrue(Lock::passes(true, 'fpm-fcgi', null, 't'), 'a logged-in user');
        self::assertTrue(Lock::passes(false, 'cli', null, 't'), 'the CLI (Gaffer\'s renders)');
        self::assertTrue(Lock::passes(false, 'fpm-fcgi', 't', 't'), 'a visitor with the cookie');
        self::assertFalse(Lock::passes(false, 'fpm-fcgi', null, 't'));
        self::assertFalse(Lock::passes(false, 'fpm-fcgi', 'wrong', 't'));
        self::assertFalse(Lock::passes(false, 'fpm-fcgi', '', 't'));
    }

    public function test_the_form(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__) . '/resources/views', 'gaffer');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $labels = ['password' => 'Wachtwoord', 'enter' => 'Invoeren', 'invalid' => 'Ongeldig wachtwoord.'];

        $first = $twig->render('@gaffer/lock.twig', ['site' => 'A & B', 'lang' => 'nl-NL', 'head' => '<style>.login{}</style>', 'logo' => ['url' => 'https://example.com/', 'text' => 'A & B'], 'field' => 'gaffer_lock_password', 'invalid' => false, 'labels' => $labels]);
        $again = $twig->render('@gaffer/lock.twig', ['site' => 'A & B', 'lang' => 'nl-NL', 'head' => '<style>.login{}</style>', 'logo' => ['url' => 'https://example.com/', 'text' => 'A & B'], 'field' => 'gaffer_lock_password', 'invalid' => true, 'labels' => $labels]);

        self::assertStringContainsString('<title>A &amp; B</title>', $first);
        self::assertStringContainsString('name="gaffer_lock_password"', $first);
        self::assertStringContainsString('<html lang="nl-NL">', $first);
        self::assertStringContainsString('<style>.login{}</style>', $first, 'login_head\'s output, unescaped');
        self::assertStringContainsString('<body class="login no-js wp-core-ui">', $first);
        self::assertStringContainsString('id="wp-submit"', $first);
        self::assertStringNotContainsString('Ongeldig', $first);
        self::assertStringContainsString('aria-invalid="true"', $again);
        self::assertStringContainsString('<div id="login_error" class="notice notice-error"><p id="gaffer-lock-invalid">Ongeldig wachtwoord.</p></div>', $again);
    }
}
