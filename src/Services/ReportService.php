<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\TimeHelper;
use DateTimeImmutable;

final class ReportService
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private PointsService $points
    ) {
    }

    /**
     * Monta o texto do relatório semanal do próprio usuário.
     *
     * @param array<string, mixed> $user
     */
    public function buildWeeklyReport(array $user, DateTimeImmutable $referenceDate): string
    {
        $telegramId = (int) $user['telegram_id'];
        [$monday, $sunday] = TimeHelper::isoWeekBounds($referenceDate);
        $isoWeek = TimeHelper::isoWeek($referenceDate);

        $entries = $this->db->select('daily_entries', [
            'select' => 'entry_date,morning_mood,evening_mood,morning_completed_at,evening_completed_at',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
        ]);

        $morningMoods = [];
        $eveningMoods = [];
        $daysResponded = 0;

        foreach ($entries as $entry) {
            if (!empty($entry['morning_completed_at']) || !empty($entry['evening_completed_at'])) {
                $daysResponded++;
            }
            if (!empty($entry['morning_mood'])) {
                $m = (string) $entry['morning_mood'];
                $morningMoods[$m] = ($morningMoods[$m] ?? 0) + 1;
            }
            if (!empty($entry['evening_mood'])) {
                $e = (string) $entry['evening_mood'];
                $eveningMoods[$e] = ($eveningMoods[$e] ?? 0) + 1;
            }
        }

        arsort($morningMoods);
        arsort($eveningMoods);

        $items = $this->db->select('daily_items', [
            'select' => 'item_type,is_completed',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
        ]);

        $routinesTotal = 0;
        $routinesDone = 0;
        $extrasTotal = 0;
        $extrasDone = 0;

        foreach ($items as $item) {
            $isDone = !empty($item['is_completed']);
            if (($item['item_type'] ?? '') === 'routine') {
                $routinesTotal++;
                if ($isDone) {
                    $routinesDone++;
                }
            } else {
                $extrasTotal++;
                if ($isDone) {
                    $extrasDone++;
                }
            }
        }

        $weeklyTasks = $this->db->select('weekly_tasks', [
            'select' => 'is_completed',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
        ]);
        $weeklyTotal = count($weeklyTasks);
        $weeklyDone = 0;
        foreach ($weeklyTasks as $wt) {
            if (!empty($wt['is_completed'])) {
                $weeklyDone++;
            }
        }

        $selfCareLogs = $this->db->select('self_care_logs', [
            'select' => 'is_completed',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
        ]);
        $scTotal = count($selfCareLogs);
        $scDone = 0;
        foreach ($selfCareLogs as $sc) {
            if (!empty($sc['is_completed'])) {
                $scDone++;
            }
        }

        $routinePct = $routinesTotal > 0 ? round(($routinesDone / $routinesTotal) * 100) : 0;
        $extraPct = $extrasTotal > 0 ? round(($extrasDone / $extrasTotal) * 100) : 0;
        $weeklyPct = $weeklyTotal > 0 ? round(($weeklyDone / $weeklyTotal) * 100) : 0;
        $scPct = $scTotal > 0 ? round(($scDone / $scTotal) * 100) : 0;

        $ledgerRows = $this->db->select('points_ledger', [
            'select' => 'points,reason',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
        ]);

        $weekPoints = 0;
        $hadStreakBonus = false;
        foreach ($ledgerRows as $row) {
            $weekPoints += (int) ($row['points'] ?? 0);
            if (($row['reason'] ?? '') === 'weekly_streak_bonus') {
                $hadStreakBonus = true;
            }
        }

        $mondayBr = (new DateTimeImmutable($monday))->format('d/m');
        $sundayBr = (new DateTimeImmutable($sunday))->format('d/m');

        $lines = [
            "📊 <b>Relatório Semanal ({$mondayBr} a {$sundayBr})</b>",
            '',
            "🗓️ <b>Dias ativos:</b> {$daysResponded} de 7 dias",
            '',
            '😊 <b>Humor ao acordar:</b>',
        ];

        if ($morningMoods === []) {
            $lines[] = '• Sem registros nesta semana';
        } else {
            foreach ($morningMoods as $mood => $count) {
                $suffix = $count === 1 ? 'dia' : 'dias';
                $lines[] = '• ' . TelegramClient::escape($mood) . ": <b>{$count} {$suffix}</b>";
            }
        }

        $lines[] = '';
        $lines[] = '🌙 <b>Resumo dos dias (noite):</b>';
        if ($eveningMoods === []) {
            $lines[] = '• Sem registros nesta semana';
        } else {
            foreach ($eveningMoods as $mood => $count) {
                $suffix = $count === 1 ? 'dia' : 'dias';
                $lines[] = '• ' . TelegramClient::escape($mood) . ": <b>{$count} {$suffix}</b>";
            }
        }

        $lines[] = '';
        $lines[] = '🔁 <b>Desempenho de Rotinas:</b>';
        $lines[] = $routinesTotal === 0
            ? '• Nenhuma rotina programada nesta semana'
            : "• <b>{$routinesDone} de {$routinesTotal}</b> concluídas (<b>{$routinePct}%</b>)";

        $lines[] = '';
        $lines[] = '📌 <b>Desempenho de Tarefas Extras:</b>';
        $lines[] = $extrasTotal === 0
            ? '• Nenhuma tarefa extra registrada nesta semana'
            : "• <b>{$extrasDone} de {$extrasTotal}</b> concluídas (<b>{$extraPct}%</b>)";

        if ($weeklyTotal > 0) {
            $lines[] = '';
            $lines[] = '🗓️ <b>Tarefas Semanais:</b>';
            $lines[] = "• <b>{$weeklyDone} de {$weeklyTotal}</b> concluídas (<b>{$weeklyPct}%</b>)";
        }

        if ($scTotal > 0) {
            $lines[] = '';
            $lines[] = '💚 <b>Modo Autocuidado:</b>';
            $lines[] = "• <b>{$scDone} de {$scTotal}</b> cuidados realizados (<b>{$scPct}%</b>)";
        }

        $lines[] = '';
        $lines[] = "⭐ <b>Pontuação total da semana: {$weekPoints} pts</b>";
        if ($hadStreakBonus) {
            $lines[] = '🔥 <i>Inclui o bônus de constância (+30 pts por 5 dias seguidos)!</i>';
        }

        $lines[] = '';
        $lines[] = 'Excelente fechamento de semana! Bora começar a próxima com tudo 💪';

        return implode("\n", $lines);
    }

    /**
     * Monta o relatório semanal do paciente para a psicóloga em 2 formatos:
     * - 'detailed': completo e detalhado, listando cada rotina, tarefa extra, tarefa semanal, autocuidado e reflexões dia a dia.
     * - 'simplified': simplificado, apenas com quantidades de tarefas cumpridas/não cumpridas + resumo de humor.
     *
     * @param array<string, mixed> $patient
     */
    public function buildPsychologistWeeklyReport(
        array $patient,
        int $weekOffset = 0,
        string $reportType = 'detailed'
    ): string {
        $telegramId = (int) $patient['telegram_id'];
        $tz = (string) ($patient['timezone'] ?? TimeHelper::defaultTimezone());
        $referenceDate = TimeHelper::nowIn($tz);
        if ($weekOffset !== 0) {
            $days = $weekOffset * 7;
            $referenceDate = $referenceDate->modify(($days > 0 ? '+' : '') . $days . ' days');
        }

        [$monday, $sunday] = TimeHelper::isoWeekBounds($referenceDate);
        $isoWeek = TimeHelper::isoWeek($referenceDate);

        $entries = $this->db->select('daily_entries', [
            'select' => 'entry_date,is_weekend,morning_mood,evening_mood,daily_focus,weekend_plan,next_week_expectation,week_expectation_review,weekend_expectation,morning_completed_at,evening_completed_at',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
            'order' => 'entry_date.asc',
        ]);

        $items = $this->db->select('daily_items', [
            'select' => 'entry_date,item_type,title,is_completed',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
            'order' => 'entry_date.asc,created_at.asc',
        ]);

        $weeklyTasks = $this->db->select('weekly_tasks', [
            'select' => 'title,is_completed,completed_date',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
            'order' => 'created_at.asc',
        ]);

        $selfCareLogs = $this->db->select('self_care_logs', [
            'select' => 'entry_date,item_label,is_completed',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
            'order' => 'entry_date.asc,created_at.asc',
        ]);

        $ledgerRows = $this->db->select('points_ledger', [
            'select' => 'points,reason',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
        ]);

        $routinesTotal = 0;
        $routinesDone = 0;
        $extrasTotal = 0;
        $extrasDone = 0;
        $itemsByDate = [];

        foreach ($items as $item) {
            $d = (string) $item['entry_date'];
            $type = (string) ($item['item_type'] ?? 'extra_task');
            $done = !empty($item['is_completed']);
            $itemsByDate[$d][$type][] = [
                'title' => (string) $item['title'],
                'done' => $done,
            ];

            if ($type === 'routine') {
                $routinesTotal++;
                if ($done) {
                    $routinesDone++;
                }
            } else {
                $extrasTotal++;
                if ($done) {
                    $extrasDone++;
                }
            }
        }

        $weeklyTotal = count($weeklyTasks);
        $weeklyDone = 0;
        foreach ($weeklyTasks as $wt) {
            if (!empty($wt['is_completed'])) {
                $weeklyDone++;
            }
        }

        $scTotal = count($selfCareLogs);
        $scDone = 0;
        $scByDate = [];
        foreach ($selfCareLogs as $sc) {
            $d = (string) $sc['entry_date'];
            $done = !empty($sc['is_completed']);
            $scByDate[$d][] = [
                'label' => (string) $sc['item_label'],
                'done' => $done,
            ];
            if ($done) {
                $scDone++;
            }
        }

        $morningMoods = [];
        $eveningMoods = [];
        $daysResponded = 0;
        $reflections = [];

        foreach ($entries as $entry) {
            if (!empty($entry['morning_completed_at']) || !empty($entry['evening_completed_at'])) {
                $daysResponded++;
            }
            if (!empty($entry['morning_mood'])) {
                $m = (string) $entry['morning_mood'];
                $morningMoods[$m] = ($morningMoods[$m] ?? 0) + 1;
            }
            if (!empty($entry['evening_mood'])) {
                $e = (string) $entry['evening_mood'];
                $eveningMoods[$e] = ($eveningMoods[$e] ?? 0) + 1;
            }
            if (!empty($entry['week_expectation_review'])) {
                $reflections[] = '• <b>Avaliação da semana (sexta):</b> ' . TelegramClient::escape((string) $entry['week_expectation_review']);
            }
            if (!empty($entry['weekend_expectation'])) {
                $reflections[] = '• <b>Expectativa do fim de semana:</b> ' . TelegramClient::escape((string) $entry['weekend_expectation']);
            }
            if (!empty($entry['next_week_expectation'])) {
                $reflections[] = '• <b>Expectativa para a próxima semana (domingo):</b> ' . TelegramClient::escape((string) $entry['next_week_expectation']);
            }
        }

        arsort($morningMoods);
        arsort($eveningMoods);

        $weekPoints = 0;
        $hadStreakBonus = false;
        foreach ($ledgerRows as $row) {
            $weekPoints += (int) ($row['points'] ?? 0);
            if (($row['reason'] ?? '') === 'weekly_streak_bonus') {
                $hadStreakBonus = true;
            }
        }

        $patientName = trim((string) ($patient['first_name'] ?? 'Paciente'));
        if (!empty($patient['username'])) {
            $patientName .= ' (@' . $patient['username'] . ')';
        }

        $mondayBr = (new DateTimeImmutable($monday))->format('d/m');
        $sundayBr = (new DateTimeImmutable($sunday))->format('d/m');
        $periodTag = $weekOffset === 0 ? 'Esta semana' : 'Semana passada';

        $routinesNotDone = $routinesTotal - $routinesDone;
        $extrasNotDone = $extrasTotal - $extrasDone;
        $weeklyNotDone = $weeklyTotal - $weeklyDone;
        $scNotDone = $scTotal - $scDone;

        $routinePct = $routinesTotal > 0 ? round(($routinesDone / $routinesTotal) * 100) : 0;
        $extraPct = $extrasTotal > 0 ? round(($extrasDone / $extrasTotal) * 100) : 0;
        $weeklyPct = $weeklyTotal > 0 ? round(($weeklyDone / $weeklyTotal) * 100) : 0;
        $scPct = $scTotal > 0 ? round(($scDone / $scTotal) * 100) : 0;

        // --------------------------------------------------------------------
        // MODO SIMPLIFICADO (apenas quantidades de tarefas + humor)
        // --------------------------------------------------------------------
        if ($reportType === 'simplified') {
            $lines = [
                '📊 <b>Relatório Simplificado</b>',
                '👤 <b>Paciente:</b> ' . TelegramClient::escape($patientName),
                "📅 <b>Período:</b> {$periodTag} ({$mondayBr} a {$sundayBr})",
                "🗓️ <b>Constância:</b> {$daysResponded} de 7 dias respondidos",
                '',
                '😊 <b>Humor ao acordar:</b>',
            ];

            if ($morningMoods === []) {
                $lines[] = '• Sem registros';
            } else {
                foreach ($morningMoods as $mood => $count) {
                    $suffix = $count === 1 ? 'dia' : 'dias';
                    $lines[] = '• ' . TelegramClient::escape($mood) . ": <b>{$count} {$suffix}</b>";
                }
            }

            $lines[] = '';
            $lines[] = '🌙 <b>Como foram os dias (noite):</b>';
            if ($eveningMoods === []) {
                $lines[] = '• Sem registros';
            } else {
                foreach ($eveningMoods as $mood => $count) {
                    $suffix = $count === 1 ? 'dia' : 'dias';
                    $lines[] = '• ' . TelegramClient::escape($mood) . ": <b>{$count} {$suffix}</b>";
                }
            }

            $lines[] = '';
            $lines[] = '📋 <b>Resumo Quantitativo de Tarefas:</b>';
            $lines[] = $routinesTotal > 0
                ? "• 🔁 <b>Rotinas:</b> ✅ {$routinesDone} cumpridas | ❌ {$routinesNotDone} não cumpridas ({$routinePct}%)"
                : '• 🔁 <b>Rotinas:</b> Nenhuma programada';
            $lines[] = $extrasTotal > 0
                ? "• 📌 <b>Tarefas Extras:</b> ✅ {$extrasDone} cumpridas | ❌ {$extrasNotDone} não cumpridas ({$extraPct}%)"
                : '• 📌 <b>Tarefas Extras:</b> Nenhuma registrada';
            if ($weeklyTotal > 0) {
                $lines[] = "• 🗓️ <b>Tarefas Semanais:</b> ✅ {$weeklyDone} cumpridas | ❌ {$weeklyNotDone} não cumpridas ({$weeklyPct}%)";
            }
            if ($scTotal > 0) {
                $lines[] = "• 💚 <b>Autocuidado:</b> ✅ {$scDone} realizados | ⬜ {$scNotDone} não realizados ({$scPct}%)";
            }

            $lines[] = '';
            $lines[] = "⭐ <b>Pontuação na semana:</b> {$weekPoints} pts" . ($hadStreakBonus ? ' 🔥 <i>(5 dias seguidos)</i>' : '');

            return implode("\n", $lines);
        }

        // --------------------------------------------------------------------
        // MODO COMPLETO E DETALHADO (cada tarefa, rotina, autocuidado, dia a dia)
        // --------------------------------------------------------------------
        $lines = [
            '📋 <b>Relatório Completo e Detalhado</b>',
            '👤 <b>Paciente:</b> ' . TelegramClient::escape($patientName),
            "📅 <b>Período:</b> {$periodTag} ({$mondayBr} a {$sundayBr})",
            "🗓️ <b>Constância:</b> {$daysResponded} de 7 dias respondidos",
            '',
            '📆 <b>Detalhamento Dia a Dia:</b>',
        ];

        $hasAnyDay = false;
        foreach ($entries as $entry) {
            $d = (string) $entry['entry_date'];
            $hasData = !empty($entry['morning_mood'])
                || !empty($entry['evening_mood'])
                || !empty($entry['daily_focus'])
                || !empty($entry['weekend_plan'])
                || isset($itemsByDate[$d])
                || isset($scByDate[$d]);

            if (!$hasData) {
                continue;
            }
            $hasAnyDay = true;

            $dt = new DateTimeImmutable($d);
            $dayName = TimeHelper::WEEKDAY_SHORT[TimeHelper::isoWeekday($dt)] ?? '';
            $dateLabel = $dayName . ' ' . $dt->format('d/m');

            $moodParts = [];
            if (!empty($entry['morning_mood'])) {
                $moodParts[] = '🌅 ' . TelegramClient::escape((string) $entry['morning_mood']);
            }
            if (!empty($entry['evening_mood'])) {
                $moodParts[] = '🌙 ' . TelegramClient::escape((string) $entry['evening_mood']);
            }
            $moodStr = $moodParts !== [] ? ' — ' . implode(' | ', $moodParts) : '';
            $lines[] = "\n<b>{$dateLabel}</b>{$moodStr}";

            $note = trim((string) ($entry['daily_focus'] ?? $entry['weekend_plan'] ?? ''));
            if ($note !== '') {
                $label = !empty($entry['is_weekend']) ? 'Lazer' : 'Foco';
                $lines[] = "  🎯 <i>{$label}: " . TelegramClient::escape(mb_substr($note, 0, 100)) . '</i>';
            }

            if (!empty($itemsByDate[$d]['routine'])) {
                $rParts = [];
                foreach ($itemsByDate[$d]['routine'] as $r) {
                    $rParts[] = ($r['done'] ? '✅ ' : '❌ ') . TelegramClient::escape(mb_substr($r['title'], 0, 40));
                }
                $lines[] = '  🔁 Rotinas: ' . implode(' · ', $rParts);
            }

            if (!empty($itemsByDate[$d]['extra_task'])) {
                $eParts = [];
                foreach ($itemsByDate[$d]['extra_task'] as $e) {
                    $eParts[] = ($e['done'] ? '✅ ' : '❌ ') . TelegramClient::escape(mb_substr($e['title'], 0, 40));
                }
                $lines[] = '  📌 Extras: ' . implode(' · ', $eParts);
            }

            if (!empty($scByDate[$d])) {
                $scParts = [];
                foreach ($scByDate[$d] as $s) {
                    $scParts[] = ($s['done'] ? '✅ ' : '⬜ ') . TelegramClient::escape(mb_substr($s['label'], 0, 32));
                }
                $lines[] = '  💚 Autocuidado: ' . implode(' · ', $scParts);
            }
        }

        if (!$hasAnyDay) {
            $lines[] = '• Nenhum registro neste período.';
        }

        if ($weeklyTasks !== []) {
            $lines[] = '';
            $lines[] = '🗓️ <b>Tarefas Semanais:</b>';
            foreach ($weeklyTasks as $wt) {
                $icon = !empty($wt['is_completed']) ? '✅' : '❌';
                $lines[] = "• {$icon} " . TelegramClient::escape((string) $wt['title']);
            }
        }

        if ($reflections !== []) {
            $lines[] = '';
            $lines[] = '💭 <b>Reflexões da Semana:</b>';
            $lines = array_merge($lines, $reflections);
        }

        $lines[] = '';
        $lines[] = '📊 <b>Totais da Semana:</b>';
        $lines[] = "• 🔁 Rotinas: <b>{$routinesDone}/{$routinesTotal}</b> ({$routinePct}%) | ❌ {$routinesNotDone} pendentes";
        $lines[] = "• 📌 Extras: <b>{$extrasDone}/{$extrasTotal}</b> ({$extraPct}%) | ❌ {$extrasNotDone} pendentes";
        if ($weeklyTotal > 0) {
            $lines[] = "• 🗓️ Semanais: <b>{$weeklyDone}/{$weeklyTotal}</b> ({$weeklyPct}%) | ❌ {$weeklyNotDone} pendentes";
        }
        if ($scTotal > 0) {
            $lines[] = "• 💚 Autocuidado: <b>{$scDone}/{$scTotal}</b> ({$scPct}%)";
        }
        $lines[] = "⭐ <b>Pontuação:</b> {$weekPoints} pts" . ($hadStreakBonus ? ' 🔥' : '');

        $output = implode("\n", $lines);
        if (mb_strlen($output) > 3950) {
            $output = mb_substr($output, 0, 3880) . "\n\n<i>… (relatório resumido pelo limite de tamanho do Telegram)</i>";
        }
        return $output;
    }

    /**
     * Fecha o ranking mensal de um grupo, congela o histórico em monthly_rankings
     * e envia o pódio final para todos os membros.
     *
     * @param array<string, mixed> $group
     * @return array{group_id: string, group_name: string, members_notified: int}
     */
    public function closeMonthForGroup(array $group, string $yearMonth): array
    {
        $groupId = (string) $group['id'];
        $groupName = (string) $group['name'];

        $scoreboard = $this->points->getGroupScoreboard($groupId, '0000-W00', $yearMonth);
        $monthly = $scoreboard['monthly'];

        $notified = 0;
        if ($monthly === []) {
            return [
                'group_id' => $groupId,
                'group_name' => $groupName,
                'members_notified' => 0,
            ];
        }

        $rankingRows = [];
        $pos = 0;
        $prevPts = null;
        $displayPos = 0;

        foreach ($monthly as $entry) {
            $pos++;
            if ($prevPts === null || $entry['points'] < $prevPts) {
                $displayPos = $pos;
                $prevPts = $entry['points'];
            }

            $rankingRows[] = [
                'group_id' => $groupId,
                'telegram_id' => $entry['telegram_id'],
                'year_month' => $yearMonth,
                'total_points' => $entry['points'],
                'rank_position' => $displayPos,
            ];
        }

        $this->db->upsert('monthly_rankings', $rankingRows, 'group_id,telegram_id,year_month');

        [$year, $month] = explode('-', $yearMonth);
        $monthLabel = "{$month}/{$year}";

        $lines = [
            "🏆 <b>FECHAMENTO MENSAL — {$monthLabel}</b>",
            '👥 Grupo: <b>' . TelegramClient::escape($groupName) . '</b>',
            '',
            '🥇 <b>Pódio e Classificação Final:</b>',
        ];

        $medals = [1 => '🥇', 2 => '🥈', 3 => '🥉'];
        foreach ($monthly as $idx => $entry) {
            $rank = $rankingRows[$idx]['rank_position'];
            $prefix = $medals[$rank] ?? "{$rank}º";
            $safeName = TelegramClient::escape($entry['name']);
            $lines[] = "{$prefix} {$safeName} — <b>{$entry['points']} pts</b>";
        }

        $lines[] = '';
        $lines[] = '✨ O histórico deste mês foi salvo! A partir do dia 1º o placar do novo mês começa zerado. Boa sorte na nova temporada!';
        $message = implode("\n", $lines);

        $ids = array_map(static fn (array $m): int => (int) $m['telegram_id'], $monthly);
        $users = $this->db->select('users', [
            'select' => 'telegram_id,chat_id',
            'telegram_id' => 'in.(' . implode(',', $ids) . ')',
        ]);

        foreach ($users as $u) {
            $chatId = (int) ($u['chat_id'] ?? $u['telegram_id']);
            $this->tg->sendMessage($chatId, $message);
            $notified++;
        }

        return [
            'group_id' => $groupId,
            'group_name' => $groupName,
            'members_notified' => $notified,
        ];
    }
}
