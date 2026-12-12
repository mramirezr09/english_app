<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Core\Model;

try {
    $db = Model::connection();
    $db->exec('CREATE TABLE IF NOT EXISTS lessons (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        file_name TEXT UNIQUE,
        title TEXT,
        transcription TEXT,
        explanation TEXT,
        exercises TEXT,
        completed INTEGER DEFAULT 0
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS exam_questions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lesson_id INTEGER,
        level TEXT,
        type TEXT NOT NULL,
        prompt TEXT NOT NULL,
        options TEXT,
        answer TEXT NOT NULL,
        alt_answers TEXT,
        explanation TEXT,
        difficulty INTEGER DEFAULT 1,
        source TEXT DEFAULT \'ai\',
        created_at TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_exam_questions_lesson ON exam_questions (lesson_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_exam_questions_level ON exam_questions (level)');

    $db->exec('CREATE TABLE IF NOT EXISTS exam_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        scope TEXT NOT NULL,
        scope_ref TEXT,
        status TEXT DEFAULT \'in_progress\',
        total INTEGER NOT NULL,
        score REAL,
        passed INTEGER DEFAULT 0,
        paper TEXT,
        details TEXT,
        started_at TEXT,
        finished_at TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_exam_attempts_status ON exam_attempts (status)');

    // Chat global + indice de lecciones (RAG). Mismo esquema que migrate_chat.php.
    $db->exec('CREATE TABLE IF NOT EXISTS lesson_chunks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lesson_id INTEGER NOT NULL,
        kind TEXT NOT NULL,
        chunk_index INTEGER NOT NULL DEFAULT 0,
        text TEXT NOT NULL,
        content_hash TEXT NOT NULL,
        embedding BLOB,
        embedding_model TEXT,
        embedding_dims INTEGER,
        created_at TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lesson_chunks_lesson ON lesson_chunks (lesson_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lesson_chunks_hash ON lesson_chunks (lesson_id, content_hash)');

    $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS lesson_chunks_fts USING fts5(
        text,
        content='lesson_chunks',
        content_rowid='id',
        tokenize='unicode61 remove_diacritics 2'
    )");
    $db->exec("CREATE TRIGGER IF NOT EXISTS lesson_chunks_ai AFTER INSERT ON lesson_chunks BEGIN
        INSERT INTO lesson_chunks_fts (rowid, text) VALUES (new.id, new.text);
    END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS lesson_chunks_ad AFTER DELETE ON lesson_chunks BEGIN
        INSERT INTO lesson_chunks_fts (lesson_chunks_fts, rowid, text) VALUES ('delete', old.id, old.text);
    END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS lesson_chunks_au AFTER UPDATE OF text ON lesson_chunks BEGIN
        INSERT INTO lesson_chunks_fts (lesson_chunks_fts, rowid, text) VALUES ('delete', old.id, old.text);
        INSERT INTO lesson_chunks_fts (rowid, text) VALUES (new.id, new.text);
    END");

    $db->exec('CREATE TABLE IF NOT EXISTS chat_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT,
        created_at TEXT,
        updated_at TEXT
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS chat_messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id INTEGER NOT NULL,
        role TEXT NOT NULL,
        content TEXT NOT NULL,
        sources TEXT,
        created_at TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_session ON chat_messages (session_id)');
    $db->exec("INSERT INTO lesson_chunks_fts (lesson_chunks_fts) VALUES ('rebuild')");

    echo 'Base de datos y tablas creadas correctamente.' . PHP_EOL;
} catch (PDOException $e) {
    echo 'Error: ' . $e->getMessage() . PHP_EOL;
}
