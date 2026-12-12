<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;
use App\Models\LessonChunk;

/**
 * Busqueda hibrida para el chat: FTS5 (palabras clave) + embeddings de Ollama
 * (similitud semantica multilingue). Si Ollama no esta disponible, FTS5 sigue
 * funcionando.
 */
final class Retriever
{
    private const MAX_VECTORS = 8000;

    /**
     * @return array<int, array{lesson:array, chunks:array<int, array{kind:string, text:string, score:float}>, score:float}>
     */
    public function search(string $query, int $maxLessons = 4, int $chunksPerLesson = 2): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $chunks = new LessonChunk();
        $ranked = [];

        // 1) Palabras clave (funciona aunque Ollama este caido).
        $match = $this->matchQuery($query);
        if ($match !== '') {
            try {
                foreach ($chunks->search($match, 30) as $rank => $row) {
                    $id = (int) $row['id'];
                    $ranked[$id] = [
                        'row'   => $row,
                        'score' => ($ranked[$id]['score'] ?? 0.0) + 1.0 / (60 + $rank + 1),
                    ];
                }
            } catch (\Throwable $e) {
                // Una expresion FTS invalida nunca debe romper el chat.
            }
        }

        // 2) Similitud semantica (pregunta en espanol contra transcripcion en ingles).
        $vectors = Ollama::embed($query, 30);
        if ($vectors !== null) {
            $queryVector = $vectors[0] ?? [];
            if ($queryVector !== []) {
                foreach ($chunks->withEmbeddings(self::MAX_VECTORS) as $row) {
                    $vector = Ollama::blobToVector((string) $row['embedding'], (int) $row['embedding_dims']);
                    if ($vector === []) {
                        continue;
                    }
                    $cosine = $this->cosine($queryVector, $vector);
                    if ($cosine < $this->minCosine()) {
                        continue;
                    }
                    $id = (int) $row['id'];
                    if (!isset($ranked[$id])) {
                        $ranked[$id] = ['row' => $row, 'score' => 0.0];
                    }
                    $ranked[$id]['score'] += 2.0 * $cosine;
                }
            }
        }

        if ($ranked === []) {
            return [];
        }

        // 3) Agrupar por leccion y quedarse con los mejores fragmentos.
        $groups = [];
        foreach ($ranked as $item) {
            $lessonId = (int) $item['row']['lesson_id'];
            if (!isset($groups[$lessonId])) {
                $groups[$lessonId] = ['lesson_id' => $lessonId, 'score' => 0.0, 'chunks' => []];
            }
            $groups[$lessonId]['score'] = max($groups[$lessonId]['score'], (float) $item['score']);
            $groups[$lessonId]['chunks'][] = [
                'kind'  => (string) $item['row']['kind'],
                'text'  => (string) $item['row']['text'],
                'score' => (float) $item['score'],
            ];
        }

        foreach ($groups as &$group) {
            usort($group['chunks'], static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $group['chunks'] = array_slice($group['chunks'], 0, max(1, $chunksPerLesson));
        }
        unset($group);

        usort($groups, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $groups = array_slice($groups, 0, max(1, $maxLessons));

        $lessons = new Lesson();
        $result = [];
        foreach ($groups as $group) {
            $lesson = $lessons->find($group['lesson_id']);
            if ($lesson === null) {
                continue;
            }
            $result[] = [
                'lesson' => $lesson,
                'chunks' => $group['chunks'],
                'score'  => $group['score'],
            ];
        }

        return $result;
    }

    /**
     * Lecciones que ya tienen contenido procesado (catalogo para el profesor).
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalog(int $limit = 150): array
    {
        $out = [];
        foreach ((new Lesson())->all() as $lesson) {
            if (empty($lesson['transcription']) && empty($lesson['explanation'])) {
                continue;
            }
            $out[] = $lesson;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * @return array{lessons:int, chunks:int, embedded:int}
     */
    public function stats(): array
    {
        return (new LessonChunk())->stats();
    }

    public static function levelOf(string $fileName): string
    {
        $dir = str_replace('\\', '/', dirname($fileName));
        return ($dir !== '.' && $dir !== '') ? $dir : 'General';
    }

    /**
     * Convierte la pregunta en una expresion FTS5 segura (palabras unidas con OR).
     */
    private function matchQuery(string $query): string
    {
        $text = utf8_lower($query);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $stop = [
            'que', 'como', 'cuando', 'donde', 'porque', 'para', 'con', 'los', 'las', 'una',
            'unos', 'unas', 'del', 'este', 'esta', 'esto', 'estos', 'estas', 'son', 'ser',
            'hay', 'fue', 'por', 'mas', 'pero', 'sus', 'les', 'nos', 'mi', 'tu', 'su',
            'al', 'se', 'lo', 'la', 'el', 'de', 'en', 'y', 'o', 'a', 'un',
            'the', 'and', 'you', 'that', 'what', 'when', 'how', 'why', 'does', 'with',
            'have', 'has', 'are', 'was', 'were', 'for', 'this', 'these', 'those',
        ];

        $words = array_values(array_unique(array_filter(
            $words,
            static fn (string $word): bool => utf8_length($word) >= 3 && !in_array($word, $stop, true)
        )));

        if ($words === []) {
            return '';
        }

        $words = array_slice($words, 0, 12);

        return implode(' OR ', array_map(
            static fn (string $word): string => '"' . str_replace('"', '', $word) . '"',
            $words
        ));
    }

    /**
     * Umbral de similitud (coseno) calibrado para qwen3-embedding en este
     * corpus. Configurable en ai_config.json (ollama.min_cosine).
     */
    private function minCosine(): float
    {
        $cfg = AiConfig::load();
        $value = (float) ($cfg['ollama']['min_cosine'] ?? 0.48);
        return min(0.95, max(0.05, $value));
    }

    /**
     * @param float[] $a
     * @param float[] $b
     */
    private function cosine(array $a, array $b): float    {
        $count = min(count($a), count($b));
        if ($count === 0) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }

        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
