<?php

declare(strict_types=1);

if (!function_exists('str_limit')) {
    /**
     * UTF-8 safe truncation that does not require the mbstring extension.
     */
    function str_limit(string $text, int $limit): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $limit, 'UTF-8');
        }
        if (function_exists('iconv_substr')) {
            $result = iconv_substr($text, 0, $limit, 'UTF-8');
            if ($result !== false) {
                return $result;
            }
        }
        if (strlen($text) <= $limit) {
            return $text;
        }
        $cut = substr($text, 0, $limit);
        while ($cut !== '' && !preg_match('//u', $cut)) {
            $cut = substr($cut, 0, -1);
        }
        return $cut;
    }
}

if (!function_exists('utf8_length')) {
    /**
     * Character count with a preg fallback when mbstring is not installed.
     */
    function utf8_length(string $text): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        $count = preg_match_all('/./us', $text);
        return $count === false ? strlen($text) : $count;
    }
}

if (!function_exists('utf8_substr')) {
    /**
     * Character-safe substring with a preg fallback.
     */
    function utf8_substr(string $text, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($text, $start, $length, 'UTF-8');
        }
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return $length === null ? substr($text, $start) : substr($text, $start, $length);
        }
        $slice = $length === null ? array_slice($chars, $start) : array_slice($chars, $start, $length);
        return implode('', $slice);
    }
}

if (!function_exists('utf8_lower')) {
    function utf8_lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}

if (!function_exists('utf8_rpos')) {
    /**
     * Character position of the last occurrence, or false.
     */
    function utf8_rpos(string $text, string $needle): int|false
    {
        if (function_exists('mb_strrpos')) {
            return mb_strrpos($text, $needle, 0, 'UTF-8');
        }
        $byte = strrpos($text, $needle);
        return $byte === false ? false : utf8_length(substr($text, 0, $byte));
    }
}
