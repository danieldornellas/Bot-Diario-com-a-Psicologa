<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\TimeHelper;
use DateTimeImmutable;

final class CheckinService
{
    public const DEFAULT_SELF_CARE_ITEMS = [
        '🚿 Tomei banho',
        '🪥 Escovei os dentes',
        '🍽️ Fiz 3 refeições',
        '💧 Bebi água',
        '💊 Tomei meus remédios/vitaminas',
        '😴 Cuidei do meu descanso',
    ];

    public const MORNING_WEEKDAY_MOODS = [
        'pilha' => '⚡ Pilha total',
        '5min' => '😴 Queria mais 5 minutinhos',
        'cafe' => '☕ Só funciono depois do café',
        'cansado_feliz' => '😌 Cansado, mas feliz',
        'desanimado' => '🌧️ Meio desanimado',
        'dominar' => '🔥 Pronto pra dominar o mundo',
    ];

    public const EVENING_WEEKDAY_MOODS = [
        'lendario' => '🏆 Dia lendário',
        'produtivo' => '🙂 Tranquilo e produtivo',
        'sobrevivi' => '😅 Sobrevivi',
        'exausto' => '😩 Exausto',
        'caotico' => '🌪️ Caótico, mas rendeu',
    ];

    public const MORNING_WEEKEND_MOODS = [
        'preguica' => '🛌 Preguiça boa',
        'curtir' => '☀️ Dia de curtir',
        'recarregando' => '🔋 Recarregando',
    ];

    public const EVENING_WEEKEND_MOODS = [
        'sim' => '🔋 Sim, recarreguei total!',
        'mais_menos' => '😌 Mais ou menos',
        'corrido' => '🏃 Foi corrido, nem tanto',
    ];

    public const FRIDAY_WEEK_REVIEW_OPTIONS = [
        'superou' => '🎯 Sim, superou minhas expectativas!',
        'esperava' => '🙂 Sim, foi como eu esperava',
        'mais_menos' => '🤷 Mais ou menos',
        'nao' => '🌧️ Não foi bem o que eu esperava',
    ];

    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state,
        private PointsService $points
    ) {
    }

    /**
     * Retorna o status dos check-ins de hoje para o menu /adiantar.
     *
     * @param array<string, mixed> $user
     * @return array{entry_date: string, morning_done: bool, evening_done: bool}
     */
    public function getTodayStatus(array $user): array
    {
        $telegramId = (int) $user['telegram_id'];
        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $today = $now->format('Y-m-d');

        $entry = $this->db->selectOne('daily_entries', [
            'select' => 'morning_completed_at,evening_completed_at',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$today}",
        ]);

        return [
            'entry_date' => $today,
            'morning_done' => !empty($entry['morning_completed_at']),
            'evening_done' => !empty($entry['evening_completed_at']),
        ];
    }

    /**
     * Adiciona tarefas extras para o dia de hoje após o check-in (/tarefa).
     *
     * @param array<string, mixed> $user
     * @return array<int, string> Lista de tarefas adicionadas
     */
    public function addExtraTasksForToday(array $user, string $rawText): array
    {
        $telegramId = (int) $user['telegram_id'];
        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $today = $now->format('Y-m-d');
        $entry = $this->ensureDailyEntry($telegramId, $today, TimeHelper::isWeekend($now));

        $rawItems = preg_split('/[\r\n,]+/', $rawText) ?: [];
        $rows = [];
        $titles = [];
        foreach ($rawItems as $raw) {
            $clean = mb_substr(trim($raw), 0, 140);
            if ($clean !== '') {
                $titles[] = $clean;
                $rows[] = [
                    'daily_entry_id' => $entry['id'],
                    'telegram_id' => $telegramId,
                    'entry_date' => $today,
                    'item_type' => 'extra_task',
                    'routine_id' => null,
                    'title' => $clean,
                    'is_completed' => false,
                ];
            }
        }

        if ($rows !== []) {
            $this->db->insert('daily_items', $rows);
        }

        return $titles;
    }

    /**
     * Lista tarefas extras já registradas para o dia de hoje.
     *
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getTodayExtraTasks(array $user): array
    {
        $telegramId = (int) $user['telegram_id'];
        $today = TimeHelper::nowIn((string) ($user['timezone'] ?? null))->format('Y-m-d');

        return $this->db->select('daily_items', [
            'select' => 'id,title,is_completed',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$today}",
            'item_type' => 'eq.extra_task',
            'order' => 'created_at.asc',
        ]);
    }

    /**
     * Inicia o Check-in Matinal (Segunda–Sexta ou Fim de Semana).
     * Também registra trava em cron_dispatches para evitar reenvio caso o usuário tenha adiantado.
     *
     * @param array<string, mixed> $user
     */
    public function startMorning(array $user, bool $markDispatched = true): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $today = $now->format('Y-m-d');
        $isWeekend = TimeHelper::isWeekend($now);

        if ($markDispatched) {
            $this->markCronDispatched('morning_checkin', $telegramId, $today);
        }

        $entry = $this->ensureDailyEntry($telegramId, $today, $isWeekend);
        $this->materializeTodayRoutines($telegramId, (string) $entry['id'], $now);

        $firstName = TelegramClient::escape((string) ($user['first_name'] ?? ''));

        if ($isWeekend) {
            $this->state->set($telegramId, 'morning_weekend', 'weekend_morning_mood', [
                'entry_date' => $today,
                'entry_id' => $entry['id'],
            ]);

            $rows = [];
            foreach (self::MORNING_WEEKEND_MOODS as $key => $label) {
                $rows[] = [['text' => $label, 'callback_data' => "ck:wmm:{$key}"]];
            }

            $this->tg->sendMessage(
                $chatId,
                "☀️ <b>Bom dia de fim de semana, {$firstName}!</b>\n\nComo você acordou hoje?",
                TelegramClient::inlineKeyboard($rows)
            );
            return;
        }

        $this->state->set($telegramId, 'morning_weekday', 'morning_mood', [
            'entry_date' => $today,
            'entry_id' => $entry['id'],
        ]);

        $rows = [];
        foreach (self::MORNING_WEEKDAY_MOODS as $key => $label) {
            $rows[] = [['text' => $label, 'callback_data' => "ck:mm:{$key}"]];
        }

        $this->tg->sendMessage(
            $chatId,
            "🌅 <b>Bom dia, {$firstName}!</b> Hora do seu check-in matinal.\n\n<b>1/4 — Como você acordou hoje?</b>",
            TelegramClient::inlineKeyboard($rows)
        );
    }

    /**
     * Inicia o Check-in Noturno (Segunda–Sexta ou Fim de Semana).
     * Também registra trava em cron_dispatches para evitar reenvio caso o usuário tenha adiantado.
     *
     * @param array<string, mixed> $user
     */
    public function startEvening(array $user, bool $markDispatched = true): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $today = $now->format('Y-m-d');
        $isWeekend = TimeHelper::isWeekend($now);

        if ($markDispatched) {
            $this->markCronDispatched('evening_checkin', $telegramId, $today);
        }

        $entry = $this->ensureDailyEntry($telegramId, $today, $isWeekend);
        $this->materializeTodayRoutines($telegramId, (string) $entry['id'], $now);

        $firstName = TelegramClient::escape((string) ($user['first_name'] ?? ''));

        if ($isWeekend) {
            $this->state->set($telegramId, 'evening_weekend', 'weekend_evening_mood', [
                'entry_date' => $today,
                'entry_id' => $entry['id'],
            ]);

            $rows = [];
            foreach (self::EVENING_WEEKEND_MOODS as $key => $label) {
                $rows[] = [['text' => $label, 'callback_data' => "ck:wem:{$key}"]];
            }

            $this->tg->sendMessage(
                $chatId,
                "🌙 <b>Boa noite, {$firstName}!</b>\n\nDeu pra descansar e recarregar as baterias hoje?",
                TelegramClient::inlineKeyboard($rows)
            );
            return;
        }

        $this->state->set($telegramId, 'evening_weekday', 'evening_mood', [
            'entry_date' => $today,
            'entry_id' => $entry['id'],
        ]);

        $rows = [];
        foreach (self::EVENING_WEEKDAY_MOODS as $key => $label) {
            $rows[] = [['text' => $label, 'callback_data' => "ck:em:{$key}"]];
        }

        $this->tg->sendMessage(
            $chatId,
            "🌙 <b>Boa noite, {$firstName}!</b> Hora de fechar o dia.\n\n<b>1/3 — Como foi o seu dia hoje?</b>",
            TelegramClient::inlineKeyboard($rows)
        );
    }

    /**
     * Processa callbacks que começam com "ck:".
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

        $now = TimeHelper::nowIn((string) ($user['timezone'] ?? null));
        $entryDate = (string) ($userState['temp_data']['entry_date'] ?? $now->format('Y-m-d'));
        $entryId = (string) ($userState['temp_data']['entry_id'] ?? '');
        $flow = (string) ($userState['current_flow'] ?? '');

        if ($entryId === '') {
            $entry = $this->ensureDailyEntry($telegramId, $entryDate, TimeHelper::isWeekend(new DateTimeImmutable($entryDate)));
            $entryId = (string) $entry['id'];
        }

        switch ($action) {
            case 'mm': // Morning weekday mood
                $moodLabel = self::MORNING_WEEKDAY_MOODS[$value] ?? null;
                if ($moodLabel === null) {
                    $this->tg->answerCallbackQuery($callbackId, 'Opção inválida.');
                    return;
                }
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], ['morning_mood' => $moodLabel]);
                $this->tg->answerCallbackQuery($callbackId, 'Humor registrado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, "🌅 <b>Humor ao acordar:</b> {$moodLabel}");
                }
                $this->askWeekdayMorningRoutines($telegramId, $chatId, $entryId, $entryDate);
                return;

            case 'mr': // Morning weekday routines ack
                $ackLabel = $value === 'yes' ? '💪 Com certeza!' : '🤞 Vou tentar';
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], ['morning_routines_ack' => $value]);
                $this->tg->answerCallbackQuery($callbackId, 'Bora!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, "🔁 <b>Rotinas do dia:</b> {$ackLabel}");
                }
                $this->askWeekdayExtraTasks($telegramId, $chatId, $entryId, $entryDate);
                return;

            case 'me': // Morning weekday extra tasks -> none
                $this->tg->answerCallbackQuery($callbackId, 'Sem tarefas extras hoje.');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '📌 <b>Tarefas extras:</b> Nada extra hoje.');
                }
                $this->askWeekdayDailyFocus($telegramId, $chatId, $entryId, $entryDate);
                return;

            case 'mf': // Morning weekday focus -> skip
                $this->tg->answerCallbackQuery($callbackId, 'Foco pulado.');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '🎯 <b>Foco do dia:</b> Pulado.');
                }
                $this->completeMorning($user, $entryId, $entryDate, null, false);
                return;

            case 'wmm': // Weekend morning mood
                $moodLabel = self::MORNING_WEEKEND_MOODS[$value] ?? null;
                if ($moodLabel === null) {
                    $this->tg->answerCallbackQuery($callbackId, 'Opção inválida.');
                    return;
                }
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], ['morning_mood' => $moodLabel]);
                $this->tg->answerCallbackQuery($callbackId, 'Humor registrado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, "☀️ <b>Humor ao acordar:</b> {$moodLabel}");
                }
                $this->askWeekendLeisurePlan($telegramId, $chatId, $entryId, $entryDate);
                return;

            case 'wmp': // Weekend leisure plan -> skip
                $this->tg->answerCallbackQuery($callbackId, 'Só relaxar!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '🛋️ <b>Plano do dia:</b> Só relaxar sem planos.');
                }
                $this->completeMorning($user, $entryId, $entryDate, null, true);
                return;

            case 'em': // Evening weekday mood
                $moodLabel = self::EVENING_WEEKDAY_MOODS[$value] ?? null;
                if ($moodLabel === null) {
                    $this->tg->answerCallbackQuery($callbackId, 'Opção inválida.');
                    return;
                }
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], ['evening_mood' => $moodLabel]);
                $this->tg->answerCallbackQuery($callbackId, 'Registrado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, "🌙 <b>Como foi o dia:</b> {$moodLabel}");
                }
                $this->showEveningChecklistOrAdvance($user, $entryId, $entryDate, false);
                return;

            case 'wem': // Weekend evening mood
                $moodLabel = self::EVENING_WEEKEND_MOODS[$value] ?? null;
                if ($moodLabel === null) {
                    $this->tg->answerCallbackQuery($callbackId, 'Opção inválida.');
                    return;
                }
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], ['evening_mood' => $moodLabel]);
                $this->tg->answerCallbackQuery($callbackId, 'Registrado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, "🌙 <b>Descanso hoje:</b> {$moodLabel}");
                }
                $this->showEveningChecklistOrAdvance($user, $entryId, $entryDate, true);
                return;

            case 'tg': // Toggle daily checklist item (routine/extra)
                $this->toggleChecklistItem($telegramId, $chatId, $messageId, $callbackId, $value, $entryDate);
                return;

            case 'wt': // Toggle weekly task inside evening checklist
                $this->toggleWeeklyTaskInChecklist($telegramId, $chatId, $messageId, $callbackId, $value, $entryDate);
                return;

            case 'ec': // Finish evening checklist -> self-care (if enabled) or day closing
                $this->finishChecklist($user, $chatId, $messageId, $callbackId, $entryId, $entryDate, $flow === 'evening_weekend');
                return;

            case 'sc': // Toggle self-care item
                $this->toggleSelfCareItem($telegramId, $chatId, $messageId, $callbackId, $value, $entryDate);
                return;

            case 'scd': // Finish self-care step -> day closing
                $this->finishSelfCareStep($user, $chatId, $messageId, $callbackId, $entryId, $entryDate, $flow === 'evening_weekend');
                return;

            case 'et': // Mon-Thu tomorrow plan -> skip
                $this->tg->answerCallbackQuery($callbackId, 'Combinado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '📝 <b>Amanhã:</b> Decido amanhã.');
                }
                $this->completeEvening($user, $entryId, $entryDate, ['tomorrow_plan' => null]);
                return;

            case 'fwr': // Friday review of Sunday's week expectation
                $reviewLabel = self::FRIDAY_WEEK_REVIEW_OPTIONS[$value] ?? null;
                if ($reviewLabel === null) {
                    $this->tg->answerCallbackQuery($callbackId, 'Opção inválida.');
                    return;
                }
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], ['week_expectation_review' => $reviewLabel]);
                $this->tg->answerCallbackQuery($callbackId, 'Registrado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, "💭 <b>Reflexão da semana:</b> {$reviewLabel}");
                }
                $this->askFridayWeekendExpectation($telegramId, $chatId, $entryId, $entryDate);
                return;

            case 'fwe': // Friday weekend expectation -> skip
                $this->tg->answerCallbackQuery($callbackId, 'Bom fim de semana!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '🌴 <b>Fim de semana:</b> Deixar rolar.');
                }
                $this->completeEvening($user, $entryId, $entryDate, ['weekend_expectation' => null]);
                return;

            case 'swe': // Sunday next week expectation -> skip
                $this->tg->answerCallbackQuery($callbackId, 'Combinado!');
                if ($messageId > 0) {
                    $this->tg->editMessageText($chatId, $messageId, '🌱 <b>Próxima semana:</b> Sem expectativas definidas.');
                }
                $this->completeEvening($user, $entryId, $entryDate, ['next_week_expectation' => null]);
                return;
        }

        $this->tg->answerCallbackQuery($callbackId, 'Ação não reconhecida.');
    }

    /**
     * Processa mensagens de texto livre durante um fluxo de check-in ativo.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $userState
     */
    public function handleText(array $user, string $text, array $userState): bool
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $step = (string) ($userState['current_step'] ?? '');
        $entryDate = (string) ($userState['temp_data']['entry_date'] ?? TimeHelper::nowIn((string) ($user['timezone'] ?? null))->format('Y-m-d'));
        $entryId = (string) ($userState['temp_data']['entry_id'] ?? '');

        if ($entryId === '') {
            $entry = $this->ensureDailyEntry($telegramId, $entryDate, TimeHelper::isWeekend(new DateTimeImmutable($entryDate)));
            $entryId = (string) $entry['id'];
        }

        switch ($step) {
            case 'morning_extra_tasks':
                $added = $this->addExtraTasksForToday($user, $text);
                if ($added !== []) {
                    $count = count($added);
                    $plural = $count === 1 ? 'tarefa extra adicionada' : 'tarefas extras adicionadas';
                    $this->tg->sendMessage($chatId, "✅ <b>{$count} {$plural}</b> ao seu plano de hoje!");
                }
                $this->askWeekdayDailyFocus($telegramId, $chatId, $entryId, $entryDate);
                return true;

            case 'morning_focus':
                $this->completeMorning($user, $entryId, $entryDate, trim($text), false);
                return true;

            case 'weekend_leisure_plan':
                $this->completeMorning($user, $entryId, $entryDate, trim($text), true);
                return true;

            case 'evening_tomorrow_plan':
                $this->completeEvening($user, $entryId, $entryDate, ['tomorrow_plan' => trim($text)]);
                return true;

            case 'evening_friday_week_review':
                $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], [
                    'week_expectation_review' => trim($text),
                ]);
                $this->tg->sendMessage($chatId, '💭 Reflexão registrada!');
                $this->askFridayWeekendExpectation($telegramId, $chatId, $entryId, $entryDate);
                return true;

            case 'evening_friday_weekend_expectation':
                $this->completeEvening($user, $entryId, $entryDate, ['weekend_expectation' => trim($text)]);
                return true;

            case 'evening_sunday_week_expectation':
                $this->completeEvening($user, $entryId, $entryDate, ['next_week_expectation' => trim($text)]);
                return true;

            case 'morning_mood':
            case 'morning_routines_ack':
            case 'weekend_morning_mood':
            case 'evening_mood':
            case 'weekend_evening_mood':
            case 'evening_checklist':
            case 'evening_self_care':
                $this->tg->sendMessage($chatId, '👆 Use os botões da mensagem acima para responder este passo (ou envie /cancelar para sair).');
                return true;
        }

        return false;
    }

    // ------------------------------------------------------------------------
    // Passos internos — Manhã
    // ------------------------------------------------------------------------

    private function askWeekdayMorningRoutines(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'morning_weekday', 'morning_routines_ack', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $routines = $this->db->select('daily_items', [
            'select' => 'title',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$entryDate}",
            'item_type' => 'eq.routine',
            'order' => 'created_at.asc',
        ]);

        if ($routines === []) {
            $msg = "<b>2/4 — Rotinas do Dia</b>\n\nVocê ainda não tem rotinas cadastradas para hoje (use /rotinas quando quiser criar).\n\nBora fazer o dia render mesmo assim?";
        } else {
            $list = array_map(
                static fn (array $r): string => '• ' . TelegramClient::escape((string) $r['title']),
                $routines
            );
            $msg = "<b>2/4 — Rotinas do Dia</b>\n\nHoje na sua rotina você tem:\n" . implode("\n", $list) . "\n\nBora cumprir?";
        }

        $kb = TelegramClient::inlineKeyboard([
            [
                ['text' => '💪 Com certeza!', 'callback_data' => 'ck:mr:yes'],
                ['text' => '🤞 Vou tentar', 'callback_data' => 'ck:mr:try'],
            ],
        ]);

        $this->tg->sendMessage($chatId, $msg, $kb);
    }

    private function askWeekdayExtraTasks(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'morning_weekday', 'morning_extra_tasks', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $reminder = $this->findPreviousTomorrowPlan($telegramId, $entryDate);
        $lines = ['<b>3/4 — Tarefas Extras do Dia</b>', ''];

        if ($reminder !== null) {
            $lines[] = '💡 <i>Na noite anterior você anotou para hoje:</i>';
            $lines[] = '«' . TelegramClient::escape($reminder) . '»';
            $lines[] = '';
        }

        $lines[] = 'Além da rotina, tem alguma tarefa específica que você quer realizar hoje?';
        $lines[] = '<i>Envie separadas por vírgula ou quebra de linha, ou toque no botão abaixo.</i>';

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '🚫 Nada extra hoje', 'callback_data' => 'ck:me:none']],
        ]);

        $this->tg->sendMessage($chatId, implode("\n", $lines), $kb);
    }

    private function askWeekdayDailyFocus(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'morning_weekday', 'morning_focus', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '⏭️ Pular', 'callback_data' => 'ck:mf:skip']],
        ]);

        $this->tg->sendMessage(
            $chatId,
            "<b>4/4 — Foco do Dia</b>\n\nSe você pudesse escolher <b>UMA coisa</b> para fazer o dia de hoje valer a pena, qual seria?",
            $kb
        );
    }

    private function askWeekendLeisurePlan(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'morning_weekend', 'weekend_leisure_plan', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $dt = new DateTimeImmutable($entryDate);
        $lines = [];

        // No sábado de manhã, relembra a expectativa do fim de semana escrita na sexta à noite
        if (TimeHelper::isoWeekday($dt) === 6) {
            $fridayExpectation = $this->findFridayWeekendExpectation($telegramId, $entryDate);
            if ($fridayExpectation !== null) {
                $lines[] = '🌴 <i>Na sexta você comentou que esperava deste fim de semana:</i>';
                $lines[] = '«' . TelegramClient::escape($fridayExpectation) . '»';
                $lines[] = '';
            }
        }

        $routines = $this->db->select('daily_items', [
            'select' => 'title',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$entryDate}",
            'item_type' => 'eq.routine',
            'order' => 'created_at.asc',
        ]);

        if ($routines !== []) {
            $lines[] = '🔁 <b>Rotinas que você deixou ativas para hoje:</b>';
            foreach ($routines as $r) {
                $lines[] = '• ' . TelegramClient::escape((string) $r['title']);
            }
            $lines[] = '';
        }

        $lines[] = '<b>Qual o plano de descanso ou lazer de hoje?</b>';

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '😌 Só relaxar sem planos', 'callback_data' => 'ck:wmp:skip']],
        ]);

        $this->tg->sendMessage($chatId, implode("\n", $lines), $kb);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function completeMorning(
        array $user,
        string $entryId,
        string $entryDate,
        ?string $focusOrPlan,
        bool $isWeekend
    ): void {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $tz = TimeHelper::timezone((string) ($user['timezone'] ?? null));
        $localDate = new DateTimeImmutable($entryDate, $tz);

        $patch = ['morning_completed_at' => gmdate('c')];
        if ($isWeekend) {
            $patch['weekend_plan'] = $focusOrPlan;
        } else {
            $patch['daily_focus'] = $focusOrPlan;
        }

        $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], $patch);
        $this->state->clear($telegramId);

        $awarded = $this->points->award(
            $telegramId,
            PointsService::PTS_MORNING_CHECKIN,
            'morning_checkin',
            $localDate,
            "morning:{$entryDate}"
        );

        $streakAwarded = $this->points->checkAndAwardWeeklyStreak($telegramId, $localDate);

        $lines = ['🎉 <b>Check-in matinal concluído!</b>'];
        if (!$isWeekend && $focusOrPlan !== null && $focusOrPlan !== '') {
            $lines[] = '🎯 Foco do dia: <i>' . TelegramClient::escape($focusOrPlan) . '</i>';
        }
        if ($awarded) {
            $lines[] = '⭐ <b>+' . PointsService::PTS_MORNING_CHECKIN . ' pts</b> pelo check-in matinal!';
        }
        if ($streakAwarded) {
            $lines[] = '🔥 <b>BÔNUS DE CONSTÂNCIA: +' . PointsService::PTS_WEEKLY_STREAK_BONUS . ' pts</b> por completar 5 dias seguidos na semana!';
        }
        $lines[] = '';
        $lines[] = '💡 <i>Lembrou de alguma tarefa depois? Use /tarefa para adicionar hoje ou /semanal para a semana!</i>';

        $this->tg->sendMessage($chatId, implode("\n", $lines));
    }

    // ------------------------------------------------------------------------
    // Passos internos — Noite (Checklist + Autocuidado + Reflexões por dia)
    // ------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     */
    private function showEveningChecklistOrAdvance(
        array $user,
        string $entryId,
        string $entryDate,
        bool $isWeekend
    ): void {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $dailyItems = $this->getTodayChecklistItems($telegramId, $entryDate);
        $weeklyTasks = $this->getRelevantWeeklyTasks($telegramId, $entryDate);

        if ($dailyItems === [] && $weeklyTasks === []) {
            if (!$isWeekend) {
                $this->tg->sendMessage($chatId, '📋 Nenhum item de rotina, tarefa extra ou tarefa semanal pendente hoje.');
            }
            $this->proceedAfterChecklist($user, $entryId, $entryDate, $isWeekend);
            return;
        }

        $flow = $isWeekend ? 'evening_weekend' : 'evening_weekday';
        $this->state->set($telegramId, $flow, 'evening_checklist', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $header = $isWeekend
            ? "📋 <b>Checklist do Dia</b>\nToque nos itens concluídos hoje e depois em <b>✅ Concluir Checklist</b>:"
            : "<b>2/3 — Checklist de Conquistas</b>\nToque para marcar o que cumpriu hoje (🔁 Rotinas, 📌 Extras, 🗓️ Semanais) e toque em <b>✅ Concluir Checklist</b>:";

        $this->tg->sendMessage($chatId, $header, $this->buildChecklistKeyboard($dailyItems, $weeklyTasks));
    }

    private function toggleChecklistItem(
        int $telegramId,
        int $chatId,
        int $messageId,
        string $callbackId,
        string $itemId,
        string $entryDate
    ): void {
        $item = $this->db->selectOne('daily_items', [
            'id' => "eq.{$itemId}",
            'telegram_id' => "eq.{$telegramId}",
        ]);

        if ($item === null) {
            $this->tg->answerCallbackQuery($callbackId, 'Item não encontrado.');
            return;
        }

        $newStatus = empty($item['is_completed']);
        $this->db->update('daily_items', [
            'id' => "eq.{$itemId}",
            'telegram_id' => "eq.{$telegramId}",
        ], [
            'is_completed' => $newStatus,
            'completed_at' => $newStatus ? gmdate('c') : null,
        ]);

        $itemDate = (string) ($item['entry_date'] ?? $entryDate);
        $dailyItems = $this->getTodayChecklistItems($telegramId, $itemDate);
        $weeklyTasks = $this->getRelevantWeeklyTasks($telegramId, $itemDate);

        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->buildChecklistKeyboard($dailyItems, $weeklyTasks));
        }
        $this->tg->answerCallbackQuery($callbackId, $newStatus ? '✅ Marcado como feito!' : '⬜ Desmarcado');
    }

    private function toggleWeeklyTaskInChecklist(
        int $telegramId,
        int $chatId,
        int $messageId,
        string $callbackId,
        string $taskId,
        string $entryDate
    ): void {
        $task = $this->db->selectOne('weekly_tasks', [
            'id' => "eq.{$taskId}",
            'telegram_id' => "eq.{$telegramId}",
        ]);

        if ($task === null) {
            $this->tg->answerCallbackQuery($callbackId, 'Tarefa semanal não encontrada.');
            return;
        }

        $newStatus = empty($task['is_completed']);
        $this->db->update('weekly_tasks', [
            'id' => "eq.{$taskId}",
            'telegram_id' => "eq.{$telegramId}",
        ], [
            'is_completed' => $newStatus,
            'completed_at' => $newStatus ? gmdate('c') : null,
            'completed_date' => $newStatus ? $entryDate : null,
        ]);

        $dailyItems = $this->getTodayChecklistItems($telegramId, $entryDate);
        $weeklyTasks = $this->getRelevantWeeklyTasks($telegramId, $entryDate);

        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->buildChecklistKeyboard($dailyItems, $weeklyTasks));
        }
        $this->tg->answerCallbackQuery($callbackId, $newStatus ? '✅ Tarefa semanal concluída!' : '⬜ Desmarcada');
    }

    /**
     * @param array<string, mixed> $user
     */
    private function finishChecklist(
        array $user,
        int $chatId,
        int $messageId,
        string $callbackId,
        string $entryId,
        string $entryDate,
        bool $isWeekend
    ): void {
        $telegramId = (int) $user['telegram_id'];
        $tz = TimeHelper::timezone((string) ($user['timezone'] ?? null));
        $localDate = new DateTimeImmutable($entryDate, $tz);

        $dailyItems = $this->getTodayChecklistItems($telegramId, $entryDate);
        $weeklyTasks = $this->getRelevantWeeklyTasks($telegramId, $entryDate);

        $routinesDone = 0;
        $routinesTotal = 0;
        $extrasDone = 0;
        $extrasTotal = 0;
        $weeklyDoneToday = 0;
        $pointsEarnedNow = 0;

        foreach ($dailyItems as $item) {
            $isRoutine = ($item['item_type'] ?? '') === 'routine';
            $done = !empty($item['is_completed']);

            if ($isRoutine) {
                $routinesTotal++;
                if ($done) {
                    $routinesDone++;
                    if ($this->points->award(
                        $telegramId,
                        PointsService::PTS_ROUTINE_COMPLETED,
                        'routine_completed',
                        $localDate,
                        'item:' . $item['id']
                    )) {
                        $pointsEarnedNow += PointsService::PTS_ROUTINE_COMPLETED;
                    }
                }
            } else {
                $extrasTotal++;
                if ($done) {
                    $extrasDone++;
                    if ($this->points->award(
                        $telegramId,
                        PointsService::PTS_EXTRA_TASK_COMPLETED,
                        'extra_task_completed',
                        $localDate,
                        'item:' . $item['id']
                    )) {
                        $pointsEarnedNow += PointsService::PTS_EXTRA_TASK_COMPLETED;
                    }
                }
            }
        }

        foreach ($weeklyTasks as $wt) {
            if (!empty($wt['is_completed'])) {
                $weeklyDoneToday++;
                if ($this->points->award(
                    $telegramId,
                    PointsService::PTS_WEEKLY_TASK_COMPLETED,
                    'weekly_task_completed',
                    $localDate,
                    'wtask:' . $wt['id']
                )) {
                    $pointsEarnedNow += PointsService::PTS_WEEKLY_TASK_COMPLETED;
                }
            }
        }

        $this->tg->answerCallbackQuery($callbackId, 'Checklist salvo!');

        $summaryLines = ['📋 <b>Checklist Concluído!</b>'];
        if ($routinesTotal > 0) {
            $summaryLines[] = "🔁 Rotinas: <b>{$routinesDone}/{$routinesTotal}</b>";
        }
        if ($extrasTotal > 0) {
            $summaryLines[] = "📌 Tarefas Extras: <b>{$extrasDone}/{$extrasTotal}</b>";
        }
        if ($weeklyDoneToday > 0) {
            $summaryLines[] = "🗓️ Tarefas Semanais concluídas hoje: <b>{$weeklyDoneToday}</b>";
        }
        if ($pointsEarnedNow > 0) {
            $summaryLines[] = "⭐ Conquistas do checklist: <b>+{$pointsEarnedNow} pts</b>";
        }

        if ($messageId > 0) {
            $this->tg->editMessageText($chatId, $messageId, implode("\n", $summaryLines));
        }

        $this->proceedAfterChecklist($user, $entryId, $entryDate, $isWeekend);
    }

    /**
     * Decide o próximo passo após o checklist:
     * se o Modo Autocuidado estiver ativo, exibe o checklist de autocuidado;
     * senão, segue para o fechamento específico do dia da semana.
     *
     * @param array<string, mixed> $user
     */
    private function proceedAfterChecklist(array $user, string $entryId, string $entryDate, bool $isWeekend): void
    {
        if (!empty($user['self_care_enabled'])) {
            $this->showSelfCareChecklist($user, $entryId, $entryDate, $isWeekend);
            return;
        }
        $this->proceedToDayClosing($user, $entryId, $entryDate);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function showSelfCareChecklist(array $user, string $entryId, string $entryDate, bool $isWeekend): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $logs = $this->materializeTodaySelfCare($user, $entryDate);

        if ($logs === []) {
            $this->proceedToDayClosing($user, $entryId, $entryDate);
            return;
        }

        $flow = $isWeekend ? 'evening_weekend' : 'evening_weekday';
        $this->state->set($telegramId, $flow, 'evening_self_care', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $this->tg->sendMessage(
            $chatId,
            "💚 <b>Modo Autocuidado</b>\nMarque o que você conseguiu fazer por você hoje (cada pequeno passo conta!) e toque em <b>💚 Concluir Autocuidado</b>:",
            $this->buildSelfCareKeyboard($logs)
        );
    }

    private function toggleSelfCareItem(
        int $telegramId,
        int $chatId,
        int $messageId,
        string $callbackId,
        string $logId,
        string $entryDate
    ): void {
        $log = $this->db->selectOne('self_care_logs', [
            'id' => "eq.{$logId}",
            'telegram_id' => "eq.{$telegramId}",
        ]);

        if ($log === null) {
            $this->tg->answerCallbackQuery($callbackId, 'Item não encontrado.');
            return;
        }

        $newStatus = empty($log['is_completed']);
        $this->db->update('self_care_logs', [
            'id' => "eq.{$logId}",
            'telegram_id' => "eq.{$telegramId}",
        ], [
            'is_completed' => $newStatus,
            'completed_at' => $newStatus ? gmdate('c') : null,
        ]);

        $logDate = (string) ($log['entry_date'] ?? $entryDate);
        $logs = $this->getTodaySelfCareLogs($telegramId, $logDate);
        if ($messageId > 0) {
            $this->tg->editMessageReplyMarkup($chatId, $messageId, $this->buildSelfCareKeyboard($logs));
        }
        $this->tg->answerCallbackQuery($callbackId, $newStatus ? '💚 Feito!' : '⬜ Desmarcado');
    }

    /**
     * @param array<string, mixed> $user
     */
    private function finishSelfCareStep(
        array $user,
        int $chatId,
        int $messageId,
        string $callbackId,
        string $entryId,
        string $entryDate,
        bool $isWeekend
    ): void {
        $telegramId = (int) $user['telegram_id'];
        $logs = $this->getTodaySelfCareLogs($telegramId, $entryDate);
        $done = 0;
        foreach ($logs as $l) {
            if (!empty($l['is_completed'])) {
                $done++;
            }
        }
        $total = count($logs);

        $this->tg->answerCallbackQuery($callbackId, 'Autocuidado registrado!');
        if ($messageId > 0) {
            $encouragement = $done === $total && $total > 0
                ? '✨ Incrível — você cuidou de tudo hoje!'
                : ($done > 0 ? '🌱 Cada cuidado com você importa muito!' : '🤍 Sem cobranças — amanhã é um novo dia para se cuidar.');
            $this->tg->editMessageText(
                $chatId,
                $messageId,
                "💚 <b>Autocuidado hoje:</b> {$done}/{$total}\n<i>{$encouragement}</i>"
            );
        }

        $this->proceedToDayClosing($user, $entryId, $entryDate);
    }

    /**
     * Direciona para a pergunta final de acordo com o dia da semana:
     * - Seg–Qui (1..4): O que pensa em fazer amanhã?
     * - Sexta (5): Revisão da expectativa do domingo anterior + O que espera do fim de semana?
     * - Sábado (6): Encerra direto (sem pergunta de amanhã).
     * - Domingo (7): O que espera da semana que se inicia?
     *
     * @param array<string, mixed> $user
     */
    private function proceedToDayClosing(array $user, string $entryId, string $entryDate): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $weekday = TimeHelper::isoWeekday(new DateTimeImmutable($entryDate));

        if ($weekday === 5) {
            // Sexta-feira: verifica se houve expectativa respondida no domingo anterior
            $sundayExpectation = $this->findPreviousSundayWeekExpectation($telegramId, $entryDate);
            if ($sundayExpectation !== null) {
                $this->askFridayWeekReview($telegramId, $chatId, $entryId, $entryDate, $sundayExpectation);
                return;
            }
            $this->askFridayWeekendExpectation($telegramId, $chatId, $entryId, $entryDate);
            return;
        }

        if ($weekday === 6) {
            // Sábado: encerra direto sem perguntar sobre amanhã
            $this->completeEvening($user, $entryId, $entryDate, []);
            return;
        }

        if ($weekday === 7) {
            // Domingo: pergunta o que espera da semana que se inicia
            $this->askSundayNextWeekExpectation($telegramId, $chatId, $entryId, $entryDate);
            return;
        }

        // Segunda a Quinta: pergunta o que pensa em fazer amanhã
        $this->askTomorrowPlan($telegramId, $chatId, $entryId, $entryDate);
    }

    private function askTomorrowPlan(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'evening_weekday', 'evening_tomorrow_plan', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '🤷 Decido amanhã', 'callback_data' => 'ck:et:skip']],
        ]);

        $this->tg->sendMessage(
            $chatId,
            "<b>3/3 — O que vem amanhã?</b>\n\nO que você já pensa em fazer amanhã?\n<i>(Vou te mostrar essa anotação no check-in de amanhã de manhã!)</i>",
            $kb
        );
    }

    private function askFridayWeekReview(
        int $telegramId,
        int $chatId,
        string $entryId,
        string $entryDate,
        string $sundayExpectation
    ): void {
        $this->state->set($telegramId, 'evening_weekday', 'evening_friday_week_review', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $rows = [];
        foreach (self::FRIDAY_WEEK_REVIEW_OPTIONS as $key => $label) {
            $rows[] = [['text' => $label, 'callback_data' => "ck:fwr:{$key}"]];
        }

        $safeExp = TelegramClient::escape($sundayExpectation);
        $this->tg->sendMessage(
            $chatId,
            "💭 <b>Fechamento da Semana</b>\n\nNo domingo passado, você disse que esperava da semana:\n«<i>{$safeExp}</i>»\n\n<b>A semana foi o que você esperava?</b>\n<i>(Escolha uma opção ou escreva sua reflexão abaixo)</i>",
            TelegramClient::inlineKeyboard($rows)
        );
    }

    private function askFridayWeekendExpectation(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'evening_weekday', 'evening_friday_weekend_expectation', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '😌 Deixar rolar', 'callback_data' => 'ck:fwe:skip']],
        ]);

        $this->tg->sendMessage(
            $chatId,
            "🌴 <b>Sextou! O que você espera deste fim de semana?</b>\n<i>(Vou te lembrar disso amanhã de manhã!)</i>",
            $kb
        );
    }

    private function askSundayNextWeekExpectation(int $telegramId, int $chatId, string $entryId, string $entryDate): void
    {
        $this->state->set($telegramId, 'evening_weekend', 'evening_sunday_week_expectation', [
            'entry_date' => $entryDate,
            'entry_id' => $entryId,
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '🤷 Sem expectativas definidas', 'callback_data' => 'ck:swe:skip']],
        ]);

        $this->tg->sendMessage(
            $chatId,
            "🌱 <b>Uma nova semana está começando!</b>\n\nO que você espera da semana que se inicia?\n<i>(Vou relembrar essa resposta com você na sexta-feira!)</i>",
            $kb
        );
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $extraFields
     */
    private function completeEvening(
        array $user,
        string $entryId,
        string $entryDate,
        array $extraFields
    ): void {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $tz = TimeHelper::timezone((string) ($user['timezone'] ?? null));
        $localDate = new DateTimeImmutable($entryDate, $tz);

        $patch = array_merge($extraFields, ['evening_completed_at' => gmdate('c')]);
        $this->db->update('daily_entries', ['id' => "eq.{$entryId}"], $patch);
        $this->state->clear($telegramId);

        $awarded = $this->points->award(
            $telegramId,
            PointsService::PTS_EVENING_CHECKIN,
            'evening_checkin',
            $localDate,
            "evening:{$entryDate}"
        );

        $streakAwarded = $this->points->checkAndAwardWeeklyStreak($telegramId, $localDate);
        $weekPts = $this->points->getUserWeekPoints($telegramId, TimeHelper::isoWeek($localDate));

        $lines = ['🌙 <b>Check-in noturno concluído!</b>'];
        if ($awarded) {
            $lines[] = '⭐ <b>+' . PointsService::PTS_EVENING_CHECKIN . ' pts</b> pelo check-in noturno!';
        }
        if ($streakAwarded) {
            $lines[] = '🔥 <b>BÔNUS DE CONSTÂNCIA: +' . PointsService::PTS_WEEKLY_STREAK_BONUS . ' pts</b> por completar 5 dias seguidos na semana!';
        }
        $lines[] = "🏅 Seu acumulado desta semana: <b>{$weekPts} pts</b>";
        $lines[] = '';
        $lines[] = 'Bom descanso e até amanhã! 😴';

        $this->tg->sendMessage($chatId, implode("\n", $lines));
    }

    // ------------------------------------------------------------------------
    // Helpers de dados
    // ------------------------------------------------------------------------

    private function markCronDispatched(string $type, int $telegramId, string $period): void
    {
        $this->db->insert('cron_dispatches', [
            'dispatch_type' => $type,
            'target_id' => (string) $telegramId,
            'reference_period' => $period,
        ], true, 'dispatch_type,target_id,reference_period');
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureDailyEntry(int $telegramId, string $entryDate, bool $isWeekend): array
    {
        $existing = $this->db->selectOne('daily_entries', [
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$entryDate}",
        ]);

        if ($existing !== null) {
            return $existing;
        }

        $rows = $this->db->upsert('daily_entries', [
            'telegram_id' => $telegramId,
            'entry_date' => $entryDate,
            'is_weekend' => $isWeekend,
        ], 'telegram_id,entry_date');

        return $rows[0] ?? [];
    }

    private function materializeTodayRoutines(int $telegramId, string $dailyEntryId, DateTimeImmutable $now): void
    {
        $weekday = TimeHelper::isoWeekday($now);
        $today = $now->format('Y-m-d');

        $routines = $this->db->select('routines', [
            'select' => 'id,name,days_of_week',
            'telegram_id' => "eq.{$telegramId}",
            'is_active' => 'eq.true',
            'order' => 'created_at.asc',
        ]);

        $toInsert = [];
        foreach ($routines as $routine) {
            $days = is_array($routine['days_of_week']) ? array_map('intval', $routine['days_of_week']) : [];
            if (!in_array($weekday, $days, true)) {
                continue;
            }
            $toInsert[] = [
                'daily_entry_id' => $dailyEntryId,
                'telegram_id' => $telegramId,
                'entry_date' => $today,
                'item_type' => 'routine',
                'routine_id' => $routine['id'],
                'title' => (string) $routine['name'],
                'is_completed' => false,
            ];
        }

        if ($toInsert !== []) {
            $this->db->insert('daily_items', $toInsert, true, 'telegram_id,entry_date,routine_id');
        }
    }

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    private function materializeTodaySelfCare(array $user, string $entryDate): array
    {
        $telegramId = (int) $user['telegram_id'];
        $items = $user['self_care_items'] ?? self::DEFAULT_SELF_CARE_ITEMS;
        if (is_string($items)) {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : self::DEFAULT_SELF_CARE_ITEMS;
        }
        if (!is_array($items) || $items === []) {
            $items = self::DEFAULT_SELF_CARE_ITEMS;
        }

        $rows = [];
        foreach ($items as $label) {
            $clean = trim((string) $label);
            if ($clean !== '') {
                $rows[] = [
                    'telegram_id' => $telegramId,
                    'entry_date' => $entryDate,
                    'item_label' => mb_substr($clean, 0, 100),
                    'is_completed' => false,
                ];
            }
        }

        if ($rows !== []) {
            $this->db->insert('self_care_logs', $rows, true, 'telegram_id,entry_date,item_label');
        }

        return $this->getTodaySelfCareLogs($telegramId, $entryDate);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getTodaySelfCareLogs(int $telegramId, string $entryDate): array
    {
        return $this->db->select('self_care_logs', [
            'select' => 'id,item_label,is_completed,entry_date',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$entryDate}",
            'order' => 'created_at.asc',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getTodayChecklistItems(int $telegramId, string $entryDate): array
    {
        $rows = $this->db->select('daily_items', [
            'select' => 'id,item_type,title,is_completed,entry_date',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$entryDate}",
            'order' => 'created_at.asc',
        ]);

        usort($rows, static function (array $a, array $b): int {
            $orderA = ($a['item_type'] ?? '') === 'routine' ? 0 : 1;
            $orderB = ($b['item_type'] ?? '') === 'routine' ? 0 : 1;
            return $orderA <=> $orderB;
        });

        return $rows;
    }

    /**
     * Retorna tarefas semanais da semana ISO que ainda estão pendentes OU foram marcadas hoje.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRelevantWeeklyTasks(int $telegramId, string $entryDate): array
    {
        $isoWeek = TimeHelper::isoWeek(new DateTimeImmutable($entryDate));
        $all = $this->db->select('weekly_tasks', [
            'select' => 'id,title,is_completed,completed_date',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
            'order' => 'created_at.asc',
        ]);

        $filtered = [];
        foreach ($all as $wt) {
            if (empty($wt['is_completed']) || (string) ($wt['completed_date'] ?? '') === $entryDate) {
                $filtered[] = $wt;
            }
        }
        return $filtered;
    }

    /**
     * @param array<int, array<string, mixed>> $dailyItems
     * @param array<int, array<string, mixed>> $weeklyTasks
     * @return array<string, mixed>
     */
    private function buildChecklistKeyboard(array $dailyItems, array $weeklyTasks): array
    {
        $rows = [];
        foreach ($dailyItems as $item) {
            $done = !empty($item['is_completed']);
            $check = $done ? '✅' : '⬜';
            $badge = ($item['item_type'] ?? '') === 'routine' ? '🔁' : '📌';
            $title = mb_substr((string) $item['title'], 0, 42);

            $rows[] = [[
                'text' => "{$check} {$badge} {$title}",
                'callback_data' => 'ck:tg:' . $item['id'],
            ]];
        }

        foreach ($weeklyTasks as $wt) {
            $done = !empty($wt['is_completed']);
            $check = $done ? '✅' : '⬜';
            $title = mb_substr((string) $wt['title'], 0, 42);

            $rows[] = [[
                'text' => "{$check} 🗓️ {$title}",
                'callback_data' => 'ck:wt:' . $wt['id'],
            ]];
        }

        $rows[] = [[
            'text' => '✅ Concluir Checklist',
            'callback_data' => 'ck:ec:done',
        ]];

        return TelegramClient::inlineKeyboard($rows);
    }

    /**
     * @param array<int, array<string, mixed>> $logs
     * @return array<string, mixed>
     */
    private function buildSelfCareKeyboard(array $logs): array
    {
        $rows = [];
        foreach ($logs as $log) {
            $check = !empty($log['is_completed']) ? '✅' : '⬜';
            $label = mb_substr((string) $log['item_label'], 0, 44);
            $rows[] = [[
                'text' => "{$check} {$label}",
                'callback_data' => 'ck:sc:' . $log['id'],
            ]];
        }

        $rows[] = [[
            'text' => '💚 Concluir Autocuidado',
            'callback_data' => 'ck:scd:done',
        ]];

        return TelegramClient::inlineKeyboard($rows);
    }

    private function findPreviousTomorrowPlan(int $telegramId, string $today): ?string
    {
        $dt = new DateTimeImmutable($today);
        $minDate = $dt->modify('-3 days')->format('Y-m-d');

        $rows = $this->db->select('daily_entries', [
            'select' => 'entry_date,tomorrow_plan',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["lt.{$today}", "gte.{$minDate}"],
            'tomorrow_plan' => 'not.is.null',
            'order' => 'entry_date.desc',
            'limit' => '1',
        ]);

        $plan = trim((string) ($rows[0]['tomorrow_plan'] ?? ''));
        return $plan !== '' ? $plan : null;
    }

    private function findPreviousSundayWeekExpectation(int $telegramId, string $fridayDate): ?string
    {
        $dt = new DateTimeImmutable($fridayDate);
        $minDate = $dt->modify('-6 days')->format('Y-m-d');

        $rows = $this->db->select('daily_entries', [
            'select' => 'entry_date,next_week_expectation',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["lt.{$fridayDate}", "gte.{$minDate}"],
            'next_week_expectation' => 'not.is.null',
            'order' => 'entry_date.desc',
            'limit' => '1',
        ]);

        $exp = trim((string) ($rows[0]['next_week_expectation'] ?? ''));
        return $exp !== '' ? $exp : null;
    }

    private function findFridayWeekendExpectation(int $telegramId, string $saturdayDate): ?string
    {
        $dt = new DateTimeImmutable($saturdayDate);
        $friday = $dt->modify('-1 day')->format('Y-m-d');

        $row = $this->db->selectOne('daily_entries', [
            'select' => 'weekend_expectation',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => "eq.{$friday}",
        ]);

        $exp = trim((string) ($row['weekend_expectation'] ?? ''));
        return $exp !== '' ? $exp : null;
    }
}
