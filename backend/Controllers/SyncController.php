<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Request;
use App\Models\Lesson;
use App\Models\LessonChunk;
use App\Services\AiConfig;
use App\Services\Ffmpeg;
use App\Services\LessonProcessor;
use App\Services\Ollama;
use App\Services\ProcessRunner;
use App\Services\Whisper;

final class SyncController extends Controller
{
    public function index(array $params = []): void
    {
        $videoDir = AiConfig::videoDir();
        $model = new Lesson();

        if ($videoDir !== '' && is_dir($videoDir)) {
            foreach ($this->scanVideos($videoDir) as $relative) {
                $model->insertIfMissing($relative, pathinfo($relative, PATHINFO_FILENAME));
            }
        }

        $this->view('sync.index', [
            'title'         => 'Gestion de Lecciones',
            'lessons'       => $model->allByFileName(),
            'stats'         => $model->stats(),
            'config'        => AiConfig::load(),
            'whisperModels' => Config::WHISPER_MODELS,
            'logs'          => ProcessRunner::recentLogs(8),
            'chunkStats'    => (new LessonChunk())->stats(),
            'ollama'        => Ollama::diagnostics(),
            'prerequisites' => [
                'ffmpeg'       => Ffmpeg::binary(),
                'whisper'      => Whisper::activeBinary(),
                'engine'       => Whisper::engineLabel(),
                'model'        => Whisper::activeModelPath(Whisper::defaultModel()),
                'model_exists' => Whisper::activeModelExists(Whisper::defaultModel()),
                'ready'        => Whisper::ready() && Ffmpeg::binary() !== null,
            ],
            'status'        => $this->statusMessage((string) Request::query('status', '')),
        ]);
    }

    public function processAll(array $params = []): void
    {
        $whisper = $this->resolveWhisper(Request::query('whisper'));
        if (($error = $this->missingPrerequisite($whisper)) !== null) {
            $this->redirect('/sync?status=' . $error);
            return;
        }
        (new LessonProcessor())->processAll($whisper);
        $this->redirect('/sync?status=processing&whisper=' . urlencode($whisper));
    }

    public function processOne(array $params): void
    {
        $whisper = $this->resolveWhisper(Request::query('whisper'));
        if (($error = $this->missingPrerequisite($whisper)) !== null) {
            $this->redirect('/sync?status=' . $error);
            return;
        }
        $file = (string) $params['file'];
        (new LessonProcessor())->processOne($file, $whisper);
        $this->redirect('/sync?status=processing_one&file=' . urlencode($file));
    }

    public function reEnrich(array $params): void
    {
        (new LessonProcessor())->reEnrich($params['id']);
        $this->redirect('/sync?status=re_enrich');
    }

    public function indexLessons(array $params = []): void
    {
        (new LessonProcessor())->indexAll();
        $this->redirect('/sync?status=indexing');
    }

    public function retitleLessons(array $params = []): void
    {
        (new LessonProcessor())->retitleAll();
        $this->redirect('/sync?status=retitling');
    }

    public function live(array $params = []): void
    {
        set_time_limit(0);
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');

        $file = (string) Request::query('file', '');
        if ($file === '') {
            echo "data: Error: no se especifico ningun archivo\n\n";
            return;
        }

        $whisper = $this->resolveWhisper(Request::query('whisper'));
        (new LessonProcessor())->streamLive($file, $whisper);
    }

    /**
     * Recursively collect .mp4 files, returned as paths relative to $videoDir
     * (e.g. "4A/Regla_1.mp4"), sorted for a stable listing.
     *
     * @return string[]
     */
    private function scanVideos(string $videoDir): array
    {
        $base = rtrim(str_replace('\\', '/', realpath($videoDir) ?: $videoDir), '/');
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'mp4') {
                continue;
            }
            $path = str_replace('\\', '/', $fileInfo->getPathname());
            $files[] = ltrim(substr($path, strlen($base)), '/');
        }

        sort($files);
        return $files;
    }

    private function resolveWhisper(mixed $requested): string
    {
        $default = AiConfig::load()['whisper']['model'];
        $value = is_string($requested) ? $requested : '';
        return in_array($value, Config::WHISPER_MODELS, true) ? $value : $default;
    }

    /**
     * @return string|null status code when a native dependency is missing
     */
    private function missingPrerequisite(?string $whisperModel = null): ?string
    {
        if (ProcessRunner::resolveBinary(AiConfig::phpBinary()) === null) {
            return 'php_missing';
        }
        if (Ffmpeg::binary() === null) {
            return 'ffmpeg_missing';
        }
        $model = $whisperModel ?: Whisper::defaultModel();
        $status = Whisper::missingStatus($model);
        if ($status !== null) {
            return $status;
        }
        return null;
    }

    private function statusMessage(string $status): string
    {
        return match ($status) {
            'processing'          => 'Procesando los videos pendientes en segundo plano. Recarga la pagina en unos minutos.',
            'processing_one'      => 'Procesando el archivo en segundo plano.',
            're_enrich'           => 'Regenerando la explicacion y los ejercicios con IA.',
            'indexing'            => 'Indexando las lecciones para el chat en segundo plano. Recarga en unos minutos.',
            'retitling'           => 'Generando titulos tematicos con IA en segundo plano. Recarga en unos minutos.',
            'reset'               => 'Leccion reseteada exitosamente.',
            'php_missing'         => 'No se encontro el binario de PHP configurado (paths.php en ai_config.json).',
            'ffmpeg_missing'      => 'No se encontro ffmpeg. Configura la ruta en /settings o en FFMPEG_BIN.',
            'whisper_missing'     => 'No hay motor Whisper disponible. Instala whisper.cpp o el CLI de openai-whisper y configura el motor en /settings.',
            'whisper_model_missing' => 'Falta el modelo ggml de whisper.cpp. Descargalo desde /settings o cambia el motor a openai-whisper.',
            default               => '',
        };
    }
}
