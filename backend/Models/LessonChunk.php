<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;
use PDO;

/**
 * Fragmentos indexados de las lecciones (transcripcion y explicacion) para el
 * chat global. La busqueda por palabras clave usa la tabla FTS5
 * lesson_chunks_fts, que los triggers mantienen sincronizada.
 */
final class LessonChunk extends Model
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function forLesson(int $lessonId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, lesson_id, kind, chunk_index, text, content_hash,
                    CASE WHEN embedding IS NULL THEN 0 ELSE 1 END AS has_embedding,
                    embedding_model, embedding_dims
             FROM lesson_chunks
             WHERE lesson_id = ?
             ORDER BY chunk_index'
        );
        $stmt->execute([$lessonId]);
        return $stmt->fetchAll();
    }

    public function deleteForLesson(int $lessonId): int
    {
        $stmt = $this->db->prepare('DELETE FROM lesson_chunks WHERE lesson_id = ?');
        $stmt->execute([$lessonId]);
        return $stmt->rowCount();
    }

    public function delete(int $id): void
    {
        $stmt = $this->db->prepare('DELETE FROM lesson_chunks WHERE id = ?');
        $stmt->execute([$id]);
    }

    public function insert(int $lessonId, string $kind, int $index, string $text, string $hash): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lesson_chunks (lesson_id, kind, chunk_index, text, content_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$lessonId, $kind, $index, $text, $hash, date('Y-m-d H:i:s')]);
        return (int) $this->db->lastInsertId();
    }

    public function updateIndex(int $id, string $kind, int $index): void
    {
        $stmt = $this->db->prepare('UPDATE lesson_chunks SET kind = ?, chunk_index = ? WHERE id = ?');
        $stmt->execute([$kind, $index, $id]);
    }

    public function updateEmbedding(int $id, string $blob, string $model, int $dims): void
    {
        $stmt = $this->db->prepare(
            'UPDATE lesson_chunks SET embedding = ?, embedding_model = ?, embedding_dims = ? WHERE id = ?'
        );
        $stmt->bindValue(1, $blob, PDO::PARAM_LOB);
        $stmt->bindValue(2, $model);
        $stmt->bindValue(3, $dims, PDO::PARAM_INT);
        $stmt->bindValue(4, $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function withEmbeddings(int $limit = 8000): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, lesson_id, kind, text, embedding, embedding_dims, embedding_model
             FROM lesson_chunks
             WHERE embedding IS NOT NULL
             ORDER BY lesson_id, chunk_index
             LIMIT ?'
        );
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Busqueda FTS5. El caller arma la expresion MATCH (palabras unidas con OR).
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $match, int $limit = 30): array
    {
        if (trim($match) === '') {
            return [];
        }

        $stmt = $this->db->prepare(
            'SELECT c.id, c.lesson_id, c.kind, c.text, bm25(lesson_chunks_fts) AS rank
             FROM lesson_chunks_fts
             JOIN lesson_chunks c ON c.id = lesson_chunks_fts.rowid
             WHERE lesson_chunks_fts MATCH ?
             ORDER BY rank
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$match]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{lessons:int, chunks:int, embedded:int}
     */
    public function stats(): array
    {
        try {
            $row = $this->db->query(
                'SELECT COUNT(DISTINCT lesson_id) AS lessons,
                        COUNT(*) AS chunks,
                        SUM(CASE WHEN embedding IS NOT NULL THEN 1 ELSE 0 END) AS embedded
                 FROM lesson_chunks'
            )->fetch();
        } catch (\Throwable $e) {
            // Esquema de chat pendiente: php bin/migrate_chat.php
            return ['lessons' => 0, 'chunks' => 0, 'embedded' => 0];
        }

        return [
            'lessons'  => (int) ($row['lessons'] ?? 0),
            'chunks'   => (int) ($row['chunks'] ?? 0),
            'embedded' => (int) ($row['embedded'] ?? 0),
        ];
    }
}
