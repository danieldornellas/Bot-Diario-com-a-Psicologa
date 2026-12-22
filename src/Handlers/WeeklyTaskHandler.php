<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Helpers\TimeHelper;
use App\Services\PointsService;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class WeeklyTaskHandler
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state,
        private PointsService $points
    ) {
    }

    /**
     * Comando /semanal [tarefas] — se vier com texto, adiciona direto; senão abre menu da semana.
     *
     * @param array<string, mixed> $user
     */
    public function handleCommand(array $user, string $arg): void
    {
        if (trim($arg) !== '') {
            $added = $this->addTasks($user, $arg);
            $count = count($added);
            $plural = $count === 1 ? 'tarefa semanal adicionada' : 'tarefas semanais adicionadas';
            $this->tg->sendMessage(
                (int) $user['chat_id'],
                "✅ <b>{$count} {$plural}</b>! Você pode concluí-la em qualquer dia desta semana (aqui em /semanal ou no check-in noturno)."
            );
            $this->showMenu($user);
            return;
        }

        $this->showMenu($user);
    }

    /**
     * @param array<string, mixed> $user
     */
    public function showMenu(array $user, ?int $editMessageId = null): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $this->state->clear($telegramId);

        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $isoWeek = TimeHelper::isoWeek($now);
        [$monday, $sunday] = TimeHelper::isoWeekBounds($now);
        $monBr = (new \DateTimeImmutable($monday))->format('d/m');
        $sunBr = (new \DateTimeImmutable($sunday))->format('d/m');

        $tasks = $this->db->select('weekly_tasks', [
            'select' => 'id,title,is_completed,completed_date',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
            'order' => 'created_at.asc',
        ]);

        $doneCount = 0;
        $rows = [];
        foreach ($tasks as $t) {
            $done = !empty($t['is_completed']);
            if ($done) {
                $doneCount++;
            }
            $icon = $done ? '✅' : '⬜';
            $title = mb_substr((string) $t['title'], 0, 42);
            $rows[] = [[
                'text' => "{$icon} {$title}",
                'callback_data' => 'wt:tg:' . $t['id'],
            ]];
        }

        $lines = [
            "🗓️ <b>Tarefas da Semana ({$monBr} a {$sunBr})</b>",
            '<i>Podem ser feitas em qualquer dia desta semana (+' . PointsService::PTS_WEEKLY_TASK_COMPLETED . ' pts cada).</i>',
            '',
        ];

        if ($tasks === []) {
            $lines[] = 'Você ainda não adicionou nenhuma tarefa semanal.';
            $lines[] = 'Toque em <b>➕ Adicionar Tarefa Semanal</b> ou use <code>/semanal Nome da tarefa</code>.';
        } else {
            $total = count($tasks);
            $lines[] = "Progresso: <b>{$doneCount}/{$total}</b> concluídas. Toque em uma tarefa para marcar/desmarcar:";
        }

        $rows[] = [['text' => '➕ Adicionar Tarefa Semanal', 'callback_data' => 'wt:add']];
        if ($tasks !== []) {
            $rows[] = [['text' => '🗑️ Remover Tarefa Semanal', 'callback_data' => 'wt:del_menu']];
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
     * Processa callbacks com prefixo "wt:".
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
                $this->showMenu($user, $messageId);
                return;

            case 'add':
                $this->state->set($telegramId, 'weekly_task_flow', 'add_weekly_task', []);
                $this->tg->answerCallbackQuery($callbackId);
                $this->tg->sendMessage(
                    $chatId,
                    "➕ <b>Nova Tarefa Semanal</b>\n\nDigite a tarefa que você quer cumprir em qualquer dia desta semana:\n<i>(Você pode enviar várias separadas por vírgula ou quebra de linha, ou /cancelar)</i>"
                );
                return;

            case 'tg':
                $task = $this->db->selectOne('weekly_tasks', [
                    'id' => "eq.{$value}",
                    'telegram_id' => "eq.{$telegramId}",
                ]);
                if ($task === null) {
                    $this->tg->answerCallbackQuery($callbackId, 'Tarefa não encontrada.');
                    return;
                }
                $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
                $today = $now->format('Y-m-d');
                $newDone = empty($task['is_completed']);

                $this->db->update('weekly_tasks', [
                    'id' => "eq.{$value}",
                    'telegram_id' => "eq.{$telegramId}",
                ], [
                    'is_completed' => $newDone,
                    'completed_at' => $newDone ? gmdate('c') : null,
                    'completed_date' => $newDone ? $today : null,
                ]);

                $toast = $newDone ? '✅ Tarefa semanal concluída!' : '⬜ Desmarcada';
                if ($newDone) {
                    $awarded = $this->points->award(
                        $telegramId,
                        PointsService::PTS_WEEKLY_TASK_COMPLETED,
                        'weekly_task_completed',
                        $now,
                        'wtask:' . $task['id']
                    );
                    if ($awarded) {
                        $toast = '✅ Concluída! +' . PointsService::PTS_WEEKLY_TASK_COMPLETED . ' pts';
                    }
                }
                $this->tg->answerCallbackQuery($callbackId, $toast);
                $this->showMenu($user, $messageId);
                return;

            case 'del_menu':
                $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
                $isoWeek = TimeHelper::isoWeek($now);
                $tasks = $this->db->select('weekly_tasks', [
                    'select' => 'id,title',
                    'telegram_id' => "eq.{$telegramId}",
                    'iso_week' => "eq.{$isoWeek}",
                    'order' => 'created_at.asc',
                ]);
                $this->tg->answerCallbackQuery($callbackId);
                if ($tasks === []) {
                    $this->showMenu($user, $messageId);
                    return;
                }
                $rows = [];
                foreach ($tasks as $t) {
                    $rows[] = [[
                        'text' => '🗑️ ' . mb_substr((string) $t['title'], 0, 38),
                        'callback_data' => 'wt:del:' . $t['id'],
                    ]];
                }
                $rows[] = [['text' => '⬅️ Voltar', 'callback_data' => 'wt:menu']];
                $this->tg->editMessageText(
                    $chatId,
                    $messageId,
                    "🗑️ <b>Remover Tarefa Semanal</b>\n\nToque na tarefa que deseja remover:",
                    TelegramClient::inlineKeyboard($rows)
                );
                return;

            case 'del':
                $this->db->delete('weekly_tasks', [
                    'id' => "eq.{$value}",
                    'telegram_id' => "eq.{$telegramId}",
                ]);
                $this->tg->answerCallbackQuery($callbackId, 'Tarefa removida!');
                $this->showMenu($user, $messageId);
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
        if (($userState['current_step'] ?? '') !== 'add_weekly_task') {
            return false;
        }

        $added = $this->addTasks($user, $text);
        $this->state->clear((int) $user['telegram_id']);

        if ($added === []) {
            $this->tg->sendMessage((int) $user['chat_id'], '⚠️ Nenhuma tarefa válida encontrada.');
            return true;
        }

        $count = count($added);
        $plural = $count === 1 ? 'tarefa semanal adicionada' : 'tarefas semanais adicionadas';
        $this->tg->sendMessage((int) $user['chat_id'], "✅ <b>{$count} {$plural}</b>!");
        $this->showMenu($user);
        return true;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<int, string>
     */
    private function addTasks(array $user, string $rawText): array
    {
        $telegramId = (int) $user['telegram_id'];
        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $isoWeek = TimeHelper::isoWeek($now);

        $parts = preg_split('/[\r\n,]+/', $rawText) ?: [];
        $rows = [];
        $titles = [];
        foreach ($parts as $raw) {
            $clean = mb_substr(trim($raw), 0, 140);
            if ($clean !== '') {
                $titles[] = $clean;
                $rows[] = [
                    'telegram_id' => $telegramId,
                    'iso_week' => $isoWeek,
                    'title' => $clean,
                    'is_completed' => false,
                ];
            }
        }

        if ($rows !== []) {
            $this->db->insert('weekly_tasks', $rows);
        }

        return $titles;
    }
}
