-- ============================================================================
-- Bot Diário Interativo + Rotinas + Conquistas & Ranking (Telegram + Supabase)
-- Script idempotente para PostgreSQL / Supabase SQL Editor
-- ============================================================================

CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- ----------------------------------------------------------------------------
-- Função auxiliar para atualizar coluna updated_at automaticamente
-- ----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION public.set_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- ----------------------------------------------------------------------------
-- 1. Usuários e configurações de horários (/horarios)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.users (
    telegram_id     BIGINT PRIMARY KEY,
    chat_id         BIGINT NOT NULL,
    username        TEXT,
    first_name      TEXT NOT NULL DEFAULT 'Usuário',
    morning_time    TIME NOT NULL DEFAULT '08:00:00',
    evening_time    TIME NOT NULL DEFAULT '21:00:00',
    timezone            TEXT NOT NULL DEFAULT 'Europe/Lisbon',
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    self_care_enabled   BOOLEAN NOT NULL DEFAULT FALSE,
    self_care_items     JSONB NOT NULL DEFAULT '["🚿 Tomei banho","🪥 Escovei os dentes","🍽️ Fiz 3 refeições","💧 Bebi água","💊 Tomei meus remédios/vitaminas","😴 Cuidei do meu descanso"]'::jsonb,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

DROP TRIGGER IF EXISTS trg_users_updated_at ON public.users;
CREATE TRIGGER trg_users_updated_at
    BEFORE UPDATE ON public.users
    FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();

-- ----------------------------------------------------------------------------
-- 2. Estado conversacional stateless (Webhook)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.user_states (
    telegram_id     BIGINT PRIMARY KEY REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    current_flow    TEXT,
    current_step    TEXT,
    temp_data       JSONB NOT NULL DEFAULT '{}'::jsonb,
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

DROP TRIGGER IF EXISTS trg_user_states_updated_at ON public.user_states;
CREATE TRIGGER trg_user_states_updated_at
    BEFORE UPDATE ON public.user_states
    FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();

-- ----------------------------------------------------------------------------
-- 3. Trava de idempotência para disparos do Cron (evita envios duplicados)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.cron_dispatches (
    id                  UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    dispatch_type       TEXT NOT NULL CHECK (dispatch_type IN (
                            'morning_checkin',
                            'evening_checkin',
                            'weekly_report',
                            'monthly_closing'
                        )),
    target_id           TEXT NOT NULL,
    reference_period    TEXT NOT NULL,
    dispatched_at       TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_cron_dispatches UNIQUE (dispatch_type, target_id, reference_period)
);

CREATE INDEX IF NOT EXISTS idx_cron_dispatches_lookup
    ON public.cron_dispatches (dispatch_type, reference_period);

-- ----------------------------------------------------------------------------
-- 4. Rotinas recorrentes (/rotinas)
-- days_of_week usa padrão ISO-8601: 1=Seg, 2=Ter, 3=Qua, 4=Qui, 5=Sex, 6=Sáb, 7=Dom
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.routines (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    name            TEXT NOT NULL,
    days_of_week    SMALLINT[] NOT NULL,
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_routines_days_not_empty CHECK (array_length(days_of_week, 1) >= 1)
);

CREATE INDEX IF NOT EXISTS idx_routines_user_active
    ON public.routines (telegram_id, is_active);

-- ----------------------------------------------------------------------------
-- 5. Registros diários (Check-in Matinal e Noturno)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.daily_entries (
    id                      UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    telegram_id             BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    entry_date              DATE NOT NULL,
    is_weekend              BOOLEAN NOT NULL DEFAULT FALSE,
    morning_mood            TEXT,
    morning_routines_ack    TEXT,
    daily_focus             TEXT,
    weekend_plan            TEXT,
    morning_completed_at    TIMESTAMPTZ,
    evening_mood            TEXT,
    tomorrow_plan           TEXT,
    next_week_expectation   TEXT,
    week_expectation_review TEXT,
    weekend_expectation     TEXT,
    evening_completed_at    TIMESTAMPTZ,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_daily_entries_user_date UNIQUE (telegram_id, entry_date)
);

CREATE INDEX IF NOT EXISTS idx_daily_entries_user_date
    ON public.daily_entries (telegram_id, entry_date DESC);

DROP TRIGGER IF EXISTS trg_daily_entries_updated_at ON public.daily_entries;
CREATE TRIGGER trg_daily_entries_updated_at
    BEFORE UPDATE ON public.daily_entries
    FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();

-- ----------------------------------------------------------------------------
-- 6. Itens do Checklist Diário (Rotinas e Tarefas Extras SEMPRE separadas)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.daily_items (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    daily_entry_id  UUID NOT NULL REFERENCES public.daily_entries(id) ON DELETE CASCADE,
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    entry_date      DATE NOT NULL,
    item_type       TEXT NOT NULL CHECK (item_type IN ('routine', 'extra_task')),
    routine_id      UUID REFERENCES public.routines(id) ON DELETE SET NULL,
    title           TEXT NOT NULL,
    is_completed    BOOLEAN NOT NULL DEFAULT FALSE,
    completed_at    TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_daily_items_routine_per_day UNIQUE (telegram_id, entry_date, routine_id)
);

CREATE INDEX IF NOT EXISTS idx_daily_items_user_date_type
    ON public.daily_items (telegram_id, entry_date, item_type);

-- ----------------------------------------------------------------------------
-- 7. Extrato de Pontos (Auditável, Idempotente, Semanal e Mensal)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.points_ledger (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    points          INTEGER NOT NULL,
    reason          TEXT NOT NULL CHECK (reason IN (
                        'morning_checkin',
                        'evening_checkin',
                        'routine_completed',
                        'extra_task_completed',
                        'weekly_task_completed',
                        'weekly_streak_bonus'
                    )),
    reference_date  DATE NOT NULL,
    iso_week        CHAR(8) NOT NULL,   -- Ex: '2026-W50'
    year_month      CHAR(7) NOT NULL,   -- Ex: '2026-12'
    source_key      TEXT NOT NULL,      -- Chave idempotente por evento
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_points_ledger_source UNIQUE (telegram_id, source_key)
);

CREATE INDEX IF NOT EXISTS idx_points_ledger_user_week
    ON public.points_ledger (telegram_id, iso_week);

CREATE INDEX IF NOT EXISTS idx_points_ledger_user_month
    ON public.points_ledger (telegram_id, year_month);

-- ----------------------------------------------------------------------------
-- 8. Grupos de Competição e Associação N:N
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.groups (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    name            TEXT NOT NULL,
    invite_code     TEXT NOT NULL UNIQUE,
    created_by      BIGINT REFERENCES public.users(telegram_id) ON DELETE SET NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS public.group_members (
    group_id        UUID NOT NULL REFERENCES public.groups(id) ON DELETE CASCADE,
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    joined_at       TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (group_id, telegram_id)
);

CREATE INDEX IF NOT EXISTS idx_group_members_user
    ON public.group_members (telegram_id);

-- ----------------------------------------------------------------------------
-- 9. Histórico Congelado dos Rankings Mensais
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.monthly_rankings (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    group_id        UUID NOT NULL REFERENCES public.groups(id) ON DELETE CASCADE,
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    year_month      CHAR(7) NOT NULL,
    total_points    INTEGER NOT NULL DEFAULT 0,
    rank_position   SMALLINT NOT NULL,
    closed_at       TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_monthly_rankings UNIQUE (group_id, telegram_id, year_month)
);

CREATE INDEX IF NOT EXISTS idx_monthly_rankings_group_month
    ON public.monthly_rankings (group_id, year_month, rank_position);

-- ----------------------------------------------------------------------------
-- 10. Vínculo Paciente ↔ Psicóloga (/psicologa)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.psychologist_links (
    id                          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    patient_telegram_id         BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    psychologist_telegram_id    BIGINT REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    access_code                 TEXT NOT NULL UNIQUE,
    status                      TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'active', 'revoked')),
    report_type                 TEXT NOT NULL DEFAULT 'detailed' CHECK (report_type IN ('detailed', 'simplified')),
    created_at                  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    linked_at                   TIMESTAMPTZ,
    revoked_at                  TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_psychologist_links_patient
    ON public.psychologist_links (patient_telegram_id, status);

CREATE INDEX IF NOT EXISTS idx_psychologist_links_psychologist
    ON public.psychologist_links (psychologist_telegram_id, status);

-- ----------------------------------------------------------------------------
-- 11. Tarefas Semanais (/semanal) e Modo Autocuidado (/autocuidado)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS public.weekly_tasks (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    iso_week        CHAR(8) NOT NULL,
    title           TEXT NOT NULL,
    is_completed    BOOLEAN NOT NULL DEFAULT FALSE,
    completed_at    TIMESTAMPTZ,
    completed_date  DATE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_weekly_tasks_user_week
    ON public.weekly_tasks (telegram_id, iso_week);

CREATE TABLE IF NOT EXISTS public.self_care_logs (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    telegram_id     BIGINT NOT NULL REFERENCES public.users(telegram_id) ON DELETE CASCADE,
    entry_date      DATE NOT NULL,
    item_label      TEXT NOT NULL,
    is_completed    BOOLEAN NOT NULL DEFAULT FALSE,
    completed_at    TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_self_care_logs_user_date_item UNIQUE (telegram_id, entry_date, item_label)
);

CREATE INDEX IF NOT EXISTS idx_self_care_logs_user_date
    ON public.self_care_logs (telegram_id, entry_date);

-- ----------------------------------------------------------------------------
-- 12. Segurança (Row Level Security)
-- Bloqueia acesso direto pela anon key; o bot usa a service_role key no backend.
-- ----------------------------------------------------------------------------
ALTER TABLE public.users ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.user_states ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.cron_dispatches ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.routines ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.daily_entries ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.daily_items ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.points_ledger ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.groups ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.group_members ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.monthly_rankings ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.psychologist_links ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.weekly_tasks ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.self_care_logs ENABLE ROW LEVEL SECURITY;

-- Garante permissões completas para a role service_role (usada pelo backend PHP)
GRANT USAGE ON SCHEMA public TO service_role;
GRANT ALL PRIVILEGES ON ALL TABLES IN SCHEMA public TO service_role;
GRANT ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA public TO service_role;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON TABLES TO service_role;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON SEQUENCES TO service_role;
