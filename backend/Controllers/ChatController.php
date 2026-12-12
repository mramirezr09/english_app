<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\AiService;
use App\Services\Markdown;
use App\Services\Ollama;
use App\Services\Professor;
use App\Services\Retriever;

/**
 * Chat global con un profesor de ingles que conoce todas las lecciones.
 *
 * Usa recuperacion hibrida (FTS5 + embeddings de Ollama) y genera la respuesta
 * con AiService/OpenCode, igual que el resto de la app.
 */
final class ChatController extends Controller
{
    public function index(array $params = []): void
    {
        $sessions = new ChatSession();
        $session = $sessions->latest();
        $messages = [];

        if ($session !== null) {
            $messages = $this->decorateMessages(
                (new ChatMessage())->recentForSession((int) $session['id'], 100)
            );
        }

        $retriever = new Retriever();

        $this->view('chat.index', [
            'title'    => 'Profesor de Ingles',
            'session'  => $session,
            'messages' => $messages,
            'stats'    => $retriever->stats(),
            'ollama'   => Ollama::diagnostics(),
        ]);
    }

    public function message(array $params = []): void
    {
        @set_time_limit(300);

        $input = Request::json();
        $message = trim((string) ($input['message'] ?? ''));
        $sessionId = (int) ($input['session_id'] ?? 0);

        if ($message === '') {
            $this->json(['ok' => false, 'error' => 'Escribe una pregunta.'], 422);
            return;
        }
        $message = str_limit($message, 2000);

        $sessions = new ChatSession();
        $messages = new ChatMessage();

        $session = $sessionId > 0 ? $sessions->find($sessionId) : null;
        if ($session === null) {
            $sessionId = $sessions->create(str_limit($message, 60));
        } elseif (trim((string) ($session['title'] ?? '')) === '') {
            $sessions->setTitle($sessionId, str_limit($message, 60));
        }

        // El historial se toma antes de guardar la pregunta actual; el prompt
        // la incluye aparte como "PREGUNTA ACTUAL".
        $history = $messages->recentForSession($sessionId, 10);
        $messages->add($sessionId, 'user', $message);
        $sessions->touch($sessionId);

        $retriever = new Retriever();
        $retrieved = $retriever->search($message);
        $catalog = $retriever->catalog(150);

        $text = (new Professor())->answer($message, $history, $retrieved, $catalog);
        if ($text === null || trim($text) === '') {
            $detail = (string) (AiService::lastError() ?? '');
            $this->json([
                'ok'         => false,
                'session_id' => $sessionId,
                'error'      => 'El profesor de IA no esta disponible.'
                    . ($detail !== '' ? ' Detalle: ' . $detail : ' Revisa /settings.'),
            ], 502);
            return;
        }

        $sources = [];
        foreach ($retrieved as $group) {
            $lesson = $group['lesson'];
            $sources[] = [
                'id'    => (int) $lesson['id'],
                'title' => (string) $lesson['title'],
                'level' => Retriever::levelOf((string) $lesson['file_name']),
            ];
        }

        $messages->add($sessionId, 'assistant', $text, $sources);
        $sessions->touch($sessionId);

        $this->json([
            'ok'            => true,
            'session_id'    => $sessionId,
            'response'      => $text,
            'response_html' => Markdown::render($text),
            'sources'       => $sources,
        ]);
    }

    public function newSession(array $params = []): void
    {
        $id = (new ChatSession())->create(null);
        $this->json(['ok' => true, 'session_id' => $id]);
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function decorateMessages(array $messages): array
    {
        $decorated = [];
        foreach ($messages as $message) {
            $sources = [];
            if (!empty($message['sources'])) {
                $decoded = json_decode((string) $message['sources'], true);
                if (is_array($decoded)) {
                    $sources = $decoded;
                }
            }

            $role = (string) $message['role'];
            $content = (string) $message['content'];
            $decorated[] = [
                'id'           => (int) $message['id'],
                'role'         => $role,
                'content'      => $content,
                'content_html' => $role === 'assistant' ? Markdown::render($content) : '',
                'sources'      => $sources,
                'created_at'   => (string) ($message['created_at'] ?? ''),
            ];
        }
        return $decorated;
    }
}
