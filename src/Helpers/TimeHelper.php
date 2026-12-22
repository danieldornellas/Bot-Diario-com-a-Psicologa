<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Config;
use DateTimeImmutable;
use DateTimeZone;

final class TimeHelper
{
    public const WEEKDAY_SHORT = [
        1 => 'Seg',
        2 => 'Ter',
        3 => 'Qua',
        4 => 'Qui',
        5 => 'Sex',
        6 => 'Sáb',
        7 => 'Dom',
    ];

    public static function defaultTimezone(): string
    {
        return Config::get('DEFAULT_TIMEZONE', 'Europe/Lisbon');
    }

    public static function timezone(?string $tz): DateTimeZone
    {
        $candidate = ($tz !== null && $tz !== '') ? $tz : self::defaultTimezone();
        try {
            return new DateTimeZone($candidate);
        } catch (\Throwable) {
            return new DateTimeZone(self::defaultTimezone());
        }
    }

    public static function isValidTimezone(string $tz): bool
    {
        return in_array($tz, DateTimeZone::listIdentifiers(), true);
    }

    public static function nowIn(?string $tz = null): DateTimeImmutable
    {
        return new DateTimeImmutable('now', self::timezone($tz));
    }

    public static function isoWeekday(DateTimeImmutable $dt): int
    {
        return (int) $dt->format('N'); // 1 (Mon) .. 7 (Sun)
    }

    public static function isWeekend(DateTimeImmutable $dt): bool
    {
        return self::isoWeekday($dt) >= 6;
    }

    public static function isoWeek(DateTimeImmutable $dt): string
    {
        return $dt->format('o-\WW'); // Ex: 2026-W50
    }

    public static function yearMonth(DateTimeImmutable $dt): string
    {
        return $dt->format('Y-m'); // Ex: 2026-12
    }

    /**
     * Retorna [segunda_feira, domingo] no formato Y-m-d para a semana ISO da data informada.
     *
     * @return array{0: string, 1: string}
     */
    public static function isoWeekBounds(DateTimeImmutable $dt): array
    {
        $dayOfWeek = self::isoWeekday($dt);
        $monday = $dt->modify('-' . ($dayOfWeek - 1) . ' days');
        $sunday = $monday->modify('+6 days');

        return [$monday->format('Y-m-d'), $sunday->format('Y-m-d')];
    }

    public static function isLastDayOfMonth(DateTimeImmutable $dt): bool
    {
        return $dt->format('d') === $dt->format('t');
    }

    /**
     * Verifica se o horário atual está dentro de [alvo, alvo + $windowMinutes) no mesmo dia.
     * Usa janela de 30 min por padrão para tolerar atrasos de agendadores (ex: GitHub Actions),
     * enquanto cron_dispatches garante que cada disparo aconteça no máximo 1 vez por período.
     */
    public static function isWithinWindow(DateTimeImmutable $now, string $targetTime, int $windowMinutes = 30): bool
    {
        $targetMin = self::timeToMinutes($targetTime);
        if ($targetMin === null) {
            return false;
        }

        $nowMin = ((int) $now->format('H')) * 60 + (int) $now->format('i');
        return $nowMin >= $targetMin && $nowMin < ($targetMin + $windowMinutes);
    }

    public static function timeToMinutes(string $timeStr): ?int
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($timeStr), $m)) {
            return null;
        }
        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    public static function normalizeTimeHHMM(string $input): ?string
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($input), $m)) {
            return null;
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    public static function formatHHMM(string $dbTime): string
    {
        return substr($dbTime, 0, 5);
    }

    /**
     * @param array<int, int|string> $days
     */
    public static function formatDaysPt(array $days): string
    {
        $ints = array_values(array_unique(array_map('intval', $days)));
        sort($ints);

        if ($ints === [1, 2, 3, 4, 5, 6, 7]) {
            return 'Todos os dias';
        }
        if ($ints === [1, 2, 3, 4, 5]) {
            return 'Seg a Sex';
        }
        if ($ints === [6, 7]) {
            return 'Fins de semana';
        }

        $labels = [];
        foreach ($ints as $d) {
            if (isset(self::WEEKDAY_SHORT[$d])) {
                $labels[] = self::WEEKDAY_SHORT[$d];
            }
        }
        return implode(', ', $labels);
    }
}
