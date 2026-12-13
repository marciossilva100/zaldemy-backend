<?php
declare(strict_types=1);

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

header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once '../server.php';
require_once 'authMiddleware.php';
require_once '../model/TraducaoReversaOpenAI.php';
require_once '../model/Categorias.php';
require_once '../model/RotacaoFrasesIA.php';
require_once '../model/PlanoLimitado.php';
require_once '../model/Nivel.php';
require_once __DIR__ . '/../api/OpenAiChat.php';
require_once __DIR__ . '/../api/OpenAiTranscribe.php';
require_once 'moderation.php';
require_once __DIR__ . '/../dotenv.php';

carregarEnv(__DIR__ . '/../.env');

class TraducaoReversaController
{
    // Mesmo limite/motivo de DailyQuestionController - manda tudo cadastrado
    // gastaria tokens à toa pra quem tem centenas de frases. Reduzido de 50
    // pra 10 pelo mesmo motivo de lá (ver comentário equivalente em
    // DailyQuestionController::MAX_FRASES_PROMPT): com 50, categorias com
    // até 50 frases elegíveis (a maioria) sempre mandavam a lista inteira e
    // sem mudar pra IA.
    const MAX_FRASES_PROMPT = 10;

    // Piso mínimo de frases garantidas por categoria elegível no pool
    // enviado pra IA - ver balancearPorCategoria() abaixo.
    const MINIMO_GARANTIDO_POR_CATEGORIA = 2;

    // Máximo de categorias que o aluno pode escolher à mão como assunto do
    // texto. Antes ficava em 1 (misturar categorias no mesmo texto gerava
    // textos sem coesão/concordância, sem assunto único de verdade) - agora
    // permite escolher várias, mas cada texto gerado usa só 1 delas por vez
    // (sorteada em getUserPhrases a cada geração, nunca mistura dentro do
    // mesmo texto) - a variedade vem de qual categoria é sorteada a cada
    // vez, não de misturar frases de categorias diferentes num texto só.
    // Não vale pra FraseDoDia (só 1 geração por dia, sem sentido sortear
    // categoria a cada "geração").
    const MAX_CATEGORIAS_ESCOLHA_MANUAL = 5;

    private $pdo;
    private $chat;
    private $chatGeracao;
    private $transcribe;

    // Mesmo padrão de DailyQuestionController::$categoriaUsadaId - ver
    // comentário lá.
    private ?int $categoriaUsadaId = null;

    public function __construct(PDO $pdo, string $apiKey)
    {
        $this->pdo = $pdo;
        // gpt-5-mini pros dois passos (geração E avaliação) - diferente de
        // Perguntas (nano só corrige). Testado direto na API: nano errava
        // consistentemente paráfrases válidas com negação dupla ("sempre
        // levo X" -> "nunca viajo sem X"), marcando como sentido errado
        // mesmo com instrução explícita no prompt; mini acerta esse caso.
        $this->chat = new OpenAiChat($apiKey, OpenAiChat::MODELO_GERACAO);
        $this->chatGeracao = new OpenAiChat($apiKey, OpenAiChat::MODELO_GERACAO);
        $this->transcribe = new OpenAiTranscribe($apiKey);
    }

    /* ===============================
       SKIP
    =============================== */
    public function skip()
    {
        try {
            $user_id = $this->getUserId();

            $sql = "UPDATE traducao_reversa_ia
                    SET status_id = 1
                    WHERE user_id = :user_id AND status_id = 0
                    ORDER BY id DESC LIMIT 1";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':user_id' => $user_id]);

            $this->json(['success' => true]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    /* ===============================
       NÃO SEI
    =============================== */
    public function naoSei()
    {
        try {
            $user_id = $this->getUserId();
            $id = (int) ($_POST['id'] ?? 0);

            if (!$id) {
                throw new Exception('id obrigatório.');
            }

            $resultado = TraducaoReversaOpenAI::naoSei($this->pdo, $id, $user_id);

            if ($resultado['success']) {
                PlanoLimitado::verificarEDowngradear($this->pdo, $user_id, $this->getPlano());
            }

            $this->json($resultado);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    /* ===============================
       GET → OBTER TEXTO
    =============================== */
    public function verificarAcessoRoute()
    {
        try {
            $user_id = $this->getUserId();
            $bloqueio = TraducaoReversaOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());
            $this->json(["acesso" => $bloqueio === null]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    // Lista só as categorias DE VERDADE elegíveis (id_treino >= 2, mesmo
    // critério de getUserPhrases) pro seletor de categoria do aluno. Sem
    // exigência de tamanho mínimo de frase - tinha um filtro de "pelo
    // menos 3 palavras" aqui que a busca que gera de verdade nunca teve,
    // então uma categoria só com frases curtas (ex: conectivos como
    // "however"/"instead"/"although") tinha conteúdo perfeitamente
    // elegível pra gerar, mas nunca aparecia pra escolher.
    public function listarCategoriasRoute()
    {
        try {
            $user_id = $this->getUserId();

            $sql = "SELECT f.categoria_id, c.categoria, COUNT(*) as total
                    FROM frases f
                    INNER JOIN idioma_referencia ir
                        ON ir.idioma_nativo = f.idioma_nativo
                        AND ir.idioma_aprender = f.idioma_aprendendo
                        AND ir.id_user = :user_id
                    LEFT JOIN categorias c ON c.id = f.categoria_id
                    WHERE f.usuario_id = :user_id
                    AND f.texto_nativo IS NOT NULL
                    AND TRIM(f.texto_nativo) <> ''
                    AND f.status_id > 0
                    AND f.id_treino >= 2
                    GROUP BY f.categoria_id, c.categoria
                    ORDER BY c.categoria ASC";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':user_id' => $user_id]);

            $this->json(['success' => true, 'categorias' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    // Tela de escolha de categoria só aparece 1x por dia - ver
    // TraducaoReversaOpenAI::precisaEscolherCategoria.
    public function precisaEscolherCategoriaRoute()
    {
        try {
            $user_id = $this->getUserId();
            $precisa = TraducaoReversaOpenAI::precisaEscolherCategoria($this->pdo, $user_id, $this->getPlano());
            $this->json(['success' => true, 'precisa_escolher' => $precisa]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    public function getTexto()
    {
        try {
            $user_id = $this->getUserId();

            $bloqueio = TraducaoReversaOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

            if ($bloqueio !== null) {
                $this->json($bloqueio);
                return;
            }

            // category_ids opcional (até 2, separadas por vírgula) - via
            // querystring porque essa rota é GET. Pedido do aluno pra
            // escolher o assunto do texto em vez de deixar sempre por
            // conta do sorteio automático.
            $categoriaIdsRequisicao = null;
            if (!empty($_GET['category_ids'])) {
                $categoriaIdsRequisicao = array_filter(array_map('intval', explode(',', $_GET['category_ids'])));
                $categoriaIdsRequisicao = !empty($categoriaIdsRequisicao) ? array_values($categoriaIdsRequisicao) : null;
            }

            // Precisa ser com o valor CRU da requisição (antes do fallback
            // logo abaixo, que reusaria a categoria da própria pendente e
            // nunca detectaria diferença nenhuma) - aluno reabriu a tela e
            // escolheu categoria(s) diferente(s) do texto pendente de hoje
            // que nunca respondeu (ver comentário no model). Abandonar
            // conta como "pular", então reconfere o limite diário antes de
            // gerar o próximo, pra não ultrapassar o teto.
            if (TraducaoReversaOpenAI::abandonarPendenteSeCategoriaDiferente($this->pdo, $user_id, $categoriaIdsRequisicao)) {
                $bloqueio = TraducaoReversaOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

                if ($bloqueio !== null) {
                    $this->json($bloqueio);
                    return;
                }
            }

            // Sem category_ids na requisição - reusa a escolha de HOJE em vez
            // de cair pro sorteio automático entre todas as categorias (ver
            // comentário em TraducaoReversaOpenAI::obterCategoriaEscolhidaHoje).
            $categoriaIds = $categoriaIdsRequisicao;
            if ($categoriaIds === null) {
                $categoriaIds = TraducaoReversaOpenAI::obterCategoriaEscolhidaHoje($this->pdo, $user_id);
            }

            $phrases = $this->getUserPhrases($user_id, $categoriaIds);
            $idiomaNativo = $this->getIdiomaNativo($user_id);
            $idiomaAprendendo = $this->getIdiomaAprendendo($user_id);
            $nivel = TraducaoReversaOpenAI::getNivelNome($this->pdo, $user_id);

            $resultado = TraducaoReversaOpenAI::obterTexto($this->pdo, $this->chatGeracao, $user_id, $phrases, $idiomaNativo, $idiomaAprendendo, $nivel, $categoriaIds, $this->getPlano());

            if ($resultado['success']) {
                $resultado['idioma_alvo'] = $idiomaAprendendo;
                // Front usa isso pra decidir se mostra a dica opcional
                // (palavras do gabarito embaralhadas) antes do aluno responder.
                $resultado['nivel_iniciante'] = mb_stripos($nivel, 'iniciante') !== false;

                $plano = $this->getPlano();

                if ($plano === 1) {
                    $resultado['numero'] = TraducaoReversaOpenAI::contarHoje($this->pdo, $user_id) + 1;
                    $resultado['total'] = TraducaoReversaOpenAI::LIMITE_DIARIO_PREMIUM;
                } else {
                    $resultado['numero'] = TraducaoReversaOpenAI::contarHoje($this->pdo, $user_id) + 1;
                    $resultado['total'] = TraducaoReversaOpenAI::LIMITE_DIARIO_LIMITADO;
                }

                // Categoria que de fato alimentou o pool deste texto (ver
                // comentário em DailyQuestionController::$categoriaUsadaId) -
                // null no modo automático (sem escolha, mistura várias
                // categorias elegíveis). Front mostra isso no topo da tela
                // quando vier preenchido.
                if ($this->categoriaUsadaId !== null) {
                    $resultado['categoria_usada_nome'] = Categorias::obterNome($this->pdo, $this->categoriaUsadaId, $user_id);
                }
            }

            $this->json($resultado);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    /* ===============================
       POST → RESPONDER (áudio, multipart)
    =============================== */
    public function responderAudio()
    {
        try {
            $user_id = $this->getUserId();

            $bloqueio = TraducaoReversaOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

            if ($bloqueio !== null) {
                $this->json($bloqueio);
                return;
            }

            $id = (int) ($_POST['id'] ?? 0);

            if (!$id) {
                throw new Exception('id obrigatório.');
            }

            if (empty($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('Áudio obrigatório.');
            }

            $resultado = TraducaoReversaOpenAI::responder(
                $this->pdo,
                $this->chat,
                $this->transcribe,
                $user_id,
                $id,
                $_FILES['audio']['tmp_name'],
                $_FILES['audio']['type'] ?: 'audio/webm',
                $this->getIdiomaNativo($user_id),
                $this->getIdiomaAprendendo($user_id)
            );

            if ($resultado['success'] && !($resultado['pode_tentar_novamente'] ?? false)) {
                PlanoLimitado::verificarEDowngradear($this->pdo, $user_id, $this->getPlano());
            }

            $this->json($resultado);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    /* ===============================
       POST → RESPONDER (texto digitado)
    =============================== */
    public function responderTexto()
    {
        try {
            $user_id = $this->getUserId();

            $bloqueio = TraducaoReversaOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

            if ($bloqueio !== null) {
                $this->json($bloqueio);
                return;
            }

            $id = (int) ($_POST['id'] ?? 0);
            $respostaTexto = (string) ($_POST['resposta'] ?? '');

            if (!$id) {
                throw new Exception('id obrigatório.');
            }

            $resultado = TraducaoReversaOpenAI::responderTexto(
                $this->pdo,
                $this->chat,
                $user_id,
                $id,
                $respostaTexto,
                $this->getIdiomaNativo($user_id),
                $this->getIdiomaAprendendo($user_id)
            );

            if ($resultado['success'] && !($resultado['pode_tentar_novamente'] ?? false)) {
                PlanoLimitado::verificarEDowngradear($this->pdo, $user_id, $this->getPlano());
            }

            $this->json($resultado);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    /* ===============================
       GET → HISTÓRICO DE RESPOSTAS
    =============================== */
    public function getHistorico()
    {
        try {
            $user_id = $this->getUserId();

            // Mesmo raciocínio de DailyQuestionController::getHistorico() -
            // status_id=1 sem nota é um texto pulado ou que esgotou tentativas
            // sem nunca ter sido avaliado, não deve sumir do histórico.
            $sql = "SELECT texto_nativo, resposta, nota, feedback, texto_traduzido_gabarito, data_criacao
                    FROM traducao_reversa_ia
                    WHERE user_id = :user_id AND status_id = 1
                    ORDER BY id DESC
                    LIMIT 30";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':user_id' => $user_id]);

            $this->json([
                'success' => true,
                'historico' => $stmt->fetchAll(PDO::FETCH_ASSOC)
            ]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    // Só frases do par de idioma ATUAL do usuário - mesmo filtro de
    // DailyQuestionController::getUserPhrases. SEM fallback relaxado
    // (diferente de Perguntas/Frase do Dia): o conteúdo tem que vir de
    // frases com id_treino >= 2 sempre, senão cai em conteúdo_insuficiente -
    // pedido explícito do usuário.
    // A 1ª tentativa de corrigir isso (janela global maior, LIMIT 300) não
    // bastava: ORDER BY id_treino DESC é aplicado ANTES do LIMIT pra tabela
    // INTEIRA, não por categoria - se uma única categoria já tem, sozinha,
    // mais itens no nível mais alto (id_treino=4) do que o tamanho da
    // janela (caso real de produção: 1 categoria com 451 frases id_treino=4,
    // outras 5 categorias em id_treino=2/3 com só 1-15 frases cada), a
    // janela inteira é preenchida só por ela ANTES de qualquer categoria
    // menor ter chance de entrar - não importa quão maior a janela seja.
    // Corrigido de vez com ROW_NUMBER() OVER (PARTITION BY categoria_id...):
    // cada categoria é rankeada (por RAND()) DENTRO DE SI MESMA, então o
    // corte por rn <= N garante até N candidatos de CADA categoria elegível,
    // não da tabela inteira - nenhuma categoria consegue mais "roubar o
    // espaço" de outra na hora de montar os candidatos. Era "id_treino DESC,
    // RAND()" - trocado pra RAND() puro junto da redução de MAX_FRASES_PROMPT
    // (mesmo motivo de DailyQuestionController: a prioridade fazia as mesmas
    // frases do estágio mais alto sempre encherem as N vagas sozinhas).
    // $categoriaIds: null = comportamento padrão (sorteia entre as categorias
    // elegíveis, ver balancearPorCategoria). Quando informado (o aluno
    // escolheu categoria(s) à mão), restringe a busca a elas - mas se forem
    // VÁRIAS, cada texto usa só 1 delas por vez (nunca mistura frases de
    // categorias diferentes num texto só). "qual" delas usar é sorteado,
    // mas TENTANDO CADA UMA em ordem embaralhada até achar uma com conteúdo
    // suficiente - antes, sorteava 1 única vez e desistia
    // (conteúdo_insuficiente) se essa viesse curta, mesmo com outra
    // categoria escolhida cheia de frases disponível (mesmo bug real de
    // DailyQuestionController::getUserPhrases, user_id=193 - ver comentário
    // lá, confirmado simulando contra backup de produção
    // zaldemyBKpv2-20261204.sql). $categoriaIds continua com o conjunto
    // INTEIRO pro resto do fluxo (resposta ao front, categoria_ids_escolhidos
    // salvo no banco, comparação de "mudou de categoria") - só o pool de
    // frases desta chamada usa a categoria efetivamente escolhida.
    private function getUserPhrases($user_id, ?array $categoriaIds = null)
    {
        $categoriaIds = !empty($categoriaIds) ? array_slice(array_map('intval', $categoriaIds), 0, self::MAX_CATEGORIAS_ESCOLHA_MANUAL) : null;

        if ($categoriaIds === null || count($categoriaIds) <= 1) {
            $this->categoriaUsadaId = $categoriaIds[0] ?? null;
            return $this->buscarFrasesPorCategoria($user_id, $categoriaIds);
        }

        $candidatas = $categoriaIds;
        shuffle($candidatas);

        $ultimoResultado = [];
        foreach ($candidatas as $categoriaId) {
            $ultimoResultado = $this->buscarFrasesPorCategoria($user_id, [$categoriaId]);
            if (count($ultimoResultado) >= 3) {
                $this->categoriaUsadaId = $categoriaId;
                return $ultimoResultado;
            }
        }

        // Nenhuma categoria escolhida tinha conteúdo suficiente sozinha -
        // conteúdo insuficiente de verdade dessa vez, não só azar no sorteio.
        $this->categoriaUsadaId = end($candidatas) ?: null;
        return $ultimoResultado;
    }

    // $categoriaParaPool: null = sorteia entre todas as categorias elegíveis
    // (balancearPorCategoria); 1 categoria = restringe a busca a ela só.
    private function buscarFrasesPorCategoria($user_id, ?array $categoriaParaPool)
    {
        $filtroCategoria = $categoriaParaPool !== null
            ? " AND f.categoria_id IN (" . implode(',', $categoriaParaPool) . ")"
            : "";

        $sql = "SELECT categoria_id, texto_nativo FROM (
                    SELECT f.categoria_id, f.texto_nativo,
                        ROW_NUMBER() OVER (
                            PARTITION BY f.categoria_id
                            ORDER BY RAND()
                        ) AS rn
                    FROM frases f
                    INNER JOIN idioma_referencia ir
                        ON ir.idioma_nativo = f.idioma_nativo
                        AND ir.idioma_aprender = f.idioma_aprendendo
                        AND ir.id_user = :user_id
                    WHERE f.texto_nativo IS NOT NULL
                    AND f.usuario_id = :user_id
                    AND TRIM(f.texto_nativo) <> ''
                    AND f.status_id > 0
                    AND f.id_treino >= 2"
                    . $filtroCategoria . "
                ) candidatos
                WHERE rn <= " . self::MAX_FRASES_PROMPT;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Afasta do pool as frases usadas como fonte nas últimas gerações
        // (dos 3 treinos de IA, ver RotacaoFrasesIA) - sem isso, frases de
        // categorias pequenas cabem quase sempre no sorteio de 50 e a IA
        // repete a mesma frase "fácil" toda vez que ela está disponível
        // (confirmado com dados reais: 1 frase em 40% de 50 gerações). Só
        // filtra se sobrar pelo menos 3 depois - com pouco vocabulário, é
        // melhor repetir do que gerar sem matéria-prima nenhuma.
        $excluir = array_flip(RotacaoFrasesIA::textosParaExcluir($this->pdo, $user_id));
        $semRecentes = array_values(array_filter(
            $linhas,
            fn($linha) => !isset($excluir[$linha['texto_nativo']])
        ));
        if (count($semRecentes) >= 3) {
            $linhas = $semRecentes;
        }

        if ($categoriaParaPool !== null) {
            return $this->dividirIgualmenteEntreCategorias($linhas, $categoriaParaPool);
        }

        return $this->balancearPorCategoria($linhas);
    }

    // Categoria(s) escolhida(s) à mão pelo aluno: divide o pool IGUALMENTE
    // entre elas, sem deixar a maior afogar a menor - mesma lógica testada
    // e corrigida em FraseDoDia::dividirIgualmenteEntreCategorias.
    private function dividirIgualmenteEntreCategorias(array $linhas, array $categoriaIds): array
    {
        $porCategoria = [];
        foreach ($linhas as $linha) {
            $porCategoria[$linha['categoria_id']][] = $linha['texto_nativo'];
        }

        $categoriasComConteudo = array_filter($categoriaIds, fn($id) => !empty($porCategoria[$id]));
        if (empty($categoriasComConteudo)) {
            return [];
        }

        $cota = (int) ceil(self::MAX_FRASES_PROMPT / count($categoriasComConteudo));
        $selecionadas = [];

        foreach ($categoriasComConteudo as $categoriaId) {
            $frasesCategoria = $porCategoria[$categoriaId];
            shuffle($frasesCategoria);
            $selecionadas = array_merge($selecionadas, array_slice($frasesCategoria, 0, $cota));
        }

        shuffle($selecionadas);
        return $selecionadas;
    }

    // Round-robin puro (testado antes) dava peso IGUAL pra toda categoria,
    // não importa o tamanho - uma categoria de 5 frases valia o mesmo que
    // uma de 455. Feedback do usuário: se uma categoria tem mais frases
    // estudadas, é natural/esperado que ela contribua mais - o problema
    // era só nenhuma categoria ficar em ZERO, não o volume ser desigual.
    // Por isso: reserva um piso mínimo (MINIMO_GARANTIDO_POR_CATEGORIA) de
    // cada categoria elegível pra garantir que nenhuma some, e preenche o
    // resto por sorteio livre entre TODAS as frases restantes - aí sim a
    // categoria maior naturalmente contribui mais, proporcional ao volume
    // real dela. Categorias são embaralhadas antes de reservar o piso, e a
    // reserva só é aplicada se ainda couber no limite total - protege
    // contra o caso de muitas categorias pequenas (ex: dezenas de
    // categorias de teste) tomando o pool inteiro só na garantia mínima.
    private function balancearPorCategoria(array $linhas): array
    {
        $porCategoria = [];
        foreach ($linhas as $linha) {
            $porCategoria[$linha['categoria_id']][] = $linha['texto_nativo'];
        }

        $idsCategorias = array_keys($porCategoria);
        shuffle($idsCategorias);

        $reservadas = [];
        $restante = [];

        foreach ($idsCategorias as $categoriaId) {
            $frasesCategoria = $porCategoria[$categoriaId];
            shuffle($frasesCategoria);
            $corte = min(count($frasesCategoria), self::MINIMO_GARANTIDO_POR_CATEGORIA);

            if (count($reservadas) + $corte <= self::MAX_FRASES_PROMPT) {
                $reservadas = array_merge($reservadas, array_slice($frasesCategoria, 0, $corte));
                $restante = array_merge($restante, array_slice($frasesCategoria, $corte));
            } else {
                $restante = array_merge($restante, $frasesCategoria);
            }
        }

        shuffle($restante);
        $selecionadas = $reservadas;
        $faltam = self::MAX_FRASES_PROMPT - count($selecionadas);

        if ($faltam > 0) {
            $selecionadas = array_merge($selecionadas, array_slice($restante, 0, $faltam));
        }

        return array_slice($selecionadas, 0, self::MAX_FRASES_PROMPT);
    }

    private function getIdiomaAprendendo($user_id): string
    {
        $sql = "SELECT i.idioma
                FROM idioma_referencia ir
                JOIN idiomas i ON i.id = ir.idioma_aprender
                WHERE ir.id_user = :user_id
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $idioma = $stmt->fetch(PDO::FETCH_ASSOC)['idioma'] ?? null;

        return $idioma ?: 'inglês';
    }

    private function getIdiomaNativo($user_id): string
    {
        $sql = "SELECT i.idioma
                FROM idioma_referencia ir
                JOIN idiomas i ON i.id = ir.idioma_nativo
                WHERE ir.id_user = :user_id
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $idioma = $stmt->fetch(PDO::FETCH_ASSOC)['idioma'] ?? null;

        return $idioma ?: 'português';
    }

    private function getUserId()
    {
        global $user_id;

        if (!isset($user_id)) {
            throw new Exception('Usuário não autenticado.');
        }

        return (int) $user_id;
    }

    private function getPlano()
    {
        global $user;

        return (int) ($user['plano'] ?? 0);
    }

    private function json(array $data)
    {
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function error(Exception $e)
    {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);

        exit;
    }
}

/* ===============================
   ROTA
=============================== */

try {
    if (!isset($_ENV['OPEN_AI'])) {
        throw new Exception('API KEY não configurada.');
    }

    $controller = new TraducaoReversaController($pdo, $_ENV['OPEN_AI']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (($_GET['action'] ?? null) === 'historico') {
            $controller->getHistorico();
        } elseif (($_GET['action'] ?? null) === 'verificar_acesso') {
            $controller->verificarAcessoRoute();
        } elseif (($_GET['action'] ?? null) === 'listar_categorias') {
            $controller->listarCategoriasRoute();
        } elseif (($_GET['action'] ?? null) === 'precisa_escolher_categoria') {
            $controller->precisaEscolherCategoriaRoute();
        } else {
            $controller->getTexto();
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? null;

        if ($action === 'skip') {
            $controller->skip();
        } elseif ($action === 'nao_sei') {
            $controller->naoSei();
        } elseif ($action === 'responder_texto') {
            $controller->responderTexto();
        } else {
            $controller->responderAudio();
        }
    }

} catch (Exception $e) {
    // Nunca devolve $e->getMessage() pro cliente - ver comentário
    // equivalente em controller/fraseDoDia.php (mesmo bug real reportado).
    error_log("[traducao-reversa] erro inesperado: " . $e->getMessage() . " em " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);

    echo json_encode([
        'success' => false,
    ]);
}
