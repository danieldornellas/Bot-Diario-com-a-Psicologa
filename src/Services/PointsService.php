<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\TimeHelper;
use DateTimeImmutable;

final class PointsService
{
    public const PTS_MORNING_CHECKIN = 10;
    public const PTS_EVENING_CHECKIN = 10;
    public const PTS_ROUTINE_COMPLETED = 20;
    public const PTS_EXTRA_TASK_COMPLETED = 10;
    public const PTS_WEEKLY_TASK_COMPLETED = 15;
    public const PTS_WEEKLY_STREAK_BONUS = 30;

    public function __construct(private SupabaseClient $db)
    {
    }

    /**
     * Registra pontos de forma idempotente via (telegram_id, source_key).
     * Retorna true se os pontos foram creditados agora; false se já haviam sido creditados antes.
     */
    public function award(
        int $telegramId,
        int $points,
        string $reason,
        DateTimeImmutable $localDate,
        string $sourceKey
    ): bool {
        $inserted = $this->db->insert('points_ledger', [
            'telegram_id' => $telegramId,
            'points' => $points,
            'reason' => $reason,
            'reference_date' => $localDate->format('Y-m-d'),
            'iso_week' => TimeHelper::isoWeek($localDate),
            'year_month' => TimeHelper::yearMonth($localDate),
            'source_key' => $sourceKey,
        ], true, 'telegram_id,source_key');

        return count($inserted) > 0;
    }

    /**
     * Verifica se o usuário respondeu 5 dias seguidos na semana ISO atual
     * e concede o bônus de +30 pts (uma única vez por semana).
     */
    public function checkAndAwardWeeklyStreak(int $telegramId, DateTimeImmutable $localDate): bool
    {
        [$monday, $sunday] = TimeHelper::isoWeekBounds($localDate);
        $isoWeek = TimeHelper::isoWeek($localDate);

        $entries = $this->db->select('daily_entries', [
            'select' => 'entry_date,morning_completed_at,evening_completed_at',
            'telegram_id' => "eq.{$telegramId}",
            'entry_date' => ["gte.{$monday}", "lte.{$sunday}"],
        ]);

        $activeDays = [];
        foreach ($entries as $entry) {
            if (!empty($entry['morning_completed_at']) || !empty($entry['evening_completed_at'])) {
                $dt = new DateTimeImmutable((string) $entry['entry_date']);
                $activeDays[TimeHelper::isoWeekday($dt)] = true;
            }
        }

        $maxConsecutive = 0;
        $current = 0;
        for ($d = 1; $d <= 7; $d++) {
            if (isset($activeDays[$d])) {
                $current++;
                if ($current > $maxConsecutive) {
                    $maxConsecutive = $current;
                }
            } else {
                $current = 0;
            }
        }

        if ($maxConsecutive < 5) {
            return false;
        }

        return $this->award(
            $telegramId,
            self::PTS_WEEKLY_STREAK_BONUS,
            'weekly_streak_bonus',
            $localDate,
            "streak:{$isoWeek}"
        );
    }

    public function getUserWeekPoints(int $telegramId, string $isoWeek): int
    {
        $rows = $this->db->select('points_ledger', [
            'select' => 'points',
            'telegram_id' => "eq.{$telegramId}",
            'iso_week' => "eq.{$isoWeek}",
        ]);

        $sum = 0;
        foreach ($rows as $row) {
            $sum += (int) ($row['points'] ?? 0);
        }
        return $sum;
    }

    public function getUserMonthPoints(int $telegramId, string $yearMonth): int
    {
        $rows = $this->db->select('points_ledger', [
            'select' => 'points',
            'telegram_id' => "eq.{$telegramId}",
            'year_month' => "eq.{$yearMonth}",
        ]);

        $sum = 0;
        foreach ($rows as $row) {
            $sum += (int) ($row['points'] ?? 0);
        }
        return $sum;
    }

    /**
     * Retorna o placar semanal e mensal de um grupo.
     *
     * @return array{
     *   weekly: array<int, array{telegram_id: int, name: string, points: int}>,
     *   monthly: array<int, array{telegram_id: int, name: string, points: int}>
     * }
     */
    public function getGroupScoreboard(string $groupId, string $isoWeek, string $yearMonth): array
    {
        $members = $this->db->select('group_members', [
            'select' => 'telegram_id',
            'group_id' => "eq.{$groupId}",
        ]);

        if ($members === []) {
            return ['weekly' => [], 'monthly' => []];
        }

        $ids = array_map(static fn (array $m): int => (int) $m['telegram_id'], $members);
        $inClause = 'in.(' . implode(',', $ids) . ')';

        $users = $this->db->select('users', [
            'select' => 'telegram_id,first_name,username',
            'telegram_id' => $inClause,
        ]);

        $names = [];
        foreach ($users as $u) {
            $tid = (int) $u['telegram_id'];
            $display = trim((string) ($u['first_name'] ?? 'Usuário'));
            if (!empty($u['username'])) {
                $display .= ' (@' . $u['username'] . ')';
            }
            $names[$tid] = $display;
        }

        $weekTotals = array_fill_keys($ids, 0);
        $weekRows = $this->db->select('points_ledger', [
            'select' => 'telegram_id,points',
            'telegram_id' => $inClause,
            'iso_week' => "eq.{$isoWeek}",
        ]);
        foreach ($weekRows as $row) {
            $tid = (int) $row['telegram_id'];
            $weekTotals[$tid] = ($weekTotals[$tid] ?? 0) + (int) $row['points'];
        }

        $monthTotals = array_fill_keys($ids, 0);
        $monthRows = $this->db->select('points_ledger', [
            'select' => 'telegram_id,points',
            'telegram_id' => $inClause,
            'year_month' => "eq.{$yearMonth}",
        ]);
        foreach ($monthRows as $row) {
            $tid = (int) $row['telegram_id'];
            $monthTotals[$tid] = ($monthTotals[$tid] ?? 0) + (int) $row['points'];
        }

        $buildList = static function (array $totals) use ($names): array {
            $list = [];
            foreach ($totals as $tid => $pts) {
                $list[] = [
                    'telegram_id' => (int) $tid,
                    'name' => $names[$tid] ?? "Usuário {$tid}",
                    'points' => (int) $pts,
                ];
            }
            usort($list, static function (array $a, array $b): int {
                if ($b['points'] !== $a['points']) {
                    return $b['points'] <=> $a['points'];
                }
                return strcmp($a['name'], $b['name']);
            });
            return $list;
        };

        return [
            'weekly' => $buildList($weekTotals),
            'monthly' => $buildList($monthTotals),
        ];
    }
}
