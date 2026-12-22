# Changelog — JournalBot (Telegram)

Todas as mudanças notáveis do projeto são registradas aqui.

## [v1.2.0] - 2026-12-14
### Adicionado
- **Versionamento oficial:** versão exibida em `/health`, `/start` e `/ajuda`.
- **Reflexão Semanal & Fim de Semana:**
  - Domingo à noite pergunta o que o usuário espera da semana que se inicia.
  - Sexta-feira à noite relembra a resposta do domingo, pergunta se a semana foi como esperava e pergunta o que espera do fim de semana (exibido como lembrete no sábado de manhã).
- **Tarefa do Dia Pós-Check-in (`/tarefa`):** permite adicionar tarefas extras para o dia atual a qualquer momento, mesmo após concluir o check-in matinal.
- **Adiantar Check-in (`/adiantar`):** menu interativo para adiantar o check-in matinal ou noturno quando acordar ou dormir mais cedo, bloqueando automaticamente o disparo duplicado do cron no horário padrão daquele dia.
- **Relatórios Completo vs. Simplificado para Psicóloga (`/psicologa`):**
  - Paciente pode escolher se compartilha relatório **Completo (detalhado)** ou **Simplificado (apenas quantidades e humor)**.
  - Psicóloga pode alternar entre visão Completa (item por item dia a dia) e Simplificada quando autorizada.
- **Tarefas Semanais (`/semanal`):** tarefas que podem ser feitas em qualquer dia da semana ISO, com toggle no `/semanal` e integradas no checklist noturno (+15 pts).
- **Modo Autocuidado (`/autocuidado`):** ativável/desativável com itens personalizáveis (banho, escovar dentes, 3 refeições, água, remédios, descanso) respondidos no check-in noturno.

## [v1.1.0] - 2026-12-13
### Adicionado
- **Área da Psicóloga (`/psicologa`):** fluxo de compartilhamento via código único (`PSI-XXXXXX`), revogação pelo paciente, painel de pacientes da psicóloga e relatório semanal clínico.

## [v1.0.0] - 2026-12-13
### Adicionado
- Lançamento inicial em PHP 8.1+ stateless (Webhook) + Supabase + Hostinger Cron Job (15 min): check-ins matinal/noturno/fim de semana, `/rotinas`, `/horarios`, pontuação com bônus de constância, relatório semanal automático, grupos N:N (`/criar_grupo`, `/entrar_grupo`, `/ranking`) e fechamento mensal automático.
