<?php
$allowedOrigins = [
    "http://localhost:5173",
    "https://zaldemy.com",
    "https://www.zaldemy.com",
    "https://www.hml.zaldemy.com",
    "https://hml.zaldemy.com",
    "https://memly-jijk.vercel.app",
    "https://localhost", // app nativo Android/iOS via Capacitor
    "capacitor://localhost" // WKWebView do Capacitor no iOS
];

if (isset($_SERVER['HTTP_ORIGIN']) && in_array($_SERVER['HTTP_ORIGIN'], $allowedOrigins)) {
    header("Access-Control-Allow-Origin: " . $_SERVER['HTTP_ORIGIN']);
}

header('Content-Type: application/json');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once '../server.php';
require_once 'authMiddleware.php';
require_once '../model/Categorias.php';
require_once '../model/Configuracoes.php';
require_once 'moderation.php';


// lê JSON do body
$input = json_decode(file_get_contents('php://input'), true);

// action vem do POST JSON
$action = $input['action'] ?? null;

// Limite de categorias (próprias + importadas somadas) por plano - premium (1)
// não tem limite; free (2) e limitado (3) ficam no mesmo teto. Reduzido de 5
// pra 2 porque agora todo usuário já ganha 3 categorias de interesse no
// onboarding (tipo=3, fora dessa contagem - ver Categorias::contarCategoriasAtivas),
// então o teto efetivo de categorias visíveis continua em 5 (3 + 2).
const LIMITE_CATEGORIAS_FREE = 2;
const LIMITE_CATEGORIAS_LIMITADO = 2;

function verificarLimiteCategorias(PDO $pdo, int $user_id, int $plano): ?array
{
    if ($plano === 1) {
        return null;
    }

    $limite = $plano === 3 ? LIMITE_CATEGORIAS_LIMITADO : LIMITE_CATEGORIAS_FREE;

    if (Categorias::contarCategoriasAtivas($pdo, $user_id) >= $limite) {
        return [
            "success" => false,
            "limite_atingido" => true,
            "message" => "Você atingiu o limite de {$limite} categorias do seu plano. Vire premium para ter categorias ilimitadas."
        ];
    }

    return null;
}

try {
    if ($action === 'listar-com-quantidade') {

        $dados = Categorias::listarComQuantidade($pdo,$user_id);

        Configuracoes::setConfiguracoes($pdo,$user_id);

        echo json_encode($dados);
        exit;
    }

    if ($action === 'obter_nome') {
        $categoria_id = $input['category_id'] ?? null;

        if (!$categoria_id) {
            http_response_code(400);
            echo json_encode(["error" => "category_id obrigatório"]);
            exit;
        }

        $nome = Categorias::obterNome($pdo, (int) $categoria_id, $user_id);

        echo json_encode(["success" => $nome !== null, "categoria" => $nome]);
        exit;
    }

    // Versão em lote de obter_nome - usada quando o aluno treina várias
    // categorias de uma vez (ver Home.jsx/ModaTreino.jsx). category_id aqui
    // aceita "12" (1 categoria) ou "12,34,56" (várias), mesmo formato usado
    // nos outros endpoints desse recurso.
    if ($action === 'obter_nomes') {
        $categoria_id = $input['category_id'] ?? null;

        if (!$categoria_id) {
            http_response_code(400);
            echo json_encode(["error" => "category_id obrigatório"]);
            exit;
        }

        $categoriaIds = array_map('intval', explode(',', (string) $categoria_id));
        $nomes = Categorias::obterNomes($pdo, $categoriaIds, $user_id);

        echo json_encode(["success" => true, "categorias" => $nomes]);
        exit;
    }

    if ($action === 'listar_para_mover') {
        $categoria_id = $input['category_id'] ?? null;

        if (!$categoria_id) {
            http_response_code(400);
            echo json_encode(["error" => "category_id obrigatório"]);
            exit;
        }

        $categorias = Categorias::listarParaMover($pdo, $user_id, (int) $categoria_id);

        echo json_encode(["success" => true, "categorias" => $categorias]);
        exit;
    }

    if ($action === 'dispensar_guia_primeira_categoria') {
        Categorias::dispensarGuiaPrimeiraCategoria($pdo, $user_id);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'get_all') {
        // Pega a página da requisição (GET ou POST)
        $page = isset($_REQUEST['page']) ? (int) $_REQUEST['page'] : 1;

        // Garante que não seja menor que 1
        $page = max($page, 1);

        $dados = Categorias::getAll($pdo,$user_id, $page);

        echo json_encode($dados);
        exit;
    }

    if ($action === 'adicionar_categoria') {
        $categoria = $input['categoria'] ?? null;
        $categoria_publica = $input['categoria_publica'] ?? null;

        if (!$categoria) {
            http_response_code(400);
            echo json_encode(["error" => "categoria obrigatória"]);
            exit;
        }

        if (verificarConteudoImproprio($categoria)) {
            echo json_encode(["success" => false, "message" => "Este texto contém conteúdo impróprio."]);
            exit;
        }

        $bloqueio = verificarLimiteCategorias($pdo, $user_id, (int) ($user['plano'] ?? 0));

        if ($bloqueio !== null) {
            echo json_encode($bloqueio);
            exit;
        }

        // Agora retorna frases já com a URL do áudio
        $frases = Categorias::cadastrarCategoria($pdo,$categoria,$user_id,null,$categoria_publica);

        echo json_encode($frases);
        exit;
    }

    if ($action === 'editar_categoria') {
        $categoria_id = $input['categoria_id'] ?? null;
        $categoria = $input['categoria'] ?? null;
        $categoria_publica = $input['categoria_publica'] ?? null;
        $gerar_frase_diaria = $input['gerar_frase_diaria'] ?? null;

        if (!$categoria) {
            http_response_code(400);
            echo json_encode(["error" => "categoria obrigatória"]);
            exit;
        }

        if (verificarConteudoImproprio($categoria)) {
            echo json_encode(["success" => false, "message" => "Este texto contém conteúdo impróprio."]);
            exit;
        }

        // Agora retorna frases já com a URL do áudio
        $frases = Categorias::editarCategoria($pdo,$categoria_id,$categoria,$user_id,$categoria_publica,$gerar_frase_diaria,$user['plano']);

        echo json_encode($frases);
        exit;
    }

    // "Desativar todas" em Configurações (ver Categorias::desativarTodasFraseDiaria).
    if ($action === 'desativar_todas_frase_diaria') {
        $resultado = Categorias::desativarTodasFraseDiaria($pdo, $user_id);

        echo json_encode($resultado);
        exit;
    }

    if ($action === 'excluir_categoria') {
        $categoria_id = $input['categoria_id'] ?? null;

        if (!$categoria_id) {
            http_response_code(400);
            echo json_encode(["error" => "categoria_id obrigatória"]);
            exit;
        }

        // Agora retorna frases já com a URL do áudio
        $frases = Categorias::excluirCategoria($pdo,$categoria_id,$user_id);

        echo json_encode($frases);
        exit;
    }

    if ($action === 'adicionar_compartilhado') {

        $categoria_id = $input['category_id'] ?? null;

        if (!$categoria_id) {
            http_response_code(400);
            echo json_encode(["error" => "categoria_id obrigatória"]);
            exit;
        }

        $bloqueio = verificarLimiteCategorias($pdo, $user_id, (int) ($user['plano'] ?? 0));

        if ($bloqueio !== null) {
            echo json_encode($bloqueio);
            exit;
        }

        // Agora retorna frases já com a URL do áudio
        $categoria = Categorias::getById($pdo,$categoria_id);

        $categoria_id_usuario = Categorias::cadastrarCategoria($pdo,$categoria,$user_id,$categoria_id);

        $frases = Categorias::getAllFrases($pdo,$categoria_id);
        $response = Categorias::addFrases($pdo,$user_id, $frases,$categoria_id_usuario['id'], false, (int) $categoria_id);
       // print_r($response);


        echo json_encode($response);
        exit;
    }



    http_response_code(400);
    echo json_encode(["error" => "Action inválida"]);

 } catch (Throwable $e) {
    error_log("[categorias] erro inesperado: " . $e->getMessage() . " em " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode([
        "error" => "Erro no servidor",
    ]);
}
