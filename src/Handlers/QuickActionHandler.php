<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Services\CheckinService;
use App\Services\StateService;
use App\Services\TelegramClient;

final class QuickActionHandler
{
    public function __construct(
        private TelegramClient $tg,
        private StateService $state,
        private CheckinService $checkins
    ) {
    }

    /**
     * Comando /tarefa [texto] — adiciona tarefa extra para hoje a qualquer momento.
     *
     * @param array<string, mixed> $user
     */
    public function handleAddDailyTaskCommand(array $user, string $arg): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];

        if (trim($arg) !== '') {
            $added = $this->checkins->addExtraTasksForToday($user, $arg);
            $count = count($added);
            $plural = $count === 1 ? 'tarefa adicionada' : 'tarefas adicionadas';
            $list = array_map(static fn (string $t): string => '• ' . TelegramClient::escape($t), $added);
            $this->tg->sendMessage(
                $chatId,
                "✅ <b>{$count} {$plural} para hoje!</b>\n" . implode("\n", $list) . "\n\n<i>Ela aparecerá no seu checklist do check-in noturno.</i>"
            );
            return;
        }

        $existing = $this->checkins->getTodayExtraTasks($user);
        $lines = ['📌 <b>Adicionar Tarefa para Hoje</b>', ''];

        if ($existing !== []) {
            $lines[] = 'Tarefas extras já anotadas hoje:';
            foreach ($existing as $item) {
                $icon = !empty($item['is_completed']) ? '✅' : '⬜';
                $lines[] = "{$icon} " . TelegramClient::escape((string) $item['title']);
            }
            $lines[] = '';
        }

        $lines[] = 'Digite a(s) tarefa(s) que deseja adicionar para hoje:';
        $lines[] = '<i>(Separe por vírgula ou quebra de linha, ou envie /cancelar)</i>';

        $this->state->set($telegramId, 'quick_action_flow', 'add_daily_task', []);
        $this->tg->sendMessage($chatId, implode("\n", $lines));
    }

    /**
     * Comando /adiantar — permite adiantar o check-in da manhã ou da noite sem duplicar no cron.
     *
     * @param array<string, mixed> $user
     */
    public function showEarlyCheckinMenu(array $user): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $this->state->clear($telegramId);

        $status = $this->checkins->getTodayStatus($user);
        $morningBadge = $status['morning_done'] ? '✅ Concluído' : '⏳ Pendente';
        $eveningBadge = $status['evening_done'] ? '✅ Concluído' : '⏳ Pendente';

        $text = implode("\n", [
            '⏩ <b>Adiantar Check-in de Hoje</b>',
            '',
            "🌅 <b>Check-in Matinal:</b> {$morningBadge}",
            "🌙 <b>Check-in Noturno:</b> {$eveningBadge}",
            '',
            'Acordou mais cedo ou vai dormir antes do horário configurado? Escolha qual check-in deseja adiantar — o envio automático no horário normal de hoje será cancelado para não repetir!',
        ]);

        $rows = [];
        $rows[] = [[
            'text' => $status['morning_done'] ? '🌅 Refazer Check-in Matinal' : '🌅 Adiantar Check-in Matinal',
            'callback_data' => 'qa:early:morning',
        ]];
        $rows[] = [[
            'text' => $status['evening_done'] ? '🌙 Refazer Check-in Noturno' : '🌙 Adiantar Check-in Noturno',
            'callback_data' => 'qa:early:evening',
        ]];

        $this->tg->sendMessage($chatId, $text, TelegramClient::inlineKeyboard($rows));
    }

    /**
     * Processa callbacks com prefixo "qa:".
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $callbackQuery
     */
    public function handleCallback(array $user, array $callbackQuery): void
    {
        $chatId = (int) $user['chat_id'];
        $callbackId = (string) $callbackQuery['id'];
        $messageId = (int) ($callbackQuery['message']['message_id'] ?? 0);
        $data = (string) ($callbackQuery['data'] ?? '');

        $parts = explode(':', $data, 3);
        $action = $parts[1] ?? '';
        $value = $parts[2] ?? '';

        if ($action === 'early' && $value === 'morning') {
            $this->tg->answerCallbackQuery($callbackId, 'Iniciando check-in matinal!');
            if ($messageId > 0) {
                $this->tg->editMessageText($chatId, $messageId, '⏩ <b>Check-in matinal adiantado!</b> O lembrete automático de hoje foi pausado.');
            }
            $this->checkins->startMorning($user, true);
            return;
        }

        if ($action === 'early' && $value === 'evening') {
            $this->tg->answerCallbackQuery($callbackId, 'Iniciando check-in noturno!');
            if ($messageId > 0) {
                $this->tg->editMessageText($chatId, $messageId, '⏩ <b>Check-in noturno adiantado!</b> O lembrete automático de hoje foi pausado.');
            }
            $this->checkins->startEvening($user, true);
            return;
        }

        $this->tg->answerCallbackQuery($callbackId);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $userState
     */
    public function handleText(array $user, string $text, array $userState): bool
    {
        if (($userState['current_step'] ?? '') !== 'add_daily_task') {
            return false;
        }

        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $added = $this->checkins->addExtraTasksForToday($user, $text);
        $this->state->clear($telegramId);

        if ($added === []) {
            $this->tg->sendMessage($chatId, '⚠️ Nenhuma tarefa válida encontrada.');
            return true;
        }

        $count = count($added);
        $plural = $count === 1 ? 'tarefa adicionada' : 'tarefas adicionadas';
        $list = array_map(static fn (string $t): string => '• ' . TelegramClient::escape($t), $added);
        $this->tg->sendMessage(
            $chatId,
            "✅ <b>{$count} {$plural} para hoje!</b>\n" . implode("\n", $list) . "\n\n<i>Ela aparecerá no seu checklist do check-in noturno.</i>"
        );
        return true;
    }
}
