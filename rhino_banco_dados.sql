-- ============================================================================
-- RHINO STREETWEAR - ESTRUTURA COMPLETA DO BANCO DE DADOS (POSTGRESQL)
-- Inclui: Grade Oversize (P ao G5), Sincronização ML/Shopee e Cupons de Desconto
-- ============================================================================

-- 1. Tabela de Variações de Produtos (Estoque Mestre / Single Source of Truth)
CREATE TABLE IF NOT EXISTS produto_variacoes (
    id SERIAL PRIMARY KEY,
    sku VARCHAR(50) UNIQUE NOT NULL,          -- Ex: RHINO-OVS-VM-G5
    nome_produto VARCHAR(120) NOT NULL,     -- Ex: Camiseta Oversized Rhino Heavy
    cor VARCHAR(30) NOT NULL,               -- Ex: Verde Militar, Preta, Off-White
    tamanho VARCHAR(10) NOT NULL,           -- Ex: P, M, G, GG, G1, G2, G3, G4, G5
    preco NUMERIC(10, 2) NOT NULL,          -- Ex: 129.90
    estoque_atual INT NOT NULL DEFAULT 0 CHECK (estoque_atual >= 0),
    ml_item_id VARCHAR(50),                 -- ID do anúncio no Mercado Livre
    ml_variation_id VARCHAR(50),            -- ID da variação no Mercado Livre
    shopee_item_id BIGINT,                  -- ID do produto na Shopee
    shopee_model_id BIGINT,                 -- ID da variação na Shopee
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 2. Tabela de Controle de Webhooks Processados (Idempotência contra baixa dupla)
CREATE TABLE IF NOT EXISTS pedidos_sincronizados (
    id SERIAL PRIMARY KEY,
    canal VARCHAR(20) NOT NULL,             -- 'SITE', 'MERCADOLIVRE', 'SHOPEE'
    pedido_externo_id VARCHAR(100) UNIQUE NOT NULL,
    sku VARCHAR(50) NOT NULL,
    quantidade INT NOT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 3. Tabela de Cupons de Desconto
CREATE TABLE IF NOT EXISTS cupons_desconto (
    id SERIAL PRIMARY KEY,
    codigo VARCHAR(30) UNIQUE NOT NULL,     -- Ex: RHINO10, BEMVINDO25
    tipo VARCHAR(15) NOT NULL CHECK (tipo IN ('PORCENTAGEM', 'FIXO')),
    valor NUMERIC(10, 2) NOT NULL,          -- Percentual (ex: 10.00) ou Valor Fixo (ex: 25.00)
    valor_minimo_pedido NUMERIC(10, 2) DEFAULT 0.00,
    limite_usos INT DEFAULT NULL,           -- NULL = ilimitado
    usos_atuais INT NOT NULL DEFAULT 0,
    validade TIMESTAMP DEFAULT NULL,
    ativo BOOLEAN NOT NULL DEFAULT TRUE,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 4. Tabela de Pedidos do Site Próprio (Checkout Mercado Pago)
CREATE TABLE IF NOT EXISTS pedidos_site (
    id SERIAL PRIMARY KEY,
    codigo_pedido VARCHAR(50) UNIQUE NOT NULL,
    cliente_nome VARCHAR(120) NOT NULL,
    cliente_email VARCHAR(120) NOT NULL,
    subtotal NUMERIC(10, 2) NOT NULL,
    cupom_codigo VARCHAR(30) REFERENCES cupons_desconto(codigo),
    valor_desconto NUMERIC(10, 2) DEFAULT 0.00,
    total_final NUMERIC(10, 2) NOT NULL,
    mp_payment_id VARCHAR(100),             -- ID do pagamento gerado no Mercado Pago
    status_pagamento VARCHAR(30) DEFAULT 'PENDENTE', -- PENDENTE, APROVADO, CANCELADO
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ============================================================================
-- DADOS INICIAIS DE EXEMPLO (GRADE OVERSIZE RHINO + CUPONS)
-- ============================================================================

INSERT INTO produto_variacoes (sku, nome_produto, cor, tamanho, preco, estoque_atual, ml_item_id, ml_variation_id, shopee_item_id, shopee_model_id)
VALUES 
('RHINO-OVS-PT-G',  'Camiseta Oversized Rhino Logo', 'Preta',         'G',  129.90, 20, 'MLB987654321', '182736451', 2299887766, 1122334451),
('RHINO-OVS-PT-G5', 'Camiseta Oversized Rhino Logo', 'Preta',         'G5', 139.90, 12, 'MLB987654321', '182736452', 2299887766, 1122334452),
('RHINO-OVS-OW-G3', 'Camiseta Oversized Rhino Logo', 'Off-White',     'G3', 139.90, 15, 'MLB987654321', '182736453', 2299887766, 1122334453),
('RHINO-OVS-VM-G4', 'Camiseta Oversized Rhino Logo', 'Verde Militar', 'G4', 139.90, 15, 'MLB987654321', '182736455', 2299887766, 1122334455),
('RHINO-OVS-VM-G5', 'Camiseta Oversized Rhino Logo', 'Verde Militar', 'G5', 139.90, 10, 'MLB987654321', '182736456', 2299887766, 1122334456)
ON CONFLICT (sku) DO NOTHING;

INSERT INTO cupons_desconto (codigo, tipo, valor, valor_minimo_pedido, limite_usos, validade)
VALUES 
('RHINO10',    'PORCENTAGEM', 10.00, 120.00, 100,  '2026-12-31 23:59:59'),
('BEMVINDO25', 'FIXO',        25.00, 180.00, NULL, NULL)
ON CONFLICT (codigo) DO NOTHING;
