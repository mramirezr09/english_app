<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Construye el prompt del "profesor" del chat global a partir del catalogo de
 * lecciones, los fragmentos recuperados y el historial de la conversacion.
 */
final class Professor
{
    private const MAX_CATALOG = 150;
    private const MAX_HISTORY = 8;
    private const MAX_CHUNK_CHARS = 1200;

    /**
     * @param array<int, array<string, mixed>> $history mensajes con role/content
     * @param array<int, array{lesson:array, chunks:array}> $retrieved
     * @param array<int, array<string, mixed>> $catalog
     */
    public function answer(string $question, array $history, array $retrieved, array $catalog): ?string
    {
        $prompt = "Eres el Profesor de Ingles de esta plataforma: un profesor experto que ensena a hispanohablantes.\n"
            . "Respondes las dudas del estudiante apoyandote en SUS lecciones y, cuando haga falta, en tu conocimiento general de ingles.\n\n"
            . "REGLAS:\n"
            . "- Responde en espanol; da ejemplos y frases en ingles.\n"
            . "- Si la respuesta esta en el contexto de las lecciones, usala y menciona el titulo de la leccion de donde sale.\n"
            . "- Si el tema no aparece en las lecciones, dilo con naturalidad y responde igual como profesor.\n"
            . "- Nunca inventes que una leccion dice algo que no este en el contexto.\n"
            . "- Se claro y breve. Usa Markdown simple: encabezados con \"###\", negritas con \"**texto**\", "
            . "listas con \"- \". No uses LaTeX ni el simbolo \"$\".\n\n";

        $prompt .= "CATALOGO DE LECCIONES CON CONTENIDO:\n";
        $catalogLines = [];
        foreach (array_slice($catalog, 0, self::MAX_CATALOG) as $lesson) {
            $catalogLines[] = '- #' . (int) $lesson['id'] . ' · '
                . str_limit((string) $lesson['title'], 90)
                . ' (nivel ' . Retriever::levelOf((string) $lesson['file_name']) . ')';
        }
        $prompt .= $catalogLines !== [] ? implode("\n", $catalogLines) . "\n\n" : "(todavia no hay lecciones procesadas)\n\n";

        $prompt .= "CONTEXTO RECUPERADO PARA ESTA PREGUNTA:\n";
        if ($retrieved === []) {
            $prompt .= "(sin coincidencias directas en las lecciones)\n\n";
        } else {
            foreach ($retrieved as $group) {
                $lesson = $group['lesson'];
                $prompt .= '### Leccion #' . (int) $lesson['id'] . ' · "'
                    . str_limit((string) $lesson['title'], 90) . '" (nivel '
                    . Retriever::levelOf((string) $lesson['file_name']) . ")\n";
                foreach ($group['chunks'] as $chunk) {
                    $label = $chunk['kind'] === 'transcript' ? 'TRANSCRIPCION' : 'EXPLICACION';
                    $prompt .= '[' . $label . '] ' . str_limit((string) $chunk['text'], self::MAX_CHUNK_CHARS) . "\n\n";
                }
            }
        }

        $historyLines = [];
        foreach (array_slice($history, -self::MAX_HISTORY) as $message) {
            $role = ($message['role'] ?? 'user') === 'assistant' ? 'Profesor' : 'Estudiante';
            $content = str_limit((string) ($message['content'] ?? ''), 500);
            if ($content !== '') {
                $historyLines[] = $role . ': ' . $content;
            }
        }
        if ($historyLines !== []) {
            $prompt .= "HISTORIAL RECIENTE:\n" . implode("\n", $historyLines) . "\n\n";
        }

        $prompt .= "PREGUNTA ACTUAL DEL ESTUDIANTE:\n" . $question . "\n\n";
        $prompt .= 'Responde ahora como el Profesor.';

        return AiService::ask($prompt, 240);
    }
}
