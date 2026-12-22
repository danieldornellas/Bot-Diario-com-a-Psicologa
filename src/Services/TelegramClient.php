<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;

final class TelegramClient
{
    private string $baseUrl;

    public function __construct(?string $token = null)
    {
        $botToken = $token ?? Config::require('TELEGRAM_BOT_TOKEN');
        $this->baseUrl = "https://api.telegram.org/bot{$botToken}";
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>|null
     */
    public function sendMessage(
        int $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML'
    ): ?array {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->call('sendMessage', $payload);
    }

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>|null
     */
    public function editMessageText(
        int $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML'
    ): ?array {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->call('editMessageText', $payload, true);
    }

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>|null
     */
    public function editMessageReplyMarkup(
        int $chatId,
        int $messageId,
        ?array $replyMarkup = null
    ): ?array {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => $replyMarkup ?? ['inline_keyboard' => []],
        ];

        return $this->call('editMessageReplyMarkup', $payload, true);
    }

    public function answerCallbackQuery(
        string $callbackQueryId,
        ?string $text = null,
        bool $showAlert = false
    ): ?array {
        $payload = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert,
        ];

        if ($text !== null && $text !== '') {
            $payload['text'] = $text;
        }

        return $this->call('answerCallbackQuery', $payload, true);
    }

    /**
     * Constrói um inline_keyboard a partir de linhas de botões.
     *
     * @param array<int, array<int, array{text: string, callback_data: string}>> $rows
     * @return array{inline_keyboard: array<int, array<int, array{text: string, callback_data: string}>>}
     */
    public static function inlineKeyboard(array $rows): array
    {
        return ['inline_keyboard' => $rows];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function call(string $method, array $payload, bool $ignoreNotModified = false): ?array
    {
        $url = "{$this->baseUrl}/{$method}";
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init($url);
        if ($ch === false) {
            Config::log('Telegram cURL init failed', ['method' => $method]);
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);

        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            Config::log('Telegram cURL error', ['method' => $method, 'error' => $curlError]);
            return null;
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            Config::log('Telegram invalid JSON', ['method' => $method, 'raw' => $raw]);
            return null;
        }

        if (($decoded['ok'] ?? false) !== true) {
            $desc = (string) ($decoded['description'] ?? '');
            if ($ignoreNotModified && str_contains(strtolower($desc), 'message is not modified')) {
                return $decoded;
            }
            Config::log('Telegram API error', ['method' => $method, 'response' => $decoded]);
        }

        return $decoded;
    }
}
