<?php
/**
 * Bezpečnostní HTTP hlavičky společné pro stránky (index.php, ucet.php) a API.
 *
 * Kompatibilita: PHP 7.4+ (bez Composeru).
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'Relace.php';

class Hlavicky
{
    /** Pravidla pro HTML stránky: vlastní zdroje, vložené skripty a styly stránky a jQuery z Google CDN. */
    public const CSP_STRANKA = "default-src 'self'; script-src 'self' 'unsafe-inline' https://ajax.googleapis.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    /** Hlavičky pro odpověď: název => hodnota. */
    public static function seznam(bool $html, bool $https): array
    {
        $hlavicky = ['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin'];
        if ($html) {
            $hlavicky['X-Frame-Options'] = 'DENY';
            $hlavicky['Content-Security-Policy'] = self::CSP_STRANKA;
        }
        if ($https) $hlavicky['Strict-Transport-Security'] = 'max-age=31536000';
        return $hlavicky;
    }

    /** Odešle hlavičky (když už výstup začal, nedělá nic). */
    public static function odesli(bool $html): void
    {
        if (headers_sent()) return;
        foreach (self::seznam($html, Relace::jeHttps()) as $nazev => $hodnota) header($nazev . ': ' . $hodnota);
    }
}
