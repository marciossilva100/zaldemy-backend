<?php

$allowedOrigins = [
    "http://localhost:5173",
    "https://zaldemy.com",
    "https://www.zaldemy.com",
    "https://hml.zaldemy.com",
    "https://www.hml.zaldemy.com",
    "https://memly-jijk.vercel.app",
    "https://localhost", // app nativo Android/iOS via Capacitor
    "capacitor://localhost" // WKWebView do Capacitor no iOS
];

if (isset($_SERVER['HTTP_ORIGIN']) && in_array($_SERVER['HTTP_ORIGIN'], $allowedOrigins)) {
    header("Access-Control-Allow-Origin: " . $_SERVER['HTTP_ORIGIN']);
}

header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

// 🔥 pega headers automaticamente (resolve 99% dos CORS)
if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
    header("Access-Control-Allow-Headers: " . $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']);
} else {
    header("Access-Control-Allow-Headers: Content-Type, Authorization");
}

header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=utf-8");
header("Vary: Origin");

// 🔥 responde preflight imediatamente
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'None'
]);

session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["erro" => "Método não permitido"]);
    exit;
}

$input = file_get_contents("php://input");
$data = json_decode($input, true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(["erro" => "JSON inválido"]);
    exit;
}

$action = isset($data['action']) ? $data['action'] : null;

if (!$action) {
    http_response_code(400);
    echo json_encode(["erro" => "Ação não informada"]);
    exit;
}



require_once '../server.php';
require_once 'email.php';
require_once '../model/Auth.php';
require_once '../model/AcessoUsuario.php';
require_once '../model/Apelido.php';
require_once '../model/GeoLocalizacao.php';

try {

    // =====================================================
    // REGISTER
    // =====================================================
    if ($action === 'register') {

        $nome     = isset($data['name']) ? trim($data['name']) : '';
        $email    = isset($data['email']) ? trim($data['email']) : '';
        $password = isset($data['password']) ? $data['password'] : '';
        $confirm_password = isset($data['confirm_password']) ? $data['confirm_password'] : '';
        $apelidoDesejado = isset($data['apelido']) ? trim($data['apelido']) : '';

        $erros = [];

        if ($nome === '' || strlen($nome) > 50) {
            $erros[] = "Nome inválido (máx. 50 caracteres)";
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $erros[] = "Email inválido";
        }

        if (strlen($password) < 8) {
            $erros[] = "Senha deve ter no mínimo 8 caracteres";
        }

        if ($password !== $confirm_password) {
            $erros[] = "As senhas não coincidem";
        }

        $resultadoApelido = Apelido::normalizarOuGerar($pdo, $apelidoDesejado);
        if (!$resultadoApelido['sucesso']) {
            $erros[] = $resultadoApelido['erro'];
        }

        if (!empty($erros)) {
            http_response_code(422);
            echo json_encode(["erro" => $erros]);
            exit;
        }

        $apelido = $resultadoApelido['apelido'];

        $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE email = :email LIMIT 1");
        $stmt->bindParam(":email", $email, PDO::PARAM_STR);
        $stmt->execute();

        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode(["erro" => "Email já cadastrado"]);
            exit;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $token = bin2hex(random_bytes(32));

        // apelido_definido_pelo_usuario só fica 1 se ele mesmo digitou um
        // apelido no cadastro - hoje a tela de cadastro não pede isso (fica
        // pra tela dedicada logo no início do onboarding), mas a API
        // continua aceitando pra quem quiser prover na hora.
        $apelidoDefinidoPeloUsuario = $apelidoDesejado !== '' ? 1 : 0;

        $stmt = $pdo->prepare("
            INSERT INTO usuarios (nome, email, password, email_token, plano, apelido, apelido_definido_pelo_usuario)
            VALUES (:nome, :email, :password, :token, 3, :apelido, :apelido_definido)
        ");

        $stmt->bindParam(":nome", $nome, PDO::PARAM_STR);
        $stmt->bindParam(":email", $email, PDO::PARAM_STR);
        $stmt->bindParam(":password", $hash, PDO::PARAM_STR);
        $stmt->bindParam(":token", $token, PDO::PARAM_STR);
        $stmt->bindParam(":apelido", $apelido, PDO::PARAM_STR);
        $stmt->bindParam(":apelido_definido", $apelidoDefinidoPeloUsuario, PDO::PARAM_INT);
        $stmt->execute();

        $user_id = $pdo->lastInsertId();

        $ipCadastro = AcessoUsuario::ipDoCliente();
        $localizacao = GeoLocalizacao::localizarIp($ipCadastro);

        $stmtLocalizacao = $pdo->prepare("
            UPDATE usuarios
            SET ip_cadastro = :ip, pais_cadastro = :pais, regiao_cadastro = :regiao, cidade_cadastro = :cidade
            WHERE id = :id
        ");
        $stmtLocalizacao->execute([
            ':ip' => $ipCadastro,
            ':pais' => $localizacao['pais'] ?? null,
            ':regiao' => $localizacao['regiao'] ?? null,
            ':cidade' => $localizacao['cidade'] ?? null,
            ':id' => $user_id,
        ]);

        enviarEmailVerificacao($email, $token);
        // Dispara aqui (cadastro em si), não só em
        // CanalAquisicao::registrarCanal (última etapa do onboarding) -
        // pedido explícito do usuário: quer ser avisado mesmo quando o
        // usuário sai no meio do onboarding e nunca chega lá. O canal de
        // aquisição ainda não é conhecido nesse momento, por isso vai null.
        enviarEmailNotificacaoNovoCadastro($nome, $email);

        echo json_encode([
            "sucesso" => true,
            "mensagem" => "Usuário cadastrado. Verifique seu email."
        ]);
        exit;
    }

    // =====================================================
    // LOGIN
    // =====================================================
    if ($action === 'login') {

        $email    = isset($data['email']) ? trim($data['email']) : '';
        $password = isset($data['password']) ? $data['password'] : '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            http_response_code(422);
            echo json_encode(["erro" => "Credenciais inválidas"]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT id, nome, email,email_verified, `password`,step FROM usuarios WHERE email = :email LIMIT 1");
        $stmt->bindParam(":email", $email, PDO::PARAM_STR);
        $stmt->execute();

        $usuario = $stmt->fetch();

        if (!$usuario || !password_verify($password, $usuario['password'])) {
            http_response_code(401);
            echo json_encode(["erro" => "Email ou senha incorretos"]);
            exit;
        }

        if ($usuario['email_verified'] == 0) {
            http_response_code(403);
            echo json_encode([
                "erro" => "Confirme seu email antes de entrar"
            ]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT 
            I1.sigla AS idioma_aprender,
            I2.sigla AS idioma_nativo
            FROM idioma_referencia IR
            LEFT JOIN idiomas I1 ON I1.id = IR.idioma_aprender
            LEFT JOIN idiomas I2 ON I2.id = IR.idioma_nativo
            WHERE IR.id_user = :id_user
            LIMIT 1");
            
        $stmt->bindParam(":id_user", $usuario['id'], PDO::PARAM_STR);
        $stmt->execute();

        $idioma_referencia = $stmt->fetch();

        // ===============================
        // GERAR TOKEN
        // ===============================

        $auth_token = bin2hex(random_bytes(32));

        $stmt = $pdo->prepare("
            UPDATE usuarios 
            SET auth_token = :token 
            WHERE id = :id
        ");

        $stmt->bindParam(":token", $auth_token, PDO::PARAM_STR);
        $stmt->bindParam(":id", $usuario['id'], PDO::PARAM_INT);
        $stmt->execute();

        AcessoUsuario::registrar($pdo, (int) $usuario['id']);

        unset($usuario['password']);

        echo json_encode([
            "sucesso" => true,
            "token" => $auth_token,
            "usuario" => $usuario
        ]);

        exit;
    }


    // =====================================================
    // FORGOT PASSWORD (solicitar link de redefinição)
    // =====================================================
    if ($action === 'forgot_password') {

        $email = isset($data['email']) ? trim($data['email']) : '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(422);
            echo json_encode(["erro" => "Email inválido"]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE email = :email LIMIT 1");
        $stmt->bindParam(":email", $email, PDO::PARAM_STR);
        $stmt->execute();

        $usuario = $stmt->fetch();

        // Sempre responde sucesso, exista ou não o email, pra não expor quais
        // emails estão cadastrados (evita enumeração de usuários).
        if ($usuario) {
            $token = bin2hex(random_bytes(32));

            $stmt = $pdo->prepare("
                UPDATE usuarios
                SET reset_token = :token,
                    reset_token_expira = DATE_ADD(NOW(), INTERVAL 1 HOUR)
                WHERE id = :id
            ");

            $stmt->bindParam(":token", $token, PDO::PARAM_STR);
            $stmt->bindParam(":id", $usuario['id'], PDO::PARAM_INT);
            $stmt->execute();

            enviarEmailRedefinicaoSenha($email, $token);
        }

        echo json_encode([
            "sucesso" => true,
            "mensagem" => "Se o email existir, enviamos um link de redefinição."
        ]);
        exit;
    }

    // =====================================================
    // RESET PASSWORD (definir nova senha a partir do token)
    // =====================================================
    if ($action === 'reset_password') {

        $token    = isset($data['token']) ? trim($data['token']) : '';
        $password = isset($data['password']) ? $data['password'] : '';
        $confirm_password = isset($data['confirm_password']) ? $data['confirm_password'] : '';

        if (!$token) {
            http_response_code(422);
            echo json_encode(["erro" => "Token não informado"]);
            exit;
        }

        if (strlen($password) < 8) {
            http_response_code(422);
            echo json_encode(["erro" => "Senha deve ter no mínimo 8 caracteres"]);
            exit;
        }

        if ($password !== $confirm_password) {
            http_response_code(422);
            echo json_encode(["erro" => "As senhas não coincidem"]);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT id FROM usuarios
            WHERE reset_token = :token
            AND reset_token_expira > NOW()
            LIMIT 1
        ");

        $stmt->bindParam(":token", $token, PDO::PARAM_STR);
        $stmt->execute();

        $usuario = $stmt->fetch();

        if (!$usuario) {
            http_response_code(400);
            echo json_encode(["erro" => "Link inválido ou expirado"]);
            exit;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare("
            UPDATE usuarios
            SET password = :password,
                reset_token = NULL,
                reset_token_expira = NULL
            WHERE id = :id
        ");

        $stmt->bindParam(":password", $hash, PDO::PARAM_STR);
        $stmt->bindParam(":id", $usuario['id'], PDO::PARAM_INT);
        $stmt->execute();

        echo json_encode([
            "sucesso" => true,
            "mensagem" => "Senha redefinida com sucesso."
        ]);
        exit;
    }

    if ($action === "login_google") {

        if (!isset($data['token'])) {
            echo json_encode([
                "success" => false,
                "message" => "Token não enviado"
            ]);
            exit;
        }

        $auth = new Auth($pdo);

        $result = $auth->loginGoogle($data['token']);

        if ($result['sucesso'] ?? false) {
            AcessoUsuario::registrar($pdo, (int) $result['user_id']);
        }

        echo json_encode($result);
        exit;
    }

    http_response_code(400);
    echo json_encode(["erro" => "Ação inválida"]);
    exit;

} catch (Throwable $e) {

    error_log("[auth] erro inesperado: " . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        "erro" => "Erro no servidor",
    ]);

    exit;
}