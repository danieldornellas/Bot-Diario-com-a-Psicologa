# Bot Diário com a Psicóloga — Diário Interativo, Rotinas, Autocuidado e Ranking no Telegram

![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)
![Supabase](https://img.shields.io/badge/Supabase-PostgreSQL-3ECF8E?logo=supabase&logoColor=white)
![Telegram Bot API](https://img.shields.io/badge/Telegram-Webhook%20Stateless-26A5E4?logo=telegram&logoColor=white)
![Zero Dependencies](https://img.shields.io/badge/Dependencies-Zero%20(Pure%20PHP)-brightgreen)
![Version](https://img.shields.io/badge/Version-v1.2.0-blue)
![License: MIT](https://img.shields.io/badge/License-MIT-yellow)

Um bot completo do Telegram que funciona como **Diário Interativo + Rastreador de Rotinas + Tarefas Semanais + Modo Autocuidado + Ranking entre Amigos + Compartilhamento Clínico com Psicóloga**, projetado para rodar em **qualquer hospedagem compartilhada PHP (sem VPS)** via **Webhook stateless**, **Supabase (PostgreSQL)** e **Cron Job / GitHub Actions**.

---

## Principais Funcionalidades

### 1. Check-ins Diários Sequenciais (uma pergunta por vez)
O estado conversacional de cada usuário é persistido em `user_states` no Supabase, permitindo um fluxo leve e 100% stateless:
- **Check-in Matinal (Seg–Sex):** humor ao acordar (botões inline), lembrete das rotinas do dia, lembrete da anotação da noite anterior + tarefas extras do dia e foco único do dia.
- **Check-in Noturno (Seg–Sex):** avaliação do dia, checklist interativo clicável (`⬜` / `✅`) separando **Rotinas**, **Tarefas Extras** e **Tarefas Semanais**, **Modo Autocuidado** *(quando ativo)* e fechamento inteligente por dia da semana:
  - **Segunda a Quinta:** pergunta *"O que você já pensa em fazer amanhã?"* (lembrado na manhã seguinte).
  - **Sexta-feira:** relembra a expectativa escrita no domingo anterior, pergunta se a semana foi como esperava e pergunta *"O que você espera deste fim de semana?"* (lembrado no sábado de manhã).
- **Modo Fim de Semana (Sáb–Dom):** fluxo mais leve focado em descanso. No **domingo à noite**, pergunta *"O que você espera da semana que se inicia?"* para revisar na sexta seguinte.
- **Adiantar Check-in (`/adiantar`):** acordou ou vai dormir mais cedo? Adiante o check-in da manhã ou da noite e o disparo automático do cron daquele período é pausado para não repetir.

### 2. Rotinas, Tarefas Extras e Tarefas Semanais
- **Rotinas Recorrentes (`/rotinas`):** adicione, liste e remova rotinas escolhendo os dias da semana por botões inline.
- **Tarefa do Dia Pós-Check-in (`/tarefa`):** lembrou de algo depois do check-in matinal? Adicione tarefas extras para hoje a qualquer momento.
- **Tarefas Semanais (`/semanal`):** tarefas sem dia fixo que podem ser concluídas em qualquer dia da semana (pelo `/semanal` ou direto no checklist noturno).

### 3. Modo Autocuidado (`/autocuidado`)
- Ativável e desativável com 1 clique.
- Quando ativo, exibe um checklist acolhedor no check-in noturno com itens personalizáveis (padrão: banho, escovar os dentes, 3 refeições, beber água, remédios/vitaminas e descanso).

### 4. Pontuação, Relatório Semanal e Grupos de Ranking
- **Sistema de Pontos (idempotente):**
  | Ação | Pontos |
  | :--- | :---: |
  | Check-in matinal completo | **+10 pts** |
  | Check-in noturno completo | **+10 pts** |
  | Cada **Rotina** concluída | **+20 pts** |
  | Cada **Tarefa Semanal** concluída | **+15 pts** |
  | Cada **Tarefa Extra** concluída | **+10 pts** |
  | Bônus de constância (5 dias seguidos na semana) | **+30 pts** |
- **Relatório Semanal Automático (Domingo à noite) e sob demanda (`/relatorio`):** frequência de humores, desempenho separado de Rotinas (%), Tarefas Extras (%), Tarefas Semanais (%) e Autocuidado (%).
- **Grupos N:N (`/criar_grupo`, `/entrar_grupo`, `/ranking`):** participe de quantos grupos quiser ao mesmo tempo com placar semanal + acumulado mensal e **fechamento mensal automático** no último dia de cada mês às 23h59 (enviando pódio a todos os membros e zerando o mês seguinte mantendo o histórico).

### 5. Área da Psicóloga (`/psicologa`)
- **Dar acesso à psicóloga (Paciente):** gera um código exclusivo (`PSI-XXXXXX`), permite escolher entre **📋 Relatório Completo e Detalhado** (cada rotina, tarefa extra, tarefa semanal, autocuidado e reflexões dia a dia) ou **📊 Relatório Simplificado** (apenas quantidades cumpridas/não cumpridas + resumo de humor), altera o nível ou revoga o acesso a qualquer momento.
- **Sou psicóloga (Psicóloga):** vincula pacientes via código, lista todos os pacientes autorizados e consulta relatórios da **Esta semana** ou **Semana passada**.

---

## Arquitetura (Sem VPS)

```mermaid
flowchart LR
    TG["Telegram Bot API"] -- "POST /webhook" --> PHP["Hospedagem Compartilhada<br/>PHP 8.1+ (index.php)"]
    CRON["Cron Job (15 min)<br/>hPanel ou GitHub Actions"] -- "GET /cron/dispatch?key=..." --> PHP
    PHP -- "HTTPS REST (PostgREST)" --> SB["Supabase (PostgreSQL)<br/>13 Tabelas + RLS"]
    PHP -- "sendMessage / editMessage" --> TG
```

### Estrutura de Pastas

```text
.
├── .htaccess                     # Roteia /webhook, /cron/dispatch e /health; bloqueia .env e src/
├── .env.example                  # Modelo de variáveis de ambiente
├── .gitignore                    # Impede versionamento de .env, logs e arquivos temporários
├── CHANGELOG.md                  # Histórico de versões
├── LICENSE                       # Licença MIT
├── index.php                     # Front controller + autoloader PSR-4 sem Composer
├── .github/workflows/cron.yml    # Workflow opcional do GitHub Actions (a cada 15 min)
├── sql/
│   ├── schema.sql                # Schema completo (13 tabelas, índices, triggers, RLS e GRANTs)
│   └── migrations/
│       └── v1.2.0.sql            # Migração incremental da v1.1.0 para v1.2.0
└── src/
    ├── Config.php                # Leitor de .env, versão (APP_VERSION) e log opcional
    ├── Helpers/
    │   └── TimeHelper.php        # Fusos horários, semana ISO, janelas do cron e fim de mês
    ├── Services/
    │   ├── SupabaseClient.php    # Cliente PostgREST via cURL nativo
    │   ├── TelegramClient.php    # Cliente Telegram Bot API via cURL nativo
    │   ├── StateService.php      # Máquina de estados stateless (user_states)
    │   ├── PointsService.php     # Extrato idempotente, streak semanal e placares
    │   ├── ReportService.php     # Relatórios semanais, clínicos (completo/simplificado) e mensal
    │   └── CheckinService.php    # Fluxos diários, fim de semana, autocuidado e reflexões
    ├── Handlers/
    │   ├── WebhookHandler.php    # Orquestrador central de comandos, textos e callbacks
    │   ├── RoutineHandler.php    # /rotinas
    │   ├── ScheduleHandler.php   # /horarios
    │   ├── QuickActionHandler.php# /tarefa e /adiantar
    │   ├── WeeklyTaskHandler.php # /semanal
    │   ├── SelfCareHandler.php   # /autocuidado
    │   ├── GroupHandler.php      # /criar_grupo, /entrar_grupo e /ranking
    │   └── PsychologistHandler.php # /psicologa
    └── Cron/
        └── CronDispatcher.php    # Orquestrador de /cron/dispatch com trava anti-duplicidade
```

---

## Comandos do Bot

| Comando | Descrição |
| :--- | :--- |
| `/start` | Cadastro inicial e resumo de configurações |
| `/horarios` | Configurar horário matinal, noturno e fuso horário |
| `/rotinas` | Gerenciar rotinas recorrentes por dia da semana |
| `/tarefa [texto]` | Adicionar tarefa extra para hoje (mesmo após o check-in) |
| `/semanal [texto]` | Gerenciar tarefas semanais (feitas em qualquer dia da semana) |
| `/autocuidado` | Ativar/desativar e personalizar itens do Modo Autocuidado |
| `/adiantar` | Adiantar o check-in da manhã ou da noite sem duplicar no cron |
| `/manha` / `/noite` | Iniciar diretamente o check-in matinal ou noturno |
| `/pontos` | Ver pontuação da semana e do mês |
| `/relatorio` | Visualizar o relatório semanal atual |
| `/criar_grupo <nome>` | Criar grupo de ranking e gerar código de convite |
| `/entrar_grupo <código>` | Entrar em um grupo (suporta múltiplos grupos simultâneos) |
| `/ranking` | Ver placar semanal e mensal dos seus grupos |
| `/psicologa` | Dar acesso à psicóloga (Completo/Simplificado) ou ver pacientes |
| `/versao` | Exibir versão atual do bot |
| `/cancelar` | Cancelar o fluxo de pergunta em andamento |
| `/ajuda` | Listar todos os comandos |

---

## Como Instalar e Hospedar

### Pré-requisitos
- Conta gratuita no [Supabase](https://supabase.com)
- Hospedagem PHP **8.1+** com **HTTPS/SSL ativo** e extensões nativas `curl`, `mbstring`, `json` e `openssl` (ex.: Hostinger compartilhada, cPanel ou qualquer servidor Apache com `mod_rewrite`)
- Um bot criado no `@BotFather` no Telegram

---

### Passo 1 — Criar o Bot no Telegram (`@BotFather`)
1. Converse com o **`@BotFather`** no Telegram e envie `/newbot`.
2. Escolha o nome e o username terminando em `bot` e copie o **`TELEGRAM_BOT_TOKEN`**.
3. *(Opcional)* Registre o menu `/` enviando `/setcommands` ao `@BotFather` (ou via chamada à API `setMyCommands`):

```text
start - Iniciar e ver boas-vindas
adiantar - Adiantar check-in da manha ou noite
tarefa - Adicionar tarefa extra para hoje
semanal - Tarefas semanais (feitas em qualquer dia)
rotinas - Gerenciar rotinas recorrentes
autocuidado - Ativar ou editar Modo Autocuidado
horarios - Configurar horarios e fuso horario
psicologa - Dar acesso a psicologa ou ver pacientes
relatorio - Ver seu relatorio semanal atual
pontos - Ver sua pontuacao semanal e mensal
ranking - Ver placar dos seus grupos
criar_grupo - Criar um grupo de ranking
entrar_grupo - Entrar em um grupo com codigo
versao - Ver versao atual do bot
cancelar - Cancelar fluxo atual
ajuda - Listar todos os comandos
```

---

### Passo 2 — Criar o Banco de Dados no Supabase
1. Crie um novo projeto em [supabase.com](https://supabase.com).
2. Abra **SQL Editor → New query**, cole todo o conteúdo de [`sql/schema.sql`](sql/schema.sql) e clique em **Run**.
   - O script já cria todas as **13 tabelas**, índices, triggers de `updated_at`, ativa **Row Level Security (RLS)** e aplica os `GRANT`s para a role `service_role`.
3. Em **Project Settings → API**, copie:
   - **Project URL** → `SUPABASE_URL`
   - **Chave `service_role` (secret)** → `SUPABASE_KEY` *(mantenha em segredo no backend `.env`; nunca exponha no frontend)*.

---

### Passo 3 — Configurar `.env` e Subir na Hospedagem
1. Copie `.env.example` para `.env` e preencha suas credenciais:

```dotenv
TELEGRAM_BOT_TOKEN=SEU_TOKEN_DO_BOTFATHER
WEBHOOK_URL=https://seudominio.com/journalbot
WEBHOOK_SECRET=gere_uma_string_aleatoria_segura_aqui
SUPABASE_URL=https://SEU_PROJETO.supabase.co
SUPABASE_KEY=sua_chave_service_role_do_supabase
CRON_SECRET=outra_string_aleatoria_muito_segura
DEFAULT_TIMEZONE=Europe/Lisbon
APP_DEBUG=false
```

2. Suba para a pasta do seu domínio (ex.: `public_html/journalbot/`) apenas:
   - `.htaccess`
   - `.env`
   - `index.php`
   - `src/`
3. Verifique no navegador:
   - `https://seudominio.com/journalbot/health` → deve retornar HTTP `200` com `{"status":"ok",...}`
   - `https://seudominio.com/journalbot/.env` → deve retornar HTTP `403 Forbidden`

---

### Passo 4 — Registrar o Webhook no Telegram

```bash
curl -X POST "https://api.telegram.org/botSEU_TELEGRAM_BOT_TOKEN/setWebhook" \
  -H "Content-Type: application/json" \
  -d '{
    "url": "https://seudominio.com/journalbot/webhook",
    "secret_token": "MESMO_VALOR_DE_WEBHOOK_SECRET",
    "allowed_updates": ["message", "callback_query"]
  }'
```

Confirme com:
```bash
curl "https://api.telegram.org/botSEU_TELEGRAM_BOT_TOKEN/getWebhookInfo"
```

---

### Passo 5 — Configurar o Agendamento (a cada 15 minutos)

Escolha **uma** das opções:

#### Opção A — Cron Job na Hospedagem (hPanel / cPanel)
Configure um Cron Job personalizado rodando em `*/15 * * * *`:
```bash
curl -fsS "https://seudominio.com/journalbot/cron/dispatch?key=SEU_CRON_SECRET" > /dev/null 2>&1
```

#### Opção B — GitHub Actions (incluso em `.github/workflows/cron.yml`)
1. No seu repositório GitHub, vá em **Settings → Secrets and variables → Actions → New repository secret** e crie:
   - `WEBHOOK_BASE_URL` = `https://seudominio.com/journalbot`
   - `CRON_SECRET` = mesmo valor do seu `.env`
2. Descomente o bloco `schedule:` em `.github/workflows/cron.yml` e faça commit.
3. Teste manualmente em **Actions → Telegram Diary Bot Cron → Run workflow**.

---

## Desenvolvimento Local

Com **PHP 8.1+** instalado localmente (extensões `curl`, `mbstring`, `openssl` e `json` habilitadas):

```bash
php -S localhost:8000 index.php
```

Teste a rota de saúde em `http://localhost:8000/health` e valide a sintaxe de todos os arquivos com:
```bash
find . -name "*.php" -exec php -l {} \;
```

---

## Segurança e Privacidade
- **`.env` nunca é versionado** (protegido via `.gitignore` e bloqueado via `.htaccess` no servidor).
- **RLS ativado** em todas as tabelas do Supabase para impedir leitura/escrita anônima pela `anon` key.
- **Webhook protegido** via header `X-Telegram-Bot-Api-Secret-Token` (`hash_equals`).
- **Endpoint `/cron/dispatch` protegido** por `CRON_SECRET` e trava atômica de idempotência na tabela `cron_dispatches`.
- **Vínculos com psicóloga** exigem consentimento explícito por código único, validação server-side a cada visualização e podem ser revogados pelo paciente com 1 clique.

---

## Licença

Distribuído sob a licença **MIT**. Consulte [LICENSE](LICENSE) para mais informações.
