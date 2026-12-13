<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Services\Piper;

/**
 * Sintesis de voz para las preguntas de la practica oral.
 *
 * Devuelve WAV generado por Piper; si no esta disponible responde 503 y el
 * frontend usa la voz del navegador como respaldo.
 */
final class TtsController extends Controller
{
    public function speak(array $params = []): void
    {
        @set_time_limit(120);

        $text = trim((string) Request::query('text', ''));
        if ($text === '') {
            $this->json(['ok' => false, 'error' => 'Falta el texto.'], 400);
            return;
        }

        $path = Piper::synthesize($text);
        if ($path === null) {
            $this->json([
                'ok'    => false,
                'error' => Piper::lastError() ?? 'La voz Piper no esta disponible.',
            ], 503);
            return;
        }

        $size = @filesize($path) ?: 0;
        header('Content-Type: audio/wav');
        header('Content-Length: ' . $size);
        header('Cache-Control: private, max-age=86400');
        readfile($path);
        exit;
    }
}
