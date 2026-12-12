<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Parte transcripciones y explicaciones en fragmentos indexables.
 *
 * La transcripcion se corta por frases con solape para no perder contexto en
 * los limites; la explicacion se corta por secciones Markdown ("### ...").
 */
final class Chunker
{
    public const TRANSCRIPT_SIZE = 700;
    public const TRANSCRIPT_OVERLAP = 140;
    public const EXPLANATION_SIZE = 900;
    public const EXPLANATION_OVERLAP = 120;

    /**
     * @return array<int, string>
     */
    public static function transcript(string $text): array
    {
        return self::split($text, self::TRANSCRIPT_SIZE, self::TRANSCRIPT_OVERLAP);
    }

    /**
     * @return array<int, string>
     */
    public static function explanation(string $text): array
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return [];
        }

        $parts = preg_split('/(?=^###\s)/m', $text) ?: [];
        $chunks = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (utf8_length($part) <= self::EXPLANATION_SIZE + 200) {
                $chunks[] = $part;
                continue;
            }
            foreach (self::split($part, self::EXPLANATION_SIZE, self::EXPLANATION_OVERLAP) as $piece) {
                $chunks[] = $piece;
            }
        }

        return array_values(array_unique($chunks));
    }

    /**
     * @return array<int, string>
     */
    private static function split(string $text, int $size, int $overlap): array
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return [];
        }

        $length = utf8_length($text);
        if ($length <= $size) {
            return [$text];
        }

        $chunks = [];
        $offset = 0;
        $guard = 0;

        while ($offset < $length && $guard++ < 500) {
            $slice = utf8_substr($text, $offset, $size);
            $sliceLength = utf8_length($slice);

            // El slice ya cubre el resto del texto: ultimo fragmento.
            if ($offset + $sliceLength >= $length) {
                $piece = trim($slice);
                if ($piece !== '') {
                    $chunks[] = $piece;
                }
                break;
            }

            $min = (int) floor($sliceLength * 0.55);
            $cut = self::lastSentenceEnd($slice, $min) ?? self::lastSpace($slice, $min) ?? $sliceLength;
            $cut = max(1, min($cut, $sliceLength - 1));

            $piece = trim(utf8_substr($slice, 0, $cut));
            if ($piece !== '') {
                $chunks[] = $piece;
            }

            $step = $cut - $overlap;
            $offset += $step > 0 ? $step : $cut;
        }

        return array_values(array_unique($chunks));
    }

    private static function lastSentenceEnd(string $slice, int $min): ?int
    {
        if (preg_match_all('/[.!?…](?:\s|$)/u', $slice, $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }
        if ($matches[0] === []) {
            return null;
        }

        $last = end($matches[0]);
        if (!is_array($last)) {
            return null;
        }
        $bytePos = (int) $last[1];
        $position = utf8_length(substr($slice, 0, $bytePos));

        return $position >= $min ? $position + 1 : null;
    }

    private static function lastSpace(string $slice, int $min): ?int
    {
        $position = utf8_rpos($slice, ' ');
        if ($position === false || $position < $min) {
            return null;
        }
        return $position;
    }
}
