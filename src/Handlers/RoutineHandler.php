<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Helpers\TimeHelper;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class RoutineHandler
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state
    ) {
    }

    /**
     * Comando /rotinas — lista rotinas ativas e mostra menu de ações.
     *
     * @param array<string, mixed> $user
     */
    public function showMenu(array $user, ?int $editMessageId = null): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $this->state->clear($telegramId);

        $routines = $this->db->select('routines', [
            'select' => 'id,name,days_of_week',
            'telegram_id' => "eq.{$telegramId}",
            'is_active' => 'eq.true',
            'order' => 'created_at.asc',
        ]);

        $lines = ['🔁 <b>Suas Rotinas Recorrentes</b>', ''];

        if ($routines === []) {
            $lines[] = 'Você ainda não cadastrou nenhuma rotina.';
            $lines[] = 'Toque em <b>➕ Adicionar Rotina</b> para começar!';
        } else {
            foreach ($routines as $idx => $r) {
                $num = $idx + 1;
                $name = TelegramClient::escape((string) $r['name']);
                $days = TimeHelper::formatDaysPt(is_array($r['days_of_week']) ? $r['days_of_week'] : []);
                $lines[] = "{$num}. <b>{$name}</b> — <i>{$days}</i>";
            }
        }

        $rows = [
            [['text' => '➕ Adicionar Rotina', 'callback_data' => 'rt:add']],
        ];
        if ($routines !== []) {
            $rows[] = [['text' => '🗑️ Remover Rotina', 'callback_data' => 'rt:del_menu']];
        }

        $text = implode("\n", $lines);
        $kb = TelegramClient::inlineKeyboard($rows);

        if ($editMessageId !== null && $editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * Processa callbacks com prefixo "rt:".
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $callbackQuery
     * @param array<string, mixed>|null $userState
     */
    public function handleCallback(array $user, array $callbackQuery, ?array $userState): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $callbackId = (string) $callbackQuery['id'];
        $messageId = (int) ($callbackQuery['message']['message_id'] ?? 0);
        $data = (string) ($callbackQuery['data'] ?? '');

        $parts = explode(':', $data, 3);
        $action = $parts[1] ?? '';
        $value = $parts[2] ?? '';

        switch ($action) {
            case 'menu':
                $this->tg->answerCallbackQuery($callbackId);
                $this->showMenu($user, $messageId);
                return;

            case 'add':
                $this->state->set($telegramId, 'add_routine', 'routine_name', ['days' => []]);
                $this->tg->answerCallbackQuery($callbackId);
                $this->tg->sendMessage(
                    $chatId,
                    "➕ <b>Nova Rotina</b>\n\nQual o nome da rotina que você quer adicionar?\n<i>Ex: Ir na academia, Ler 20 min, Beber 2L de água</i>"
                );
                return;

            case 'day':
                $dayNum = (int) $value;
                if ($dayNum < 1 || $dayNum > 7) {
                    $this->tg->answerCallbackQuery($callbackId, 'Dia inválido.');
                    return;
                }
                $temp = $userState['temp_data'] ?? [];
                $name = (string) ($temp['name'] ?? '');
                if ($name === '') {
                    $this->tg->answerCallbackQuery($callbackId, 'Sessão expirada. Use /rotinas novamente.');
                    return;
                }
                $days = array_map('intval', is_array($temp['days'] ?? null) ? $temp['days'] : []);
                if (in_array($dayNum, $days, true)) {
                    $days = array_values(array_diff($days, [$dayNum]));
                } else {
                    $days[] = $dayNum;
                    sort($days);
                }
                $temp['days'] = $days;
                $this->state->set($telegramId, 'add_routine', 'routine_days', $temp);
                if ($messageId > 0) {
                    $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->buildDaysKeyboard($days));
                }
                $this->tg->answerCallbackQuery($callbackId);
                return;

            case 'preset':
                $temp = $userState['temp_data'] ?? [];
                if (empty($temp['name'])) {
                    $this->tg->answerCallbackQuery($callbackId, 'Sessão expirada. Use /rotinas novamente.');
                    return;
                }
                $days = $value === 'weekdays' ? [1, 2, 3, 4, 5] : [1, 2, 3, 4, 5, 6, 7];
                $temp['days'] = $days;
                $this->state->set($telegramId, 'add_routine', 'routine_days', $temp);
                if ($messageId > 0) {
                    $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->buildDaysKeyboard($days));
                }
                $this->tg->answerCallbackQuery($callbackId, 'Dias selecionados!');
                return;

            case 'save':
                $temp = $userState['temp_data'] ?? [];
                $name = trim((string) ($temp['name'] ?? ''));
                $days = array_values(array_unique(array_map('intval', is_array($temp['days'] ?? null) ? $temp['days'] : [])));
                sort($days);

                if ($name === '') {
                    $this->tg->answerCallbackQuery($callbackId, 'Sessão expirada. Use /rotinas.');
                    return;
                }
                if ($days === []) {
                    $this->tg->answerCallbackQuery($callbackId, 'Selecione pelo menos 1 dia da semana!', true);
                    return;
                }

                $this->db->insert('routines', [
                    'telegram_id' => $telegramId,
                    'name' => $name,
                    'days_of_week' => $days,
                    'is_active' => true,
                ]);
                $this->state->clear($telegramId);

                $this->tg->answerCallbackQuery($callbackId, 'Rotina salva!');
                $safeName = TelegramClient::escape($name);
                $daysStr = TimeHelper::formatDaysPt($days);

                if ($messageId > 0) {
                    $this->tg->editMessageText(
                        $chatId,
                        $messageId,
                        "✅ <b>Rotina criada com sucesso!</b>\n\n🔁 <b>{$safeName}</b>\n📅 Dias: <i>{$daysStr}</i>"
                    );
                }
                return;

            case 'cancel':
                $this->state->clear($telegramId);
                $this->tg->answerCallbackQuery($callbackId, 'Cancelado.');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '❌ Cadastro de rotina cancelado.');
                }
                return;

            case 'del_menu':
                $routines = $this->db->select('routines', [
                    'select' => 'id,name,days_of_week',
                    'telegram_id' => "eq.{$telegramId}",
                    'is_active' => 'eq.true',
                    'order' => 'created_at.asc',
                ]);
                $this->tg->answerCallbackQuery($callbackId);

                if ($routines === []) {
                    $this->showMenu($user, $messageId);
                    return;
                }

                $rows = [];
                foreach ($routines as $r) {
                    $title = mb_substr((string) $r['name'], 0, 35);
                    $rows[] = [[
                        'text' => "🗑️ {$title}",
                        'callback_data' => 'rt:del:' . $r['id'],
                    ]];
                }
                $rows[] = [['text' => '⬅️ Voltar', 'callback_data' => 'rt:menu']];

                $this->tg->editMessageText(
                    $chatId,
                    $messageId,
                    "🗑️ <b>Remover Rotina</b>\n\nToque na rotina que deseja remover:",
                    TelegramClient::inlineKeyboard($rows)
                );
                return;

            case 'del':
                $this->db->update('routines', [
                    'id' => "eq.{$value}",
                    'telegram_id' => "eq.{$telegramId}",
                ], [
                    'is_active' => false,
                ]);
                $this->tg->answerCallbackQuery($callbackId, 'Rotina removida!');
                $this->showMenu($user, $messageId);
                return;
        }

        $this->tg->answerCallbackQuery($callbackId);
    }

    /**
     * Recebe o nome da rotina digitado pelo usuário.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $userState
     */
    public function handleText(array $user, string $text, array $userState): bool
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $step = (string) ($userState['current_step'] ?? '');

        if ($step === 'routine_name') {
            $name = mb_substr(trim($text), 0, 100);
            if ($name === '') {
                $this->tg->sendMessage($chatId, '⚠️ Envie um nome válido para a rotina.');
                return true;
            }

            $this->state->set($telegramId, 'add_routine', 'routine_days', [
                'name' => $name,
                'days' => [],
            ]);

            $safeName = TelegramClient::escape($name);
            $this->tg->sendMessage(
                $chatId,
                "📅 <b>Dias da rotina «{$safeName}»</b>\n\nMarque os dias da semana em que você quer praticar e clique em <b>💾 Salvar</b>:",
                $this->buildDaysKeyboard([])
            );
            return true;
        }

        if ($step === 'routine_days') {
            $this->tg->sendMessage($chatId, '👆 Selecione os dias usando os botões acima e clique em <b>💾 Salvar</b>.');
            return true;
        }

        return false;
    }

    /**
     * @param array<int, int> $selectedDays
     * @return array<string, mixed>
     */
    private function buildDaysKeyboard(array $selectedDays): array
    {
        $btn = static function (int $day) use ($selectedDays): array {
            $icon = in_array($day, $selectedDays, true) ? '✅' : '⬜';
            $label = TimeHelper::WEEKDAY_SHORT[$day];
            return ['text' => "{$icon} {$label}", 'callback_data' => "rt:day:{$day}"];
        };

        return TelegramClient::inlineKeyboard([
            [$btn(1), $btn(2), $btn(3), $btn(4)],
            [$btn(5), $btn(6), $btn(7)],
            [
                ['text' => '💼 Seg–Sex', 'callback_data' => 'rt:preset:weekdays'],
                ['text' => '🗓️ Todos os dias', 'callback_data' => 'rt:preset:all'],
            ],
            [
                ['text' => '💾 Salvar', 'callback_data' => 'rt:save'],
                ['text' => '❌ Cancelar', 'callback_data' => 'rt:cancel'],
            ],
        ]);
    }
}
