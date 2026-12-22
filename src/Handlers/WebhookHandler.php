<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config;
use App\Helpers\TimeHelper;
use App\Services\CheckinService;
use App\Services\PointsService;
use App\Services\ReportService;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class WebhookHandler
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state,
        private PointsService $points,
        private ReportService $reports,
        private CheckinService $checkins,
        private RoutineHandler $routines,
        private ScheduleHandler $schedules,
        private GroupHandler $groups,
        private PsychologistHandler $psychologist,
        private WeeklyTaskHandler $weeklyTasks,
        private SelfCareHandler $selfCare,
        private QuickActionHandler $quickActions
    ) {
    }

    /**
     * Ponto de entrada de cada update JSON recebido pelo Webhook do Telegram.
     *
     * @param array<string, mixed> $update
     */
    public function handle(array $update): void
    {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query']);
            return;
        }

        if (isset($update['message']) && is_array($update['message'])) {
            $this->handleMessage($update['message']);
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    private function handleMessage(array $message): void
    {
        $from = $message['from'] ?? null;
        $chat = $message['chat'] ?? null;

        if (!is_array($from) || !is_array($chat)) {
            return;
        }

        if (($chat['type'] ?? '') !== 'private') {
            return;
        }

        $user = $this->syncUser($from, (int) $chat['id']);
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $text = trim((string) ($message['text'] ?? ''));

        if ($text === '') {
            return;
        }

        if (str_starts_with($text, '/')) {
            $this->handleCommand($user, $text);
            return;
        }

        $userState = $this->state->get($telegramId);
        $flow = (string) ($userState['current_flow'] ?? '');

        if ($userState !== null && $flow !== '') {
            if (in_array($flow, ['morning_weekday', 'morning_weekend', 'evening_weekday', 'evening_weekend'], true)) {
                if ($this->checkins->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'add_routine') {
                if ($this->routines->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'set_schedule') {
                if ($this->schedules->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'group_flow') {
                if ($this->groups->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'psychologist_flow') {
                if ($this->psychologist->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'weekly_task_flow') {
                if ($this->weeklyTasks->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'self_care_flow') {
                if ($this->selfCare->handleText($user, $text, $userState)) {
                    return;
                }
            } elseif ($flow === 'quick_action_flow') {
                if ($this->quickActions->handleText($user, $text, $userState)) {
                    return;
                }
            }
        }

        $this->tg->sendMessage(
            $chatId,
            "💬 Não há nenhuma pergunta aberta no momento.\nUse /ajuda para ver todos os comandos disponíveis!"
        );
    }

    /**
     * @param array<string, mixed> $callbackQuery
     */
    private function handleCallbackQuery(array $callbackQuery): void
    {
        $from = $callbackQuery['from'] ?? null;
        $chatId = (int) ($callbackQuery['message']['chat']['id'] ?? ($from['id'] ?? 0));

        if (!is_array($from) || $chatId === 0) {
            return;
        }

        $user = $this->syncUser($from, $chatId);
        $telegramId = (int) $user['telegram_id'];
        $userState = $this->state->get($telegramId);
        $data = (string) ($callbackQuery['data'] ?? '');

        if (str_starts_with($data, 'ck:')) {
            $this->checkins->handleCallback($user, $callbackQuery, $userState);
            return;
        }
        if (str_starts_with($data, 'rt:')) {
            $this->routines->handleCallback($user, $callbackQuery, $userState);
            return;
        }
        if (str_starts_with($data, 'sc:')) {
            $this->schedules->handleCallback($user, $callbackQuery);
            return;
        }
        if (str_starts_with($data, 'grp:')) {
            $this->groups->handleCallback($user, $callbackQuery);
            return;
        }
        if (str_starts_with($data, 'psy:')) {
            $this->psychologist->handleCallback($user, $callbackQuery);
            return;
        }
        if (str_starts_with($data, 'wt:')) {
            $this->weeklyTasks->handleCallback($user, $callbackQuery);
            return;
        }
        if (str_starts_with($data, 'ac:')) {
            $this->selfCare->handleCallback($user, $callbackQuery);
            return;
        }
        if (str_starts_with($data, 'qa:')) {
            $this->quickActions->handleCallback($user, $callbackQuery);
            return;
        }

        $this->tg->answerCallbackQuery((string) $callbackQuery['id']);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function handleCommand(array $user, string $text): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];

        $parts = preg_split('/\s+/', $text, 2) ?: [];
        $rawCommand = strtolower((string) ($parts[0] ?? ''));
        $command = explode('@', $rawCommand, 2)[0];
        $arg = trim((string) ($parts[1] ?? ''));

        switch ($command) {
            case '/start':
                $this->state->clear($telegramId);
                $this->sendWelcome($user);
                return;

            case '/ajuda':
            case '/help':
                $this->sendHelp($chatId);
                return;

            case '/versao':
                $this->tg->sendMessage($chatId, '🤖 <b>Diário Interativo</b> — versão atual: <code>v' . Config::APP_VERSION . '</code>');
                return;

            case '/cancelar':
                $this->state->clear($telegramId);
                $this->tg->sendMessage($chatId, '✅ Fluxo atual cancelado.');
                return;

            case '/horarios':
                $this->schedules->showMenu($user);
                return;

            case '/rotinas':
                $this->routines->showMenu($user);
                return;

            case '/tarefa':
            case '/add_tarefa':
                $this->quickActions->handleAddDailyTaskCommand($user, $arg);
                return;

            case '/semanal':
                $this->weeklyTasks->handleCommand($user, $arg);
                return;

            case '/autocuidado':
                $this->selfCare->showMenu($user);
                return;

            case '/adiantar':
                $this->quickActions->showEarlyCheckinMenu($user);
                return;

            case '/manha':
                $this->checkins->startMorning($user, true);
                return;

            case '/noite':
                $this->checkins->startEvening($user, true);
                return;

            case '/criar_grupo':
                $this->groups->createGroup($user, $arg);
                return;

            case '/entrar_grupo':
                $this->groups->joinGroup($user, $arg);
                return;

            case '/ranking':
                $this->groups->showRankingSelector($user);
                return;

            case '/psicologa':
                $this->psychologist->showMainMenu($user);
                return;

            case '/relatorio':
                $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
                $reportText = $this->reports->buildWeeklyReport($user, $now);
                $this->tg->sendMessage($chatId, $reportText);
                return;

            case '/pontos':
                $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
                $isoWeek = TimeHelper::isoWeek($now);
                $yearMonth = TimeHelper::yearMonth($now);
                $wPts = $this->points->getUserWeekPoints($telegramId, $isoWeek);
                $mPts = $this->points->getUserMonthPoints($telegramId, $yearMonth);
                $this->tg->sendMessage(
                    $chatId,
                    implode("\n", [
                        '⭐ <b>Sua Pontuação</b>',
                        '',
                        "📅 Semana atual ({$isoWeek}): <b>{$wPts} pts</b>",
                        '🗓️ Mês atual (' . $now->format('m/Y') . "): <b>{$mPts} pts</b>",
                        '',
                        '<i>Regras: Check-in manhã (+10), Check-in noite (+10), Rotina (+20), Tarefa extra (+10), Tarefa semanal (+15), 5 dias seguidos na semana (+30).</i>',
                    ])
                );
                return;

            default:
                $this->tg->sendMessage($chatId, '❓ Comando não reconhecido. Envie /ajuda para listar os comandos.');
                return;
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function sendWelcome(array $user): void
    {
        $chatId = (int) $user['chat_id'];
        $name = TelegramClient::escape((string) ($user['first_name'] ?? 'amigo'));
        $morning = TimeHelper::formatHHMM((string) ($user['morning_time'] ?? '08:00:00'));
        $evening = TimeHelper::formatHHMM((string) ($user['evening_time'] ?? '21:00:00'));
        $tz = TelegramClient::escape((string) ($user['timezone'] ?? TimeHelper::defaultTimezone()));
        $scBadge = !empty($user['self_care_enabled']) ? '🟢 Ativo' : '⚪ Desativado';

        $this->tg->sendMessage(
            $chatId,
            implode("\n", [
                "👋 <b>Olá, {$name}! Bem-vindo ao seu Diário & Rastreador de Rotinas</b> <code>v" . Config::APP_VERSION . '</code>',
                '',
                'Todos os dias vou te enviar perguntas leves, uma de cada vez, para acompanhar seu humor, rotinas, tarefas extras, tarefas semanais e conquistas.',
                '',
                "⏰ <b>Horários:</b> Manhã {$morning} | Noite {$evening} ({$tz})",
                "💚 <b>Modo Autocuidado:</b> {$scBadge}",
                '',
                '🚀 <b>Primeiros passos recomendados:</b>',
                '1. Configure horários e fuso em /horarios',
                '2. Cadastre rotinas recorrentes em /rotinas e tarefas da semana em /semanal',
                '3. Ative o /autocuidado se quiser acompanhar cuidados básicos à noite',
                '4. Crie ou entre em grupos em /criar_grupo ou /entrar_grupo',
                '',
                'Envie /ajuda para ver todos os comandos!',
            ])
        );
    }

    private function sendHelp(int $chatId): void
    {
        $this->tg->sendMessage(
            $chatId,
            implode("\n", [
                '📖 <b>Comandos Disponíveis</b> <code>v' . Config::APP_VERSION . '</code>',
                '',
                '<b>Diário, Tarefas & Rotinas</b>',
                '• /horarios — Configurar hora da manhã, noite e fuso horário',
                '• /rotinas — Adicionar, listar e remover rotinas recorrentes',
                '• /tarefa <i>texto</i> — Adicionar tarefa para hoje (mesmo após o check-in)',
                '• /semanal <i>texto</i> — Gerenciar tarefas semanais (feitas em qualquer dia)',
                '• /autocuidado — Ativar/desativar e personalizar o Modo Autocuidado',
                '• /adiantar — Adiantar check-in da manhã ou da noite sem repetir depois',
                '• /manha | /noite — Iniciar check-in matinal ou noturno agora',
                '• /cancelar — Cancelar o fluxo de pergunta atual',
                '',
                '<b>Conquistas & Ranking</b>',
                '• /pontos — Ver seus pontos da semana e do mês',
                '• /relatorio — Visualizar seu relatório semanal atual',
                '• /criar_grupo <i>Nome</i> — Criar grupo de competição',
                '• /entrar_grupo <i>CODIGO</i> — Entrar em um grupo via convite',
                '• /ranking — Ver placar semanal e mensal dos seus grupos',
                '',
                '<b>Acompanhamento</b>',
                '• /psicologa — Dar acesso (Completo ou Simplificado) ou ver pacientes',
            ])
        );
    }

    /**
     * Garante que o usuário exista e esteja atualizado na tabela users.
     *
     * @param array<string, mixed> $from
     * @return array<string, mixed>
     */
    private function syncUser(array $from, int $chatId): array
    {
        $telegramId = (int) $from['id'];
        $firstName = trim((string) ($from['first_name'] ?? 'Usuário'));
        $username = isset($from['username']) ? (string) $from['username'] : null;

        $existing = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]);

        if ($existing === null) {
            $inserted = $this->db->upsert('users', [
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'first_name' => $firstName,
                'username' => $username,
                'timezone' => TimeHelper::defaultTimezone(),
                'is_active' => true,
            ], 'telegram_id');
            return $inserted[0] ?? [
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'first_name' => $firstName,
                'username' => $username,
                'morning_time' => '08:00:00',
                'evening_time' => '21:00:00',
                'timezone' => TimeHelper::defaultTimezone(),
                'self_care_enabled' => false,
                'self_care_items' => CheckinService::DEFAULT_SELF_CARE_ITEMS,
            ];
        }

        if (
            (int) $existing['chat_id'] !== $chatId ||
            (string) $existing['first_name'] !== $firstName ||
            ($existing['username'] ?? null) !== $username ||
            empty($existing['is_active'])
        ) {
            $updated = $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], [
                'chat_id' => $chatId,
                'first_name' => $firstName,
                'username' => $username,
                'is_active' => true,
            ]);
            if (isset($updated[0])) {
                return $updated[0];
            }
        }

        return $existing;
    }
}
