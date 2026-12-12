<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;
use App\Models\LessonChunk;

/**
 * Indexa las lecciones para el chat: fragmenta transcripcion y explicacion,
 * mantiene la tabla FTS5 y genera embeddings con Ollama.
 *
 * Es idempotente: los fragmentos sin cambios se reutilizan (incluido su
 * embedding) gracias al hash del contenido.
 */
final class Indexer
{
    private const EMBED_BATCH = 16;

    /**
     * @return array{chunks:int, embedded:int, reused:int, removed:int, embeddings:bool}
     */
    public function indexLesson(
        int $lessonId,
        bool $force = false,
        bool $embeddings = true,
        ?callable $log = null
    ): array {
        $log = $log ?? static function (string $line): void {
            echo $line . PHP_EOL;
        };

        $lesson = (new Lesson())->find($lessonId);
        if ($lesson === null) {
            $log('Error: no existe la leccion ' . $lessonId . '.');
            return ['chunks' => 0, 'embedded' => 0, 'reused' => 0, 'removed' => 0, 'embeddings' => false];
        }

        $chunks = $this->buildChunks($lesson);
        if ($chunks === []) {
            $log('Leccion ' . $lessonId . ': sin transcripcion ni explicacion, no se indexa.');
            return ['chunks' => 0, 'embedded' => 0, 'reused' => 0, 'removed' => 0, 'embeddings' => false];
        }

        $model = new LessonChunk();
        if ($force) {
            $model->deleteForLesson($lessonId);
        }

        $existing = [];
        if (!$force) {
            foreach ($model->forLesson($lessonId) as $row) {
                $existing[(string) $row['content_hash']] = $row;
            }
        }

        $embedModel = Ollama::embedModel();
        $keep = [];
        $pending = [];
        $reused = 0;

        foreach ($chunks as $index => $chunk) {
            $hash = hash('sha256', $chunk['kind'] . '|' . $chunk['text']);

            if (isset($existing[$hash])) {
                $row = $existing[$hash];
                $id = (int) $row['id'];
                $model->updateIndex($id, $chunk['kind'], $index);
                $keep[$id] = true;
                $reused++;

                $hasEmbedding = !empty($row['has_embedding'])
                    && (string) ($row['embedding_model'] ?? '') === $embedModel;
                if ($embeddings && !$hasEmbedding) {
                    $pending[] = ['id' => $id, 'text' => $chunk['text']];
                }
                continue;
            }

            $id = $model->insert($lessonId, $chunk['kind'], $index, $chunk['text'], $hash);
            $keep[$id] = true;
            if ($embeddings) {
                $pending[] = ['id' => $id, 'text' => $chunk['text']];
            }
        }

        $removed = 0;
        foreach ($existing as $row) {
            if (!isset($keep[(int) $row['id']])) {
                $model->delete((int) $row['id']);
                $removed++;
            }
        }

        $embedded = 0;
        $embeddingsOk = $embeddings;
        if ($pending !== []) {
            [$embedded, $embeddingsOk] = $this->embedPending($pending, $log);
        }

        $log('Leccion ' . $lessonId . ' indexada: ' . count($chunks) . ' fragmentos'
            . ($embedded > 0 ? ', ' . $embedded . ' con embeddings' : '')
            . ($reused > 0 ? ', ' . $reused . ' reutilizados' : '')
            . ($removed > 0 ? ', ' . $removed . ' obsoletos' : '')
            . ($embeddings && !$embeddingsOk ? ' (solo texto: Ollama no disponible)' : '')
            . '.');

        return [
            'chunks'     => count($chunks),
            'embedded'   => $embedded,
            'reused'     => $reused,
            'removed'    => $removed,
            'embeddings' => $embeddingsOk,
        ];
    }

    /**
     * @return array{lessons:int, skipped:int, chunks:int, embedded:int}
     */
    public function indexAll(bool $force = false, bool $embeddings = true, ?callable $log = null): array
    {
        $log = $log ?? static function (string $line): void {
            echo $line . PHP_EOL;
        };

        if ($embeddings && !Ollama::isAvailable()) {
            $log('Aviso: Ollama no responde en ' . Ollama::baseUrl()
                . '. Se indexa solo texto (la busqueda por palabras clave sigue funcionando).');
            $embeddings = false;
        }

        $lessons = (new Lesson())->all();
        $indexed = 0;
        $skipped = 0;

        foreach ($lessons as $lesson) {
            if (empty($lesson['transcription']) && empty($lesson['explanation'])) {
                $skipped++;
                continue;
            }
            $stats = $this->indexLesson((int) $lesson['id'], $force, $embeddings, $log);
            if ($stats['chunks'] > 0) {
                $indexed++;
            }
        }

        $total = (new LessonChunk())->stats();
        $log('Indexado completo: ' . $indexed . ' lecciones con contenido, ' . $skipped
            . ' sin contenido, ' . $total['chunks'] . ' fragmentos en total ('
            . $total['embedded'] . ' con embeddings).');

        return [
            'lessons'  => $indexed,
            'skipped'  => $skipped,
            'chunks'   => $total['chunks'],
            'embedded' => $total['embedded'],
        ];
    }

    /**
     * @return array<int, array{kind:string, text:string}>
     */
    private function buildChunks(array $lesson): array
    {
        $chunks = [];

        $transcription = trim((string) ($lesson['transcription'] ?? ''));
        if ($transcription !== '') {
            foreach (Chunker::transcript($transcription) as $text) {
                $chunks[] = ['kind' => 'transcript', 'text' => $text];
            }
        }

        $explanation = trim((string) ($lesson['explanation'] ?? ''));
        if ($explanation !== '') {
            foreach (Chunker::explanation($explanation) as $text) {
                $chunks[] = ['kind' => 'explanation', 'text' => $text];
            }
        }

        return $chunks;
    }

    /**
     * @param array<int, array{id:int, text:string}> $pending
     * @return array{0:int, 1:bool} [embedding count, ollama ok]
     */
    private function embedPending(array $pending, callable $log): array
    {
        if (!Ollama::isAvailable()) {
            $log('Aviso: Ollama no responde en ' . Ollama::baseUrl()
                . '. Los fragmentos quedan sin embeddings y se pueden completar luego con el indexador.');
            return [0, false];
        }

        $done = 0;
        $total = count($pending);
        $model = new LessonChunk();

        foreach (array_chunk($pending, self::EMBED_BATCH) as $batch) {
            $vectors = Ollama::embed(array_column($batch, 'text'), 180);
            if ($vectors === null) {
                $log('Aviso: Ollama no pudo generar embeddings ('
                    . (Ollama::lastError() ?? 'sin detalle') . ').');
                return [$done, false];
            }

            foreach ($batch as $index => $item) {
                $vector = $vectors[$index] ?? null;
                if (!is_array($vector) || $vector === []) {
                    continue;
                }
                $model->updateEmbedding(
                    (int) $item['id'],
                    Ollama::vectorToBlob($vector),
                    Ollama::embedModel(),
                    count($vector)
                );
                $done++;
            }

            $log('Embeddings: ' . $done . '/' . $total . '...');
        }

        return [$done, true];
    }
}
