<?php

function processarAcaoConta(PDO $pdo, string $acao, array $dados): bool
{
    switch ($acao) {
        case 'conta_estado':
            iniciarSessaoConta();
            enviarJsonConta(['csrf_token' => $_SESSION['csrf_token'], 'usuario' => usuarioAtual($pdo)]);
            return true;
        case 'conta_cadastrar':
            iniciarSessaoConta();
            validarTokenCsrf();
            cadastrarCliente($pdo, $dados);
            return true;
        case 'conta_login':
            iniciarSessaoConta();
            validarTokenCsrf();
            entrarNaConta($pdo, $dados);
            return true;
        case 'conta_sair':
            iniciarSessaoConta();
            validarTokenCsrf();
            unset($_SESSION['usuario_id'], $_SESSION['papel']);
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            enviarJsonConta(['csrf_token' => $_SESSION['csrf_token'], 'usuario' => null]);
            return true;
        case 'conta_preferencias':
            iniciarSessaoConta();
            validarTokenCsrf();
            atualizarPreferencias($pdo, $dados);
            return true;
        case 'admin_login':
            iniciarSessaoConta();
            validarTokenCsrf();
            entrarAdministrador($pdo, $dados);
            return true;
        case 'admin_campanhas':
            iniciarSessaoConta();
            exigirAdministrador();
            listarCampanhas($pdo);
            return true;
        case 'admin_criar_campanha':
            iniciarSessaoConta();
            validarTokenCsrf();
            exigirAdministrador();
            criarCampanha($pdo, $dados);
            return true;
        default:
            return false;
    }
}

function iniciarSessaoConta(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function validarTokenCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || $token === '' ||
        !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        enviarJsonConta(['erro' => 'Sessão expirada. Atualize a página e tente novamente.'], 403);
    }
}

function enviarJsonConta(array $dados, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function textoConta(mixed $valor): string
{
    return is_string($valor) ? trim($valor) : '';
}

function telefoneWhatsapp(mixed $valor, bool $obrigatorio): ?string
{
    $telefone = textoConta($valor);
    if ($telefone === '') {
        if ($obrigatorio) {
            enviarJsonConta(['erro' => 'Informe o WhatsApp no formato internacional, por exemplo +55 11 99999-9999.'], 400);
        }
        return null;
    }
    $digitos = preg_replace('/\D+/', '', $telefone);
    if (!str_starts_with($telefone, '+') || !preg_match('/^[1-9]\d{7,14}$/', $digitos)) {
        enviarJsonConta(['erro' => 'Informe o WhatsApp no formato internacional, por exemplo +55 11 99999-9999.'], 400);
    }
    return '+' . $digitos;
}

function usuarioPublico(array $usuario): array
{
    return [
        'id' => (int)$usuario['id'],
        'nome' => $usuario['nome'],
        'email' => $usuario['email'],
        'papel' => 'CLIENTE',
        'whatsapp' => $usuario['telefone'],
        'aceita_email' => (bool)$usuario['recebe_email'],
        'aceita_whatsapp' => (bool)$usuario['recebe_whatsapp']
    ];
}

function usuarioAtual(PDO $pdo): ?array
{
    if (($_SESSION['papel'] ?? '') === 'ADMIN') {
        return ['id' => 0, 'nome' => 'Administrador RHINO', 'email' => getenv('PROMO_ADMIN_USERNAME') ?: 'admin', 'papel' => 'ADMIN',
            'whatsapp' => null, 'aceita_email' => false, 'aceita_whatsapp' => false];
    }
    $id = $_SESSION['usuario_id'] ?? null;
    if (!is_int($id) && !ctype_digit((string)$id)) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT id, nome, email, telefone, recebe_email, recebe_whatsapp FROM clientes WHERE id = :id'
    );
    $stmt->execute(['id' => (int)$id]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$usuario) {
        unset($_SESSION['usuario_id'], $_SESSION['papel']);
        return null;
    }
    return usuarioPublico($usuario);
}

function exigirAdministrador(): void
{
    if (($_SESSION['papel'] ?? '') !== 'ADMIN') {
        enviarJsonConta(['erro' => 'Entre com uma conta administrativa.'], 403);
    }
}

function cadastrarCliente(PDO $pdo, array $dados): void
{
    $nome = textoConta($dados['nome'] ?? null);
    $email = strtolower(textoConta($dados['email'] ?? null));
    $senha = is_string($dados['senha'] ?? null) ? $dados['senha'] : '';
    $aceitaEmail = is_bool($dados['aceita_email'] ?? null) ? $dados['aceita_email'] : null;
    $aceitaWhatsapp = is_bool($dados['aceita_whatsapp'] ?? null) ? $dados['aceita_whatsapp'] : null;
    if (strlen($nome) < 2 || strlen($nome) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        enviarJsonConta(['erro' => 'Informe nome e e-mail válidos.'], 400);
    }
    if (strlen($senha) < 12) {
        enviarJsonConta(['erro' => 'A senha deve ter pelo menos 12 caracteres.'], 400);
    }
    if ($aceitaEmail === null || $aceitaWhatsapp === null) {
        enviarJsonConta(['erro' => 'Revise as opções de recebimento de promoções.'], 400);
    }
    $whatsapp = telefoneWhatsapp($dados['whatsapp'] ?? null, $aceitaWhatsapp);
    $hash = password_hash($senha, PASSWORD_DEFAULT);
    if ($hash === false) {
        throw new RuntimeException('Não foi possível proteger a senha.');
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            "INSERT INTO clientes (nome, email, telefone, senha_hash, recebe_email, recebe_whatsapp)
             VALUES (:nome, :email, :telefone, :senha_hash, :aceita_email, :aceita_whatsapp)
             RETURNING id"
        );
        $stmt->execute([
            'nome' => $nome,
            'email' => $email,
            'telefone' => $whatsapp,
            'senha_hash' => $hash,
            'aceita_email' => $aceitaEmail,
            'aceita_whatsapp' => $aceitaWhatsapp
        ]);
        $id = (int)$stmt->fetchColumn();
        registrarConsentimento($pdo, $id, 'EMAIL', $aceitaEmail);
        registrarConsentimento($pdo, $id, 'WHATSAPP', $aceitaWhatsapp);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e->getCode() === '23505') {
            enviarJsonConta(['erro' => 'Já existe uma conta com este e-mail.'], 409);
        }
        throw $e;
    }
    session_regenerate_id(true);
    $_SESSION['usuario_id'] = $id;
    $_SESSION['papel'] = 'CLIENTE';
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    enviarJsonConta(['mensagem' => 'Conta criada com sucesso.', 'csrf_token' => $_SESSION['csrf_token'], 'usuario' => usuarioAtual($pdo)], 201);
}

function entrarNaConta(PDO $pdo, array $dados): void
{
    $email = strtolower(textoConta($dados['email'] ?? null));
    $senha = is_string($dados['senha'] ?? null) ? $dados['senha'] : '';
    $stmt = $pdo->prepare('SELECT id, senha_hash FROM clientes WHERE email = :email');
    $stmt->execute(['email' => $email]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$usuario || !password_verify($senha, $usuario['senha_hash'])) {
        enviarJsonConta(['erro' => 'E-mail ou senha inválidos.'], 401);
    }
    session_regenerate_id(true);
    $_SESSION['usuario_id'] = (int)$usuario['id'];
    $_SESSION['papel'] = 'CLIENTE';
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    enviarJsonConta(['mensagem' => 'Login realizado.', 'csrf_token' => $_SESSION['csrf_token'], 'usuario' => usuarioAtual($pdo)]);
}

function registrarConsentimento(PDO $pdo, int $clienteId, string $canal, bool $permitido): void
{
    $stmt = $pdo->prepare(
        "INSERT INTO consentimentos_marketing (cliente_id, canal, acao, origem)
         VALUES (:cliente_id, :canal, :acao, 'SITE')"
    );
    $stmt->execute([
        'cliente_id' => $clienteId,
        'canal' => $canal,
        'acao' => $permitido ? 'ACEITO' : 'REVOGADO'
    ]);
}

function atualizarPreferencias(PDO $pdo, array $dados): void
{
    $usuario = usuarioAtual($pdo);
    if (!$usuario || $usuario['papel'] !== 'CLIENTE') {
        enviarJsonConta(['erro' => 'Entre na sua conta de cliente.'], 403);
    }
    $aceitaEmail = is_bool($dados['aceita_email'] ?? null) ? $dados['aceita_email'] : null;
    $aceitaWhatsapp = is_bool($dados['aceita_whatsapp'] ?? null) ? $dados['aceita_whatsapp'] : null;
    if ($aceitaEmail === null || $aceitaWhatsapp === null) {
        enviarJsonConta(['erro' => 'Revise as opções de recebimento de promoções.'], 400);
    }
    $whatsapp = telefoneWhatsapp($dados['whatsapp'] ?? null, $aceitaWhatsapp);
    $antesEmail = $usuario['aceita_email'];
    $antesWhatsapp = $usuario['aceita_whatsapp'];
    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        'UPDATE clientes SET telefone = :telefone, recebe_email = :email, recebe_whatsapp = :whatsapp, atualizado_em = NOW() WHERE id = :id'
    );
    $stmt->execute(['telefone' => $whatsapp, 'email' => $aceitaEmail, 'whatsapp' => $aceitaWhatsapp, 'id' => $usuario['id']]);
    if ($antesEmail !== $aceitaEmail) {
        registrarConsentimento($pdo, $usuario['id'], 'EMAIL', $aceitaEmail);
    }
    if ($antesWhatsapp !== $aceitaWhatsapp) {
        registrarConsentimento($pdo, $usuario['id'], 'WHATSAPP', $aceitaWhatsapp);
    }
    $pdo->commit();
    enviarJsonConta(['mensagem' => 'Preferências atualizadas.', 'usuario' => usuarioAtual($pdo)]);
}

function entrarAdministrador(PDO $pdo, array $dados): void
{
    $usuario = textoConta($dados['usuario'] ?? null);
    $senha = is_string($dados['senha'] ?? null) ? $dados['senha'] : '';
    $usuarioEsperado = getenv('PROMO_ADMIN_USERNAME') ?: 'admin';
    $senhaEsperada = getenv('PROMO_ADMIN_PASSWORD') ?: '';
    if ($usuario === '' || $senhaEsperada === '' || !hash_equals($usuarioEsperado, $usuario) || !hash_equals($senhaEsperada, $senha)) {
        enviarJsonConta(['erro' => 'Usuário ou senha administrativos inválidos.'], 401);
    }
    session_regenerate_id(true);
    $_SESSION['papel'] = 'ADMIN';
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    enviarJsonConta(['mensagem' => 'Login administrativo realizado.', 'csrf_token' => $_SESSION['csrf_token'], 'usuario' => usuarioAtual($pdo)]);
}

function listarCampanhas(PDO $pdo): void
{
    $stmt = $pdo->query(
        "SELECT c.id, c.titulo, c.mensagem, c.canais AS canal, c.status,
                c.total_destinatarios, c.total_enviados, c.total_falhas, c.criado_em,
                (SELECT COUNT(*) FROM clientes x WHERE x.recebe_email) AS destinatarios_email,
                (SELECT COUNT(*) FROM clientes x WHERE x.recebe_whatsapp) AS destinatarios_whatsapp
         FROM campanhas_promocionais c
         ORDER BY c.criado_em DESC, c.id DESC LIMIT 100"
    );
    enviarJsonConta(['campanhas' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

function criarCampanha(PDO $pdo, array $dados): void
{
    $titulo = textoConta($dados['titulo'] ?? null);
    $mensagem = textoConta($dados['mensagem'] ?? null);
    $canal = strtoupper(textoConta($dados['canal'] ?? null));
    if ($titulo === '' || strlen($titulo) > 120 || $mensagem === '' || strlen($mensagem) > 2000) {
        enviarJsonConta(['erro' => 'Informe um título e uma mensagem de até 2.000 caracteres.'], 400);
    }
    if (!in_array($canal, ['EMAIL', 'WHATSAPP', 'AMBOS'], true)) {
        enviarJsonConta(['erro' => 'Selecione um canal válido.'], 400);
    }
    $stmt = $pdo->prepare(
        "INSERT INTO campanhas_promocionais (titulo, mensagem, canais, status, criado_por)
         VALUES (:titulo, :mensagem, :canais, 'PROCESSANDO', 'ADMIN')
         RETURNING id, titulo, mensagem, canais, status, criado_em"
    );
    $stmt->execute(['titulo' => $titulo, 'mensagem' => $mensagem, 'canais' => $canal]);
    enviarJsonConta(['mensagem' => 'Rascunho salvo. Nenhuma mensagem foi enviada.', 'campanha' => $stmt->fetch(PDO::FETCH_ASSOC)], 201);
}
