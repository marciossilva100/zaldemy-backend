<?php

// Modo de treino de IA "Tradução Reversa" - o INVERSO de Perguntas/Frase do
// Dia: a IA gera um texto curto no idioma NATIVO do usuário (baseado nas
// frases que ele já estudou de verdade) e ele traduz falando ou digitando
// pro idioma que está aprendendo. Estrutura espelha DailyQuestionOpenAI.php
// (mesmo padrão de limite diário, geração baseada em vocabulário do aluno,
// avaliação por IA tolerante a paráfrase) - ver esse arquivo pra contexto
// de decisões já testadas e validadas (ex: exceção de números/nomes
// próprios na checagem de idioma).
class TraducaoReversaOpenAI
{
    const LIMITE_DIARIO_PREMIUM = 10;
    const LIMITE_DIARIO_LIMITADO = 2;
    const MAX_TENTATIVAS_POR_TEXTO = 3;
    const MAX_TENTATIVAS_GERACAO = 5;

    // Mesmo mecanismo/mesma janela validada em DailyQuestionOpenAI
    // (JANELA_ANTI_REPETICAO_TEMA) - sem isso, a IA converge sempre na
    // mesma abertura de cena fácil de encaixar com qualquer frase-fonte
    // (reportado com dado real do usuário: textos seguidos abrindo com
    // "Na semana passada..."), do mesmo jeito que perguntas.php convergia
    // sempre no mesmo tema/conectivo antes dessa correção existir lá.
    const JANELA_ANTI_REPETICAO_ABERTURA = 10;

    // Mesma lógica de FraseDoDia/DailyQuestionOpenAI: CJK é muito mais denso
    // em significado por caractere, então usa um teto bem menor pra manter
    // a complexidade equivalente.
    // $plano (1=premium, 3=limitado) encurta o avançado pro limitado - a API
    // não-oficial do Google TTS (fallback quando a cota de voz natural,
    // ilimitada só pro premium nesse treino, acaba) rejeita texto acima de
    // ~200 caracteres (confirmado direto: 169 funciona, 207 retorna erro
    // 400). Sem isso, o áudio do gabarito (só ele toca som, só depois do
    // "Não sei" - o texto nativo nunca tem botão de ouvir) falhava em
    // silêncio pro limitado no avançado. Iniciante/intermediário já ficam
    // abaixo desse teto em qualquer plano.
    private static function limiteCaracteresPara(string $idiomaNome, ?string $nivelNome = null, int $plano = 1): int
    {
        $cjk = ['chin', 'japon', 'corean'];
        $ehCjk = false;

        foreach ($cjk as $termo) {
            if (mb_stripos($idiomaNome, $termo) !== false) {
                $ehCjk = true;
                break;
            }
        }

        $ehIniciante = $nivelNome !== null && mb_stripos($nivelNome, 'iniciante') !== false;

        // Reduzido de 100/40 - mesmo motivo de DailyQuestionOpenAI::limiteCaracteresPara
        // (reportado como "muito grande" pro iniciante de verdade, A1/A2).
        if ($ehIniciante) {
            return $ehCjk ? 18 : 55;
        }

        // Intermediário tinha o MESMO limite do avançado (220/90) - mesmo
        // ajuste feito em DailyQuestionOpenAI::limiteCaracteresPara, pelo
        // mesmo motivo (reportado como texto "muito grande" pra esse nível).
        $ehIntermediario = $nivelNome !== null && mb_stripos($nivelNome, 'intermedi') !== false;

        if ($ehIntermediario) {
            return $ehCjk ? 65 : 160;
        }

        if ($plano === 3 && !$ehCjk) {
            return 180;
        }
        return $ehCjk ? 90 : 220;
    }

    private static function limiteTraducaoPara(string $idiomaNome, ?string $nivelNome = null, int $plano = 1): int
    {
        $limite = (int) round(self::limiteCaracteresPara($idiomaNome, $nivelNome, $plano) * 1.3);

        // O ×1.3 sozinho ainda estourava os ~200 caracteres do Google pro
        // limitado no intermediário (160 × 1.3 = 208) - limiteCaracteresPara
        // só aplica o teto do limitado no ramo "avançado" (default), não no
        // intermediário, que tem seu próprio valor fixo. Trava o resultado
        // FINAL aqui em vez de espalhar a checagem de plano em cada ramo de
        // nível - cobre qualquer combinação.
        if ($plano === 3 && mb_stripos($idiomaNome, 'chin') === false && mb_stripos($idiomaNome, 'japon') === false && mb_stripos($idiomaNome, 'corean') === false) {
            $limite = min($limite, 180);
        }

        return $limite;
    }

    public static function contarHoje(PDO $pdo, int $user_id): int
    {
        $sql = "SELECT COUNT(*) as total FROM traducao_reversa_ia
                WHERE user_id = :user_id AND status_id = 1
                  AND DATE(data_criacao) = CURDATE()";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    }

    public static function verificarAcesso(PDO $pdo, int $user_id, int $plano): ?array
    {
        if ($plano === 1) {
            if (self::contarHoje($pdo, $user_id) >= self::LIMITE_DIARIO_PREMIUM) {
                return ["success" => false, "limite_atingido" => true, "message" => "Você já traduziu " . self::LIMITE_DIARIO_PREMIUM . " textos hoje. Volte amanhã!"];
            }
            // Mesmo gate de contarFrasesEstudadas() aplicado lá embaixo em
            // obterTexto() - sem repetir aqui, o selo "disponível hoje"
            // (Home/ModalIA) aparecia mesmo sem nenhuma frase estudada no
            // par de idioma atual (ex: acabou de trocar o idioma nativo),
            // só pra bloquear depois que o aluno já tinha entrado na tela.
            if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
                return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear a Tradução Reversa com IA."];
            }
            return null;
        }

        if ($plano === 3) {
            if (self::contarHoje($pdo, $user_id) >= self::LIMITE_DIARIO_LIMITADO) {
                return ["success" => false, "limite_atingido" => true, "message" => "Você já traduziu " . self::LIMITE_DIARIO_LIMITADO . " texto" . (self::LIMITE_DIARIO_LIMITADO > 1 ? "s" : "") . " hoje. Volte amanhã ou vire premium para mais traduções por dia."];
            }
            if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
                return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear a Tradução Reversa com IA."];
            }
            return null;
        }

        return ["success" => false, "premium_necessario" => true, "message" => "Tradução Reversa por IA é um recurso exclusivo do plano Premium."];
    }

    // O seletor de categoria aparece toda vez que o aluno entra na tela (não
    // só 1x por dia) - pedido explícito do usuário pra poder trocar de
    // assunto a qualquer momento, não só "no treino do dia seguinte". Só não
    // mostra quando o acesso já está bloqueado (premium necessário ou limite
    // diário atingido) - nesse caso o seletor não teria pra onde ir mesmo.
    // Reescolher um texto ainda pendente (não respondido) de uma categoria
    // diferente da nova escolha abandona ele (ver
    // abandonarPendenteSeCategoriaDiferente, chamado pelo controller antes
    // de gerar) - do mesmo jeito que "pular" já fazia, então NÃO estoura o
    // limite diário: quem já usou todas as tentativas de hoje simplesmente
    // não consegue mais gerar (verificarAcesso acima cobre isso).
    public static function precisaEscolherCategoria(PDO $pdo, int $user_id, int $plano): bool
    {
        return self::verificarAcesso($pdo, $user_id, $plano) === null;
    }

    // Só considera pendente do PAR DE IDIOMAS ATUAL do usuário (JOIN com
    // idioma_referencia) - sem isso, trocar de idioma aprendendo no mesmo
    // dia continuava devolvendo o texto pendente antigo, gerado no idioma
    // anterior, porque a tabela não guardava qual par de idiomas gerou
    // cada linha (reportado: "treino permite acessar com frases em inglês
    // mesmo com o idioma da Home setado pra outro").
    private static function getPendente(PDO $pdo, int $user_id): ?array
    {
        $sql = "SELECT f.id, f.texto_nativo, f.texto_traduzido_gabarito, f.categoria_ids_escolhidos, DATE(f.data_criacao) = CURDATE() AS eh_de_hoje
                FROM traducao_reversa_ia f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprender
                    AND ir.id_user = :user_id
                WHERE f.user_id = :user_id AND f.status_id = 0
                ORDER BY f.id DESC LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    // Mesmo padrão de DailyQuestionOpenAI::getUltimasPerguntas - só do PAR
    // DE IDIOMAS atual do usuário, mais recentes primeiro.
    private static function getUltimosTextos(PDO $pdo, int $user_id): array
    {
        $sql = "SELECT f.texto_nativo
                FROM traducao_reversa_ia f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprender
                    AND ir.id_user = :user_id
                WHERE f.user_id = :user_id
                ORDER BY f.id DESC LIMIT " . self::JANELA_ANTI_REPETICAO_ABERTURA;
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // Chamado pelo controller antes de gerar, quando o aluno reabriu a tela
    // e escolheu categoria(s) diferente(s) do texto pendente de hoje que ele
    // nunca respondeu - sem isso, obterTexto() abaixo ignorava a escolha
    // nova e devolvia a pendente antiga de novo (bug real: "escolhe
    // categoria de novo e não muda nada"). Fecha a pendente antiga como
    // status_id=1 sem nota, mesmo efeito de "pular" (conta pro limite diário
    // - trocar de categoria não é brecha pra gerar mais que o permitido).
    // $categoriaIds null (sem escolha explícita nessa chamada) nunca
    // abandona - só some quando o aluno realmente escolheu outra coisa.
    public static function abandonarPendenteSeCategoriaDiferente(PDO $pdo, int $user_id, ?array $categoriaIds): bool
    {
        if ($categoriaIds === null) {
            return false;
        }

        $pendente = self::getPendente($pdo, $user_id);

        if (!$pendente || empty($pendente['eh_de_hoje'])) {
            return false;
        }

        $categoriaIdsPendente = !empty($pendente['categoria_ids_escolhidos'])
            ? array_map('intval', explode(',', $pendente['categoria_ids_escolhidos']))
            : [];

        $escolhaAtual = array_map('intval', $categoriaIds);
        sort($categoriaIdsPendente);
        sort($escolhaAtual);

        if ($categoriaIdsPendente === $escolhaAtual) {
            return false;
        }

        $stmt = $pdo->prepare("UPDATE traducao_reversa_ia SET status_id = 1 WHERE id = :id");
        $stmt->execute([':id' => $pendente['id']]);

        return true;
    }

    // Lembra a última categoria escolhida à mão pelo aluno HOJE, pra reusar
    // quando uma geração nova chegar SEM category_ids na requisição - mesmo
    // raciocínio/mesmo bug de DailyQuestionOpenAI::obterCategoriaEscolhidaHoje
    // (reportado com dados reais: category_ids parava de ser reenviado pelo
    // frontend numa geração seguinte, provavelmente por um app suspenso/
    // recarregado pelo SO em segundo plano, e a geração caía pro sorteio
    // automático entre todas as categorias).
    public static function obterCategoriaEscolhidaHoje(PDO $pdo, int $user_id): ?array
    {
        $sql = "SELECT f.categoria_ids_escolhidos
                FROM traducao_reversa_ia f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprender
                    AND ir.id_user = :user_id
                WHERE f.user_id = :user_id
                AND DATE(f.data_criacao) = CURDATE()
                AND f.categoria_ids_escolhidos IS NOT NULL
                ORDER BY f.id DESC LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $valor = $stmt->fetchColumn();

        if (!$valor) {
            return null;
        }

        $ids = array_filter(array_map('intval', explode(',', $valor)));
        return !empty($ids) ? array_values($ids) : null;
    }

    // Mesmo gate de Perguntas/Frase do Dia: só libera pra quem já estudou
    // pelo menos algumas frases de verdade (id_treino>=2 alguma vez,
    // cobrindo o histórico pra não travar em caso de dessincronia antiga -
    // ver comentário equivalente em DailyQuestionOpenAI.php).
    private static function contarFrasesEstudadas(PDO $pdo, int $user_id): int
    {
        $sql = "SELECT COUNT(DISTINCT f.id) as total
                FROM frases f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprendendo
                    AND ir.id_user = :user_id
                LEFT JOIN treino_data_atualizacao t
                    ON t.id_frase = f.id
                    AND t.id_treino >= 2
                WHERE f.usuario_id = :user_id
                AND f.status_id > 0
                AND (f.id_treino >= 2 OR t.id IS NOT NULL)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    }

    // Nível de proficiência do usuário NO PAR DE IDIOMA ativo agora
    // (Nivel::registrar, por par) - usado no prompt pra ajustar a
    // complexidade do texto gerado.
    public static function getNivelNome(PDO $pdo, int $user_id): string
    {
        return Nivel::obterNomeDoUsuario($pdo, $user_id);
    }

    // $phrases já vem filtrado pelo controller com f.id_treino >= 2
    // OBRIGATÓRIO (sem fallback relaxado, diferente de Perguntas/Frase do
    // Dia) - pedido explícito do usuário: o conteúdo tem que vir de frases
    // que ele já estudou de verdade, sem exceção.
    public static function obterTexto(PDO $pdo, OpenAiChat $chat, int $user_id, array $phrases, string $idiomaNativoNome, string $idiomaAprendendoNome, ?string $nivelNome = null, ?array $categoriaIds = null, int $plano = 1): array
    {
        $nivelNome = $nivelNome ?? Nivel::nomeParaPrompt(null);
        $ehIniciante = mb_stripos($nivelNome, 'iniciante') !== false;
        $pendente = self::getPendente($pdo, $user_id);

        if ($pendente && !empty($pendente['eh_de_hoje'])) {
            return [
                "success" => true,
                "id" => (int) $pendente['id'],
                "texto" => $pendente['texto_nativo'],
                // Só pro iniciante (ver dica opcional no front) - pra
                // intermediário/avançado o gabarito continua escondido até o
                // aluno clicar "Não sei" (ver handleNaoSei), senão o
                // exercício de tradução virava cópia.
                "gabarito_dica" => $ehIniciante ? $pendente['texto_traduzido_gabarito'] : null,
            ];
        }

        // Pendência abandonada de um dia anterior (usuário gerou o texto e
        // nunca respondeu nem pulou) - descarta e gera um novo em vez de
        // reaproveitar. Sem esse filtro, um texto de dias atrás "ressuscita"
        // como se fosse o de hoje, e como a data de criação dele continua
        // antiga, respondê-lo não conta pro contador diário (mesmo bug já
        // corrigido em DailyQuestionOpenAI.php, replicado aqui por engano ao
        // copiar a estrutura).
        if ($pendente) {
            $pdo->prepare("DELETE FROM traducao_reversa_ia WHERE id = :id")->execute([':id' => $pendente['id']]);
        }

        if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
            return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear a Tradução Reversa com IA."];
        }

        // Só filtra frase curta (< 3 palavras) no SORTEIO AUTOMÁTICO
        // ($categoriaIds null) - quando o aluno ESCOLHE a categoria à mão,
        // esse corte não roda: mesmo bug/mesma correção de
        // FraseDoDia::buscarFrasesPorEstagio (ver comentário lá) - uma
        // categoria só com conectivos curtos (however/instead/although)
        // ficava com ZERO frases utilizáveis mesmo sendo a escolha explícita
        // do aluno, silenciosamente.
        if ($categoriaIds === null) {
            $phrases = array_filter($phrases, fn($p) => str_word_count($p) >= 3);
            $phrases = array_values($phrases);
        }

        if (count($phrases) < 3) {
            return ["success" => false, "conteudo_insuficiente" => true, "frases_curtas" => true, "message" => "Treine frases mais completas nos flashcards (não só palavras soltas) para gerar textos melhores."];
        }

        shuffle($phrases);

        // Cópia antes de truncar por tamanho - usada só pra detectar quais
        // frases foram de fato usadas depois (ver RotacaoFrasesIA), com o
        // texto completo original.
        $phrasesOriginais = $phrases;

        $maxTexto = self::limiteCaracteresPara($idiomaNativoNome, $nivelNome);
        // $limiteGabarito nunca recebeu $nivelNome antes (só o idioma) -
        // sempre caía no teto solto do "avançado" (220×1.3≈286) pra
        // qualquer nível. Corrigido aqui de passagem, já que a função
        // precisava do nível de qualquer forma pra aplicar o teto do
        // limitado certo.
        $limiteGabarito = self::limiteTraducaoPara($idiomaAprendendoNome, $nivelNome, $plano);
        $phrases = array_map(fn($p) => mb_substr($p, 0, $maxTexto), $phrases);
        $phrasesText = implode("\n", $phrases);

        // Mesma disciplina de "coerência antes de quantidade" já validada em
        // DailyQuestionOpenAI::obterPergunta - testado de novo aqui direto
        // na API (frases reais + frases propositalmente desconexas) antes
        // de aceitar o prompt.
        //
        // Efeito colateral descoberto depois (usuário reportou só ver
        // conteúdo de uma categoria específica): "é preferível usar 1 frase
        // só" fazia a IA ancorar quase sempre num tema só por geração, mesmo
        // com frases de várias categorias disponíveis - testado com frases
        // reais de 5 categorias, 8 gerações: só 3 categorias apareceram.
        // Trocado o padrão pra "combine quando for plausível" (testado de
        // novo: mais categorias representadas), mantendo as mesmas travas
        // de coerência (lugar/tempo/interlocutor) como exceção, não regra.
        // Textos recentes (qualquer categoria) - evita convergir sempre na
        // mesma abertura de cena (ex: "Na semana passada...") mesmo usando
        // frases-fonte diferentes a cada vez. Mesmo mecanismo/mesma posição
        // (ANTES do prompt principal) de DailyQuestionOpenAI::obterPergunta -
        // ver JANELA_ANTI_REPETICAO_ABERTURA e getUltimosTextos.
        $ultimosTextos = self::getUltimosTextos($pdo, $user_id);
        $instrucaoAntiRepeticao = "";
        if (!empty($ultimosTextos)) {
            $listaAnteriores = implode(' / ', array_map(fn($t) => "\"{$t}\"", $ultimosTextos));
            $instrucaoAntiRepeticao = "IMPORTANTE: os textos mais recentes já gerados pra esse aluno foram: "
                . "{$listaAnteriores}. O texto novo tem que ter um ASSUNTO e uma ABERTURA/ESTRUTURA DE FRASE "
                . "claramente diferentes desses - nunca comece com a mesma expressão de tempo/lugar usada neles "
                . "(ex: \"na semana passada\", \"ontem\", \"todo dia\"), mesmo que o resto do texto mude. Se a "
                . "maioria das frases disponíveis levar pro mesmo assunto ou pra mesma forma de abrir o texto de "
                . "novo, escolha deliberadamente um trecho, ângulo ou tempo verbal diferente das frases fornecidas "
                . "pra fugir disso. ";
        }

        $ehIniciante = mb_stripos($nivelNome, 'iniciante') !== false;

        $systemPrompt = $instrucaoAntiRepeticao
            . "Você é um professor de idiomas. Crie UM pequeno texto (1 a 2 frases), em {$idiomaNativoNome}, "
            . "pra um aluno de nível {$nivelNome} praticar tradução do {$idiomaNativoNome} para {$idiomaAprendendoNome}. "
            . "Ajuste o vocabulário e a complexidade gramatical do texto pro nível do aluno - intermediário pode "
            . "incluir conectivos e tempos verbais variados; avançado pode usar vocabulário mais rico e estruturas "
            . "mais elaboradas. ";

        if ($ehIniciante) {
            $systemPrompt .= "REGRAS RÍGIDAS pro iniciante (nível A1/A2 real, não confundir com intermediário): "
                . "(1) só presente simples ou passado simples - NUNCA tempos compostos/perfeitos, condicionais, "
                . "ou futuro com estruturas elaboradas; (2) UMA ÚNICA oração, sem nenhum conectivo de subordinação "
                . "(porque/que/embora/se/quando e equivalentes) - se a ideia precisar de 2 orações pra fazer "
                . "sentido, simplifique a ideia em vez de ligar duas orações; (3) só vocabulário do dia a dia mais "
                . "comum (objetos, ações e lugares básicos) - PROIBIDO expressões idiomáticas ou termos técnicos/ "
                . "abstratos; (4) frase curta e direta, sem vírgulas múltiplas. ";
        }

        $systemPrompt .= "Monte o texto usando trechos das frases "
            . "fornecidas pelo aluno a seguir - elas são a matéria-prima principal do texto, não apenas uma "
            . "referência solta de vocabulário. As frases vêm de temas variados do dia a dia do aluno - SEMPRE "
            . "QUE FOR PLAUSÍVEL, combine trechos de frases de temas DIFERENTES dentro de uma mesma cena real (ex: "
            . "uma situação sobre compras pode mencionar algo de saúde, tipo comprar remédio numa farmácia) - "
            . "varie as fontes em vez de girar "
            . "sempre em torno de uma frase só, desde que a combinação faça sentido como uma cena real e coerente. "
            . "Só use 1 frase só (ou nenhuma combinação, criando algo simples inspirado em UMA delas) quando as "
            . "frases disponíveis realmente não combinarem de forma natural - coerência sempre vem antes de "
            . "quantidade de trechos, mas dentro do que for coerente, misturar mais de uma fonte é melhor que usar "
            . "sempre só uma. O TEMA central (do que se trata) tem que vir claramente de 1 ou 2 frases do aluno, "
            . "nunca de um assunto novo sem relação nenhuma com o que ele estuda - mas VOCÊ PODE E DEVE elaborar "
            . "detalhes ao redor desse tema pra completar o texto (quando, onde, por quê, como a pessoa se sente, "
            . "o que ela pretende fazer a respeito), mesmo que esse detalhe específico não esteja escrito em "
            . "nenhuma frase do aluno. Elaborar detalhe inventado sobre o MESMO tema é sempre melhor do que puxar "
            . "uma 3ª frase-fonte só pra ter mais conteúdo - é assim que se chega em \"1 a 2 frases\" de "
            . "substância sem virar lista de fatos. LIMITE RÍGIDO: NUNCA use trechos de mais de 2 "
            . "frases-fonte diferentes no mesmo texto, mesmo que o texto tenha 2 orações - \"1 a 2 frases\" é sobre "
            . "o TEXTO final, não uma licença pra encaixar 1 frase-fonte por oração. ESSE LIMITE DE 2 VALE TAMBÉM "
            . "QUANDO AS FRASES SÃO DO MESMO TEMA - frases sobre o mesmo assunto (ex: várias sobre cozinhar) "
            . "encaixam fácil umas nas outras justamente por serem parecidas, o que é uma armadilha: \"I slice "
            . "vegetables thin for the salad... I want to taste the dish to adjust the seasoning... before I "
            . "clean the counter and organize the kitchen\" está ERRADO mesmo sendo tudo sobre culinária e mesmo "
            . "soando fluente - são 3 frases-fonte diferentes encadeadas, não 2. Escolha só as 2 melhores (ou 1) "
            . "desse mesmo grupo temático, nunca 3 ou mais. Se, entre as frases "
            . "disponíveis, nenhum par de 2 combinar numa cena só, use apenas 1 frase-fonte (nunca 3 ou mais). "
            . "Encadear 3+ frases desconexas separadas por ';' ou '.', cada uma sobre uma pessoa/situação "
            . "diferente, só pra aproveitar mais vocabulário, vira uma lista de fatos soltos sem lógica entre si "
            . "(ex: \"Você é novo aqui? Vou à academia toda manhã. Ela disse que compraria pão mas esqueceu.\" - "
            . "três afirmações sobre pessoas/situações diferentes, sem nenhuma relação real entre si, coladas só "
            . "porque estavam na lista), NÃO um texto natural - isso é ERRADO mesmo que cada frase individual "
            . "esteja gramaticalmente correta. CUIDADO ESPECIAL: quando as frases do aluno forem afirmações "
            . "soltas sobre a vida/identidade dele (onde nasceu, do que gosta, no que trabalha, o que deseja), a "
            . "tentação natural é escrever um texto de AUTOAPRESENTAÇÃO/CURRÍCULO encadeando várias delas com "
            . "\"e\" - isso é o MESMO erro de listar fatos soltos, só que disfarçado de gênero de texto válido (ex: "
            . "\"Eu nasci no Brasil e amo trabalhar com computadores, e estou tentando entender como funciona "
            . "porque preciso de motivação para continuar e espero inspirar outras pessoas.\" - isso é ERRADO: "
            . "encadeia 4+ fatos de vida diferentes só porque soa como um texto de autoapresentação comum). Nesse "
            . "caso, escolha só 1 desses fatos e crie uma cena curta e específica em torno dele (um momento, um "
            . "lugar, uma ação concreta), em vez de listar vários fatos sobre quem a pessoa é. Preste atenção "
            . "especial a: (1) quem fala e sobre "
            . "quem/com quem se fala; (2) referências de lugar e tempo - NUNCA misture uma frase que fala de estar EM algum "
            . "lugar com outra que fala de IR pra outro lugar diferente, ou uma frase sobre HOJE com outra sobre "
            . "um dia diferente, só porque compartilham uma palavra parecida. O texto final tem que soar como se "
            . "fosse dito por UM narrador, sobre UMA cena real e específica só. Se um trecho só encaixar ajustando "
            . "pessoa gramatical, tempo verbal ou outro detalhe gramatical pra combinar com o resto, ajuste; se "
            . "não der pra encaixar sem parecer forçado, não use esse trecho. Revise mentalmente o texto final "
            . "antes de responder pra garantir que ele é SEM REDUNDÂNCIA - nunca use duas palavras/expressões "
            . "diferentes fazendo o mesmo papel na mesma frase (ex: \"and then... afterward\" repete a mesma ideia "
            . "de sequência temporal duas vezes; o mesmo vale pra cortesia duplicada, tipo \"please\" no início E "
            . "no fim). Escolha só uma. Revise também o MODO VERBAL de cada oração, não só o tempo, de acordo com "
            . "as regras gramaticais PRÓPRIAS de {$idiomaNativoNome} (não as do português, que é só a língua "
            . "usada aqui pra te dar instruções) - erro comum em línguas que têm modo subjuntivo: usar indicativo "
            . "(futuro/presente) numa oração que a conjunção exige subjuntivo. Exemplo do erro em português (só "
            . "pra ilustrar o TIPO de erro, aplique a regra equivalente de {$idiomaNativoNome} se ela existir "
            . "nesse idioma): depois de \"para que\", \"embora\", \"caso\", \"a menos que\", o verbo tem que ir "
            . "pro subjuntivo (\"para que você chegue lá\", NUNCA \"para que você chegará lá\"). Se "
            . "{$idiomaNativoNome} não tiver esse conceito de modo subjuntivo, ignore esse exemplo e revise só as "
            . "regras de modo/tempo verbal que existem de fato nesse idioma. Depois de criar o texto em "
            . "{$idiomaNativoNome}, produza também a tradução de referência dele em {$idiomaAprendendoNome} - essa "
            . "tradução deve ser natural e idiomática (como um nativo do idioma-alvo diria), não literal palavra "
            . "por palavra. CUIDADO: mantenha a MESMA pessoa gramatical em TODOS os verbos da tradução, sem "
            . "trocar no meio por engano (ex: um texto todo narrado em 1ª pessoa não pode ter um verbo isolado "
            . "conjugado na 3ª pessoa). Revise cada verbo da tradução antes de responder. CUIDADO TAMBÉM COM "
            . "TEMPO VERBAL MISTURADO SEM MOTIVO: se duas orações da tradução se referem à MESMA linha do tempo "
            . "(ex: duas ações futuras dentro da mesma cena), use a MESMA forma verbal nas duas, nunca registros "
            . "diferentes pra expressar o mesmo tempo (ex: em português, \"vou à loja e comprarei pão\" está "
            . "ERRADO - mistura o futuro perifrástico \"vou\" com o futuro simples \"comprarei\" pra duas ações "
            . "da mesma cena futura; o certo é escolher só uma forma pras duas: \"vou à loja e compro pão\" ou "
            . "\"irei à loja e comprarei pão\"). Aplique esse mesmo cuidado de consistência em "
            . "{$idiomaAprendendoNome}, usando as formas verbais que esse idioma realmente tem disponíveis pra "
            . "expressar a mesma ideia de tempo. O campo \"texto\" tem "
            . "que conter SÓ o texto final em si, ESCRITO INTEIRAMENTE EM "
            . "{$idiomaNativoNome} do início ao fim (nunca troque de idioma no meio nem responda em outro idioma) "
            . "- nunca inclua comentários, explicações ou qualquer menção de como/por que você combinou as frases "
            . "do aluno. Máximo {$maxTexto} caracteres no texto original. Não use aspas. "
            . 'Responda em JSON: {"texto": "...", "traducao_gabarito": "..."}';

        $texto = null;
        $gabarito = null;

        for ($tentativa = 1; $tentativa <= self::MAX_TENTATIVAS_GERACAO; $tentativa++) {
            $resultado = $chat->completar([
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => "Frases:\n" . $phrasesText],
            ], true, 400);

            if ($resultado['erro']) {
                return ["success" => false, "message" => "Não foi possível gerar o texto: " . $resultado['mensagem']];
            }

            $decodificado = json_decode($resultado['texto'], true);

            if (!is_array($decodificado) || empty($decodificado['texto'])) {
                return ["success" => false, "message" => "Resposta inválida da IA."];
            }

            $textoCandidato = trim((string) $decodificado['texto'], "\" \n\r\t");
            $gabaritoCandidato = trim((string) ($decodificado['traducao_gabarito'] ?? ''), "\" \n\r\t");

            // O prompt já pede "no máximo 2 frases-fonte", mas isso é só uma
            // instrução de linguagem natural - confirmado com 50 gerações
            // reais (Frase do Dia, mesmo prompt/pool) que 16% delas ainda
            // combinavam 3+ fontes, principalmente quando as frases do pool
            // são do mesmo tema e "encaixam bem" juntas. Verifica de verdade
            // em vez de confiar só na instrução.
            $excedeuFontes = count(RotacaoFrasesIA::frasesFonteDetectadas($phrasesOriginais, $textoCandidato)) > 2;

            if (mb_strlen($textoCandidato) <= $maxTexto && !$excedeuFontes) {
                $texto = $textoCandidato;
                $gabarito = self::truncarPreservandoPalavras($gabaritoCandidato, $limiteGabarito);
                break;
            }

            // Guarda a última tentativa como fallback (texto completo, mesmo
            // que um pouco acima do limite) em vez de truncar cru no meio.
            $texto = $textoCandidato;
            $gabarito = $gabaritoCandidato;
        }

        // Garante a conexão viva antes de escrever - ver garantirConexaoViva()
        // em server.php (loop acima pode ter levado dezenas de segundos em
        // chamadas à OpenAI, tempo suficiente pra derrubar uma conexão MySQL
        // ociosa em hospedagem compartilhada).
        garantirConexaoViva($pdo);

        // Grava junto o par de idiomas atual (via subquery em idioma_referencia)
        // pra getPendente() conseguir filtrar por ele depois - ver comentário lá.
        // categoria_ids_escolhidos: só preenche quando o aluno escolheu à mão
        // (null em geração automática) - ver obterCategoriaEscolhidaHoje.
        $categoriaIdsStr = !empty($categoriaIds) ? implode(',', $categoriaIds) : null;
        $stmt = $pdo->prepare("
            INSERT INTO traducao_reversa_ia (user_id, status_id, texto_nativo, texto_traduzido_gabarito, idioma_nativo, idioma_aprender, categoria_ids_escolhidos)
            SELECT :user_id, 0, :texto, :gabarito, ir.idioma_nativo, ir.idioma_aprender, :categoria_ids
            FROM idioma_referencia ir WHERE ir.id_user = :user_id2
        ");
        $stmt->execute([':user_id' => $user_id, ':texto' => $texto, ':gabarito' => $gabarito, ':categoria_ids' => $categoriaIdsStr, ':user_id2' => $user_id]);
        // Captura o id JÁ AQUI - ver comentário equivalente em
        // FraseDoDia::obterFraseDoDia (lastInsertId() depois de
        // registrarUsadas() retorna 0, confirmado isolado).
        $novoId = (int) $pdo->lastInsertId();

        // Marca quais frases do pool foram de fato usadas nesta geração,
        // pra elas saírem de circulação por um tempo (ver RotacaoFrasesIA).
        RotacaoFrasesIA::registrarUsadas($pdo, $user_id, $phrasesOriginais, $texto);

        return [
            "success" => true,
            "id" => $novoId,
            "texto" => $texto,
            "gabarito_dica" => $ehIniciante ? $gabarito : null,
        ];
    }

    // mb_substr corta no meio de uma palavra - corta no último espaço antes
    // do limite (ou pontuação, pra CJK). Mesma lógica de
    // DailyQuestionOpenAI::truncarPreservandoPalavras/FraseDoDia.
    private static function truncarPreservandoPalavras(string $texto, int $limite): string
    {
        if (mb_strlen($texto) <= $limite) {
            return $texto;
        }

        $cortado = mb_substr($texto, 0, $limite);
        $pontoDeCorte = mb_strrpos($cortado, ' ');

        if ($pontoDeCorte === false) {
            foreach (['。', '！', '？', '、', '，', '.', '!', '?', ','] as $pontuacao) {
                $posicao = mb_strrpos($cortado, $pontuacao);
                if ($posicao !== false && ($pontoDeCorte === false || $posicao > $pontoDeCorte)) {
                    $pontoDeCorte = $posicao + 1;
                }
            }
        }

        if ($pontoDeCorte !== false) {
            $cortado = mb_substr($cortado, 0, $pontoDeCorte);
        }

        return rtrim($cortado, " ,;:-、，");
    }

    // Mapeia o nome do idioma (ex: "Inglês") pra sigla ISO-639-1 (ex: "en") -
    // hint pro Whisper na transcrição do áudio de resposta (ver comentário em
    // OpenAiTranscribe::transcrever).
    private static function siglaIdioma(PDO $pdo, string $nomeIdioma): ?string
    {
        $stmt = $pdo->prepare("SELECT sigla FROM idiomas WHERE idioma = :nome LIMIT 1");
        $stmt->execute([':nome' => $nomeIdioma]);
        return $stmt->fetch(PDO::FETCH_ASSOC)['sigla'] ?? null;
    }

    private static function registrarTentativaSemNota(PDO $pdo, int $id, int $tentativaAtual, string $resposta): bool
    {
        $esgotou = $tentativaAtual >= self::MAX_TENTATIVAS_POR_TEXTO;

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("
            UPDATE traducao_reversa_ia
            SET status_id = :status_id, tentativas = :tentativas, resposta = :resposta
            WHERE id = :id
        ");
        $stmt->execute([
            ':status_id' => $esgotou ? 1 : 0,
            ':tentativas' => $tentativaAtual,
            ':resposta' => $resposta,
            ':id' => $id,
        ]);

        return $esgotou;
    }

    public static function responder(
        PDO $pdo,
        OpenAiChat $chat,
        OpenAiTranscribe $transcribe,
        int $user_id,
        int $id,
        string $caminhoAudio,
        string $mimeType,
        string $idiomaNativoNome,
        string $idiomaAprendendoNome
    ): array {
        $row = self::buscarPendente($pdo, $id, $user_id);

        if (!$row) {
            return ["success" => false, "message" => "Texto não encontrado ou já respondido."];
        }

        $tentativaAtual = (int) $row['tentativas'] + 1;

        $nomeArquivo = "audio." . self::extensaoParaMime($mimeType);
        $transcricaoResult = $transcribe->transcrever($caminhoAudio, $nomeArquivo, $mimeType, self::siglaIdioma($pdo, $idiomaAprendendoNome));

        if ($transcricaoResult['erro']) {
            return ["success" => false, "message" => "Não foi possível transcrever o áudio: " . $transcricaoResult['mensagem']];
        }

        $resposta = $transcricaoResult['texto'];

        if (trim($resposta) === '') {
            $esgotou = self::registrarTentativaSemNota($pdo, $id, $tentativaAtual, $resposta);

            return [
                "success" => false,
                "audio_vazio" => true,
                "pode_tentar_novamente" => !$esgotou,
                "message" => $esgotou
                    ? "Não conseguimos identificar sua fala nas últimas tentativas. Vamos pro próximo texto."
                    : "Não conseguimos identificar sua fala no áudio. Tente gravar de novo, falando mais perto do microfone."
            ];
        }

        $nivelNome = Nivel::obterNomeDoUsuario($pdo, $user_id);

        return self::avaliarESalvarResposta($pdo, $chat, $id, $row, $tentativaAtual, $resposta, $idiomaNativoNome, $idiomaAprendendoNome, true, $nivelNome);
    }

    public static function responderTexto(
        PDO $pdo,
        OpenAiChat $chat,
        int $user_id,
        int $id,
        string $respostaTexto,
        string $idiomaNativoNome,
        string $idiomaAprendendoNome
    ): array {
        $row = self::buscarPendente($pdo, $id, $user_id);

        if (!$row) {
            return ["success" => false, "message" => "Texto não encontrado ou já respondido."];
        }

        $respostaTexto = trim($respostaTexto);

        if ($respostaTexto === '') {
            return ["success" => false, "message" => "Digite uma tradução."];
        }

        $tentativaAtual = (int) $row['tentativas'] + 1;

        $nivelNome = Nivel::obterNomeDoUsuario($pdo, $user_id);

        return self::avaliarESalvarResposta($pdo, $chat, $id, $row, $tentativaAtual, $respostaTexto, $idiomaNativoNome, $idiomaAprendendoNome, false, $nivelNome);
    }

    // "Não sei" - aluno desiste do texto pendente sem tentar responder.
    // Diferente de skip() (pula pro próximo sem mostrar nada), aqui o
    // gabarito (já gerado junto com o texto em obterTexto, nunca exposto
    // antes da hora) é revelado de volta pro aluno ver a resposta certa.
    // Conta como tentativa esgotada (status_id=1, sem nota - mesmo estado
    // de um texto pulado, ver comentário em getHistorico) pra não ficar
    // pendente pra sempre nem contar de novo no limite diário.
    public static function naoSei(PDO $pdo, int $id, int $user_id): array
    {
        $row = self::buscarPendente($pdo, $id, $user_id);

        if (!$row) {
            return ["success" => false, "message" => "Texto não encontrado ou já respondido."];
        }

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("UPDATE traducao_reversa_ia SET status_id = 1 WHERE id = :id");
        $stmt->execute([':id' => $id]);

        return [
            "success" => true,
            "traducao_gabarito" => $row['texto_traduzido_gabarito'],
        ];
    }

    private static function buscarPendente(PDO $pdo, int $id, int $user_id): ?array
    {
        $stmt = $pdo->prepare("SELECT texto_nativo, texto_traduzido_gabarito, tentativas FROM traducao_reversa_ia WHERE id = :id AND user_id = :user_id AND status_id = 0");
        $stmt->execute([':id' => $id, ':user_id' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private static function avaliarESalvarResposta(
        PDO $pdo,
        OpenAiChat $chat,
        int $id,
        array $row,
        int $tentativaAtual,
        string $resposta,
        string $idiomaNativoNome,
        string $idiomaAprendendoNome,
        bool $ehAudio,
        ?string $nivelNome = null
    ): array {
        $textoOriginal = $row['texto_nativo'];
        $gabarito = $row['texto_traduzido_gabarito'];
        $ehIniciante = $nivelNome !== null && mb_stripos($nivelNome, 'iniciante') !== false;

        if (verificarConteudoImproprio($resposta)) {
            $esgotou = self::registrarTentativaSemNota($pdo, $id, $tentativaAtual, $resposta);

            return [
                "success" => false,
                "pode_tentar_novamente" => !$esgotou,
                "message" => "A resposta contém conteúdo impróprio."
            ];
        }

        if ($ehAudio) {
            $tipoResposta = "ORAL (transcrita automaticamente a partir do áudio)";
            $focoAvaliacao = "Avalie principalmente se o sentido foi preservado e a fluência/gramática da fala. Como "
                . "o texto vem de transcrição automática, palavras estranhas ou fora de contexto podem indicar "
                . "erro de pronúncia do aluno (e não erro de digitação) - quando notar isso, mencione no feedback "
                . "como possível problema de pronúncia daquela palavra, sem penalizar tanto quanto um erro "
                . "gramatical real.";
        } else {
            $tipoResposta = "ESCRITA (digitada pelo próprio aluno)";
            $focoAvaliacao = $ehIniciante
                ? "Avalie a escrita olhando primeiro se o sentido foi preservado e comunicado com clareza - erros "
                    . "pequenos e esperados de quem está começando (artigo errado ou faltando, preposição errada, "
                    . "concordância verbal/nominal simples) não devem pesar muito na nota, mencione-os no feedback "
                    . "de forma encorajadora mas sem tratá-los como erro grave."
                : "Avalie com rigor a escrita: ortografia, gramática, concordância, pontuação e uso "
                    . "correto das palavras. Como o aluno digitou a resposta, não há motivo pra tolerância com erros - "
                    . "aponte no feedback os erros de escrita mais importantes de forma específica.";
        }

        $instrucaoNivelAvaliacao = $ehIniciante
            ? "O aluno está no nível INICIANTE (A1/A2) - priorize se ele conseguiu comunicar o sentido do texto "
                . "original com clareza acima de perfeição gramatical. Erros pequenos e esperados nesse nível "
                . "(artigo, preposição, tempo verbal simples, concordância) devem reduzir pouco a nota, não muito - "
                . "reserve nota baixa pra quando o sentido realmente mudou. O feedback deve ser encorajador, "
                . "apontando o erro sem fazer parecer grave. "
            : "";

        // Testado direto na API (com gpt-5-mini): "sempre levo X" traduzido
        // como "nunca viajo sem X" (negação dupla logicamente equivalente) é
        // uma paráfrase válida, mas precisa dizer isso explicitamente no
        // prompt, senão o modelo marca como mudança de sentido. gpt-5-nano
        // continuava errando esse caso mesmo com a instrução explícita -
        // por isso essa avaliação usa gpt-5-mini (diferente de Perguntas,
        // que usa nano pra corrigir) - testado e confirmado que mini acerta
        // consistentemente onde nano falhava.
        $systemPrompt = "Você é um professor de idiomas avaliando a tradução {$tipoResposta} de um aluno. Vai "
            . "receber um texto original em {$idiomaNativoNome}, a tradução de referência em "
            . "{$idiomaAprendendoNome} (só como apoio seu, não mostre ela pro aluno) e a tradução que o aluno "
            . "produziu. "
            . $instrucaoNivelAvaliacao
            . "REQUISITO OBRIGATÓRIO: a tradução do aluno precisa estar em {$idiomaAprendendoNome} - se "
            . "tiver palavras de outro idioma (verbos, artigos, conectivos, substantivos etc, incluindo do idioma "
            . "nativo do aluno), ela é automaticamente incorreta (nota baixa, no máximo 3, correto=false), mesmo "
            . "que o sentido esteja certo, e o feedback deve deixar claro que a tradução precisa ser em "
            . "{$idiomaAprendendoNome}. EXCEÇÃO: números, nomes próprios e datas sozinhos não têm idioma - não "
            . "penalize por isso. Se estiver no idioma certo, avalie se o SENTIDO do texto original foi "
            . "preservado - não precisa ser tradução literal palavra por palavra: paráfrases, sinônimos e "
            . "construções gramaticais diferentes (ex: reescrever uma afirmação como negação dupla logicamente "
            . "equivalente, tipo \"sempre levo X\" virar \"nunca viajo sem X\") contam como corretos, desde que o "
            . "significado final seja o mesmo. Só considere o sentido errado se a tradução realmente disser outra "
            . "coisa (trocar a ação, o objeto, quem faz o quê, inverter um sentimento positivo/negativo etc), não "
            . "só por usar palavras ou estrutura gramatical diferentes da tradução de referência. Avalie também a "
            . "qualidade gramatical da tradução em {$idiomaAprendendoNome}. {$focoAvaliacao} Dê nota de 0 a 10, se "
            . "está correto, e explique os principais erros em {$idiomaNativoNome} (máx 200 caracteres). "
            . "REVISÃO FINAL antes de responder: o campo \"feedback\" tem que estar INTEIRAMENTE em "
            . "{$idiomaNativoNome} do início ao fim - a única exceção é citar literalmente um trecho da resposta "
            . "do aluno como exemplo do erro; NUNCA escreva a explicação em si (a parte que você está dizendo, "
            . "não citando) em {$idiomaAprendendoNome} ou em qualquer outro idioma. "
            . 'Responda em JSON: {"nota": 0-10, "correto": true ou false, "feedback": "..."}';

        // Mesmo ajuste de folga de DailyQuestionOpenAI/FraseDoDia (já
        // cortaram feedback no meio da frase por orçamento de tokens curto
        // demais) - 900 é folga grande o bastante mesmo só com 1 campo de
        // texto aqui (custo extra é zero, max_tokens é só um teto).
        $correcaoResult = $chat->completar([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => "Texto original: {$textoOriginal}\nTradução de referência: {$gabarito}\nTradução do aluno: {$resposta}"],
        ], true, 900);

        if ($correcaoResult['erro']) {
            // Falha técnica pontual da API (ex: resposta vazia por estouro de
            // reasoning tokens) - geralmente some ao tentar de novo. Motivo
            // real só vai pro log; correcao_indisponivel deixa o front
            // mostrar mensagem amigável traduzida em vez do texto cru daqui
            // (só em português - mesmo cuidado já tomado nos outros campos
            // estruturados de erro).
            error_log("[traducao-reversa] falha ao corrigir: " . $correcaoResult['mensagem']);
            return ["success" => false, "correcao_indisponivel" => true, "message" => $correcaoResult['mensagem']];
        }

        $correcao = json_decode($correcaoResult['texto'], true);

        if (!is_array($correcao) || !isset($correcao['nota'])) {
            error_log("[traducao-reversa] JSON de correção inválido: " . $correcaoResult['texto']);
            return ["success" => false, "correcao_indisponivel" => true, "message" => "Resposta inválida da IA."];
        }

        $nota = max(0, min(10, (int) $correcao['nota']));
        $correto = (bool) ($correcao['correto'] ?? false);
        // 300 e depois 500 já cortaram no meio da frase (mesmo bug corrigido
        // em DailyQuestionOpenAI/FraseDoDia) mesmo com a IA instruída a
        // ficar em ~200 caracteres. 2000 é só uma trava de sanidade contra a
        // IA enlouquecer, não deve cortar NADA em uso normal, nunca mais.
        $feedback = self::truncarPreservandoPalavras((string) ($correcao['feedback'] ?? ''), 2000);

        $passou = $nota >= 5 && $correto;
        $esgotouTentativas = $tentativaAtual >= self::MAX_TENTATIVAS_POR_TEXTO;
        $statusFinal = ($passou || $esgotouTentativas) ? 1 : 0;

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("
            UPDATE traducao_reversa_ia
            SET status_id = :status_id, tentativas = :tentativas, resposta = :resposta, nota = :nota, feedback = :feedback
            WHERE id = :id
        ");
        $stmt->execute([
            ':status_id' => $statusFinal,
            ':tentativas' => $tentativaAtual,
            ':resposta' => $resposta,
            ':nota' => $nota,
            ':feedback' => $feedback,
            ':id' => $id,
        ]);

        $podeTentarNovamente = !$passou && !$esgotouTentativas;

        return [
            "success" => true,
            "resposta" => $resposta,
            "nota" => $nota,
            "correto" => $correto,
            "feedback" => $feedback,
            // Só manda o gabarito quando o treino desse texto acabou (acertou
            // ou esgotou as tentativas) - antes disso devolveria a resposta
            // pro aluno enquanto ele ainda pode tentar de novo (mesmo cuidado
            // de DailyQuestionOpenAI::avaliarESalvarResposta com resposta_ideal).
            "traducao_gabarito" => $podeTentarNovamente ? null : $gabarito,
            "pode_tentar_novamente" => $podeTentarNovamente,
        ];
    }

    private static function extensaoParaMime(string $mimeType): string
    {
        $mapa = [
            'audio/webm' => 'webm',
            'audio/ogg' => 'ogg',
            'audio/mp4' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/wav' => 'wav',
            'audio/x-wav' => 'wav',
        ];

        return $mapa[$mimeType] ?? 'webm';
    }
}
