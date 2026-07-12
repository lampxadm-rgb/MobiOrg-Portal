<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Translator — Simple i18n system with dot-notation keys and fallback to English.
 *
 * Usage:
 *   trans('app.name')           → 'DSC Portal'
 *   trans('common.error')        → 'An error occurred.'
 *   trans('org.dashboard')
 *
 * Language files are plain PHP arrays in lang/{code}.php.
 */
class Translator
{
    private static string $locale = 'en';
    private static array $translations = [];
    private static array $fallbackTranslations = [];
    private static bool $loaded = false;

    public static function init(): void
    {
        // 1. Session override (highest priority — set by the ?lang= switcher)
        if (isset($_SESSION['lang']) && in_array($_SESSION['lang'], ['en', 'it'], true)) {
            self::$locale = $_SESSION['lang'];
        }
        // 2. APP_LANG from environment (default deploy language)
        elseif (isset($_ENV['APP_LANG']) && $_ENV['APP_LANG'] !== '') {
            self::$locale = $_ENV['APP_LANG'];
        }
        // 3. Browser Accept-Language
        elseif (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            $browserLang = substr($_SERVER['HTTP_ACCEPT_LANGUAGE'], 0, 2);
            if (in_array($browserLang, ['en', 'it'], true)) {
                self::$locale = $browserLang;
            }
        }

        self::loadTranslations(self::$locale);
        self::$loaded = true;
    }

    private static function loadTranslations(string $lang): void
    {
        $file = __DIR__ . '/../../lang/' . $lang . '.php';
        if (file_exists($file)) {
            self::$translations = require $file;
        } else {
            self::$translations = [];
        }

        // Load fallback (English) if current is not English
        if ($lang !== 'en') {
            $fallbackFile = __DIR__ . '/../../lang/en.php';
            if (file_exists($fallbackFile)) {
                self::$fallbackTranslations = require $fallbackFile;
            } else {
                self::$fallbackTranslations = [];
            }
        } else {
            self::$fallbackTranslations = [];
        }
    }

    /**
     * Translate a dot-notation key with optional :param replacements.
     *
     * @param string $key    Translation key (e.g. 'app.name')
     * @param array  $params Replacement params (e.g. ['name' => 'John'])
     */
    public static function trans(string $key, array $params = []): string
    {
        if (!self::$loaded) {
            self::init();
        }

        $value = self::lookup($key, self::$translations);

        // Fallback to English
        if ($value === null && self::$locale !== 'en') {
            $value = self::lookup($key, self::$fallbackTranslations);
        }

        if ($value === null) {
            return $key;
        }

        // Replace :param placeholders
        foreach ($params as $pKey => $pVal) {
            $value = str_replace(':' . $pKey, (string)$pVal, $value);
        }

        return $value;
    }

    private static function lookup(string $key, array $source): ?string
    {
        // 1. Try flat key first (e.g. 'app.name' as a single array key)
        if (isset($source[$key]) && is_string($source[$key])) {
            return $source[$key];
        }

        // 2. Fall back to nested dot-notation traversal
        $keys = explode('.', $key);
        $value = $source;

        foreach ($keys as $segment) {
            if (is_array($value) && isset($value[$segment])) {
                $value = $value[$segment];
            } else {
                return null;
            }
        }

        return is_string($value) ? $value : null;
    }

    public static function setLocale(string $lang): void
    {
        self::$locale = $lang;
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['lang'] = $lang;
        }
        self::loadTranslations($lang);
    }

    public static function getLocale(): string
    {
        return self::$locale;
    }
}