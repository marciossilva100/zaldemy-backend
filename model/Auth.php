<?php
date_default_timezone_set('America/Sao_Paulo');
require_once 'Categorias.php';
require_once 'Apelido.php';
require_once 'AcessoUsuario.php';
require_once 'GeoLocalizacao.php';

class Auth {

    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function getUserByToken($token) {

        $stmt = $this->pdo->prepare(
            "SELECT id, nome, email, plano
             FROM usuarios
             WHERE auth_token = :token
             LIMIT 1"
        );

        $stmt->bindParam(":token", $token);
        $stmt->execute();

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function loginGoogle($googleToken) {

        // endpoint correto para access_token
        $url = "https://www.googleapis.com/oauth2/v1/userinfo?access_token=" . urlencode($googleToken);

        // file_get_contents depende de allow_url_fopen, que muitos servidores
        // de hospedagem desabilitam por segurança - cURL é mais confiável e é
        // o padrão já usado no resto do backend pra chamadas de API externas.
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $response = curl_exec($ch);
        $curlErro = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $curlErro) {
            return [
                "sucesso" => false,
                "erro" => "Erro ao validar token: " . ($curlErro ?: "sem resposta do Google")
            ];
        }

        $google = json_decode($response);

        if ($httpCode !== 200 || !$google || !isset($google->email)) {
            $motivo = $google->error->message ?? ("HTTP " . $httpCode);
            return [
                "sucesso" => false,
                "erro" => "Token inválido: " . $motivo
            ];
        }

        $email = $google->email;
        $nome  = $google->name ?? '';
        $foto  = $google->picture ?? null;

        // verifica se usuário existe
        $stmt = $this->pdo->prepare(
            "SELECT id, step FROM usuarios WHERE email = :email LIMIT 1"
        );

        $stmt->bindParam(":email", $email);
        $stmt->execute();

        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {

            // cria usuário automaticamente - Google não fornece apelido,
            // então sempre gera um automático (editável depois em
            // Configurações > Perfil).
            $apelido = Apelido::gerarAutomatico($this->pdo);

            $stmt = $this->pdo->prepare(
                "INSERT INTO usuarios
                (nome, email, email_verified, plano, apelido)
                VALUES (:nome, :email, 1, 3, :apelido)"
            );

            $stmt->bindParam(":nome", $nome);
            $stmt->bindParam(":email", $email);
            $stmt->bindParam(":apelido", $apelido);
            $stmt->execute();

            $userId = $this->pdo->lastInsertId();

            $ipCadastro = AcessoUsuario::ipDoCliente();
            $localizacao = GeoLocalizacao::localizarIp($ipCadastro);

            $stmtLocalizacao = $this->pdo->prepare("
                UPDATE usuarios
                SET ip_cadastro = :ip, pais_cadastro = :pais, regiao_cadastro = :regiao, cidade_cadastro = :cidade
                WHERE id = :id
            ");
            $stmtLocalizacao->execute([
                ':ip' => $ipCadastro,
                ':pais' => $localizacao['pais'] ?? null,
                ':regiao' => $localizacao['regiao'] ?? null,
                ':cidade' => $localizacao['cidade'] ?? null,
                ':id' => $userId,
            ]);

            // 🔥 CRIAR REGISTRO DE IDIOMA (ESSENCIAL)
            $stmt = $this->pdo->prepare("
                INSERT INTO idioma_referencia (id_user, idioma_nativo, idioma_aprender)
                VALUES (:user, NULL, NULL)
            ");
            $stmt->bindParam(":user", $userId);
            $stmt->execute();

            enviarEmailBoasVindasGoogle($email, $nome, $google->locale ?? null);

            // Dispara aqui (cadastro em si), não só em
            // CanalAquisicao::registrarCanal (última etapa do onboarding) -
            // pedido explícito do usuário: quer ser avisado mesmo quando o
            // usuário sai no meio do onboarding e nunca chega lá (ex: ficou
            // travado, fechou o app). O canal de aquisição ainda não é
            // conhecido nesse momento, por isso vai null.
            enviarEmailNotificacaoNovoCadastro($nome, $email);

        } else {

            $userId = $user['id'];
        }

        // gerar token de sessão
        $authToken = bin2hex(random_bytes(32));

        $stmt = $this->pdo->prepare(
            "UPDATE usuarios 
            SET auth_token = :token 
            WHERE id = :id"
        );

        $stmt->bindParam(":token", $authToken);
        $stmt->bindParam(":id", $userId);
        $stmt->execute();

        return [
            "sucesso" => true,
            "token" => $authToken,
            "user_id" => $userId,
            "email" => $email,
            "nome" => $nome,
            "foto" => $foto,
            "step" => $user['step']
        ];
    }

    public function cadastrarCategoriaFrasesss($user_id){
return;
        $pdo = $this->pdo;

        // busca idioma_nativo e idioma_aprender do usuário
        $stmt = $pdo->prepare("
            SELECT idioma_nativo, idioma_aprender
            FROM idioma_referencia
            WHERE id_user = :id_user
            AND idioma_nativo > 0
            AND idioma_aprender > 0
            LIMIT 1
        ");
        $stmt->bindValue(':id_user', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        $idiomaReferencia = $stmt->fetch(PDO::FETCH_ASSOC);

        $idiomaNativo = $idiomaReferencia['idioma_nativo'] ?? null;
        $idiomaAprender = $idiomaReferencia['idioma_aprender'] ?? null;

        // busca a categoria padrão (tipo = 2) correspondente ao par de idiomas
        $stmt = $pdo->prepare("
            SELECT id, categoria
            FROM categorias
            WHERE idioma_nativo = :idioma_nativo
            AND idioma_aprendendo = :idioma_aprendendo
            AND tipo = 2
            LIMIT 1
        ");
        $stmt->bindValue(':idioma_nativo', $idiomaNativo, $idiomaNativo === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':idioma_aprendendo', $idiomaAprender, $idiomaAprender === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();

        $categoriaEncontrada = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$categoriaEncontrada) {
            return;
        }

        $categoria_id = (int) $categoriaEncontrada['id'];
        $categoria = $categoriaEncontrada['categoria'];

        $categoria_id_usuario = Categorias::cadastrarCategoria($pdo,$categoria,$user_id,$categoria_id);

        $frases = Categorias::getAllFrases($pdo,$categoria_id);
        $response = Categorias::addFrases($pdo,$user_id, $frases,$categoria_id_usuario['id']);
        return;

    }

    // Conta de referência/testes usada nesta sessão de desenvolvimento -
    // protegida contra exclusão pelo fluxo normal do app. Exclusão real,
    // se precisar, só direto no banco.
    const USER_ID_PROTEGIDO = 47;

    // Exclui (soft-delete) a conta do usuário: anonimiza dados pessoais,
    // invalida o token de sessão e marca o registro como inativo.
    public function excluirConta($user_id) {

        if ((int) $user_id === self::USER_ID_PROTEGIDO) {
            return [
                'success' => false,
                'message' => 'Esta conta não pode ser excluída.'
            ];
        }

        $emailAnonimizado = 'excluido_' . $user_id . '_' . time() . '@zaldemy.local';
        $senhaInvalida = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);

        $stmt = $this->pdo->prepare(
            "UPDATE usuarios
             SET status_id = 0,
                 auth_token = NULL,
                 email = :email,
                 nome = 'Usuário excluído',
                 password = :senha
             WHERE id = :id"
        );

        $stmt->bindValue(':email', $emailAnonimizado, PDO::PARAM_STR);
        $stmt->bindValue(':senha', $senhaInvalida, PDO::PARAM_STR);
        $stmt->bindValue(':id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        if ($stmt->rowCount() === 0) {
            return [
                'success' => false,
                'message' => 'Usuário não encontrado'
            ];
        }

        return [
            'success' => true,
            'message' => 'Conta excluída com sucesso'
        ];
    }

}