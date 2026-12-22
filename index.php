<?php

declare(strict_types=1);

// Autoloader PSR-4 simples (sem necessidade de Composer na Hostinger)
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use App\Config;
use App\Cron\CronDispatcher;
use App\Handlers\GroupHandler;
use App\Handlers\PsychologistHandler;
use App\Handlers\QuickActionHandler;
use App\Handlers\RoutineHandler;
use App\Handlers\ScheduleHandler;
use App\Handlers\SelfCareHandler;
use App\Handlers\WebhookHandler;
use App\Handlers\WeeklyTaskHandler;
use App\Services\CheckinService;
use App\Services\PointsService;
use App\Services\ReportService;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

Config::load(__DIR__ . '/.env');

header('Content-Type: application/json; charset=utf-8');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

// Resolve rota limpa suportando raiz do domínio ou subpasta (ex: /bot/webhook)
$route = '';
if (!empty($_GET['route']) && is_string($_GET['route'])) {
    $route = '/' . ltrim($_GET['route'], '/');
} else {
    $uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($scriptDir !== '' && $scriptDir !== '/' && str_starts_with($uriPath, $scriptDir)) {
        $uriPath = substr($uriPath, strlen($scriptDir));
    }
    $route = '/' . trim($uriPath, '/');
}

// ----------------------------------------------------------------------------
// GET /health — verificação rápida de saúde do endpoint
// ----------------------------------------------------------------------------
if ($route === '/health') {
    $sendJson(200, [
        'status' => 'ok',
        'service' => 'telegram-diary-bot',
        'version' => Config::APP_VERSION,
        'php' => PHP_VERSION,
        'utc' => gmdate('c'),
    ]);
}

// ----------------------------------------------------------------------------
// POST /webhook — receptor stateless de updates do Telegram
// ----------------------------------------------------------------------------
if ($route === '/webhook') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $sendJson(405, ['error' => 'Method Not Allowed']);
    }

    $webhookSecret = Config::get('WEBHOOK_SECRET');
    if ($webhookSecret !== '') {
        $providedSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
        if (!hash_equals($webhookSecret, $providedSecret)) {
            $sendJson(403, ['error' => 'Invalid webhook secret']);
        }
    }

    $rawBody = file_get_contents('php://input');
    $update = json_decode((string) $rawBody, true);
    if (!is_array($update)) {
        $sendJson(400, ['error' => 'Invalid JSON payload']);
    }

    try {
        $db = new SupabaseClient();
        $tg = new TelegramClient();
        $state = new StateService($db);
        $points = new PointsService($db);
        $reports = new ReportService($db, $tg, $points);
        $checkins = new CheckinService($db, $tg, $state, $points);
        $routines = new RoutineHandler($db, $tg, $state);
        $schedules = new ScheduleHandler($db, $tg, $state);
        $groups = new GroupHandler($db, $tg, $state, $points);
        $psychologist = new PsychologistHandler($db, $tg, $state, $reports);
        $weeklyTasks = new WeeklyTaskHandler($db, $tg, $state, $points);
        $selfCare = new SelfCareHandler($db, $tg, $state);
        $quickActions = new QuickActionHandler($tg, $state, $checkins);

        $handler = new WebhookHandler(
            $db,
            $tg,
            $state,
            $points,
            $reports,
            $checkins,
            $routines,
            $schedules,
            $groups,
            $psychologist,
            $weeklyTasks,
            $selfCare,
            $quickActions
        );
        $handler->handle($update);
    } catch (\Throwable $e) {
        // Retorna 200 para evitar loop infinito de retries do Telegram, registrando no log
        Config::log('Webhook unhandled exception', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
    }

    $sendJson(200, ['ok' => true]);
}

// ----------------------------------------------------------------------------
// GET|POST /cron/dispatch?key=CRON_SECRET — agendador externo (15 em 15 min)
// ----------------------------------------------------------------------------
if ($route === '/cron/dispatch') {
    try {
        $expectedKey = Config::require('CRON_SECRET');
    } catch (\Throwable $e) {
        $sendJson(500, ['error' => 'CRON_SECRET não configurado no servidor.']);
    }

    $providedKey = (string) ($_GET['key'] ?? $_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        $sendJson(403, ['error' => 'Forbidden: invalid cron key']);
    }

    try {
        $db = new SupabaseClient();
        $tg = new TelegramClient();
        $state = new StateService($db);
        $points = new PointsService($db);
        $reports = new ReportService($db, $tg, $points);
        $checkins = new CheckinService($db, $tg, $state, $points);

        $dispatcher = new CronDispatcher($db, $tg, $checkins, $reports);
        $result = $dispatcher->dispatch();
        $sendJson(200, $result);
    } catch (\Throwable $e) {
        Config::log('Cron dispatch fatal error', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
        $sendJson(500, ['status' => 'error', 'message' => $e->getMessage()]);
    }
}

$sendJson(404, ['error' => 'Not Found']);
