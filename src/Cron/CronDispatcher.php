<?php

declare(strict_types=1);

namespace App\Cron;

use App\Config;
use App\Helpers\TimeHelper;
use App\Services\CheckinService;
use App\Services\ReportService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class CronDispatcher
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private CheckinService $checkins,
        private ReportService $reports
    ) {
    }

    /**
     * Executado a cada 15 minutos via Hostinger Cron Job ou GitHub Actions.
     * Verifica:
     *  1) Check-ins matinais e noturnos no horário/fuso de cada usuário;
     *  2) Relatório semanal automático (domingo à noite);
     *  3) Fechamento do ranking mensal (último dia do mês às 23h59).
     *
     * @return array<string, mixed>
     */
    public function dispatch(): array
    {
        $stats = [
            'status' => 'ok',
            'executed_at_utc' => gmdate('c'),
            'users_checked' => 0,
            'morning_sent' => 0,
            'evening_sent' => 0,
            'weekly_reports_sent' => 0,
            'monthly_groups_closed' => 0,
            'errors' => [],
        ];

        $users = $this->db->select('users', [
            'select' => 'telegram_id,chat_id,first_name,morning_time,evening_time,timezone,self_care_enabled,self_care_items',
            'is_active' => 'eq.true',
        ]);

        $stats['users_checked'] = count($users);

        foreach ($users as $user) {
            $telegramId = (int) $user['telegram_id'];
            $chatId = (int) $user['chat_id'];
            $tz = (string) ($user['timezone'] ?? TimeHelper::defaultTimezone());
            $now = TimeHelper::nowIn($tz);
            $today = $now->format('Y-m-d');

            // 1. Check-in Matinal (pula se já adiantou/concluiu hoje)
            $morningTime = (string) ($user['morning_time'] ?? '08:00:00');
            if (TimeHelper::isWithinWindow($now, $morningTime, 30)) {
                if ($this->acquireDispatchLock('morning_checkin', (string) $telegramId, $today)) {
                    try {
                        $this->checkins->startMorning($user, false);
                        $stats['morning_sent']++;
                    } catch (\Throwable $e) {
                        $stats['errors'][] = "morning:{$telegramId}:" . $e->getMessage();
                        Config::log('Cron morning error', ['user' => $telegramId, 'err' => $e->getMessage()]);
                    }
                }
            }

            // 2. Check-in Noturno (pula se já adiantou/concluiu hoje)
            $eveningTime = (string) ($user['evening_time'] ?? '21:00:00');
            if (TimeHelper::isWithinWindow($now, $eveningTime, 30)) {
                if ($this->acquireDispatchLock('evening_checkin', (string) $telegramId, $today)) {
                    try {
                        $this->checkins->startEvening($user, false);
                        $stats['evening_sent']++;
                    } catch (\Throwable $e) {
                        $stats['errors'][] = "evening:{$telegramId}:" . $e->getMessage();
                        Config::log('Cron evening error', ['user' => $telegramId, 'err' => $e->getMessage()]);
                    }
                }
            }

            // 3. Relatório Semanal Automático (Domingo à noite: 45 min após evening_time, limitado até 23:30)
            if (TimeHelper::isoWeekday($now) === 7) {
                $eveningMin = TimeHelper::timeToMinutes($eveningTime) ?? (21 * 60);
                $reportMin = min($eveningMin + 45, 23 * 60 + 30);
                $reportTime = sprintf('%02d:%02d', intdiv($reportMin, 60), $reportMin % 60);

                if (TimeHelper::isWithinWindow($now, $reportTime, 45)) {
                    $isoWeek = TimeHelper::isoWeek($now);
                    if ($this->acquireDispatchLock('weekly_report', (string) $telegramId, $isoWeek)) {
                        try {
                            $reportText = $this->reports->buildWeeklyReport($user, $now);
                            $this->tg->sendMessage($chatId, $reportText);
                            $stats['weekly_reports_sent']++;
                        } catch (\Throwable $e) {
                            $stats['errors'][] = "weekly:{$telegramId}:" . $e->getMessage();
                            Config::log('Cron weekly error', ['user' => $telegramId, 'err' => $e->getMessage()]);
                        }
                    }
                }
            }
        }

        // 4. Fechamento do Ranking Mensal (último dia do mês às 23:45–23:59 no fuso padrão,
        //    com janela de segurança nos primeiros 30 min do dia 01 caso o cron atrase)
        $globalNow = TimeHelper::nowIn(TimeHelper::defaultTimezone());
        $closingMonth = $this->resolveMonthlyClosingPeriod($globalNow);

        if ($closingMonth !== null) {
            $groups = $this->db->select('groups', [
                'select' => 'id,name',
            ]);

            foreach ($groups as $group) {
                $groupId = (string) $group['id'];
                if ($this->acquireDispatchLock('monthly_closing', $groupId, $closingMonth)) {
                    try {
                        $this->reports->closeMonthForGroup($group, $closingMonth);
                        $stats['monthly_groups_closed']++;
                    } catch (\Throwable $e) {
                        $stats['errors'][] = "monthly:{$groupId}:" . $e->getMessage();
                        Config::log('Cron monthly error', ['group' => $groupId, 'err' => $e->getMessage()]);
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * Trava atômica via UNIQUE (dispatch_type, target_id, reference_period) no Supabase.
     * Retorna true se esta execução adquiriu o direito de envio; false se já foi enviado.
     */
    private function acquireDispatchLock(string $type, string $targetId, string $period): bool
    {
        $inserted = $this->db->insert('cron_dispatches', [
            'dispatch_type' => $type,
            'target_id' => $targetId,
            'reference_period' => $period,
        ], true, 'dispatch_type,target_id,reference_period');

        return count($inserted) > 0;
    }

    private function resolveMonthlyClosingPeriod(\DateTimeImmutable $now): ?string
    {
        $hour = (int) $now->format('H');
        $minute = (int) $now->format('i');

        // Último dia do mês a partir das 23:45 (janela do cron de 15 em 15 min antes da virada 23:59)
        if (TimeHelper::isLastDayOfMonth($now) && $hour === 23 && $minute >= 45) {
            return TimeHelper::yearMonth($now);
        }

        // Janela de fallback no dia 01 entre 00:00 e 00:29 (caso o cron das 23:45 tenha atrasado)
        if ((int) $now->format('d') === 1 && $hour === 0 && $minute < 30) {
            return TimeHelper::yearMonth($now->modify('-1 day'));
        }

        return null;
    }
}
