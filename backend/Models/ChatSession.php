<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/**
 * Conversaciones del chat global con el profesor.
 */
final class ChatSession extends Model
{
    public function create(?string $title = null): int
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'INSERT INTO chat_sessions (title, created_at, updated_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$title, $now, $now]);
        return (int) $this->db->lastInsertId();
    }

    public function find(int|string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM chat_sessions WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function latest(): ?array
    {
        $row = $this->db->query(
            'SELECT * FROM chat_sessions ORDER BY updated_at DESC, id DESC LIMIT 1'
        )->fetch();
        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $limit = 20): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM chat_sessions ORDER BY updated_at DESC, id DESC LIMIT ?'
        );
        $stmt->bindValue(1, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function touch(int|string $id): void
    {
        $stmt = $this->db->prepare('UPDATE chat_sessions SET updated_at = ? WHERE id = ?');
        $stmt->execute([date('Y-m-d H:i:s'), $id]);
    }

    public function setTitle(int|string $id, string $title): void
    {
        $stmt = $this->db->prepare('UPDATE chat_sessions SET title = ? WHERE id = ?');
        $stmt->execute([$title, $id]);
    }
}
