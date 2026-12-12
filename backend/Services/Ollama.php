<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Env;

/**
 * Cliente HTTP minimo para Ollama, usado para embeddings.
 *
 * La generacion de texto sigue pasando por OpenCode/AiService; Ollama solo
 * aporta la busqueda semantica (multilingue espanol <-> ingles). Si Ollama no
 * responde, el chat sigue funcionando con la busqueda FTS5.
 */
final class Ollama
{
    private static ?string $lastError = null;

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * URL base de Ollama: .env (OLLAMA_URL) gana sobre ai_config.json.
     */
    public static function baseUrl(): string
    {
        $fromEnv = trim((string) Env::get('OLLAMA_URL', ''));
        if ($fromEnv === '') {
            $cfg = AiConfig::load();
            $fromEnv = trim((string) ($cfg['ollama']['url'] ?? ''));
        }
        return $fromEnv !== '' ? rtrim($fromEnv, '/') : 'http://127.0.0.1:11434';
    }

    /**
     * Modelo de embeddings: .env (OLLAMA_EMBED_MODEL) gana sobre ai_config.json.
     */
    public static function embedModel(): string
    {
        $fromEnv = trim((string) Env::get('OLLAMA_EMBED_MODEL', ''));
        if ($fromEnv !== '') {
            return $fromEnv;
        }
        $cfg = AiConfig::load();
        $model = trim((string) ($cfg['ollama']['embed_model'] ?? ''));
        return $model !== '' ? $model : 'qwen3-embedding:0.6b';
    }

    public static function timeout(): int
    {
        $cfg = AiConfig::load();
        return max(10, (int) ($cfg['ollama']['timeout'] ?? 120));
    }

    /**
     * Comprobacion rapida de disponibilidad (GET /api/tags).
     */
    public static function isAvailable(): bool
    {
        return self::request('GET', '/api/tags', null, 3) !== null;
    }

    /**
     * Genera embeddings para uno o varios textos con POST /api/embed.
     *
     * @param string|string[] $input
     * @return array<int, array<int, float>>|null un vector por texto de entrada
     */
    public static function embed(string|array $input, ?int $timeout = null): ?array
    {
        self::$lastError = null;

        $texts = is_array($input) ? array_values($input) : [$input];
        $texts = array_values(array_filter(
            array_map(static fn (mixed $t): string => trim((string) $t), $texts),
            static fn (string $t): bool => $t !== ''
        ));
        if ($texts === []) {
            self::$lastError = 'No hay texto para generar embeddings.';
            return null;
        }

        $response = self::request(
            'POST',
            '/api/embed',
            ['model' => self::embedModel(), 'input' => $texts],
            $timeout ?? self::timeout()
        );
        if ($response === null) {
            return null;
        }

        $vectors = $response['embeddings'] ?? null;
        if (!is_array($vectors) || $vectors === []) {
            self::$lastError = 'Ollama no devolvio embeddings.';
            self::log('[ollama] respuestas sin embeddings model=' . self::embedModel());
            return null;
        }

        $normalized = [];
        foreach ($vectors as $vector) {
            if (!is_array($vector) || $vector === []) {
                continue;
            }
            $normalized[] = array_map(static fn (mixed $v): float => (float) $v, array_values($vector));
        }

        if (count($normalized) !== count($texts)) {
            self::$lastError = 'Ollama devolvio ' . count($normalized) . ' vectores para ' . count($texts) . ' textos.';
            self::log('[ollama] ' . self::$lastError);
            return null;
        }

        return $normalized;
    }

    /**
     * @return array{ok:bool,url:string,version:?string,model:string,installed:bool,models:string[],error:?string}
     */
    public static function diagnostics(bool $fresh = false): array
    {
        $cache = Config::tmpDir() . '/ollama_status.json';
        if (!$fresh && is_file($cache)) {
            $data = json_decode((string) file_get_contents($cache), true);
            if (is_array($data)
                && (time() - (int) ($data['ts'] ?? 0)) < 60
                && isset($data['status'])
                && is_array($data['status'])
            ) {
                return $data['status'];
            }
        }

        self::$lastError = null;
        $url = self::baseUrl();
        $version = self::request('GET', '/api/version', null, 3);

        if ($version === null) {
            $status = [
                'ok'        => false,
                'url'       => $url,
                'version'   => null,
                'model'     => self::embedModel(),
                'installed' => false,
                'models'    => [],
                'error'     => self::$lastError ?? 'sin conexion',
            ];
        } else {
            $tags = self::request('GET', '/api/tags', null, 5);
            $models = [];
            foreach ($tags['models'] ?? [] as $model) {
                if (is_array($model) && isset($model['name'])) {
                    $models[] = (string) $model['name'];
                }
            }

            $configured = self::embedModel();
            $status = [
                'ok'        => true,
                'url'       => $url,
                'version'   => isset($version['version']) ? (string) $version['version'] : null,
                'model'     => $configured,
                'installed' => self::modelInstalled($configured, $models),
                'models'    => $models,
                'error'     => $tags === null ? self::$lastError : null,
            ];
        }

        Config::ensureDirectory(Config::tmpDir());
        @file_put_contents($cache, json_encode(['ts' => time(), 'status' => $status], JSON_UNESCAPED_SLASHES));

        return $status;
    }

    /**
     * Empaqueta un vector como float32 little-endian para SQLite BLOB.
     *
     * @param float[] $vector
     */
    public static function vectorToBlob(array $vector): string
    {
        return pack('g*', ...array_values(array_map('floatval', $vector)));
    }

    /**
     * @return float[]
     */
    public static function blobToVector(?string $blob, ?int $dims = null): array
    {
        if ($blob === null || $blob === '' || strlen($blob) % 4 !== 0) {
            return [];
        }
        $vector = array_values(unpack('g*', $blob) ?: []);
        if ($dims !== null && $dims > 0 && count($vector) !== $dims) {
            return [];
        }
        return $vector;
    }

    /**
     * @param string[] $models
     */
    private static function modelInstalled(string $model, array $models): bool
    {
        $hasTag = str_contains($model, ':');
        $base = $hasTag ? substr($model, 0, (int) strpos($model, ':')) : $model;

        foreach ($models as $name) {
            if ($name === $model) {
                return true;
            }
            if (!$hasTag && $name === $model . ':latest') {
                return true;
            }
            if ($name === $base . ':latest') {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function request(string $method, string $path, ?array $payload, int $timeout): ?array
    {
        self::$lastError = null;

        if (!extension_loaded('curl')) {
            self::$lastError = 'La extension curl no esta disponible en PHP.';
            return null;
        }

        $url = self::baseUrl() . $path;
        $handle = curl_init($url);
        if ($handle === false) {
            self::$lastError = 'No se pudo inicializar curl.';
            return null;
        }

        $headers = ['Accept: application/json'];
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                curl_close($handle);
                self::$lastError = 'No se pudo codificar el JSON para Ollama.';
                return null;
            }
            $headers[] = 'Content-Type: application/json';
            curl_setopt($handle, CURLOPT_POST, true);
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        if (strtoupper($method) !== 'POST') {
            curl_setopt($handle, CURLOPT_HTTPGET, true);
        }

        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($handle, CURLOPT_TIMEOUT, max(3, $timeout));
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($raw === false || $raw === '') {
            self::$lastError = $error !== '' ? $error : 'Ollama no respondio en ' . self::baseUrl() . '.';
            return null;
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            self::$lastError = 'Respuesta invalida de Ollama.';
            return null;
        }

        if ($status >= 400) {
            $detail = $data['error'] ?? '';
            self::$lastError = 'Ollama HTTP ' . $status . ($detail !== '' ? ': ' . $detail : '');
            self::log('[ollama] ' . self::$lastError . ' url=' . $url);
            return null;
        }

        return $data;
    }

    private static function log(string $message): void
    {
        Config::ensureDirectory(Config::tmpDir());
        @file_put_contents(
            Config::tmpDir() . '/ollama.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
            FILE_APPEND
        );
    }
}
