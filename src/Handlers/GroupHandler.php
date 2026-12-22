<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Helpers\TimeHelper;
use App\Services\PointsService;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class GroupHandler
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state,
        private PointsService $points
    ) {
    }

    /**
     * Comando /criar_grupo <nome>
     *
     * @param array<string, mixed> $user
     */
    public function createGroup(array $user, string $rawName): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $name = mb_substr(trim($rawName), 0, 80);

        if ($name === '') {
            $this->state->set($telegramId, 'group_flow', 'create_group_name', []);
            $this->tg->sendMessage(
                $chatId,
                "👥 <b>Criar Grupo de Ranking</b>\n\nQual nome você quer dar para o novo grupo?\n<i>(Ou use diretamente: <code>/criar_grupo Nome do Grupo</code>)</i>"
            );
            return;
        }

        $inviteCode = $this->generateUniqueInviteCode();
        $created = $this->db->insert('groups', [
            'name' => $name,
            'invite_code' => $inviteCode,
            'created_by' => $telegramId,
        ]);

        $group = $created[0] ?? null;
        if ($group === null) {
            $this->tg->sendMessage($chatId, '❌ Não foi possível criar o grupo agora. Tente novamente.');
            return;
        }

        $this->db->insert('group_members', [
            'group_id' => $group['id'],
            'telegram_id' => $telegramId,
        ], true, 'group_id,telegram_id');

        $this->state->clear($telegramId);
        $safeName = TelegramClient::escape($name);

        $this->tg->sendMessage(
            $chatId,
            implode("\n", [
                "🎉 <b>Grupo criado com sucesso!</b>",
                '',
                "👥 <b>Grupo:</b> {$safeName}",
                "🔑 <b>Código de convite:</b> <code>{$inviteCode}</code>",
                '',
                "Compartilhe este comando com seus amigos para entrarem no ranking:",
                "<code>/entrar_grupo {$inviteCode}</code>",
            ])
        );
    }

    /**
     * Comando /entrar_grupo <codigo>
     *
     * @param array<string, mixed> $user
     */
    public function joinGroup(array $user, string $rawCode): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $code = strtoupper(trim($rawCode));

        if ($code === '') {
            $this->state->set($telegramId, 'group_flow', 'join_group_code', []);
            $this->tg->sendMessage(
                $chatId,
                "🔑 <b>Entrar em um Grupo</b>\n\nEnvie o código de convite do grupo:\n<i>(Ou use diretamente: <code>/entrar_grupo CODIGO</code>)</i>"
            );
            return;
        }

        $group = $this->db->selectOne('groups', [
            'invite_code' => "eq.{$code}",
        ]);

        if ($group === null) {
            $this->tg->sendMessage(
                $chatId,
                "❌ Código <code>" . TelegramClient::escape($code) . "</code> não encontrado. Confira com quem enviou o convite."
            );
            return;
        }

        $inserted = $this->db->insert('group_members', [
            'group_id' => $group['id'],
            'telegram_id' => $telegramId,
        ], true, 'group_id,telegram_id');

        $this->state->clear($telegramId);
        $safeName = TelegramClient::escape((string) $group['name']);

        if ($inserted === []) {
            $this->tg->sendMessage($chatId, "ℹ️ Você já faz parte do grupo <b>{$safeName}</b>! Use /ranking para ver o placar.");
            return;
        }

        $this->tg->sendMessage(
            $chatId,
            "🎉 Você entrou no grupo <b>{$safeName}</b>!\n\nUse /ranking para acompanhar o placar da semana e do mês."
        );
    }

    /**
     * Comando /ranking — lista grupos do usuário para escolher qual placar ver.
     *
     * @param array<string, mixed> $user
     */
    public function showRankingSelector(array $user, ?int $editMessageId = null): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $groups = $this->getUserGroups($telegramId);

        if ($groups === []) {
            $msg = implode("\n", [
                '🏆 <b>Ranking entre Amigos</b>',
                '',
                'Você ainda não participa de nenhum grupo.',
                '',
                '• Crie um grupo com <code>/criar_grupo Nome</code>',
                '• Ou entre com convite usando <code>/entrar_grupo CODIGO</code>',
            ]);
            if ($editMessageId !== null && $editMessageId > 0) {
                $this->tg->editMessageText($chatId, $editMessageId, $msg);
            } else {
                $this->tg->sendMessage($chatId, $msg);
            }
            return;
        }

        $rows = [];
        foreach ($groups as $g) {
            $rows[] = [[
                'text' => '🏆 ' . mb_substr((string) $g['name'], 0, 40),
                'callback_data' => 'grp:rank:' . $g['id'],
            ]];
        }

        $text = "🏆 <b>Escolha o grupo para ver o Ranking</b>\n<i>Você pode participar de quantos grupos quiser ao mesmo tempo!</i>";
        $kb = TelegramClient::inlineKeyboard($rows);

        if ($editMessageId !== null && $editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * Processa callbacks com prefixo "grp:".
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
            case 'list':
                $this->tg->answerCallbackQuery($callbackId);
                $this->showRankingSelector($user, $messageId);
                return;

            case 'rank':
                $this->tg->answerCallbackQuery($callbackId);
                $this->showGroupScoreboard($user, $value, $messageId);
                return;

            case 'leave':
                $this->db->delete('group_members', [
                    'group_id' => "eq.{$value}",
                    'telegram_id' => "eq.{$telegramId}",
                ]);
                $this->tg->answerCallbackQuery($callbackId, 'Você saiu do grupo.');
                $this->showRankingSelector($user, $messageId);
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
        $step = (string) ($userState['current_step'] ?? '');
        if ($step === 'create_group_name') {
            $this->createGroup($user, $text);
            return true;
        }
        if ($step === 'join_group_code') {
            $this->joinGroup($user, $text);
            return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function showGroupScoreboard(array $user, string $groupId, int $editMessageId): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];

        $membership = $this->db->selectOne('group_members', [
            'group_id' => "eq.{$groupId}",
            'telegram_id' => "eq.{$telegramId}",
        ]);
        if ($membership === null) {
            $this->tg->sendMessage($chatId, '⚠️ Você não é membro deste grupo.');
            return;
        }

        $group = $this->db->selectOne('groups', ['id' => "eq.{$groupId}"]);
        if ($group === null) {
            $this->tg->sendMessage($chatId, '⚠️ Grupo não encontrado.');
            return;
        }

        $now = TimeHelper::nowIn(TimeHelper::defaultTimezone());
        $isoWeek = TimeHelper::isoWeek($now);
        $yearMonth = TimeHelper::yearMonth($now);
        $monthLabel = $now->format('m/Y');

        $board = $this->points->getGroupScoreboard($groupId, $isoWeek, $yearMonth);
        $safeName = TelegramClient::escape((string) $group['name']);
        $code = TelegramClient::escape((string) $group['invite_code']);

        $lines = [
            "🏆 <b>Ranking — {$safeName}</b>",
            '',
            "📅 <b>Placar da Semana ({$isoWeek}):</b>",
        ];
        $lines = array_merge($lines, $this->formatRankingLines($board['weekly'], $telegramId));

        $lines[] = '';
        $lines[] = "🗓️ <b>Acumulado do Mês ({$monthLabel}):</b>";
        $lines = array_merge($lines, $this->formatRankingLines($board['monthly'], $telegramId));

        $lines[] = '';
        $lines[] = "🔑 Convite: <code>/entrar_grupo {$code}</code>";

        $kb = TelegramClient::inlineKeyboard([
            [
                ['text' => '🔄 Atualizar', 'callback_data' => "grp:rank:{$groupId}"],
                ['text' => '⬅️ Meus Grupos', 'callback_data' => 'grp:list'],
            ],
            [
                ['text' => '🚪 Sair deste grupo', 'callback_data' => "grp:leave:{$groupId}"],
            ],
        ]);

        if ($editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, implode("\n", $lines), $kb);
        } else {
            $this->tg->sendMessage($chatId, implode("\n", $lines), $kb);
        }
    }

    /**
     * @param array<int, array{telegram_id: int, name: string, points: int}> $list
     * @return array<int, string>
     */
    private function formatRankingLines(array $list, int $viewerId): array
    {
        if ($list === []) {
            return ['• Sem membros no grupo'];
        }

        $medals = [1 => '🥇', 2 => '🥈', 3 => '🥉'];
        $lines = [];
        $pos = 0;
        $prevPts = null;
        $rank = 0;

        foreach ($list as $entry) {
            $pos++;
            if ($prevPts === null || $entry['points'] < $prevPts) {
                $rank = $pos;
                $prevPts = $entry['points'];
            }

            $prefix = $medals[$rank] ?? "{$rank}º";
            $name = TelegramClient::escape($entry['name']);
            $you = $entry['telegram_id'] === $viewerId ? ' <i>(você)</i>' : '';
            $lines[] = "{$prefix} {$name}{$you} — <b>{$entry['points']} pts</b>";
        }

        return $lines;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getUserGroups(int $telegramId): array
    {
        $memberships = $this->db->select('group_members', [
            'select' => 'group_id',
            'telegram_id' => "eq.{$telegramId}",
        ]);

        if ($memberships === []) {
            return [];
        }

        $groupIds = array_map(static fn (array $m): string => (string) $m['group_id'], $memberships);
        return $this->db->select('groups', [
            'select' => 'id,name,invite_code',
            'id' => 'in.(' . implode(',', $groupIds) . ')',
            'order' => 'name.asc',
        ]);
    }

    private function generateUniqueInviteCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $existing = $this->db->selectOne('groups', ['invite_code' => "eq.{$code}"]);
            if ($existing === null) {
                return $code;
            }
        }
        return strtoupper(bin2hex(random_bytes(4)));
    }
}
