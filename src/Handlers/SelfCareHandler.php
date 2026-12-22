<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Services\CheckinService;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class SelfCareHandler
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state
    ) {
    }

    /**
     * Comando /autocuidado — ativa/desativa o modo e permite personalizar itens.
     *
     * @param array<string, mixed> $user
     */
    public function showMenu(array $user, ?int $editMessageId = null): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $this->state->clear($telegramId);

        $enabled = !empty($user['self_care_enabled']);
        $items = $this->extractItems($user);

        $statusBadge = $enabled ? '🟢 <b>ATIVADO</b>' : '⚪ <b>DESATIVADO</b>';
        $lines = [
            '💚 <b>Modo Autocuidado</b>',
            '',
            "Status atual: {$statusBadge}",
            '<i>Quando ativado, no check-in noturno eu te pergunto de forma leve sobre seus cuidados básicos do dia (banho, dentes, refeições, água, etc.).</i>',
            '',
            '📋 <b>Itens configurados:</b>',
        ];

        foreach ($items as $idx => $item) {
            $lines[] = ($idx + 1) . '. ' . TelegramClient::escape($item);
        }

        $toggleBtn = $enabled
            ? ['text' => '🔴 Desativar Modo Autocuidado', 'callback_data' => 'ac:toggle:0']
            : ['text' => '🟢 Ativar Modo Autocuidado', 'callback_data' => 'ac:toggle:1'];

        $rows = [
            [$toggleBtn],
            [
                ['text' => '➕ Adicionar item', 'callback_data' => 'ac:add'],
                ['text' => '🗑️ Remover item', 'callback_data' => 'ac:del_menu'],
            ],
            [
                ['text' => '🔄 Restaurar padrão', 'callback_data' => 'ac:reset'],
            ],
        ];

        $text = implode("\n", $lines);
        $kb = TelegramClient::inlineKeyboard($rows);

        if ($editMessageId !== null && $editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * Processa callbacks com prefixo "ac:".
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $callbackQuery
     */
    public function handleCallback(array $user, array $callbackQuery): void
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
                $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
                $this->showMenu($fresh, $messageId);
                return;

            case 'toggle':
                $enable = $value === '1';
                $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], [
                    'self_care_enabled' => $enable,
                ]);
                $this->tg->answerCallbackQuery(
                    $callbackId,
                    $enable ? '💚 Modo Autocuidado ativado!' : 'Modo Autocuidado desativado.'
                );
                $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
                $this->showMenu($fresh, $messageId);
                return;

            case 'add':
                $this->state->set($telegramId, 'self_care_flow', 'add_item', []);
                $this->tg->answerCallbackQuery($callbackId);
                $this->tg->sendMessage(
                    $chatId,
                    "➕ <b>Novo item de Autocuidado</b>\n\nDigite o item que deseja acompanhar no check-in noturno:\n<i>Ex: ☀️ Peguei 10 min de sol, 🧘 Fiz uma pausa para respirar</i>"
                );
                return;

            case 'del_menu':
                $items = $this->extractItems($user);
                $this->tg->answerCallbackQuery($callbackId);
                if (count($items) <= 1) {
                    $this->tg->sendMessage($chatId, 'ℹ️ Mantenha pelo menos 1 item na lista (ou use Desativar Modo Autocuidado).');
                    return;
                }
                $rows = [];
                foreach ($items as $idx => $item) {
                    $rows[] = [[
                        'text' => '🗑️ ' . mb_substr($item, 0, 38),
                        'callback_data' => "ac:del:{$idx}",
                    ]];
                }
                $rows[] = [['text' => '⬅️ Voltar', 'callback_data' => 'ac:menu']];
                $this->tg->editMessageText(
                    $chatId,
                    $messageId,
                    "🗑️ <b>Remover item de Autocuidado</b>\n\nEscolha qual item remover:",
                    TelegramClient::inlineKeyboard($rows)
                );
                return;

            case 'del':
                $idx = (int) $value;
                $items = $this->extractItems($user);
                if (isset($items[$idx]) && count($items) > 1) {
                    array_splice($items, $idx, 1);
                    $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], [
                        'self_care_items' => array_values($items),
                    ]);
                    $this->tg->answerCallbackQuery($callbackId, 'Item removido!');
                } else {
                    $this->tg->answerCallbackQuery($callbackId, 'Não foi possível remover.');
                }
                $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
                $this->showMenu($fresh, $messageId);
                return;

            case 'reset':
                $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], [
                    'self_care_items' => CheckinService::DEFAULT_SELF_CARE_ITEMS,
                ]);
                $this->tg->answerCallbackQuery($callbackId, 'Itens padrão restaurados!');
                $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
                $this->showMenu($fresh, $messageId);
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
        if (($userState['current_step'] ?? '') !== 'add_item') {
            return false;
        }

        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $clean = mb_substr(trim($text), 0, 80);

        if ($clean === '') {
            $this->tg->sendMessage($chatId, '⚠️ Envie um texto válido para o item.');
            return true;
        }

        $items = $this->extractItems($user);
        if (count($items) >= 12) {
            $this->state->clear($telegramId);
            $this->tg->sendMessage($chatId, '⚠️ Limite máximo de 12 itens de autocuidado atingido. Remova algum antes de adicionar.');
            return true;
        }

        $items[] = $clean;
        $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], [
            'self_care_items' => array_values($items),
        ]);
        $this->state->clear($telegramId);

        $this->tg->sendMessage($chatId, '✅ Item adicionado ao Modo Autocuidado: <b>' . TelegramClient::escape($clean) . '</b>');
        $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
        $this->showMenu($fresh);
        return true;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<int, string>
     */
    private function extractItems(array $user): array
    {
        $raw = $user['self_care_items'] ?? CheckinService::DEFAULT_SELF_CARE_ITEMS;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : CheckinService::DEFAULT_SELF_CARE_ITEMS;
        }
        if (!is_array($raw) || $raw === []) {
            return CheckinService::DEFAULT_SELF_CARE_ITEMS;
        }
        return array_values(array_map('strval', $raw));
    }
}
