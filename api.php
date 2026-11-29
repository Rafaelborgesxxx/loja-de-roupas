<?php
header('Content-Type: application/json; charset=utf-8');

// =========================================================================
// CONFIGURAÇÕES DO BANCO DE DADOS (POSTGRESQL) E TOKENS DE INTEGRAÇÃO
// =========================================================================
$dbHost = getenv('DB_HOST') ?: 'localhost';
$dbPort = getenv('DB_PORT') ?: '5432';
$dbName = getenv('DB_NAME') ?: 'rhino_saas';
$dbUser = getenv('DB_USER');
$dbPass = getenv('DB_PASSWORD');

$mlAccessToken     = getenv('ML_ACCESS_TOKEN') ?: '';
$shopeePartnerId   = (int)(getenv('SHOPEE_PARTNER_ID') ?: 0);
$shopeePartnerKey  = getenv('SHOPEE_PARTNER_KEY') ?: '';
$shopeeShopId      = (int)(getenv('SHOPEE_SHOP_ID') ?: 0);
$shopeeAccessToken = getenv('SHOPEE_ACCESS_TOKEN') ?: '';

if ($dbUser === false || $dbPass === false) {
    http_response_code(500);
    echo json_encode(['erro' => 'Configure DB_USER e DB_PASSWORD no ambiente.']);
    exit;
}

try {
    $pdo = new PDO("pgsql:host={$dbHost};port={$dbPort};dbname={$dbName}", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
} catch (PDOException $e) {
    error_log('Falha na conexão com PostgreSQL: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['erro' => 'Falha na conexão com PostgreSQL. Verifique a configuração do banco.']);
    exit;
}

$acao = $_GET['acao'] ?? '';
$dadosDecodificados = json_decode(file_get_contents('php://input'), true);
$payload = is_array($dadosDecodificados) ? $dadosDecodificados : [];

require_once __DIR__ . '/contas.php';
if (processarAcaoConta($pdo, $acao, $payload)) {
    exit;
}

switch ($acao) {
    case 'validar_cupom':
        validarCupom($pdo, $payload);
        break;

    case 'webhook_estoque':
        processarBaixaEstoque($pdo, $payload, $mlAccessToken, $shopeePartnerId, $shopeePartnerKey, $shopeeShopId, $shopeeAccessToken);
        break;

    case 'listar_estoque':
        $stmt = $pdo->query("SELECT * FROM produto_variacoes ORDER BY cor, id");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        break;

    default:
        http_response_code(400);
        echo json_encode(['erro' => 'Ação inválida. Use ?acao=validar_cupom, ?acao=webhook_estoque ou ?acao=listar_estoque']);
        break;
}

// =========================================================================
// 1. VALIDAÇÃO SEGURA DE CUPOM DE DESCONTO
// =========================================================================
function validarCupom(PDO $pdo, array $dados): void {
    $codigo = strtoupper(trim($dados['codigo'] ?? ''));
    $subtotal = (float)($dados['subtotal'] ?? 0);

    if (empty($codigo) || $subtotal <= 0) {
        echo json_encode(['valido' => false, 'mensagem' => 'Informe um cupom válido.']);
        return;
    }

    $stmt = $pdo->prepare("SELECT * FROM cupons_desconto WHERE codigo = :codigo AND ativo = TRUE");
    $stmt->execute(['codigo' => $codigo]);
    $cupom = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$cupom) {
        echo json_encode(['valido' => false, 'mensagem' => 'Cupom inválido ou inexistente.']);
        return;
    }

    if ($cupom['validade'] && strtotime($cupom['validade']) < time()) {
        echo json_encode(['valido' => false, 'mensagem' => 'Este cupom já expirou.']);
        return;
    }

    if ($cupom['limite_usos'] !== null && $cupom['usos_atuais'] >= $cupom['limite_usos']) {
        echo json_encode(['valido' => false, 'mensagem' => 'Limite de uso atingido.']);
        return;
    }

    if ($subtotal < (float)$cupom['valor_minimo_pedido']) {
        $min = number_format($cupom['valor_minimo_pedido'], 2, ',', '.');
        echo json_encode(['valido' => false, 'mensagem' => "Mínimo de R$ {$min} para este cupom."]);
        return;
    }

    $desconto = ($cupom['tipo'] === 'PORCENTAGEM')
        ? ($subtotal * (float)$cupom['valor']) / 100
        : (float)$cupom['valor'];

    $desconto = min($subtotal, round($desconto, 2));
    $totalFinal = round($subtotal - $desconto, 2);

    echo json_encode([
        'valido' => true,
        'codigo' => $cupom['codigo'],
        'desconto' => $desconto,
        'total_final' => $totalFinal,
        'mensagem' => 'Cupom aplicado com sucesso!'
    ]);
}

// =========================================================================
// 2. BAIXA DE ESTOQUE OMNICHANNEL (SITE + MERCADO LIVRE + SHOPEE)
// =========================================================================
function processarBaixaEstoque(PDO $pdo, array $dados, string $mlToken, int $spPartnerId, string $spKey, int $spShopId, string $spToken): void {
    $canal = $dados['canal'] ?? null;
    $pedidoId = $dados['pedido_id'] ?? null;
    $sku = $dados['sku'] ?? null;
    $qtd = (int)($dados['quantidade'] ?? 1);

    if (!$canal || !$pedidoId || !$sku) {
        http_response_code(400);
        echo json_encode(['erro' => 'Payload incompleto']);
        return;
    }

    try {
        $pdo->beginTransaction();

        $check = $pdo->prepare("SELECT id FROM pedidos_sincronizados WHERE pedido_externo_id = :pid");
        $check->execute(['pid' => $pedidoId]);
        if ($check->fetch()) {
            $pdo->rollBack();
            echo json_encode(['status' => 'Já processado']);
            return;
        }

        $lock = $pdo->prepare("SELECT * FROM produto_variacoes WHERE sku = :sku FOR UPDATE");
        $lock->execute(['sku' => $sku]);
        $var = $lock->fetch(PDO::FETCH_ASSOC);

        if (!$var) {
            throw new Exception("SKU não encontrado: {$sku}");
        }

        $novoEstoque = max(0, $var['estoque_atual'] - $qtd);

        $upd = $pdo->prepare("UPDATE produto_variacoes SET estoque_atual = :est, atualizado_em = NOW() WHERE id = :id");
        $upd->execute(['est' => $novoEstoque, 'id' => $var['id']]);

        $log = $pdo->prepare("INSERT INTO pedidos_sincronizados (canal, pedido_externo_id, sku, quantidade) VALUES (:c, :p, :s, :q)");
        $log->execute(['c' => $canal, 'p' => $pedidoId, 's' => $sku, 'q' => $qtd]);

        $pdo->commit();

        if ($canal !== 'MERCADOLIVRE' && $mlToken !== '' && !empty($var['ml_item_id'])) {
            atualizarMercadoLivre($mlToken, $var['ml_item_id'], $var['ml_variation_id'], $novoEstoque);
        }

        if ($canal !== 'SHOPEE' && $spPartnerId > 0 && $spKey !== '' && $spShopId > 0 && $spToken !== '' && !empty($var['shopee_item_id'])) {
            atualizarShopee($spPartnerId, $spKey, $spShopId, $spToken, $var['shopee_item_id'], $var['shopee_model_id'], $novoEstoque);
        }

        echo json_encode(['status' => 'sucesso', 'sku' => $sku, 'novo_estoque' => $novoEstoque]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['erro' => $e->getMessage()]);
    }
}

function atualizarMercadoLivre(string $token, string $itemId, string $variationId, int $estoque): void {
    $ch = curl_init("https://api.mercadolibre.com/items/{$itemId}");
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => json_encode(['variations' => [['id' => (int)$variationId, 'available_quantity' => $estoque]]]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}", "Content-Type: application/json"]
    ]);
    curl_exec($ch);
    curl_close($ch);
}

function atualizarShopee(int $partnerId, string $partnerKey, int $shopId, string $token, int $itemId, int $modelId, int $estoque): void {
    $ts = time();
    $path = '/api/v2/product/update_stock';
    $sign = hash_hmac('sha256', "{$partnerId}{$path}{$ts}{$token}{$shopId}", $partnerKey);
    $url = "https://partner.shopeemobile.com{$path}?partner_id={$partnerId}&timestamp={$ts}&access_token={$token}&shop_id={$shopId}&sign={$sign}";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'item_id' => $itemId,
            'stock_list' => [['model_id' => $modelId, 'seller_stock' => [['stock' => $estoque]]]]
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json']
    ]);
    curl_exec($ch);
    curl_close($ch);
}
