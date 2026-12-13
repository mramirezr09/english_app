<?php

declare(strict_types=1);

/**
 * Descarga un modelo de voz de Piper en storage/models/piper.
 *
 * Uso:
 *   php bin/download-piper-model.php                              # en_US-lessac-medium
 *   php bin/download-piper-model.php en_US-amy-medium
 *   php bin/download-piper-model.php en_US-lessac-medium --force
 *
 * El binario de Piper se instala aparte (ver README): debe quedar en
 * storage/bin/piper/piper (o piper.exe en Windows) o en el PATH.
 */

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Services\Piper;

$args = array_values(array_filter(
    array_slice($argv ?? [], 1),
    static fn (string $arg): bool => !str_starts_with($arg, '--')
));
$force = in_array('--force', $argv ?? [], true);
$voice = trim((string) ($args[0] ?? Piper::modelName()));

if (preg_match('/^[a-z]{2}_[A-Z]{2}-[A-Za-z0-9_]+-[a-z]+$/', $voice) !== 1) {
    fwrite(STDERR, 'Nombre de voz invalido: ' . $voice . PHP_EOL);
    fwrite(STDERR, 'Ejemplo: en_US-lessac-medium' . PHP_EOL);
    exit(1);
}

$parts = explode('-', $voice);
$locale = $parts[0];
$speaker = $parts[1] ?? '';
$quality = $parts[2] ?? 'medium';
$language = substr($locale, 0, 2);

$baseUrl = 'https://huggingface.co/rhasspy/piper-voices/resolve/main/'
    . $language . '/' . $locale . '/' . $speaker . '/' . $quality . '/' . $voice;

$dir = Piper::modelsDir();
if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, 'No se pudo crear ' . $dir . PHP_EOL);
    exit(1);
}

/**
 * @return bool true cuando el archivo quedo descargado y valido
 */
$download = static function (string $url, string $target, int $minBytes) use ($force): bool {
    if (is_file($target) && filesize($target) >= $minBytes && !$force) {
        echo 'Ya existe: ' . $target . ' (' . round(filesize($target) / 1048576, 1) . ' MB)' . PHP_EOL;
        return true;
    }

    echo 'Descargando ' . basename($target) . PHP_EOL;
    $tmp = $target . '.part';
    @unlink($tmp);

    if (extension_loaded('curl')) {
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            fwrite(STDERR, 'No se pudo abrir ' . $tmp . PHP_EOL);
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT        => 0,
            CURLOPT_USERAGENT      => 'english-app/1.0',
        ]);
        $ok = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        if (!$ok) {
            @unlink($tmp);
            fwrite(STDERR, 'Error de descarga: ' . $error . PHP_EOL);
            return false;
        }
    } else {
        $in = @fopen($url, 'rb', false, stream_context_create([
            'http' => ['timeout' => 600, 'user_agent' => 'english-app/1.0'],
        ]));
        if ($in === false) {
            fwrite(STDERR, 'No se pudo descargar (falta curl y allow_url_fopen).' . PHP_EOL);
            return false;
        }
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
    }

    if (!is_file($tmp) || filesize($tmp) < $minBytes) {
        @unlink($tmp);
        fwrite(STDERR, 'La descarga quedo vacia o incompleta: ' . basename($target) . PHP_EOL);
        return false;
    }

    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        fwrite(STDERR, 'No se pudo mover el archivo a ' . $target . PHP_EOL);
        return false;
    }

    echo 'Listo: ' . $target . ' (' . round(filesize($target) / 1048576, 1) . ' MB)' . PHP_EOL;
    return true;
};

$ok = $download($baseUrl . '.onnx', $dir . DIRECTORY_SEPARATOR . $voice . '.onnx', 1048576);
$ok = $download($baseUrl . '.onnx.json', $dir . DIRECTORY_SEPARATOR . $voice . '.onnx.json', 100) && $ok;

if (!$ok) {
    exit(1);
}

echo PHP_EOL . 'Voz instalada en ' . $dir . PHP_EOL;
echo 'Recuerda el binario de Piper: debe quedar en storage/bin/piper/piper ' . PHP_EOL;
echo 'o en el PATH (https://github.com/rhasspy/piper/releases).' . PHP_EOL;
echo 'Prueba: echo "Hello!" | storage/bin/piper/piper --model '
    . $dir . DIRECTORY_SEPARATOR . $voice . '.onnx --output_file /tmp/piper.wav' . PHP_EOL;
