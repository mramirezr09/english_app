<?php

declare(strict_types=1);

/**
 * Genera titulos tematicos para las lecciones ya enriquecidas.
 *
 * Uso:
 *   php backend/workers/retitle_lessons.php --all [--force]
 *   php backend/workers/retitle_lessons.php --lesson 12 [--force]
 */

require_once __DIR__ . '/bootstrap.php';

use App\Models\Lesson;
use App\Services\Titler;

[$positional, $options] = worker_parse_args($argv, ['lesson']);

$force = isset($options['force']);
$lessons = new Lesson();

if (isset($options['lesson'])) {
    $lesson = $lessons->find((int) $options['lesson']);
    $targets = $lesson !== null ? [$lesson] : [];
} else {
    $targets = $lessons->all();
}

$titler = new Titler();
$updated = 0;
$skipped = 0;
$failed = 0;

foreach ($targets as $lesson) {
    $transcription = trim((string) ($lesson['transcription'] ?? ''));
    $explanation = trim((string) ($lesson['explanation'] ?? ''));

    if ($transcription === '' && $explanation === '') {
        $skipped++;
        continue;
    }
    if (!$force && !Titler::isGenericTitle($lesson)) {
        $skipped++;
        continue;
    }

    $label = 'Leccion ' . (int) $lesson['id'] . ' (' . (string) $lesson['file_name'] . ')';
    worker_log('Generando titulo: ' . $label . '...');

    $title = $titler->generate($transcription, $explanation, 'worker_log');
    if ($title === null) {
        worker_log('Aviso: sin titulo para ' . $label . '.');
        $failed++;
        continue;
    }

    $lessons->saveTitle((int) $lesson['id'], $title);
    worker_log('Titulo guardado: ' . $title);
    $updated++;
}

worker_log('Titulos actualizados: ' . $updated . ' | omitidos: ' . $skipped . ' | fallidos: ' . $failed);
exit($failed > 0 ? 1 : 0);
