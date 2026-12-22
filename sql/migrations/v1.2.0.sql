-- ============================================================================
-- Migração v1.2.0 — Bot Diário Interativo (Telegram + Supabase)
-- ============================================================================

-- 1. Modo Autocuidado em users
ALTER TABLE public.users
    ADD COLUMN IF NOT EXISTS self_care_enabled BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS self_care_items JSONB NOT NULL DEFAULT '["🚿 Tomei banho","🪥 Escovei os dentes","🍽️ Fiz 3 refeições","💧 Bebi água","💊 Tomei meus remédios/vitaminas","😴 Cuidei do meu descanso"]'::jsonb;

-- 2. Expectativas da semana (domingo) e revisão + fim de semana (sexta) em daily_entries
ALTER TABLE public.daily_entries
    ADD COLUMN IF NOT EXISTS next_week_expectation TEXT,
    ADD COLUMN IF NOT EXISTS week_expectation_review TEXT,
    ADD COLUMN IF NOT EXISTS weekend_expectation TEXT;

-- 3. Tipo de relatório permitido/selecionado para a psicóloga
ALTER TABLE public.psychologist_links
    ADD COLUMN IF NOT EXISTS report_type TEXT NOT NULL DEFAULT 'detailed';

ALTER TABLE public.psychologist_links
    DROP CONSTRAINT IF EXISTS psychologist_links_report_type_check;
ALTER TABLE public.psychologist_links
    ADD CONSTRAINT psychologist_links_report_type_check
    CHECK (report_type IN ('detailed', 'simplified'));

-- 4. Novo motivo de pontuação para tarefas semanais concluídas
ALTER TABLE public.points_ledger
    DROP CONSTRAINT IF EXISTS points_ledger_reason_check;
ALTER TABLE public.points_ledger
    ADD CONSTRAINT points_ledger_reason_check
    CHECK (reason IN (
        'morning_checkin',
        'evening_checkin',
        'routine_completed',
        'extra_task_completed',
        'weekly_task_completed',
        'weekly_streak_bonus'
    ));

-- 5. Tabela de Tarefas Semanais (cumpríveis em qualquer dia da semana ISO)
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

ALTER TABLE public.weekly_tasks ENABLE ROW LEVEL SECURITY;

-- 6. Tabela de Registros de Autocuidado (check-in noturno quando modo ativo)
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

ALTER TABLE public.self_care_logs ENABLE ROW LEVEL SECURITY;

-- 7. Permissões service_role
GRANT USAGE ON SCHEMA public TO service_role;
GRANT ALL PRIVILEGES ON ALL TABLES IN SCHEMA public TO service_role;
GRANT ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA public TO service_role;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON TABLES TO service_role;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON SEQUENCES TO service_role;
