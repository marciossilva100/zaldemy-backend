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
require_once '../model/DailyQuestionOpenAI.php';
require_once '../model/Categorias.php';
require_once '../model/RotacaoFrasesIA.php';
require_once '../model/PlanoLimitado.php';
require_once '../model/Nivel.php';
require_once '../model/DuvidaPerguntaIA.php';
require_once __DIR__ . '/../api/OpenAiChat.php';
require_once __DIR__ . '/../api/OpenAiTranscribe.php';
require_once 'moderation.php';
require_once __DIR__ . '/../dotenv.php';

carregarEnv(__DIR__ . '/../.env');

class DailyQuestionController
{
    // Limite de frases enviadas pro prompt da IA - mandar tudo que o usuário
    // já tem cadastrado gastaria tokens/tempo de processamento à toa,
    // principalmente pra quem tem centenas de frases. Reduzido de 50 pra 10
    // (reportado: perguntas sempre "com o mesmo sentido") - com 50, qualquer
    // categoria com até 50 frases elegíveis (a maioria) mandava SEMPRE a
    // lista inteira e sem mudar pra IA, pouco importa quantas vezes gerasse
    // de novo - só a exclusão de frases recém-usadas (RotacaoFrasesIA)
    // dava alguma variedade, e só até sobrar menos de 3 frases depois dela.
    // Com 10, a amostragem aleatória (ORDER BY RAND() abaixo, sem mais
    // prioridade de id_treino) passa a valer de verdade pra praticamente
    // toda categoria, trocando o pool a cada geração.
    const MAX_FRASES_PROMPT = 10;

    // Piso mínimo de frases garantidas por categoria elegível no pool
    // enviado pra IA - ver balancearPorCategoria() abaixo.
    const MINIMO_GARANTIDO_POR_CATEGORIA = 2;

    // Máximo de categorias que o aluno pode escolher à mão como assunto da
    // pergunta. Antes ficava em 1 (misturar categorias na mesma pergunta
    // gerava perguntas sem coesão/concordância, sem assunto único de
    // verdade) - agora permite escolher várias, mas cada pergunta gerada
    // usa só 1 delas por vez (sorteada em getUserPhrases a cada geração,
    // nunca mistura dentro da mesma pergunta) - a variedade vem de qual
    // categoria é sorteada a cada vez, não de misturar frases de categorias
    // diferentes numa pergunta só. Não vale pra FraseDoDia (só 1 geração
    // por dia, sem sentido sortear categoria a cada "geração").
    const MAX_CATEGORIAS_ESCOLHA_MANUAL = 5;

    private $pdo;
    private $chat;
    private $chatGeracao;
    private $transcribe;

    // Preenchido por dividirIgualmenteEntreCategorias() quando alguma das
    // categorias escolhidas à mão só tem frases-fonte curtas (conectivos
    // como "however"/"instead"/"although", sem tema/cena próprios) - ver
    // comentário lá. obterPergunta() usa isso pra reforçar no prompt que a
    // IA deve mesmo assim encaixar um desses conectivos na pergunta, em vez
    // de só oferecer o material e torcer pra IA escolher por conta própria
    // (confirmado com 5 gerações reais seguidas: sem esse reforço, a
    // categoria de conectivos nunca aparecia, mesmo estando no pool).
    private $conectivosObrigatorios = [];

    // Preenchido por getUserPhrases() com a categoria que de fato alimentou
    // o pool desta geração - só quando dá pra apontar UMA única categoria
    // (escolha manual de 1, ou sorteada entre várias escolhidas). No modo
    // automático (sem escolha, mistura várias categorias elegíveis) fica
    // null - não tem uma categoria só pra mostrar nesse caso. Usado em
    // getDailyQuestion() pra devolver o nome dela pro front mostrar no topo
    // da tela.
    private ?int $categoriaUsadaId = null;

    public function __construct(PDO $pdo, string $apiKey)
    {
        $this->pdo = $pdo;
        // gpt-5-mini pros dois - $this->chat (avaliar a resposta do aluno)
        // usava nano até aqui, por ser "mais simples" que compor uma pergunta
        // nova a partir de frases soltas. Só que testado direto na API (5x
        // com o mesmo texto 100% em inglês, só gramaticalmente ruim): nano
        // alegou falsamente "mistura de português"/"não está em inglês" em
        // 4 das 5 vezes (mesmo com o prompt já reforçado distinguindo erro
        // gramatical de idioma errado); mini acertou "está em inglês, mas..."
        // nas 5 de 5, com feedback bem mais específico. Mesmo motivo que já
        // levou $this->chatGeracao a usar mini (nano confunde conteúdo
        // parecido/mal formado com algo que não é).
        $this->chat = new OpenAiChat($apiKey, OpenAiChat::MODELO_GERACAO);
        $this->chatGeracao = new OpenAiChat($apiKey, OpenAiChat::MODELO_GERACAO);
        $this->transcribe = new OpenAiTranscribe($apiKey);
    }

    /* ===============================
       SKIP
    =============================== */
    public function skipDailyQuestion()
    {
        try {
            $user_id = $this->getUserId();

            $sql = "UPDATE perguntas_ia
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
       GET → OBTER PERGUNTA
    =============================== */
    // Checagem leve (sem gerar nada) pro ModalIA decidir se mostra o selo de
    // premium no botão antes mesmo do usuário clicar - mesma regra de
    // verificarAcesso, incluindo a amostra vitalícia do limitado expirada.
    public function verificarAcessoRoute()
    {
        try {
            $user_id = $this->getUserId();
            $bloqueio = DailyQuestionOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());
            $this->json(["acesso" => $bloqueio === null]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    public function getDailyQuestion()
    {
        try {
            $user_id = $this->getUserId();

            $bloqueio = DailyQuestionOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

            if ($bloqueio !== null) {
                $this->json($bloqueio);
                return;
            }

            // category_ids opcional (até 2, separadas por vírgula) - via
            // querystring porque essa rota é GET (sem corpo JSON, diferente
            // de FraseDoDia/TraducaoReversa). Pedido do aluno pra escolher o
            // assunto da pergunta em vez de deixar sempre por conta do
            // sorteio automático.
            $categoriaIdsRequisicao = null;
            if (!empty($_GET['category_ids'])) {
                $categoriaIdsRequisicao = array_filter(array_map('intval', explode(',', $_GET['category_ids'])));
                $categoriaIdsRequisicao = !empty($categoriaIdsRequisicao) ? array_values($categoriaIdsRequisicao) : null;
            }

            // Precisa ser com o valor CRU da requisição (antes do fallback
            // logo abaixo, que reusaria a categoria da própria pendente e
            // nunca detectaria diferença nenhuma) - aluno reabriu a tela e
            // escolheu categoria(s) diferente(s) da pergunta pendente de
            // hoje que nunca respondeu (ver comentário no model). Abandonar
            // conta como "pular", então reconfere o limite diário antes de
            // gerar a próxima, pra não ultrapassar o teto.
            if (DailyQuestionOpenAI::abandonarPendenteSeCategoriaDiferente($this->pdo, $user_id, $categoriaIdsRequisicao)) {
                $bloqueio = DailyQuestionOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

                if ($bloqueio !== null) {
                    $this->json($bloqueio);
                    return;
                }
            }

            // Sem category_ids na requisição - reusa a escolha de HOJE em vez
            // de cair pro sorteio automático entre todas as categorias (ver
            // comentário em DailyQuestionOpenAI::obterCategoriaEscolhidaHoje).
            $categoriaIds = $categoriaIdsRequisicao;
            if ($categoriaIds === null) {
                $categoriaIds = DailyQuestionOpenAI::obterCategoriaEscolhidaHoje($this->pdo, $user_id);
            }

            $phrases = $this->getUserPhrases($user_id, $categoriaIds);
            $idioma = $this->getIdiomaAprendendo($user_id);
            $idiomaNativo = $this->getIdiomaNativo($user_id);
            $nivel = DailyQuestionOpenAI::getNivelNome($this->pdo, $user_id);
            $plano = $this->getPlano();

            $resultado = DailyQuestionOpenAI::obterPergunta($this->pdo, $this->chatGeracao, $user_id, $phrases, $idioma, $idiomaNativo, $nivel, $categoriaIds, $this->conectivosObrigatorios, $plano);

            if ($resultado['success']) {
                // Front usa isso pra decidir se mostra a dica opcional
                // (exemplo de resposta) antes do aluno responder.
                $resultado['nivel_iniciante'] = mb_stripos($nivel, 'iniciante') !== false;

                if ($plano === 1) {
                    $resultado['numero'] = DailyQuestionOpenAI::contarHoje($this->pdo, $user_id) + 1;
                    $resultado['total'] = DailyQuestionOpenAI::LIMITE_DIARIO_PREMIUM;
                } else {
                    $resultado['numero'] = DailyQuestionOpenAI::contarHoje($this->pdo, $user_id) + 1;
                    $resultado['total'] = DailyQuestionOpenAI::LIMITE_DIARIO_LIMITADO;
                }

                // Categoria(s) ESCOLHIDA(S) (o conjunto inteiro, já resolvido
                // acima da requisição OU da escolha de hoje via
                // obterCategoriaEscolhidaHoje) - não necessariamente a única
                // usada nessa pergunta específica quando são várias (ver
                // categoria_usada_nome abaixo). O front usa isso pra manter
                // categoriasSelecionadas em dia mesmo quando não reenvia
                // category_ids (2ª+ pergunta do dia), pro botão "Vocabulário".
                $resultado['categoria_ids'] = $categoriaIds;

                // Categoria que de fato alimentou o pool desta pergunta
                // (preenchida em getUserPhrases) - null no modo automático
                // (sem escolha, mistura várias categorias elegíveis), onde
                // não existe uma categoria só pra apontar. Front mostra isso
                // no topo da tela quando vier preenchido.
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
    public function answerDailyQuestion()
    {
        try {
            $user_id = $this->getUserId();

            $bloqueio = DailyQuestionOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

            if ($bloqueio !== null) {
                $this->json($bloqueio);
                return;
            }

            $perguntaId = (int) ($_POST['question_id'] ?? 0);

            if (!$perguntaId) {
                throw new Exception('question_id obrigatório.');
            }

            if (empty($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('Áudio obrigatório.');
            }

            $resultado = DailyQuestionOpenAI::responder(
                $this->pdo,
                $this->chat,
                $this->transcribe,
                $user_id,
                $perguntaId,
                $_FILES['audio']['tmp_name'],
                $_FILES['audio']['type'] ?: 'audio/webm',
                $this->getIdiomaAprendendo($user_id),
                $this->getIdiomaNativo($user_id)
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
    public function answerDailyQuestionTexto()
    {
        try {
            $user_id = $this->getUserId();

            $bloqueio = DailyQuestionOpenAI::verificarAcesso($this->pdo, $user_id, $this->getPlano());

            if ($bloqueio !== null) {
                $this->json($bloqueio);
                return;
            }

            $perguntaId = (int) ($_POST['question_id'] ?? 0);
            $respostaTexto = (string) ($_POST['resposta'] ?? '');

            if (!$perguntaId) {
                throw new Exception('question_id obrigatório.');
            }

            $resultado = DailyQuestionOpenAI::responderTexto(
                $this->pdo,
                $this->chat,
                $user_id,
                $perguntaId,
                $respostaTexto,
                $this->getIdiomaAprendendo($user_id),
                $this->getIdiomaNativo($user_id)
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

            // status_id=1 sem nota é uma pergunta que foi gerada mas nunca
            // chegou a ter nota (pulada, ou áudio vazio/conteúdo impróprio
            // esgotando as tentativas) - antes ficava invisível no histórico,
            // como se a pergunta nunca tivesse existido. Mostra também,
            // o front trata nota null como "não respondida".
            $sql = "SELECT question, transcricao, nota, feedback, data_criacao
                    FROM perguntas_ia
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

    /* ===============================
       GET → HISTÓRICO DO CHAT DE DÚVIDA (reabrir a tela não perde o que já foi perguntado)
    =============================== */
    public function duvidaHistoricoRoute()
    {
        try {
            $user_id = $this->getUserId();
            $perguntaId = (int) ($_GET['question_id'] ?? 0);

            if (!$perguntaId) {
                throw new Exception('question_id obrigatório.');
            }

            $historico = DuvidaPerguntaIA::listarHistorico($this->pdo, $perguntaId, $user_id);
            $usadas = DuvidaPerguntaIA::contarMensagensUsuario($this->pdo, $perguntaId, $user_id);

            $this->json([
                'success' => true,
                'historico' => $historico,
                'mensagens_restantes' => DuvidaPerguntaIA::MAX_MENSAGENS_USUARIO - $usadas,
            ]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    /* ===============================
       POST → ENVIAR MENSAGEM NO CHAT DE DÚVIDA
    =============================== */
    public function duvidaEnviar()
    {
        try {
            $user_id = $this->getUserId();
            $perguntaId = (int) ($_POST['question_id'] ?? 0);
            $mensagem = (string) ($_POST['mensagem'] ?? '');

            if (!$perguntaId) {
                throw new Exception('question_id obrigatório.');
            }

            $resultado = DuvidaPerguntaIA::responder(
                $this->pdo,
                $this->chat,
                $user_id,
                $perguntaId,
                $mensagem,
                $this->getIdiomaNativo($user_id)
            );

            $this->json($resultado);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

    // Só frases do par de idioma (nativo/aprendendo) ATUAL do usuário -
    // sem esse filtro, alguém que já trocou de idioma de estudo (ou tem
    // frases de mais de um par cadastradas) tinha tudo misturado indo pra
    // IA junto, gerando pergunta sem relação nenhuma com o que está
    // estudando agora. Mesmo filtro de idioma_referencia já usado em
    // Categorias::contarCategoriasAtivas.
    // $categoriaIds: null = comportamento padrão (sorteia entre as categorias
    // elegíveis, ver balancearPorCategoria). Quando informado (o aluno
    // escolheu categoria(s) à mão), restringe a busca a elas - mas se forem
    // VÁRIAS, cada pergunta usa só 1 delas por vez (nunca mistura frases de
    // categorias diferentes numa pergunta só, pra manter coesão). "qual"
    // delas usar é sorteado, mas TENTANDO CADA UMA em ordem embaralhada até
    // achar uma com conteúdo suficiente - antes, sorteava 1 única vez e
    // desistia (conteúdo_insuficiente) se essa viesse curta, mesmo com outra
    // categoria escolhida cheia de frases disponível (bug real, user_id=193:
    // escolheu "Filmes/Séries" com 20 frases elegíveis + "Vídeos/podcasts"
    // com só 2 - 1 em cada 3 gerações falhava, sempre que o sorteio batia na
    // segunda; confirmado simulando as 2 categorias reais do usuário contra
    // backup de produção, zaldemyBKpv2-20261204.sql). $categoriaIds continua
    // com o conjunto INTEIRO pro resto do fluxo (resposta ao front,
    // categoria_ids_escolhidos salvo no banco, comparação de "mudou de
    // categoria") - só o pool de frases desta chamada usa a categoria
    // efetivamente escolhida.
    private function getUserPhrases($user_id, ?array $categoriaIds = null)
    {
        if ($categoriaIds === null || count($categoriaIds) <= 1) {
            $this->categoriaUsadaId = $categoriaIds[0] ?? null;
            return $this->buscarFrasesComFallback($user_id, $categoriaIds);
        }

        $candidatas = $categoriaIds;
        shuffle($candidatas);

        $ultimoResultado = [];
        foreach ($candidatas as $categoriaId) {
            // Zera antes de cada tentativa - sem isso, uma categoria
            // descartada por conteúdo insuficiente (mas que só tinha
            // conectivos curtos) deixava essa instrução "vazando" pra
            // categoria seguinte que efetivamente for usada.
            $this->conectivosObrigatorios = [];

            $ultimoResultado = $this->buscarFrasesComFallback($user_id, [$categoriaId]);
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

    // O gate que libera o recurso (DailyQuestionOpenAI::contarFrasesEstudadas)
    // conta pelo histórico (já alcançou id_treino>=2 alguma vez), mas essa
    // busca usa o estágio ATUAL da frase - se as frases regrediram todas
    // de volta pro estágio 1 depois de já terem liberado o recurso, essa
    // busca podia vir vazia mesmo com o gate liberado. Cai pra buscar sem
    // esse filtro (mantendo a priorização por estágio) em vez de bloquear
    // a geração por falta de frases que na verdade existem.
    private function buscarFrasesComFallback($user_id, ?array $categoriaIds): array
    {
        $phrases = $this->buscarFrasesPorEstagio($user_id, true, $categoriaIds);

        if (count($phrases) < 3) {
            $phrases = $this->buscarFrasesPorEstagio($user_id, false, $categoriaIds);
        }

        return $phrases;
    }

    // Lista só as categorias DE VERDADE elegíveis (id_treino >= 2, mesmo
    // critério da busca principal - não o filtro relaxado do fallback) pro
    // seletor de categoria do aluno. Sem exigência de tamanho mínimo de
    // frase - tinha um filtro de "pelo menos 3 palavras" aqui que
    // buscarFrasesPorEstagio() (a busca que gera de verdade) nunca teve,
    // então uma categoria só com frases curtas (ex: conectivos como
    // "however"/"instead"/"although") tinha conteúdo perfeitamente
    // elegível pra gerar, mas nunca aparecia pra escolher (reportado com
    // dado real: categoria nova, id_treino/status corretos, 0 linhas na
    // listagem por causa só dessa exigência).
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
                    AND f.texto_traduzido IS NOT NULL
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
    // DailyQuestionOpenAI::precisaEscolherCategoria.
    public function precisaEscolherCategoriaRoute()
    {
        try {
            $user_id = $this->getUserId();
            $precisa = DailyQuestionOpenAI::precisaEscolherCategoria($this->pdo, $user_id, $this->getPlano());
            $this->json(['success' => true, 'precisa_escolher' => $precisa]);
        } catch (Exception $e) {
            $this->error($e);
        }
    }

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
    // RAND()" (priorizava as frases mais bem estudadas) - trocado pra RAND()
    // puro junto da redução de MAX_FRASES_PROMPT (50->10): com a prioridade,
    // as frases do estágio mais alto quase sempre enchiam sozinhas as N
    // vagas, então praticamente as mesmas frases voltavam toda geração -
    // RAND() puro deixa qualquer frase elegível (de qualquer estágio)
    // rotacionar de verdade entre uma geração e outra.
    private function buscarFrasesPorEstagio($user_id, bool $exigirTreinoMinimo, ?array $categoriaIds = null)
    {
        $categoriaIds = !empty($categoriaIds) ? array_slice(array_map('intval', $categoriaIds), 0, self::MAX_CATEGORIAS_ESCOLHA_MANUAL) : null;
        $filtroCategoria = $categoriaIds !== null
            ? " AND f.categoria_id IN (" . implode(',', $categoriaIds) . ")"
            : "";

        $sql = "SELECT categoria_id, texto_traduzido FROM (
                    SELECT f.categoria_id, f.texto_traduzido,
                        ROW_NUMBER() OVER (
                            PARTITION BY f.categoria_id
                            ORDER BY RAND()
                        ) AS rn
                    FROM frases f
                    INNER JOIN idioma_referencia ir
                        ON ir.idioma_nativo = f.idioma_nativo
                        AND ir.idioma_aprender = f.idioma_aprendendo
                        AND ir.id_user = :user_id
                    WHERE f.texto_traduzido IS NOT NULL
                    AND f.usuario_id = :user_id
                    AND TRIM(f.texto_nativo) <> ''
                    AND f.status_id > 0"
                    . ($exigirTreinoMinimo ? " AND f.id_treino >= 2" : "")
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
        // (confirmado com dados reais: 1 frase em 36% de 50 gerações). Só
        // filtra se sobrar pelo menos 3 depois - com pouco vocabulário, é
        // melhor repetir do que gerar sem matéria-prima nenhuma.
        $excluir = array_flip(RotacaoFrasesIA::textosParaExcluir($this->pdo, $user_id));
        $semRecentes = array_values(array_filter(
            $linhas,
            fn($linha) => !isset($excluir[$linha['texto_traduzido']])
        ));
        if (count($semRecentes) >= 3) {
            $linhas = $semRecentes;
        }

        if ($categoriaIds !== null) {
            return $this->dividirIgualmenteEntreCategorias($linhas, $categoriaIds);
        }

        return $this->balancearPorCategoria($linhas);
    }

    // Categoria(s) escolhida(s) à mão pelo aluno: divide o pool IGUALMENTE
    // entre elas, sem deixar a maior afogar a menor - mesma lógica testada
    // e corrigida em FraseDoDia::dividirIgualmenteEntreCategorias (a 1ª
    // versão completava a vaga sobrando com o excedente da categoria maior,
    // voltando a desequilibrar).
    private function dividirIgualmenteEntreCategorias(array $linhas, array $categoriaIds): array
    {
        $porCategoria = [];
        foreach ($linhas as $linha) {
            $porCategoria[$linha['categoria_id']][] = $linha['texto_traduzido'];
        }

        $categoriasComConteudo = array_filter($categoriaIds, fn($id) => !empty($porCategoria[$id]));
        if (empty($categoriasComConteudo)) {
            return [];
        }

        // Categoria escolhida onde NENHUMA frase tem 3+ palavras (só
        // conectivos, sem tema/cena próprios pra virar assunto de pergunta)
        // - oferecer no pool não basta, a IA precisa ser instruída a usar
        // um desses conectivos de propósito (ver comentário na propriedade
        // $conectivosObrigatorios). Manda a lista INTEIRA (sem cortar aqui) -
        // obterPergunta() filtra os já usados recentemente antes de montar o
        // prompt; cortar pra só 5 aqui (como antes) podia descartar logo de
        // cara justo os que ainda não foram usados, se calharem de vir
        // depois na lista.
        foreach ($categoriasComConteudo as $categoriaId) {
            $temFraseComTema = false;
            foreach ($porCategoria[$categoriaId] as $frase) {
                if (str_word_count($frase) >= 3) {
                    $temFraseComTema = true;
                    break;
                }
            }
            if (!$temFraseComTema) {
                $this->conectivosObrigatorios = $porCategoria[$categoriaId];
            }
        }

        $cota = (int) ceil(self::MAX_FRASES_PROMPT / count($categoriasComConteudo));
        $selecionadas = [];

        foreach ($categoriasComConteudo as $categoriaId) {
            $selecionadas = array_merge($selecionadas, $this->selecionarComDiversidade($porCategoria[$categoriaId], $cota));
        }

        shuffle($selecionadas);
        return $selecionadas;
    }

    // Agrupa por categoria (cada uma já vem ordenada por prioridade de
    // treino, graças ao ORDER BY da query acima) e intercala 1 frase de
    // cada categoria por volta, até bater o limite final - garante que
    // nenhuma categoria domine o pool só por ter mais frases (ou frases
    // mais adiantadas no treino) que as outras.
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
            $porCategoria[$linha['categoria_id']][] = $linha['texto_traduzido'];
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

        $selecionadas = $reservadas;
        $faltam = self::MAX_FRASES_PROMPT - count($selecionadas);

        if ($faltam > 0) {
            $selecionadas = array_merge($selecionadas, $this->selecionarComDiversidade($restante, $faltam));
        }

        return array_slice($selecionadas, 0, self::MAX_FRASES_PROMPT);
    }

    // Quando uma categoria acumula muita frase que é, na prática, a MESMA
    // história/fato contado de formas diferentes (ex: várias reformulações
    // de "corrigi um bug na API e documentei a correção"), um sorteio
    // puramente aleatório tende a entregar o pool inteiro dominado por essas
    // variações - mesmo a pergunta saindo com palavras diferentes a cada
    // vez, o SENTIDO converge sempre pro mesmo fato, porque é basicamente a
    // única matéria-prima disponível (reportado como "perguntas diferentes
    // mas com mesmo sentido", confirmado com dado real: categoria com 109
    // frases, ~70 só reformulando o mesmo fato, questions geradas sempre em
    // torno dele). Isso NÃO altera o prompt nem a instrução de coerência
    // enviada à IA - só decide quais frases-fonte entram no pool, pra sobrar
    // espaço pras frases de outros assuntos da mesma categoria que ficavam
    // afogadas numericamente.
    // Comparação é só por palavras em comum (4+ letras) - não entende
    // idioma nem sentido de verdade, então duas frases sobre o mesmo fato
    // mas com vocabulário bem diferente entre si podem não ser agrupadas;
    // aceito como limite conhecido por ser simples e não ter risco de
    // quebrar nada.
    const MAX_FRASES_POR_GRUPO_SIMILAR = 3;
    const SIMILARIDADE_MINIMA_PALAVRAS = 0.35;

    private function selecionarComDiversidade(array $frases, int $quantidade): array
    {
        if (count($frases) <= $quantidade) {
            return $frases;
        }

        shuffle($frases);

        $palavrasPorFrase = array_map(fn($f) => $this->palavrasDeConteudo($f), $frases);

        $selecionadas = [];
        $indicesSelecionados = [];
        $sobra = [];

        foreach ($frases as $i => $frase) {
            if (count($selecionadas) >= $quantidade) {
                $sobra[] = $frase;
                continue;
            }

            $parecidas = 0;
            foreach ($indicesSelecionados as $j) {
                if ($this->similaridadePalavras($palavrasPorFrase[$i], $palavrasPorFrase[$j]) >= self::SIMILARIDADE_MINIMA_PALAVRAS) {
                    $parecidas++;
                }
            }

            if ($parecidas >= self::MAX_FRASES_POR_GRUPO_SIMILAR) {
                $sobra[] = $frase;
                continue;
            }

            $selecionadas[] = $frase;
            $indicesSelecionados[] = $i;
        }

        // Não tinha material distinto suficiente pra preencher a cota -
        // melhor completar repetindo tema (comportamento de hoje) do que
        // entregar um pool menor que o normal, o que reduziria a qualidade
        // da pergunta gerada por falta de matéria-prima.
        $faltam = $quantidade - count($selecionadas);
        if ($faltam > 0 && !empty($sobra)) {
            $selecionadas = array_merge($selecionadas, array_slice($sobra, 0, $faltam));
        }

        return $selecionadas;
    }

    private function palavrasDeConteudo(string $frase): array
    {
        preg_match_all('/[\p{L}\p{N}\'’]+/u', mb_strtolower(str_replace('’', "'", $frase)), $m);
        return array_values(array_unique(array_filter($m[0], fn($p) => mb_strlen($p) >= 4)));
    }

    private function similaridadePalavras(array $a, array $b): float
    {
        if (empty($a) || empty($b)) {
            return 0.0;
        }

        $comuns = count(array_intersect($a, $b));
        $menor = min(count($a), count($b));

        return $menor > 0 ? $comuns / $menor : 0.0;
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

    $controller = new DailyQuestionController($pdo, $_ENV['OPEN_AI']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (($_GET['action'] ?? null) === 'historico') {
            $controller->getHistorico();
        } elseif (($_GET['action'] ?? null) === 'verificar_acesso') {
            $controller->verificarAcessoRoute();
        } elseif (($_GET['action'] ?? null) === 'duvida_historico') {
            $controller->duvidaHistoricoRoute();
        } elseif (($_GET['action'] ?? null) === 'listar_categorias') {
            $controller->listarCategoriasRoute();
        } elseif (($_GET['action'] ?? null) === 'precisa_escolher_categoria') {
            $controller->precisaEscolherCategoriaRoute();
        } else {
            $controller->getDailyQuestion();
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? null;

        if ($action === 'skip') {
            $controller->skipDailyQuestion();
        } elseif ($action === 'responder_texto') {
            $controller->answerDailyQuestionTexto();
        } elseif ($action === 'duvida_enviar') {
            $controller->duvidaEnviar();
        } else {
            $controller->answerDailyQuestion();
        }
    }

} catch (Exception $e) {
    // Nunca devolve $e->getMessage() pro cliente - ver comentário
    // equivalente em controller/fraseDoDia.php (mesmo bug real reportado).
    error_log("[daily-question] erro inesperado: " . $e->getMessage() . " em " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);

    echo json_encode([
        'success' => false,
    ]);
}
