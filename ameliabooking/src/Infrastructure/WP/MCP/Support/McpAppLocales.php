<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Support;

use MO;

/**
 * UI label dictionaries for Amelia MCP Apps when the user chats in a language different
 * from the WordPress site locale (passed via the optional `language` tool argument).
 *
 * The labels come from the plugin's own translation files (languages/<locale>/wpamelia-<locale>.mo,
 * maintained in Localazy), so every language the plugin ships is available and nothing is hardcoded.
 * The app HTML is fetched before the chat language is known, so dictionaries for all shipped
 * languages are embedded; untranslated labels are left out and the app falls back to English.
 */
class McpAppLocales
{
    private const CACHE_KEY = 'amelia_mcp_app_locales';

    private const CACHE_TTL = 604800;

    /**
     * @param callable(): array<string, string> $labelsProvider Returns the app labels through __() calls.
     * @param string|null                        $languagesDir   Defaults to the plugin's languages/ folder.
     *
     * @return array<string, array<string, string>> Short language code (e.g. "de") => key => label.
     */
    public static function getDictionaries(callable $labelsProvider, ?string $languagesDir = null): array
    {
        $domain = defined('AMELIA_DOMAIN') ? AMELIA_DOMAIN : 'ameliabooking';

        if (!function_exists('add_filter') || !function_exists('remove_filter') || !class_exists('MO')) {
            return array();
        }

        if ($languagesDir === null) {
            if (!defined('AMELIA_PATH')) {
                return array();
            }
            $languagesDir = AMELIA_PATH . '/languages';
        }

        $files = self::findMoFiles($languagesDir, $domain);
        if (empty($files)) {
            return array();
        }

        $english = self::collectLabels($labelsProvider, $domain, null);
        if (empty($english)) {
            return array();
        }

        $fingerprint = self::fingerprint($files, $english);
        $cached      = function_exists('get_transient') ? get_transient(self::CACHE_KEY) : false;
        if (
            is_array($cached)
            && isset($cached['fingerprint'], $cached['dictionaries'])
            && $cached['fingerprint'] === $fingerprint
            && is_array($cached['dictionaries'])
        ) {
            return $cached['dictionaries'];
        }

        $dictionaries = array();
        foreach ($files as $short => $file) {
            $mo = new MO();
            if (!$mo->import_from_file($file)) {
                continue;
            }

            $labels     = self::collectLabels($labelsProvider, $domain, $mo);
            $translated = array();
            foreach ($labels as $key => $label) {
                if (isset($english[$key]) && $label !== '' && $label !== $english[$key]) {
                    $translated[$key] = $label;
                }
            }

            if (!empty($translated)) {
                $dictionaries[$short] = $translated;
            }
        }

        if (function_exists('set_transient')) {
            set_transient(
                self::CACHE_KEY,
                array('fingerprint' => $fingerprint, 'dictionaries' => $dictionaries),
                self::CACHE_TTL
            );
        }

        return $dictionaries;
    }

    /**
     * Picks one translation file per short language code. For a code with several regional files the
     * "xx_XX" one wins (de_DE over de_AT), then a bare "xx" folder, then the first in alphabetical order.
     * English is skipped: it is the source language.
     *
     * @return array<string, string> Short code => absolute .mo path.
     */
    public static function findMoFiles(string $languagesDir, string $domain): array
    {
        $paths = glob(rtrim($languagesDir, '/') . '/*/' . $domain . '-*.mo');
        if (!is_array($paths)) {
            return array();
        }
        sort($paths);

        $candidates = array();
        foreach ($paths as $path) {
            $locale = basename(dirname($path));
            if ($path !== dirname($path) . '/' . $domain . '-' . $locale . '.mo') {
                continue;
            }
            if (!preg_match('/^([a-z]{2,3})(?:_|$)/', $locale, $matches) || $matches[1] === 'en') {
                continue;
            }
            $candidates[$matches[1]][$locale] = $path;
        }

        $files = array();
        foreach ($candidates as $short => $locales) {
            $preferred = $short . '_' . strtoupper($short);
            if (isset($locales[$preferred])) {
                $files[$short] = $locales[$preferred];
            } elseif (isset($locales[$short])) {
                $files[$short] = $locales[$short];
            } else {
                $files[$short] = reset($locales);
            }
        }

        return $files;
    }

    /**
     * Calls the labels provider with every Amelia gettext lookup answered from $mo,
     * or with the untranslated source text when $mo is null.
     *
     * @return array<string, string>
     */
    private static function collectLabels(callable $labelsProvider, string $domain, ?MO $mo): array
    {
        $hook     = 'gettext_' . $domain;
        $callback = static function ($translation, $text) use ($mo): string {
            return $mo === null ? (string) $text : (string) $mo->translate((string) $text);
        };

        add_filter($hook, $callback, PHP_INT_MAX, 2);
        try {
            $labels = $labelsProvider();
        } finally {
            remove_filter($hook, $callback, PHP_INT_MAX);
        }

        $result = array();
        foreach ($labels as $key => $label) {
            if (is_string($key) && strpos($key, '__') !== 0 && is_string($label)) {
                $result[$key] = $label;
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $english
     */
    private static function fingerprint(array $files, array $english): string
    {
        $parts = array(defined('AMELIA_VERSION') ? AMELIA_VERSION : '', md5((string) json_encode($english)));
        foreach ($files as $short => $file) {
            $parts[] = $short . ':' . $file . ':' . (string) @filemtime($file) . ':' . (string) @filesize($file);
        }

        return md5(implode('|', $parts));
    }
}
