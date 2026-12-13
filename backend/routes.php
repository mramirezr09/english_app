<?php

declare(strict_types=1);

use App\Controllers\ExamController;
use App\Controllers\ChatController;
use App\Controllers\HomeController;
use App\Controllers\LessonController;
use App\Controllers\SettingsController;
use App\Controllers\SpeechController;
use App\Controllers\SyncController;
use App\Controllers\TtsController;
use App\Controllers\TutorController;
use App\Controllers\VideoController;
use App\Core\Router;

return static function (Router $router): void {
    $router->get('/', [HomeController::class, 'index']);
    $router->get('/index.php', [HomeController::class, 'index']);
    $router->get('/random', [HomeController::class, 'random']);

    $router->get('/videos/{path...}', [VideoController::class, 'stream']);
    $router->head('/videos/{path...}', [VideoController::class, 'stream']);

    $router->get('/lessons/{id}', [LessonController::class, 'show']);
    $router->get('/lessons/{id}/reset', [LessonController::class, 'reset']);
    $router->post('/api/lessons/{id}/complete', [LessonController::class, 'complete']);
    $router->post('/api/tutor', [TutorController::class, 'message']);

    $router->get('/chat', [ChatController::class, 'index']);
    $router->post('/api/chat', [ChatController::class, 'message']);
    $router->post('/api/chat/session', [ChatController::class, 'newSession']);
    $router->post('/api/lessons/{id}/speech/evaluate', [SpeechController::class, 'evaluate']);
    $router->post('/api/lessons/{id}/speech/question', [SpeechController::class, 'question']);
    $router->get('/api/tts', [TtsController::class, 'speak']);

    $router->get('/exams', [ExamController::class, 'index']);
    $router->get('/exams/new', [ExamController::class, 'take']);
    $router->get('/exams/generate', [ExamController::class, 'generate']);
    $router->get('/exams/log', [ExamController::class, 'log']);
    $router->get('/exams/results/{id}', [ExamController::class, 'results']);
    $router->post('/api/exams/grade', [ExamController::class, 'grade']);

    $router->get('/sync', [SyncController::class, 'index']);
    $router->get('/sync/process', [SyncController::class, 'processAll']);
    $router->get('/sync/process/{file}', [SyncController::class, 'processOne']);
    $router->get('/sync/re-enrich/{id}', [SyncController::class, 'reEnrich']);
    $router->get('/sync/index', [SyncController::class, 'indexLessons']);
    $router->get('/sync/retitle', [SyncController::class, 'retitleLessons']);
    $router->get('/sync/live', [SyncController::class, 'live']);

    $router->get('/settings', [SettingsController::class, 'index']);
    $router->post('/settings', [SettingsController::class, 'save']);
    $router->get('/settings/models', [SettingsController::class, 'models']);
    $router->get('/settings/test-ai', [SettingsController::class, 'testAi']);
    $router->get('/settings/test-whisper', [SettingsController::class, 'testWhisper']);
    $router->get('/settings/test-ollama', [SettingsController::class, 'testOllama']);
    $router->get('/settings/test-tts', [SettingsController::class, 'testTts']);
    $router->get('/settings/doctor', [SettingsController::class, 'doctor']);
};
