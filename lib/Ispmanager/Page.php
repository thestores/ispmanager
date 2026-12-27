<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Branding\Product;
use SslPlugin\Config;
use SslPlugin\I18n\Lang;
use SslPlugin\View\View;

/**
 * Root's part of what the browser gets: the frame around the content a customer's process made, and the headers.
 *
 * The content is not trusted: another program of the same customer could change what the process prints, and an
 * administrator signed in "as" the customer may be looking at it, on the panel's own address. So only the plugin's
 * own script runs (it carries a random mark), forms can only go to this page, and the page cannot leave its frame.
 */
final class Page
{
    /**
     * @param string $ownScript a script of the plugin's own files that this page needs on top
     * @return string the whole answer, headers included
     */
    public static function html(string $content, string $host, bool $wide = false, string $ownScript = ''): string
    {
        $core   = Plugin::DIR . '/core';
        $config = Config::load(Plugin::CONFIG);
        $accent = $config->accentColour();
        $brand  = $config->brandName();
        $logo   = $config->logo();
        $help   = $config->supportUrl();
        $nonce  = bin2hex(random_bytes(16));
        $script = '<script nonce="' . $nonce . '">';
        $e      = static fn (string $text): string => View::e($text);
        $head   = $logo !== '' ? '<div class="sp-brand"><img src="' . $e($logo) . '" alt="' . $e($brand !== '' ? $brand : 'Logo') . '"></div>'
            : ($brand !== '' ? '<div class="sp-brand"><span>' . $e($brand) . '</span></div>' : Product::banner($core . '/assets'));
        $foot   = $help !== '' ? '<p class="sp-small sp-muted sp-foot">' . $e(Lang::t('Need help?')) . ' <a href="' . $e($help) . '" target="_blank" rel="noopener noreferrer">' . $e(Lang::t('Contact support')) . '</a></p>' : '';
        $body   = '<!DOCTYPE html><html lang="' . $e(Lang::code()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e(Product::NAME) . '</title>'
            . '<style>' . (string)@file_get_contents($core . '/assets/sslplugin.css')
            . "\nbody{margin:0;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}.sp{max-width:" . ($wide ? 1200 : 1100) . 'px;margin:0 auto;padding:16px;text-align:left}</style>'
            . str_replace('<script>', $script, Skin::dark()) . '</head><body>'
            . '<div class="sp"' . ($accent !== '' ? ' style="--sp-accent:' . $e($accent) . '"' : '') . '>' . $head . $content . $foot . '</div>'
            . $script . (string)@file_get_contents($core . '/assets/sslplugin.js') . "\n" . $ownScript . '</script></body></html>';

        return self::headers('text/html; charset=utf-8', self::policy($nonce, $host)) . $body;
    }

    /** ISPmanager answers every script with 200 and drops Location, so the browser is sent on by the page itself. */
    public static function goTo(string $address, string $host, string $cookie = ''): string
    {
        $nonce = bin2hex(random_bytes(16));

        return self::headers('text/html; charset=utf-8', self::policy($nonce, $host), $cookie === '' ? [] : ['Set-Cookie: ' . Gate::COOKIE . '=' . $cookie . '; Path=' . Plugin::PAGE . '; Secure; HttpOnly; SameSite=Strict'])
            . '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . View::e(Product::NAME) . '</title><script nonce="' . $nonce . '">location.replace(' . json_encode($address, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');</script>'
            . '<noscript><meta http-equiv="refresh" content="0;url=' . View::e($address) . '"></noscript></head><body></body></html>';
    }

    public static function file(string $name, string $type, string $body): string
    {
        return self::headers($type, "default-src 'none'; sandbox", ['Content-Disposition: attachment; filename="' . $name . '"', 'Content-Length: ' . strlen($body)]) . $body;
    }

    /** @param bool $back with a link to the plugin's first page: the panel's menu only brings the open tab to the front */
    public static function notice(string $title, string $text, string $host, bool $back = false): string
    {
        $link = $back ? '<p><a class="sp-btn" href="' . View::e(Plugin::PAGE) . '">' . View::e(Lang::t('Back')) . '</a></p>' : '';

        return self::html('<div class="sp-card"><div class="sp-card__body"><h1 class="sp-title">' . View::e($title) . '</h1><p class="sp-lead">' . View::e($text) . '</p>' . $link . '</div></div>', $host);
    }

    private static function policy(string $nonce, string $host): string
    {
        // the exact address of this page; without a usable Host header no form can be sent at all
        $self = preg_match('/^[A-Za-z0-9.:\[\]-]{1,255}$/D', $host) === 1 ? 'https://' . $host . Plugin::PAGE : "'none'";

        return "default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; img-src data:; connect-src " . $self . '; form-action ' . $self
            . "; base-uri 'none'; frame-ancestors 'self'; sandbox allow-same-origin allow-scripts allow-forms allow-downloads allow-popups allow-popups-to-escape-sandbox";
    }

    /** @param string[] $more */
    // same-origin, not no-referrer: with that a browser sends "Origin: null" with our own forms, and gate.php refuses them
    private static function headers(string $type, string $policy, array $more = []): string
    {
        return implode("\r\n", array_merge(['Content-Type: ' . $type, 'Cache-Control: no-store, private', 'Pragma: no-cache', 'X-Content-Type-Options: nosniff', 'Referrer-Policy: same-origin', 'Content-Security-Policy: ' . $policy], $more)) . "\r\n\r\n";
    }
}
