<?php

declare(strict_types=1);

namespace App\Services;

final class StateService
{
    public function __construct(private SupabaseClient $db)
    {
    }

    /**
     * @return array{telegram_id: int, current_flow: ?string, current_step: ?string, temp_data: array<string, mixed>}|null
     */
    public function get(int $telegramId): ?array
    {
        $row = $this->db->selectOne('user_states', [
            'telegram_id' => "eq.{$telegramId}",
        ]);

        if ($row === null) {
            return null;
        }

        $tempData = $row['temp_data'] ?? [];
        if (is_string($tempData)) {
            $decoded = json_decode($tempData, true);
            $tempData = is_array($decoded) ? $decoded : [];
        }

        return [
            'telegram_id' => (int) $row['telegram_id'],
            'current_flow' => isset($row['current_flow']) ? (string) $row['current_flow'] : null,
            'current_step' => isset($row['current_step']) ? (string) $row['current_step'] : null,
            'temp_data' => is_array($tempData) ? $tempData : [],
        ];
    }

    /**
     * @param array<string, mixed> $tempData
     */
    public function set(int $telegramId, ?string $flow, ?string $step, array $tempData = []): void
    {
        $this->db->upsert('user_states', [
            'telegram_id' => $telegramId,
            'current_flow' => $flow,
            'current_step' => $step,
            'temp_data' => $tempData,
        ], 'telegram_id');
    }

    public function clear(int $telegramId): void
    {
        $this->set($telegramId, null, null, []);
    }
}
