CREATE TABLE IF NOT EXISTS usuarios (
    id BIGSERIAL PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    senha_hash TEXT NOT NULL,
    papel VARCHAR(10) NOT NULL DEFAULT 'CLIENTE'
        CHECK (papel IN ('CLIENTE', 'ADMIN')),
    whatsapp VARCHAR(20),
    aceita_email BOOLEAN NOT NULL DEFAULT FALSE,
    aceita_whatsapp BOOLEAN NOT NULL DEFAULT FALSE,
    criado_em TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    atualizado_em TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CHECK (NOT aceita_whatsapp OR whatsapp IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS idx_usuarios_email_promocoes
    ON usuarios (id) WHERE papel = 'CLIENTE' AND aceita_email = TRUE;

CREATE INDEX IF NOT EXISTS idx_usuarios_whatsapp_promocoes
    ON usuarios (id) WHERE papel = 'CLIENTE' AND aceita_whatsapp = TRUE;

CREATE TABLE IF NOT EXISTS consentimentos_marketing (
    id BIGSERIAL PRIMARY KEY,
    usuario_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    canal VARCHAR(10) NOT NULL CHECK (canal IN ('EMAIL', 'WHATSAPP')),
    permitido BOOLEAN NOT NULL,
    origem VARCHAR(30) NOT NULL DEFAULT 'SITE',
    registrado_em TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_consentimentos_usuario
    ON consentimentos_marketing (usuario_id, registrado_em DESC);

CREATE TABLE IF NOT EXISTS campanhas_promocionais (
    id BIGSERIAL PRIMARY KEY,
    titulo VARCHAR(120) NOT NULL,
    mensagem TEXT NOT NULL,
    canal VARCHAR(10) NOT NULL CHECK (canal IN ('EMAIL', 'WHATSAPP', 'AMBOS')),
    status VARCHAR(20) NOT NULL DEFAULT 'RASCUNHO'
        CHECK (status IN ('RASCUNHO')),
    criado_por BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE RESTRICT,
    criado_em TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
