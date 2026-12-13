<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Env;

/**
 * TTS neuronal local con Piper (https://github.com/rhasspy/piper).
 *
 * La app usa Piper para leer las preguntas de la practica oral; si el binario
 * o el modelo no estan instalados, el frontend cae a la voz del navegador.
 */
final class Piper
{
    public const DEFAULT_MODEL = 'en_US-lessac-medium';
    private const DEFAULT_LENGTH_SCALE = 1.15;
    private const MAX_TEXT = 600;
    private const CACHE_MAX_AGE = 604800; // 7 dias

    private static ?string $lastError = null;

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    public static function engine(): string
    {
        $cfg = AiConfig::load();
        $engine = strtolower(trim((string) ($cfg['tts']['engine'] ?? 'auto')));
        return in_array($engine, ['auto', 'piper', 'browser'], true) ? $engine : 'auto';
    }

    public static function binary(): ?string
    {
        $cfg = AiConfig::load();
        $configured = trim((string) Env::get('PIPER_BIN', (string) ($cfg['tts']['binary'] ?? '')));

        $names = Shell::isWindows()
            ? ['piper.exe', 'piper.cmd', 'piper.bat', 'piper']
            : ['piper'];

        $base = Config::storageDir() . '/bin/piper';
        $known = [
            $base . '/piper',
            $base . '/piper.exe',
            $base . '/piper/piper',
            $base . '/piper/piper.exe',
        ];

        return Shell::resolveBinary($names, $configured, $known);
    }

    public static function modelsDir(): string
    {
        $cfg = AiConfig::load();
        $dir = trim((string) ($cfg['tts']['models_dir'] ?? ''));
        return $dir !== '' ? AiConfig::absolutePath($dir) : Config::storageDir() . '/models/piper';
    }

    public static function modelName(): string
    {
        $cfg = AiConfig::load();
        $model = trim((string) Env::get('PIPER_MODEL', (string) ($cfg['tts']['model'] ?? '')));
        if ($model === '') {
            return self::DEFAULT_MODEL;
        }
        $name = basename(str_replace('\\', '/', $model));
        return preg_replace('/\.onnx$/i', '', $name) ?: self::DEFAULT_MODEL;
    }

    public static function modelPath(): string
    {
        $cfg = AiConfig::load();
        $model = trim((string) Env::get('PIPER_MODEL', (string) ($cfg['tts']['model'] ?? '')));
        if ($model === '') {
            $model = self::DEFAULT_MODEL;
        }

        if (!str_contains($model, '/') && !str_contains($model, '\\')) {
            $file = preg_match('/\.onnx$/i', $model) === 1 ? $model : $model . '.onnx';
            return self::modelsDir() . DIRECTORY_SEPARATOR . $file;
        }

        if (preg_match('/\.onnx$/i', $model) !== 1) {
            $model .= '.onnx';
        }
        return AiConfig::absolutePath($model);
    }

    public static function lengthScale(): float
    {
        $fromEnv = trim((string) Env::get('PIPER_LENGTH_SCALE', ''));
        if ($fromEnv !== '' && is_numeric($fromEnv)) {
            return min(2.0, max(0.5, (float) $fromEnv));
        }
        $cfg = AiConfig::load();
        $value = (float) ($cfg['tts']['length_scale'] ?? self::DEFAULT_LENGTH_SCALE);
        return min(2.0, max(0.5, $value));
    }

    public static function available(): bool
    {
        if (self::engine() === 'browser') {
            return false;
        }
        $model = self::modelPath();
        return self::binary() !== null && is_file($model) && is_file($model . '.json');
    }

    /**
     * Genera (o reutiliza de cache) un WAV para el texto.
     */
    public static function synthesize(string $text, bool $useCache = true): ?string
    {
        self::$lastError = null;

        if (self::engine() === 'browser') {
            self::$lastError = 'La voz Piper esta desactivada (motor: navegador).';
            return null;
        }

        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $text = str_replace("\0", '', $text);
        if ($text === '') {
            self::$lastError = 'No hay texto para leer.';
            return null;
        }
        $text = str_limit($text, self::MAX_TEXT);

        $binary = self::binary();
        $model = self::modelPath();
        if ($binary === null) {
            self::$lastError = 'No se encontro el binario de Piper. Configuralo en /settings o en PIPER_BIN.';
            return null;
        }
        if (!is_file($model)) {
            self::$lastError = 'Falta el modelo de Piper: ' . $model;
            return null;
        }
        if (!is_file($model . '.json')) {
            self::$lastError = 'Falta el archivo de configuracion del modelo: ' . $model . '.json';
            return null;
        }

        if ($useCache) {
            $out = self::cachePath($text);
            if (is_file($out) && filesize($out) > 1024) {
                return $out;
            }
        } else {
            $out = Config::tmpDir() . DIRECTORY_SEPARATOR . 'tts_' . bin2hex(random_bytes(6)) . '.wav';
        }

        Config::ensureDirectory(dirname($out));

        $result = Shell::run(
            [
                $binary,
                '--model', $model,
                '--output_file', $out,
                '--length_scale', number_format(self::lengthScale(), 2, '.', ''),
            ],
            $text,
            60
        );

        if ($result['timeout']) {
            self::$lastError = 'Piper excedio el tiempo limite.';
            @unlink($out);
            self::log('[piper] timeout model=' . basename($model));
            return null;
        }
        if (!is_file($out) || filesize($out) < 1024) {
            $detail = trim($result['stderr']) !== '' ? trim($result['stderr']) : trim($result['stdout']);
            self::$lastError = 'Piper no genero audio'
                . ($detail !== '' ? ': ' . str_limit($detail, 300) : ' (exit ' . $result['exit'] . ').');
            @unlink($out);
            self::log('[piper] error exit=' . $result['exit'] . ': ' . str_limit($detail, 500));
            return null;
        }

        if (random_int(1, 20) === 1) {
            self::cleanup();
        }

        return $out;
    }

    public static function cachePath(string $text): string
    {
        $key = sha1(self::modelName() . '|' . self::lengthScale() . '|' . $text);
        return Config::tmpDir() . DIRECTORY_SEPARATOR . 'tts' . DIRECTORY_SEPARATOR . $key . '.wav';
    }

    public static function cleanup(int $maxAge = self::CACHE_MAX_AGE): void
    {
        $cut = time() - max(3600, $maxAge);
        foreach (glob(Config::tmpDir() . '/tts/*.wav') ?: [] as $file) {
            if (@filemtime($file) < $cut) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array{
     *   engine:string, binary:?string, model:string, model_name:string,
     *   model_exists:bool, config_exists:bool, length_scale:float, available:bool
     * }
     */
    public static function diagnostics(): array
    {
        $model = self::modelPath();
        return [
            'engine'       => self::engine(),
            'binary'       => self::binary(),
            'model'        => $model,
            'model_name'   => self::modelName(),
            'model_exists' => is_file($model),
            'config_exists' => is_file($model . '.json'),
            'length_scale' => self::lengthScale(),
            'available'    => self::available(),
        ];
    }

    private static function log(string $message): void
    {
        Config::ensureDirectory(Config::tmpDir());
        @file_put_contents(
            Config::tmpDir() . '/piper.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
            FILE_APPEND
        );
    }
}
