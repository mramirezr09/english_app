<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/**
 * Mensajes de las conversaciones del chat con el profesor.
 */
final class ChatMessage extends Model
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function forSession(int $sessionId, int $limit = 200): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM chat_messages WHERE session_id = ? ORDER BY id ASC LIMIT ?'
        );
        $stmt->bindValue(1, $sessionId, \PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Ultimos mensajes de la sesion, en orden cronologico.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentForSession(int $sessionId, int $limit = 10): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM chat_messages WHERE session_id = ? ORDER BY id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $sessionId, \PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        return array_reverse($stmt->fetchAll());
    }

    /**
     * @param array<int, array{id:int, title:string, level:string}>|null $sources
     */
    public function add(int $sessionId, string $role, string $content, ?array $sources = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO chat_messages (session_id, role, content, sources, created_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sessionId,
            $role,
            $content,
            $sources !== null ? json_encode($sources, JSON_UNESCAPED_UNICODE) : null,
            date('Y-m-d H:i:s'),
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function deleteForSession(int $sessionId): int
    {
        $stmt = $this->db->prepare('DELETE FROM chat_messages WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        return $stmt->rowCount();
    }
}
