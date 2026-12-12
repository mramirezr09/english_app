<?php

declare(strict_types=1);

/**
 * Indexa las lecciones para el chat global (fragmentos + FTS5 + embeddings).
 *
 * Uso:
 *   php backend/workers/index_lessons.php --all
 *   php backend/workers/index_lessons.php --lesson 12 [--force] [--no-embeddings]
 */

require_once __DIR__ . '/bootstrap.php';

use App\Services\Indexer;

[$positional, $options] = worker_parse_args($argv, ['lesson']);

$force = isset($options['force']);
$embeddings = !isset($options['no-embeddings']);
$indexer = new Indexer();

if (isset($options['lesson'])) {
    $lessonId = (int) $options['lesson'];
    if ($lessonId <= 0) {
        worker_log('Uso: php index_lessons.php --lesson <id> [--force] [--no-embeddings]');
        exit(1);
    }
    $stats = $indexer->indexLesson($lessonId, $force, $embeddings, 'worker_log');
    exit($stats['chunks'] > 0 ? 0 : 1);
}

$stats = $indexer->indexAll($force, $embeddings, 'worker_log');
exit(0);
