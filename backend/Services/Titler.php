<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Genera el titulo tematico de una leccion a partir de su contenido.
 *
 * Reemplaza titulos tecnicos como "Regla_1" por el tema central de la clase
 * (por ejemplo "Present Perfect: experiencias y resultados").
 */
final class Titler
{
    private const SCHEMA = [
        'type'       => 'object',
        'properties' => [
            'title' => [
                'type'        => 'string',
                'description' => 'Titulo tematico en espanol, maximo 8 palabras, sin comillas ni punto final',
            ],
        ],
        'required'   => ['title'],
    ];

    public function generate(string $transcription, ?string $explanation, callable $log): ?string
    {
        $context = 'TRANSCRIPCION DE LA CLASE:\n' . str_limit($transcription, 4000);
        if ($explanation !== null && trim($explanation) !== '') {
            $context .= "\n\nEXPLICACION GENERADA:\n" . str_limit($explanation, 2500);
        }

        $prompt = 'Eres un profesor de ingles para hispanohablantes. Lee la clase y crea un titulo '
            . 'tematico corto EN ESPANOL (maximo 8 palabras) que describa el tema central de gramatica '
            . 'o vocabulario. No uses el numero de regla, no empieces con "Leccion" ni "Regla", '
            . 'no uses comillas ni punto final. Ejemplos validos: "Present Perfect: experiencias", '
            . '"Preguntas con do y does", "Vocabulario: aeropuerto y viajes".'
            . "\n\n" . AiJson::schemaPrompt(self::SCHEMA)
            . "\n\n" . $context;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $raw = OpenCode::chat($prompt, ['json_mode' => true, 'timeout' => 180]);
            $decoded = AiJson::decode((string) $raw);
            $title = $this->normalize($decoded);

            if ($title !== null) {
                return $title;
            }

            $log('Intento ' . $attempt . ': titulo invalido ('
                . (OpenCode::lastError() ?? 'respuesta vacia') . '), reintentando...');
        }

        $log('Aviso: no se pudo generar un titulo tematico.');
        return null;
    }

    /**
     * Indica si el titulo actual sigue siendo tecnico (nombre de archivo).
     */
    public static function isGenericTitle(array $lesson): bool
    {
        $title = trim((string) ($lesson['title'] ?? ''));
        if ($title === '') {
            return true;
        }

        $stem = pathinfo((string) ($lesson['file_name'] ?? ''), PATHINFO_FILENAME);
        if ($stem !== '' && strcasecmp($title, $stem) === 0) {
            return true;
        }

        return preg_match('/^(regla|leccion|lesson)[\s_\-#]*\d+$/iu', $title) === 1;
    }

    private function normalize(mixed $decoded): ?string
    {
        if (!is_array($decoded)) {
            return null;
        }

        $title = $decoded['title'] ?? $decoded['titulo'] ?? $decoded['tema'] ?? null;
        if (!is_string($title)) {
            return null;
        }

        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $title = trim($title, " \t\n\r\0\x0B\"'“”‘’");
        $title = rtrim($title, '.');

        if ($title === '') {
            return null;
        }
        if (preg_match('/^(regla|leccion|lesson)\s*[#nº]?\s*\d+$/iu', $title) === 1) {
            return null;
        }

        if (utf8_length($title) > 90) {
            $title = rtrim(utf8_substr($title, 0, 90));
            $space = utf8_rpos($title, ' ');
            if ($space !== false && $space > 40) {
                $title = utf8_substr($title, 0, $space);
            }
        }

        return $title !== '' ? $title : null;
    }
}
