<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Helpers\TimeHelper;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class ScheduleHandler
{
    private const PRESET_TIMEZONES = [
        'Europe/Lisbon' => '🇵🇹 Lisboa (Europe/Lisbon)',
        'America/Sao_Paulo' => '🇧🇷 Brasília/SP (America/Sao_Paulo)',
        'America/Fortaleza' => '🇧🇷 Nordeste (America/Fortaleza)',
        'America/Manaus' => '🇧🇷 Manaus (America/Manaus)',
        'Europe/London' => '🇬🇧 Londres (Europe/London)',
        'America/New_York' => '🇺🇸 Nova York (America/New_York)',
    ];

    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state
    ) {
    }

    /**
     * Comando /horarios — exibe horários atuais e botões de edição.
     *
     * @param array<string, mixed> $user
     */
    public function showMenu(array $user, ?int $editMessageId = null): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $this->state->clear($telegramId);

        $morning = TimeHelper::formatHHMM((string) ($user['morning_time'] ?? '08:00:00'));
        $evening = TimeHelper::formatHHMM((string) ($user['evening_time'] ?? '21:00:00'));
        $tz = (string) ($user['timezone'] ?? TimeHelper::defaultTimezone());
        $localNow = TimeHelper::nowIn($tz)->format('H:i');

        $text = implode("\n", [
            '⏰ <b>Seus Horários de Check-in</b>',
            '',
            "🌅 <b>Acordar (Manhã):</b> {$morning}",
            "🌙 <b>Encerrar dia (Noite):</b> {$evening}",
            '🌍 <b>Fuso horário:</b> ' . TelegramClient::escape($tz) . " <i>(agora: {$localNow})</i>",
            '',
            '<i>Os disparos automáticos acontecem em intervalos de 15 minutos pelo agendador.</i>',
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [
                ['text' => '🌅 Alterar Manhã', 'callback_data' => 'sc:edit:morning'],
                ['text' => '🌙 Alterar Noite', 'callback_data' => 'sc:edit:evening'],
            ],
            [
                ['text' => '🌍 Alterar Fuso Horário', 'callback_data' => 'sc:tz_menu'],
            ],
        ]);

        if ($editMessageId !== null && $editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * Processa callbacks com prefixo "sc:".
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

            case 'edit':
                $this->tg->answerCallbackQuery($callbackId);
                if ($value === 'morning') {
                    $this->state->set($telegramId, 'set_schedule', 'morning_time', []);
                    $this->tg->sendMessage(
                        $chatId,
                        "🌅 Envie o novo <b>horário matinal</b> no formato <code>HH:MM</code> (24h).\n<i>Exemplo: 07:30 ou 08:00</i>"
                    );
                    return;
                }
                if ($value === 'evening') {
                    $this->state->set($telegramId, 'set_schedule', 'evening_time', []);
                    $this->tg->sendMessage(
                        $chatId,
                        "🌙 Envie o novo <b>horário noturno</b> no formato <code>HH:MM</code> (24h).\n<i>Exemplo: 21:00 ou 22:30</i>"
                    );
                    return;
                }
                return;

            case 'tz_menu':
                $this->tg->answerCallbackQuery($callbackId);
                $rows = [];
                foreach (self::PRESET_TIMEZONES as $tzId => $label) {
                    $rows[] = [['text' => $label, 'callback_data' => "sc:tz:{$tzId}"]];
                }
                $rows[] = [['text' => '⌨️ Digitar outro fuso (IANA)', 'callback_data' => 'sc:tz_custom']];
                $rows[] = [['text' => '⬅️ Voltar', 'callback_data' => 'sc:menu']];

                $this->tg->editMessageText(
                    $chatId,
                    $messageId,
                    "🌍 <b>Escolha seu Fuso Horário</b>\n\nSelecione uma opção abaixo ou digite manualmente:",
                    TelegramClient::inlineKeyboard($rows)
                );
                return;

            case 'tz':
                if (!TimeHelper::isValidTimezone($value)) {
                    $this->tg->answerCallbackQuery($callbackId, 'Fuso inválido.');
                    return;
                }
                $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], ['timezone' => $value]);
                $this->tg->answerCallbackQuery($callbackId, 'Fuso atualizado!');
                $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
                $this->showMenu($fresh, $messageId);
                return;

            case 'tz_custom':
                $this->state->set($telegramId, 'set_schedule', 'timezone_custom', []);
                $this->tg->answerCallbackQuery($callbackId);
                $this->tg->sendMessage(
                    $chatId,
                    "🌍 Digite seu fuso horário no padrão IANA.\n<i>Exemplos: Europe/Lisbon, America/Sao_Paulo, Europe/Madrid, UTC</i>"
                );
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
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $step = (string) ($userState['current_step'] ?? '');

        if ($step === 'morning_time' || $step === 'evening_time') {
            $normalized = TimeHelper::normalizeTimeHHMM($text);
            if ($normalized === null) {
                $this->tg->sendMessage($chatId, '⚠️ Formato inválido. Envie no formato <code>HH:MM</code> (ex: <code>08:00</code> ou <code>21:30</code>).');
                return true;
            }

            $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], [
                $step => $normalized . ':00',
            ]);
            $this->state->clear($telegramId);

            $label = $step === 'morning_time' ? 'Horário matinal' : 'Horário noturno';
            $this->tg->sendMessage($chatId, "✅ <b>{$label}</b> atualizado para <b>{$normalized}</b>!");

            $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
            $this->showMenu($fresh);
            return true;
        }

        if ($step === 'timezone_custom') {
            $tz = trim($text);
            if (!TimeHelper::isValidTimezone($tz)) {
                $this->tg->sendMessage(
                    $chatId,
                    "⚠️ Fuso horário não reconhecido: <code>" . TelegramClient::escape($tz) . "</code>.\nTente um identificador IANA válido, como <code>Europe/Lisbon</code> ou <code>America/Sao_Paulo</code>."
                );
                return true;
            }

            $this->db->update('users', ['telegram_id' => "eq.{$telegramId}"], ['timezone' => $tz]);
            $this->state->clear($telegramId);
            $this->tg->sendMessage($chatId, '✅ Fuso horário atualizado para <b>' . TelegramClient::escape($tz) . '</b>!');

            $fresh = $this->db->selectOne('users', ['telegram_id' => "eq.{$telegramId}"]) ?? $user;
            $this->showMenu($fresh);
            return true;
        }

        return false;
    }
}
