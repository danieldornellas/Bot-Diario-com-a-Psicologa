<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Services\ReportService;
use App\Services\StateService;
use App\Services\SupabaseClient;
use App\Services\TelegramClient;

final class PsychologistHandler
{
    public function __construct(
        private SupabaseClient $db,
        private TelegramClient $tg,
        private StateService $state,
        private ReportService $reports
    ) {
    }

    /**
     * Comando /psicologa — menu principal: "Dar acesso à psicóloga" ou "Sou psicóloga".
     *
     * @param array<string, mixed> $user
     */
    public function showMainMenu(array $user, ?int $editMessageId = null): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $this->state->clear($telegramId);

        $text = implode("\n", [
            '🩺 <b>Área da Psicóloga</b>',
            '',
            'Compartilhe o acompanhamento semanal do seu diário com sua psicóloga (no formato <b>Completo</b> ou <b>Simplificado</b>), ou acesse os relatórios dos pacientes que te deram permissão.',
            '',
            'Escolha uma opção abaixo:',
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '🤝 Dar acesso à psicóloga', 'callback_data' => 'psy:patient_menu']],
            [['text' => '🩺 Sou psicóloga', 'callback_data' => 'psy:psych_menu']],
        ]);

        if ($editMessageId !== null && $editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * Processa callbacks com prefixo "psy:".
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

        $parts = explode(':', $data, 5);
        $action = $parts[1] ?? '';
        $arg1 = $parts[2] ?? '';
        $arg2 = $parts[3] ?? '';
        $arg3 = $parts[4] ?? '';

        switch ($action) {
            case 'main':
                $this->tg->answerCallbackQuery($callbackId);
                $this->showMainMenu($user, $messageId);
                return;

            case 'patient_menu':
                $this->tg->answerCallbackQuery($callbackId);
                $this->showPatientMenu($user, $messageId);
                return;

            case 'gen_code':
                $reportType = ($arg1 === 'simplified') ? 'simplified' : 'detailed';
                $this->tg->answerCallbackQuery($callbackId, 'Código gerado!');
                $this->generateAccessCode($user, $messageId, $reportType);
                return;

            case 'mode':
                $newType = ($arg2 === 'simplified') ? 'simplified' : 'detailed';
                $this->db->update('psychologist_links', [
                    'id' => "eq.{$arg1}",
                    'patient_telegram_id' => "eq.{$telegramId}",
                ], [
                    'report_type' => $newType,
                ]);
                $label = $newType === 'detailed' ? 'Completo (detalhado)' : 'Simplificado';
                $this->tg->answerCallbackQuery($callbackId, "Relatório alterado para: {$label}");
                $this->showPatientMenu($user, $messageId);
                return;

            case 'revoke':
                $this->db->update('psychologist_links', [
                    'id' => "eq.{$arg1}",
                    'patient_telegram_id' => "eq.{$telegramId}",
                ], [
                    'status' => 'revoked',
                    'revoked_at' => gmdate('c'),
                ]);
                $this->tg->answerCallbackQuery($callbackId, 'Acesso revogado!');
                $this->showPatientMenu($user, $messageId);
                return;

            case 'psych_menu':
                $this->tg->answerCallbackQuery($callbackId);
                $this->showPsychologistMenu($user, $messageId);
                return;

            case 'claim_start':
                $this->state->set($telegramId, 'psychologist_flow', 'claim_access_code', []);
                $this->tg->answerCallbackQuery($callbackId);
                $this->tg->sendMessage(
                    $chatId,
                    "🔑 <b>Vincular Paciente</b>\n\nEnvie o código de acesso que seu paciente gerou no bot (ex: <code>PSI-A7K9P2</code>).\n<i>Envie /cancelar para sair.</i>"
                );
                return;

            case 'view':
                $patientId = (int) $arg1;
                $weekOffset = ($arg2 === '-1') ? -1 : 0;
                $requestedType = in_array($arg3, ['detailed', 'simplified'], true) ? $arg3 : '';
                $this->showPatientReport($user, $patientId, $weekOffset, $requestedType, $messageId, $callbackId);
                return;
        }

        $this->tg->answerCallbackQuery($callbackId);
    }

    /**
     * Recebe o código de acesso digitado pela psicóloga.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $userState
     */
    public function handleText(array $user, string $text, array $userState): bool
    {
        if (($userState['current_step'] ?? '') !== 'claim_access_code') {
            return false;
        }

        $psychId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];
        $code = strtoupper(trim($text));

        $link = $this->db->selectOne('psychologist_links', [
            'access_code' => "eq.{$code}",
            'status' => 'eq.pending',
        ]);

        if ($link === null) {
            $this->tg->sendMessage(
                $chatId,
                '❌ Código <code>' . TelegramClient::escape($code) . "</code> inválido, já utilizado ou revogado.\nPeça um novo código ao paciente ou envie /cancelar."
            );
            return true;
        }

        $patientId = (int) $link['patient_telegram_id'];

        $existingActive = $this->db->selectOne('psychologist_links', [
            'patient_telegram_id' => "eq.{$patientId}",
            'psychologist_telegram_id' => "eq.{$psychId}",
            'status' => 'eq.active',
        ]);

        if ($existingActive !== null) {
            $this->db->update('psychologist_links', ['id' => 'eq.' . $link['id']], [
                'status' => 'revoked',
                'revoked_at' => gmdate('c'),
            ]);
            $this->state->clear($psychId);
            $this->tg->sendMessage($chatId, 'ℹ️ Você já possui acesso ativo aos relatórios deste paciente!');
            $this->showPsychologistMenu($user);
            return true;
        }

        $this->db->update('psychologist_links', ['id' => 'eq.' . $link['id']], [
            'psychologist_telegram_id' => $psychId,
            'status' => 'active',
            'linked_at' => gmdate('c'),
        ]);
        $this->state->clear($psychId);

        if ($patientId !== $psychId) {
            $patient = $this->db->selectOne('users', ['telegram_id' => "eq.{$patientId}"]);
            if ($patient !== null) {
                $psychName = TelegramClient::escape($this->formatUserName($user));
                $modeLabel = (($link['report_type'] ?? 'detailed') === 'simplified') ? 'Simplificado' : 'Completo';
                $this->tg->sendMessage(
                    (int) $patient['chat_id'],
                    "🩺 <b>Acesso concedido!</b>\n\n<b>{$psychName}</b> vinculou seu código e agora pode consultar o seu relatório semanal (modo: <b>{$modeLabel}</b>).\nVocê pode alterar o tipo de relatório ou revogar o acesso quando quiser em /psicologa."
                );
            }
        }

        $this->tg->sendMessage($chatId, '✅ <b>Paciente vinculado com sucesso!</b> Selecione abaixo para abrir o relatório:');
        $this->showPsychologistMenu($user);
        return true;
    }

    // ------------------------------------------------------------------------
    // Telas do Paciente (Dar acesso + escolher Completo vs. Simplificado)
    // ------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     */
    private function showPatientMenu(array $user, int $editMessageId): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];

        $activeLinks = $this->db->select('psychologist_links', [
            'select' => 'id,psychologist_telegram_id,report_type,linked_at',
            'patient_telegram_id' => "eq.{$telegramId}",
            'status' => 'eq.active',
            'order' => 'linked_at.desc',
        ]);

        $pendingLink = $this->db->selectOne('psychologist_links', [
            'select' => 'id,access_code,report_type,created_at',
            'patient_telegram_id' => "eq.{$telegramId}",
            'status' => 'eq.pending',
            'order' => 'created_at.desc',
        ]);

        $names = [];
        if ($activeLinks !== []) {
            $psychIds = array_values(array_unique(array_map(
                static fn (array $l): int => (int) $l['psychologist_telegram_id'],
                $activeLinks
            )));
            $users = $this->db->select('users', [
                'select' => 'telegram_id,first_name,username',
                'telegram_id' => 'in.(' . implode(',', $psychIds) . ')',
            ]);
            foreach ($users as $u) {
                $names[(int) $u['telegram_id']] = $this->formatUserName($u);
            }
        }

        $lines = ['🤝 <b>Dar Acesso à Psicóloga</b>', ''];
        $rows = [];

        if ($activeLinks === []) {
            $lines[] = '🔒 Nenhuma psicóloga tem acesso aos seus relatórios no momento.';
        } else {
            $lines[] = '🩺 <b>Acessos ativos:</b>';
            foreach ($activeLinks as $link) {
                $pid = (int) $link['psychologist_telegram_id'];
                $pName = $names[$pid] ?? "Psicóloga ({$pid})";
                $isDetailed = ($link['report_type'] ?? 'detailed') === 'detailed';
                $modeTag = $isDetailed ? '📋 Completo' : '📊 Simplificado';
                $lines[] = '• ' . TelegramClient::escape($pName) . " — <i>{$modeTag}</i>";

                $switchTo = $isDetailed ? 'simplified' : 'detailed';
                $switchLabel = $isDetailed ? '📊 Mudar p/ Simplificado' : '📋 Mudar p/ Completo';
                $rows[] = [
                    ['text' => $switchLabel, 'callback_data' => 'psy:mode:' . $link['id'] . ':' . $switchTo],
                    ['text' => '🚫 Revogar', 'callback_data' => 'psy:revoke:' . $link['id']],
                ];
            }
        }

        if ($pendingLink !== null) {
            $code = TelegramClient::escape((string) $pendingLink['access_code']);
            $modeLabel = (($pendingLink['report_type'] ?? 'detailed') === 'simplified') ? '📊 Simplificado' : '📋 Completo';
            $lines[] = '';
            $lines[] = "⏳ <b>Código pendente:</b> <code>{$code}</code> ({$modeLabel})";
            $lines[] = '<i>Envie este código para sua psicóloga ativar em /psicologa → Sou psicóloga.</i>';
            $rows[] = [['text' => '❌ Cancelar código pendente', 'callback_data' => 'psy:revoke:' . $pendingLink['id']]];
        } else {
            $lines[] = '';
            $lines[] = 'Escolha o <b>nível de detalhe</b> para gerar o código de acesso:';
            $lines[] = '• <b>📋 Completo:</b> mostra cada tarefa/rotina dia a dia, reflexões e humores.';
            $lines[] = '• <b>📊 Simplificado:</b> mostra apenas quantidades cumpridas/não cumpridas e humores.';
            $rows[] = [['text' => '🔑 Gerar código (📋 Completo)', 'callback_data' => 'psy:gen_code:detailed']];
            $rows[] = [['text' => '🔑 Gerar código (📊 Simplificado)', 'callback_data' => 'psy:gen_code:simplified']];
        }

        $rows[] = [['text' => '⬅️ Voltar', 'callback_data' => 'psy:main']];

        $text = implode("\n", $lines);
        $kb = TelegramClient::inlineKeyboard($rows);

        if ($editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function generateAccessCode(array $user, int $editMessageId, string $reportType): void
    {
        $telegramId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];

        $this->db->update('psychologist_links', [
            'patient_telegram_id' => "eq.{$telegramId}",
            'status' => 'eq.pending',
        ], [
            'status' => 'revoked',
            'revoked_at' => gmdate('c'),
        ]);

        $code = $this->generateUniqueAccessCode();
        $this->db->insert('psychologist_links', [
            'patient_telegram_id' => $telegramId,
            'psychologist_telegram_id' => null,
            'access_code' => $code,
            'status' => 'pending',
            'report_type' => $reportType,
        ]);

        $modeLabel = $reportType === 'simplified'
            ? '📊 Simplificado (quantidades + humor)'
            : '📋 Completo e Detalhado (cada tarefa + humor)';

        $text = implode("\n", [
            '🔑 <b>Código de Acesso Gerado!</b>',
            '',
            "Código: <code>{$code}</code>",
            "Tipo de relatório: <b>{$modeLabel}</b>",
            '',
            '<b>Como sua psicóloga ativa o acesso:</b>',
            '1. Ela abre este bot no Telegram',
            '2. Envia /psicologa e toca em <b>🩺 Sou psicóloga</b>',
            '3. Toca em <b>➕ Vincular paciente</b> e envia o código acima',
            '',
            '🔒 <i>Você pode alterar entre Completo/Simplificado ou revogar o acesso quando quiser em /psicologa.</i>',
        ]);

        $kb = TelegramClient::inlineKeyboard([
            [['text' => '⬅️ Voltar', 'callback_data' => 'psy:patient_menu']],
        ]);

        if ($editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    // ------------------------------------------------------------------------
    // Telas da Psicóloga (Pacientes + Alternar Completo vs. Simplificado)
    // ------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     */
    private function showPsychologistMenu(array $user, ?int $editMessageId = null): void
    {
        $psychId = (int) $user['telegram_id'];
        $chatId = (int) $user['chat_id'];

        $links = $this->db->select('psychologist_links', [
            'select' => 'patient_telegram_id,report_type,linked_at',
            'psychologist_telegram_id' => "eq.{$psychId}",
            'status' => 'eq.active',
            'order' => 'linked_at.desc',
        ]);

        $patientIds = [];
        $patientMode = [];
        foreach ($links as $l) {
            $pid = (int) $l['patient_telegram_id'];
            if (!isset($patientMode[$pid])) {
                $patientIds[] = $pid;
                $patientMode[$pid] = (string) ($l['report_type'] ?? 'detailed');
            }
        }

        $patients = [];
        if ($patientIds !== []) {
            $rows = $this->db->select('users', [
                'select' => 'telegram_id,first_name,username',
                'telegram_id' => 'in.(' . implode(',', $patientIds) . ')',
                'order' => 'first_name.asc',
            ]);
            foreach ($rows as $r) {
                $patients[(int) $r['telegram_id']] = $r;
            }
        }

        $lines = ['🩺 <b>Painel da Psicóloga</b>', ''];
        $kbRows = [];

        if ($patients === []) {
            $lines[] = 'Você ainda não tem pacientes vinculados.';
            $lines[] = 'Peça ao paciente para gerar um código em <code>/psicologa</code> → <b>Dar acesso à psicóloga</b> e toque em <b>➕ Vincular paciente</b> abaixo.';
        } else {
            $lines[] = 'Selecione um paciente para ver o <b>relatório semanal</b>:';
            foreach ($patients as $pid => $pUser) {
                $display = $this->formatUserName($pUser);
                $defaultMode = $patientMode[$pid] ?? 'detailed';
                $kbRows[] = [[
                    'text' => '👤 ' . mb_substr($display, 0, 38),
                    'callback_data' => "psy:view:{$pid}:0:{$defaultMode}",
                ]];
            }
        }

        $kbRows[] = [['text' => '➕ Vincular paciente (digitar código)', 'callback_data' => 'psy:claim_start']];
        $kbRows[] = [['text' => '⬅️ Voltar', 'callback_data' => 'psy:main']];

        $text = implode("\n", $lines);
        $kb = TelegramClient::inlineKeyboard($kbRows);

        if ($editMessageId !== null && $editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $text, $kb);
        } else {
            $this->tg->sendMessage($chatId, $text, $kb);
        }
    }

    /**
     * @param array<string, mixed> $psychUser
     */
    private function showPatientReport(
        array $psychUser,
        int $patientId,
        int $weekOffset,
        string $requestedType,
        int $editMessageId,
        string $callbackId
    ): void {
        $psychId = (int) $psychUser['telegram_id'];
        $chatId = (int) $psychUser['chat_id'];

        $activeLink = $this->db->selectOne('psychologist_links', [
            'select' => 'id,report_type',
            'patient_telegram_id' => "eq.{$patientId}",
            'psychologist_telegram_id' => "eq.{$psychId}",
            'status' => 'eq.active',
        ]);

        if ($activeLink === null) {
            $this->tg->answerCallbackQuery($callbackId, 'Acesso não autorizado ou revogado pelo paciente.', true);
            $this->showPsychologistMenu($psychUser, $editMessageId);
            return;
        }

        $allowedType = (string) ($activeLink['report_type'] ?? 'detailed');
        // Se o paciente autorizou apenas 'simplified', respeita a privacidade;
        // se autorizou 'detailed', a psicóloga pode alternar livremente entre Completo e Simplificado!
        if ($allowedType === 'simplified') {
            $effectiveType = 'simplified';
        } else {
            $effectiveType = ($requestedType === 'simplified') ? 'simplified' : 'detailed';
        }

        $patient = $this->db->selectOne('users', [
            'select' => 'telegram_id,first_name,username,timezone',
            'telegram_id' => "eq.{$patientId}",
        ]);

        if ($patient === null) {
            $this->tg->answerCallbackQuery($callbackId, 'Paciente não encontrado.', true);
            return;
        }

        $this->tg->answerCallbackQuery($callbackId);
        $reportText = $this->reports->buildPsychologistWeeklyReport($patient, $weekOffset, $effectiveType);

        if ($allowedType === 'simplified') {
            $reportText .= "\n\n🔒 <i>O paciente autorizou o compartilhamento no modo Simplificado.</i>";
        }

        $thisWeekLabel = $weekOffset === 0 ? '✅ Esta semana' : '📅 Esta semana';
        $lastWeekLabel = $weekOffset === -1 ? '✅ Semana passada' : '⏮️ Semana passada';

        $rows = [
            [
                ['text' => $thisWeekLabel, 'callback_data' => "psy:view:{$patientId}:0:{$effectiveType}"],
                ['text' => $lastWeekLabel, 'callback_data' => "psy:view:{$patientId}:-1:{$effectiveType}"],
            ],
        ];

        if ($allowedType === 'detailed') {
            $detailedLabel = $effectiveType === 'detailed' ? '✅ 📋 Completo' : '📋 Completo';
            $simplifiedLabel = $effectiveType === 'simplified' ? '✅ 📊 Simplificado' : '📊 Simplificado';
            $rows[] = [
                ['text' => $detailedLabel, 'callback_data' => "psy:view:{$patientId}:{$weekOffset}:detailed"],
                ['text' => $simplifiedLabel, 'callback_data' => "psy:view:{$patientId}:{$weekOffset}:simplified"],
            ];
        }

        $rows[] = [
            ['text' => '🔄 Atualizar', 'callback_data' => "psy:view:{$patientId}:{$weekOffset}:{$effectiveType}"],
            ['text' => '⬅️ Meus pacientes', 'callback_data' => 'psy:psych_menu'],
        ];

        $kb = TelegramClient::inlineKeyboard($rows);

        if ($editMessageId > 0) {
            $this->tg->editMessageText($chatId, $editMessageId, $reportText, $kb);
        } else {
            $this->tg->sendMessage($chatId, $reportText, $kb);
        }
    }

    /**
     * @param array<string, mixed> $u
     */
    private function formatUserName(array $u): string
    {
        $name = trim((string) ($u['first_name'] ?? 'Usuário'));
        if (!empty($u['username'])) {
            $name .= ' (@' . $u['username'] . ')';
        }
        return $name;
    }

    private function generateUniqueAccessCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $part = '';
            for ($i = 0; $i < 6; $i++) {
                $part .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = "PSI-{$part}";
            $existing = $this->db->selectOne('psychologist_links', ['access_code' => "eq.{$code}"]);
            if ($existing === null) {
                return $code;
            }
        }
        return 'PSI-' . strtoupper(bin2hex(random_bytes(3)));
    }
}
