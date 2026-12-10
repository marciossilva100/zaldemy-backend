<?php

// Versão OpenAI (gpt-5-nano) do recurso de perguntas diárias - substitui
// model/DailyQuestionIA.php (Groq) no fluxo ativo, mas não o exclui (mesmo
// padrão de api/ElevenLabs.php: fica intocado, só sem uso).
// Diferença principal: resposta agora é por voz (gravada, transcrita) em vez
// de texto digitado, e o limite é diário pros dois planos (maior pro
// premium) em vez de um número fixo pra todo mundo.
class DailyQuestionOpenAI
{
    const LIMITE_DIARIO_PREMIUM = 10;
    const LIMITE_DIARIO_LIMITADO = 1;
    const MAX_TENTATIVAS_POR_PERGUNTA = 3;
    const MAX_TENTATIVAS_GERACAO = 5;

    // Quantas perguntas recentes mandar pro prompt como "não repita esse
    // assunto" (ver obterPergunta) - testado de ponta a ponta pelo endpoint
    // real (dado real do usuário, 8 gerações seguidas por teste): janela 2
    // ainda repetia tema espaçado (a 4ª voltava a se parecer com a 1ª);
    // janela 5 melhorou mas ainda tinha 3-4 repetições em 8; janela 10
    // ficou com só 1 repetição em 8 (o resto claramente distinto: DevOps,
    // idiomas, manutenção frontend, equilíbrio de habilidades, desafio de
    // debug, vaga internacional). Não elimina 100% - a IA às vezes ignora a
    // instrução mesmo com o tema anterior na lista - mas reduz bastante
    // sem nenhum efeito colateral notado. RotacaoFrasesIA já evita repetir
    // a MESMA frase-fonte, mas não
    // evita convergir sempre no mesmo TEMA usando frases-fonte diferentes -
    // problema catalogado com dado real: 25 perguntas reais seguidas (dias
    // diferentes) giravam quase todas em torno de "bug"/"API não retornou
    // dado", ignorando outras frases do pool (ex: idiomas que domina,
    // preferência ágil/tradicional) que nunca apareciam.
    const JANELA_ANTI_REPETICAO_TEMA = 10;

    // Tamanho máximo de trecho (palavras ou caracteres, conforme o idioma)
    // considerado ao montar/buscar os n-gramas do destaque de vocabulário -
    // suficiente pra capturar frases inteiras curtas sem custo quadrático
    // alto em frases muito longas.
    const MAX_TAMANHO_TRECHO = 10;

    // Trecho mínimo de 2 palavras, mas com regra mais rígida pra bigramas
    // (ver trechoValidoPorPalavra): um bigrama só vale se AMBAS as palavras
    // forem "de conteúdo" (ver TAMANHO_MIN_PALAVRA_CONTEUDO), senão pares
    // puramente gramaticais ("and I", "on the", "because the") batem com
    // praticamente qualquer frase por coincidência - mas um bigrama de duas
    // palavras de conteúdo de verdade ("stay calm", "make sense") é um
    // reaproveitamento genuíno e não deveria ficar de fora só por ter 2
    // palavras. Trechos de 3+ palavras já bastam ter uma palavra de conteúdo.
    const MIN_TAMANHO_TRECHO_PALAVRAS = 2;
    const TAMANHO_MIN_PALAVRA_CONTEUDO = 4;

    // Chinês, japonês e coreano usam caracteres muito mais densos em
    // significado que os idiomas alfabéticos - 220 caracteres nesses idiomas
    // equivaleria a uma pergunta MUITO mais longa/complexa (e o cartão do
    // flashcard estouraria). Usa um máximo bem menor pra manter a pergunta
    // com complexidade equivalente. Mesma lógica em FraseDoDia.
    // Iniciante recebe um limite bem menor - pergunta curta e direta é mais
    // fácil de entender e responder oralmente em uma frase pra quem ainda tá
    // começando; o limite maior (220/90) fica pra intermediário/avançado.
    // $plano (1=premium, 3=limitado) encurta o avançado pro limitado - a API
    // não-oficial do Google TTS (fallback quando a cota de voz natural,
    // ilimitada só pro premium nesse treino, acaba) rejeita texto acima de
    // ~200 caracteres (confirmado direto: 169 funciona, 207 retorna erro
    // 400). Sem isso, o áudio do limitado falhava em silêncio no avançado
    // assim que a amostra vitalícia (sempre só 1) era usada. Iniciante/
    // intermediário já ficam abaixo desse teto em qualquer plano.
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

        // Reduzido de 100/40 - reportado como "pergunta muito grande" pro
        // iniciante de verdade (A1/A2): 100 caracteres cabe uma frase
        // composta com 2 orações, o que já é intermediário. 55/18 força uma
        // pergunta de 1 oração só.
        if ($ehIniciante) {
            return $ehCjk ? 18 : 55;
        }

        // Intermediário tinha o MESMO limite do avançado (220/90) - reportado
        // como pergunta "muito grande" pra quem está nesse nível. Fica no meio
        // do caminho entre iniciante e avançado, em vez de pular direto pro
        // teto do avançado.
        $ehIntermediario = $nivelNome !== null && mb_stripos($nivelNome, 'intermedi') !== false;

        if ($ehIntermediario) {
            return $ehCjk ? 65 : 160;
        }

        if ($plano === 3 && !$ehCjk) {
            return 180;
        }
        return $ehCjk ? 90 : 220;
    }

    // Tradução tende a ficar um pouco mais longa que o original (idiomas
    // alfabéticos) ou seguir a mesma densidade (CJK) - dá uma margem
    // proporcional ao máximo já calculado pro idioma.
    private static function limiteTraducaoPara(string $idiomaNome): int
    {
        return (int) round(self::limiteCaracteresPara($idiomaNome) * 1.3);
    }

    public static function contarHoje(PDO $pdo, int $user_id): int
    {
        $sql = "SELECT COUNT(*) as total FROM perguntas_ia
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
                return ["success" => false, "limite_atingido" => true, "message" => "Você já respondeu " . self::LIMITE_DIARIO_PREMIUM . " perguntas hoje. Volte amanhã!"];
            }
            // Mesmo gate de contarFrasesEstudadas() aplicado lá embaixo em
            // obterPergunta() - sem repetir aqui, o selo "disponível hoje"
            // (Home/ModalIA) aparecia mesmo sem nenhuma frase estudada no
            // par de idioma atual (ex: acabou de trocar o idioma nativo),
            // só pra bloquear depois que o aluno já tinha entrado na tela.
            if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
                return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear as perguntas faladas com IA."];
            }
            return null;
        }

        if ($plano === 3) {
            if (self::contarHoje($pdo, $user_id) >= self::LIMITE_DIARIO_LIMITADO) {
                return ["success" => false, "limite_atingido" => true, "message" => "Você já respondeu " . self::LIMITE_DIARIO_LIMITADO . " pergunta hoje. Volte amanhã ou vire premium para mais perguntas por dia."];
            }
            if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
                return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear as perguntas faladas com IA."];
            }
            return null;
        }

        return ["success" => false, "premium_necessario" => true, "message" => "Perguntas diárias por IA são um recurso exclusivo do plano Premium."];
    }

    // Volta a só mostrar o seletor quando NÃO existe pendente de hoje -
    // revertido de propósito (tinha ficado "sempre mostra, não só 1x por
    // dia", pedido anterior do usuário pra poder trocar de assunto a
    // qualquer momento). Na prática incomodava mais do que ajudava: o caso
    // comum reportado é o aluno gerar a pergunta, sair pra Home (de
    // propósito ou sem querer) e voltar pouco depois só pra responder a
    // MESMA pergunta - não decidiu trocar de categoria, só queria continuar
    // de onde parou, e tinha que passar pelo seletor de novo à toa toda
    // vez. abandonarPendenteSeCategoriaDiferente() fica no código (não
    // remove) - só deixa de ser alcançável pelo fluxo normal do seletor,
    // mas é inofensivo e serve de rede de segurança caso algo volte a
    // mandar category_ids explícito com uma pendente ainda aberta.
    public static function precisaEscolherCategoria(PDO $pdo, int $user_id, int $plano): bool
    {
        if (self::verificarAcesso($pdo, $user_id, $plano) !== null) {
            return false;
        }

        $pendente = self::getPendente($pdo, $user_id);
        $temPendenteValida = $pendente && !empty($pendente['question_traducao']) && !empty($pendente['eh_de_hoje']);

        return !$temPendenteValida;
    }

    // Só considera pendente do PAR DE IDIOMAS ATUAL do usuário (JOIN com
    // idioma_referencia) - sem isso, trocar de idioma aprendendo no mesmo
    // dia continuava devolvendo a pergunta pendente antiga, gerada no
    // idioma anterior, porque a tabela não guardava qual par de idiomas
    // gerou cada linha (reportado: "treino permite acessar com frases em
    // inglês mesmo com o idioma da Home setado pra outro").
    // Últimas perguntas geradas (qualquer status/categoria, mesmo par de
    // idioma atual) - manda pro prompt como "não repita esse assunto" (ver
    // JANELA_ANTI_REPETICAO_TEMA). Diferente de RotacaoFrasesIA (que
    // lembra frases-FONTE usadas), isso lembra a pergunta FINAL já gerada,
    // pra evitar convergir sempre no mesmo tema mesmo com frases-fonte
    // diferentes a cada vez.
    private static function getUltimasPerguntas(PDO $pdo, int $user_id): array
    {
        $sql = "SELECT f.question
                FROM perguntas_ia f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprender
                    AND ir.id_user = :user_id
                WHERE f.user_id = :user_id
                ORDER BY f.id DESC LIMIT " . self::JANELA_ANTI_REPETICAO_TEMA;
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function getPendente(PDO $pdo, int $user_id): ?array
    {
        $sql = "SELECT f.id, f.question, f.question_traducao, f.categoria_ids_escolhidos, f.exemplo_resposta, DATE(f.data_criacao) = CURDATE() AS eh_de_hoje
                FROM perguntas_ia f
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

    // Chamado pelo controller antes de gerar, quando o aluno reabriu a tela
    // e escolheu categoria(s) diferente(s) da pergunta pendente de hoje que
    // ele nunca respondeu - sem isso, obterPergunta() abaixo ignorava a
    // escolha nova e devolvia a pendente antiga de novo (bug real: "escolhe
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

        $stmt = $pdo->prepare("UPDATE perguntas_ia SET status_id = 1 WHERE id = :id");
        $stmt->execute([':id' => $pendente['id']]);

        return true;
    }

    // Lembra a última categoria escolhida à mão pelo aluno HOJE, pra reusar
    // quando uma geração nova chegar SEM category_ids na requisição - sem
    // isso, o frontend é a ÚNICA fonte de verdade pra qual categoria usar, e
    // qualquer falha em reenviar a escolha (ex: app suspenso/recarregado
    // pelo SO em segundo plano sem o usuário perceber - único cenário
    // reproduzido que ainda vazava categoria mesmo com o fluxo do frontend
    // já corrigido) fazia a geração cair pro sorteio automático entre TODAS
    // as categorias, ignorando a escolha original. Só considera o PAR DE
    // IDIOMAS ATUAL (mesmo motivo de getPendente) e só pega registros que
    // realmente guardaram uma escolha (categoria_ids_escolhidos não nulo) -
    // uma geração automática (sem escolha) no meio do dia não "apaga" a
    // escolha anterior, porque simplesmente não teria essa coluna preenchida
    // pra sobrescrever.
    public static function obterCategoriaEscolhidaHoje(PDO $pdo, int $user_id): ?array
    {
        $sql = "SELECT f.categoria_ids_escolhidos
                FROM perguntas_ia f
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

    // Só conta como "estudada" a frase que já passou pelo menos uma vez pelo
    // treino 2 (memorizando) - treino_data_atualizacao é um histórico (várias
    // linhas por frase ao longo do tempo), então cobre o caso de ter voltado
    // pro treino 1 depois. Frases recém-cadastradas (inclusive as da categoria
    // criada automaticamente no cadastro, categorias.tipo=3) nunca chegaram
    // lá, então não contam pra liberar o recurso - só existir a frase não
    // significa que o aluno já estudou aquele conteúdo.
    //
    // Checa f.id_treino >= 2 TAMBÉM (não só o histórico) - treino_data_atualizacao
    // pode dessincronizar do campo atual da frase (updateRepeat só avança o
    // histórico se achar uma linha com o valor antigo exato, então uma
    // dessincronia antiga nunca se corrige sozinha) - sem esse OR, um usuário
    // com frases genuinamente treinadas (id_treino >= 2 na tabela frases)
    // ficava travado no gate pra sempre, reportado mais de uma vez.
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

    // Usado só pra recalcular o destaque de uma pergunta PENDENTE (já gerada,
    // ainda não respondida) - reabrir a tela sorteia um novo lote aleatório de
    // até 50 frases (mesmo filtro de par de idioma do controller), quase
    // certamente diferente do lote que gerou o texto original, fazendo o
    // destaque sumir mesmo a pergunta reaproveitando vocabulário de verdade.
    // Sem LIMIT porque isso é só computação local (n-gramas), não vai pra IA.
    public static function getTodasFrasesElegiveis(PDO $pdo, int $user_id): array
    {
        $sql = "SELECT f.texto_traduzido
                FROM frases f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprendendo
                    AND ir.id_user = :user_id
                WHERE f.texto_traduzido IS NOT NULL
                AND f.usuario_id = :user_id
                AND TRIM(f.texto_nativo) <> ''
                AND f.status_id > 0";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // Nível de proficiência do usuário NO PAR DE IDIOMA ativo agora
    // (Nivel::registrar, por par) - usado no prompt pra ajustar a
    // complexidade da pergunta gerada.
    public static function getNivelNome(PDO $pdo, int $user_id): string
    {
        return Nivel::obterNomeDoUsuario($pdo, $user_id);
    }

    // Gera também a tradução da pergunta pro idioma nativo - a tela
    // funciona como um flashcard (frente = pergunta gerada, verso = tradução).
    public static function obterPergunta(PDO $pdo, OpenAiChat $chat, int $user_id, array $phrases, string $idiomaNome, string $idiomaNativoNome, ?string $nivelNome = null, ?array $categoriaIds = null, array $conectivosObrigatorios = [], int $plano = 1): array
    {
        $nivelNome = $nivelNome ?? Nivel::nomeParaPrompt(null);
        $pendente = self::getPendente($pdo, $user_id);

        if ($pendente && !empty($pendente['question_traducao']) && !empty($pendente['eh_de_hoje'])) {
            $todasFrases = self::getTodasFrasesElegiveis($pdo, $user_id);

            return [
                "success" => true,
                "id" => (int) $pendente['id'],
                "question" => $pendente['question'],
                "traducao" => $pendente['question_traducao'],
                "exemplo_resposta" => $pendente['exemplo_resposta'] ?? null,
                "question_destacada" => self::destacarPalavrasConhecidas($pendente['question'], $todasFrases, $idiomaNome),
            ];
        }

        // Pendência órfã (gerada antes da coluna question_traducao existir,
        // OU abandonada de um dia anterior - usuário gerou a pergunta e
        // nunca respondeu nem pulou) - descarta e gera uma nova em vez de
        // reaproveitar. Sem o filtro de data, uma pergunta de dias atrás
        // "ressuscitava" como se fosse a de hoje, e como a data de criação
        // dela continuava antiga, respondê-la não contava pro contador
        // diário (numero ficava travado em 1, reportado pelo usuário).
        if ($pendente) {
            $pdo->prepare("DELETE FROM perguntas_ia WHERE id = :id")->execute([':id' => $pendente['id']]);
        }

        if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
            return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear as perguntas faladas com IA."];
        }

        // Só filtra frase curta (< 3 palavras) no SORTEIO AUTOMÁTICO
        // ($categoriaIds null) - quando o aluno ESCOLHE a categoria à mão,
        // esse corte não roda: mesmo bug/mesma correção de
        // FraseDoDia::buscarFrasesPorEstagio (ver comentário lá) - uma
        // categoria só com conectivos curtos (however/instead/although)
        // ficava com ZERO frases utilizáveis mesmo sendo a escolha explícita
        // do aluno, silenciosamente (bug real reportado: escolheu 2
        // categorias, uma delas nunca aparecia na pergunta gerada).
        if ($categoriaIds === null) {
            $phrases = array_filter($phrases, fn($p) => str_word_count($p) >= 3);
            $phrases = array_values($phrases);
        }

        // Motivo diferente da checagem acima de propósito - aqui o usuário já
        // treinou frases suficientes, só que curtas demais (ex: só palavras
        // soltas como "Trip"). "message" é só texto de log/debug em
        // português - o front NUNCA deve exibir esse texto direto pro
        // usuário (quebraria os outros 14 idiomas do app); "frases_curtas"
        // é o campo que o front usa pra escolher a tradução certa.
        if (count($phrases) < 3) {
            return ["success" => false, "conteudo_insuficiente" => true, "frases_curtas" => true, "message" => "Treine frases mais completas nos flashcards (não só palavras soltas) para gerar perguntas melhores."];
        }

        // $phrases já vem limitado e sorteado (getUserPhrases) - embaralha só
        // a ordem de apresentação de novo aqui, sem mudar quais frases entram.
        shuffle($phrases);

        // Mesma lista (já filtrada e embaralhada) usada no prompt e no
        // destaque - o destaque só deve marcar o que a IA realmente viu.
        $phrasesOriginais = $phrases;

        $maxPergunta = self::limiteCaracteresPara($idiomaNome, $nivelNome, $plano);
        $limiteTraducao = self::limiteTraducaoPara($idiomaNativoNome);
        $phrases = array_map(fn($p) => mb_substr($p, 0, $maxPergunta), $phrases);
        $phrasesText = implode("\n", $phrases);

        // Prompt validado com testes reais na API (não só teoria) contra frases
        // de um usuário de verdade - a versão anterior (que pedia pra usar o
        // MÁXIMO de trechos possível) gerava perguntas incoerentes com
        // frequência (ex: misturava "você é novo aqui" com "você chegará lá",
        // duas cenas de lugares diferentes só por compartilharem uma palavra
        // parecida). Trocado o incentivo de "usar o máximo" por "coerência
        // antes de quantidade" - testado de novo com as mesmas frases
        // problemáticas e outro lote de frases desconexas, sem repetir esse
        // tipo de mistura em nenhuma tentativa.
        //
        // Efeito colateral descoberto depois (usuário reportou só ver
        // conteúdo de uma categoria específica): a instrução "é preferível
        // usar 1 frase só" fazia a IA ancorar quase sempre numa frase/tema só
        // por geração, mesmo com frases de 5+ categorias diferentes
        // disponíveis no pool - testado com 54 frases reais de 5 categorias,
        // 8 gerações: só 3 categorias apareceram. Trocado o padrão pra
        // "combine quando for plausível" (testado de novo com o mesmo lote:
        // mais categorias representadas), mantendo as mesmas travas de
        // coerência (lugar/tempo/interlocutor) como exceção, não como regra.
        // Perguntas recentes (qualquer categoria) - evita convergir sempre
        // no mesmo TEMA mesmo usando frases-fonte diferentes a cada vez
        // (ver JANELA_ANTI_REPETICAO_TEMA e getUltimasPerguntas). Fica ANTES
        // do prompt principal de propósito, pra IA já "descartar" esses
        // temas antes de decidir o que montar, não depois.
        $ultimasPerguntas = self::getUltimasPerguntas($pdo, $user_id);
        $instrucaoAntiRepeticao = "";
        if (!empty($ultimasPerguntas)) {
            $listaAnteriores = implode(' / ', array_map(fn($p) => "\"{$p}\"", $ultimasPerguntas));
            $instrucaoAntiRepeticao = "IMPORTANTE: as perguntas mais recentes já geradas pra esse aluno foram: "
                . "{$listaAnteriores}. A pergunta nova tem que ser sobre um ASSUNTO CLARAMENTE DIFERENTE dessas - "
                . "não repita o mesmo tema, mesmo com palavras diferentes. Se a maioria das frases disponíveis "
                . "levar pro mesmo assunto de novo, escolha deliberadamente um trecho ou ângulo diferente das "
                . "frases fornecidas pra fugir disso. ";
        }

        $ehIniciante = mb_stripos($nivelNome, 'iniciante') !== false;

        $systemPrompt = $instrucaoAntiRepeticao
            . "Você é um professor de idiomas. Crie UMA pergunta simples em {$idiomaNome}, pra um aluno de "
            . "nível {$nivelNome}, respondível oralmente em uma frase, e também a tradução dela em {$idiomaNativoNome}. "
            . "Ajuste o vocabulário e a complexidade gramatical da pergunta pro nível do aluno - intermediário pode "
            . "incluir conectivos e tempos verbais variados; avançado pode usar vocabulário mais rico e estruturas "
            . "mais elaboradas. ";

        if ($ehIniciante) {
            $systemPrompt .= "REGRAS RÍGIDAS pro iniciante (nível A1/A2 real, não confundir com intermediário): "
                . "(1) só presente simples ou passado simples - NUNCA tempos compostos/perfeitos (ex: 'have been "
                . "doing'), condicionais, ou futuro com estruturas elaboradas; (2) UMA ÚNICA oração, sem nenhum "
                . "conectivo de subordinação (porque/that/although/if/when/since e equivalentes em {$idiomaNome}) - "
                . "se a ideia precisar de 2 orações pra fazer sentido, simplifique a ideia em vez de ligar duas "
                . "orações; (3) só vocabulário do dia a dia mais comum (objetos, ações e lugares básicos) - PROIBIDO "
                . "phrasal verbs, expressões idiomáticas ou termos técnicos/abstratos; (4) frase curta e direta, sem "
                . "vírgulas múltiplas. Exemplo do nível certo: 'Do you like coffee?' ou 'What did you eat today?' - "
                . "NUNCA algo como 'What would you do if you could travel anywhere, and why?' (isso é avançado). ";
        }

        $systemPrompt .= "Monte a pergunta usando trechos das frases fornecidas pelo aluno a seguir - elas são a matéria-prima "
            . "principal da pergunta, não apenas uma referência solta de vocabulário. As frases vêm de temas "
            . "variados do dia a dia do aluno - SEMPRE QUE FOR PLAUSÍVEL, combine trechos de frases de temas "
            . "DIFERENTES dentro de uma mesma cena real (ex: uma situação sobre compras pode mencionar algo de "
            . "saúde, tipo comprar remédio numa farmácia) - varie as fontes em vez de girar sempre em torno de uma "
            . "frase só, desde que a combinação faça sentido como uma cena real e coerente. Só use 1 frase só (ou "
            . "nenhuma combinação, criando algo simples inspirado "
            . "em UMA delas) quando as frases disponíveis realmente não combinarem de forma natural - coerência "
            . "sempre vem antes de quantidade de trechos, mas dentro do que for coerente, misturar mais de uma "
            . "fonte é melhor que usar sempre só uma. O conteúdo (temas, ações, situações) tem que vir claramente "
            . "do que está nessas frases, não de uma ideia nova inventada do zero. As frases do aluno "
            . "vêm de conversas soltas e diferentes entre si - muitas só fazem sentido dentro do contexto original "
            . "delas (ex: uma resposta a alguém específico, uma instrução dirigida a outra pessoa, uma expressão "
            . "sobre um assunto que não tem nada a ver com outra frase da lista mesmo se compartilharem uma "
            . "palavra). Preste atenção especial a: (1) quem fala e sobre quem/com quem se fala (sujeito, pessoa "
            . "gramatical, referências a outras pessoas); (2) referências de lugar e tempo (aqui/lá, hoje/aquele "
            . "dia, isso/aquilo) - NUNCA misture uma frase que fala de estar EM algum lugar com outra que fala de "
            . "IR pra outro lugar diferente, ou uma frase sobre HOJE com outra sobre um dia diferente, só porque "
            . "compartilham uma palavra parecida. Exemplo do que NÃO fazer: frase A = \"você é novo aqui, certo?\" "
            . "(sobre estar em um lugar) + frase B = \"você chegará lá\" (sobre chegar em OUTRO lugar, viagem) "
            . "viram \"Você é novo aqui, o que gosta de fazer quando chega lá?\" - isso é incoerente, são dois "
            . "lugares/situações diferentes coladas só por acaso terem uma palavra parecida (aqui/lá). Nesse caso "
            . "use só a frase A ou só a B, nunca as duas juntas. LIMITE RÍGIDO: NUNCA use trechos de mais de 2 "
            . "frases-fonte diferentes na mesma pergunta. CUIDADO ESPECIAL: quando as frases do aluno forem "
            . "afirmações soltas sobre a vida/identidade dele (onde nasceu, do que gosta, no que trabalha, o que "
            . "deseja), a tentação natural é criar uma pergunta que já emenda várias delas de uma vez (ex: \"Você "
            . "nasceu no Brasil, ama trabalhar com computadores e espera inspirar outras pessoas - o que te "
            . "motiva a continuar?\") - isso é o MESMO erro de listar fatos soltos, só que disfarçado de pergunta "
            . "de entrevista/autoapresentação. Nesse caso, escolha só 1 ou 2 desses fatos (nunca mais) e pergunte "
            . "sobre uma cena curta e específica em torno deles. A pergunta final tem que soar como se fosse dita "
            . "por UM narrador, sobre UMA cena real e específica só. Se um trecho só encaixar ajustando pessoa "
            . "gramatical, tempo verbal ou outro detalhe gramatical pra combinar com o resto, ajuste; se não der "
            . "pra encaixar sem parecer forçado, não use esse trecho. Revise mentalmente a pergunta final antes de "
            . "responder pra garantir que ela é SEM REDUNDÂNCIA - nunca use duas palavras/expressões diferentes "
            . "fazendo o mesmo papel na mesma frase (ex: \"and then... afterward\" repete a mesma ideia de sequência "
            . "temporal duas vezes; o mesmo vale pra cortesia duplicada, tipo \"please\" no início E no fim). Escolha "
            . "só uma. Revise também o MODO VERBAL de cada oração, não só o tempo, de acordo com as regras "
            . "gramaticais PRÓPRIAS de {$idiomaNome} - erro comum em línguas que têm modo subjuntivo: usar "
            . "indicativo (futuro/presente) numa oração que a conjunção exige subjuntivo. Exemplo do erro em "
            . "português (só pra ilustrar o TIPO de erro, aplique a regra equivalente de {$idiomaNome} se ela "
            . "existir nesse idioma): depois de \"para que\", \"embora\", \"caso\", \"a menos que\", o verbo tem "
            . "que ir pro subjuntivo (\"para que você chegue lá\", NUNCA \"para que você chegará lá\"). Se "
            . "{$idiomaNome} não tiver esse conceito de modo subjuntivo, ignore esse exemplo e revise só as regras "
            . "de modo/tempo verbal que existem de fato nesse idioma. O campo \"pergunta\" tem que conter SÓ a "
            . "pergunta final em si, ESCRITA INTEIRAMENTE EM {$idiomaNome} do início ao fim (nunca troque de "
            . "idioma no meio nem responda em outro idioma) - nunca inclua comentários, explicações ou qualquer "
            . "menção de como/por que você combinou as frases. "
            . "Máximo {$maxPergunta} caracteres na "
            . "pergunta. Não use aspas. "
            . "Produza também a tradução dela em {$idiomaNativoNome} (campo \"traducao\") - natural e "
            . "idiomática, não literal palavra por palavra, mas fiel ao sentido. CUIDADO: mantenha a MESMA "
            . "pessoa gramatical em TODOS os verbos da tradução, sem trocar no meio por engano (ex: uma pergunta "
            . "toda na 2ª pessoa não pode ter um verbo isolado conjugado na 3ª pessoa). Revise cada verbo da "
            . "tradução antes de responder. CUIDADO TAMBÉM COM TEMPO VERBAL MISTURADO SEM MOTIVO: se duas orações "
            . "da tradução se referem à MESMA linha do tempo (ex: duas ações futuras dentro da mesma cena), use a "
            . "MESMA forma verbal nas duas, nunca registros diferentes pra expressar o mesmo tempo (ex: em "
            . "português, \"vou à loja e comprarei pão\" está ERRADO - mistura o futuro perifrástico \"vou\" com o "
            . "futuro simples \"comprarei\" pra duas ações da mesma cena futura; o certo é escolher só uma forma "
            . "pras duas: \"vou à loja e compro pão\" ou \"irei à loja e comprarei pão\"). Aplique esse mesmo "
            . "cuidado de consistência em {$idiomaNativoNome}, usando as formas verbais que esse idioma realmente "
            . "tem disponíveis pra expressar a mesma ideia de tempo. ";

        // Uma das categorias que o aluno escolheu à mão só tem palavras de
        // conexão (sem tema/cena próprios pra virar assunto de pergunta,
        // ex: "however"/"instead"/"although") - sem essa instrução direta a
        // IA nunca usa esse grupo mesmo estando no pool oferecido, porque
        // não tem "sobre o quê" perguntar usando só um conectivo (testado
        // com 5 gerações reais seguidas, 0 usaram - a diferença aqui é do
        // tipo de tarefa: numa frase corrida um conectivo encaixa natural,
        // numa PERGUNTA não tem assunto pra puxar dele sozinho, a IA
        // simplesmente ignora esse grupo sem essa instrução).
        // Dentro do grupo de conectivos, evita sempre sugerir o mesmo (ex:
        // "So far") só porque é o mais fácil de encaixar como abertura de
        // frase - reaproveita $ultimasPerguntas (já buscado acima) pra tirar
        // da lista oferecida qualquer conectivo que já apareceu numa das
        // últimas gerações, mesmo que a pergunta fosse de assunto diferente.
        // Confirmado com dado real de produção: 13 de 20 perguntas com essa
        // mesma categoria escolhida abriam com "So far", os outros 7
        // conectivos quase não apareciam - sem essa exclusão, a IA sempre
        // pega o mesmo item "fácil" da lista, do jeito que já tinha
        // acontecido com o TEMA inteiro antes dessa correção existir. Se
        // TODOS já foram usados recentemente (vocabulário pequeno demais
        // pra sempre ter opção nova), libera a lista inteira de novo - é
        // melhor repetir um conectivo do que nunca representar a categoria.
        $conectivosUsadosRecentemente = [];
        if (!empty($conectivosObrigatorios) && !empty($ultimasPerguntas)) {
            $naoUsadosRecentemente = array_values(array_filter($conectivosObrigatorios, function ($conectivo) use ($ultimasPerguntas) {
                foreach ($ultimasPerguntas as $perguntaAnterior) {
                    if (mb_stripos($perguntaAnterior, $conectivo) !== false) {
                        return false;
                    }
                }
                return true;
            }));

            if (!empty($naoUsadosRecentemente)) {
                $conectivosUsadosRecentemente = array_values(array_diff($conectivosObrigatorios, $naoUsadosRecentemente));
                $conectivosObrigatorios = $naoUsadosRecentemente;
            }
        }

        if (!empty($conectivosObrigatorios)) {
            $listaConectivos = implode(', ', array_map(fn($c) => "\"{$c}\"", $conectivosObrigatorios));
            $systemPrompt .= "IMPORTANTE: o aluno escolheu, DE PROPÓSITO, um grupo de frases que são só palavras/expressões de conexão (sem cena ou tema próprio): {$listaConectivos}. Ele quer esse grupo representado também, não só o outro - tente de verdade, não descarte essa parte só porque é mais fácil ignorar. Regras rígidas: (1) use NO MÁXIMO 1 (UMA SÓ) dessas palavras/expressões na pergunta inteira - NUNCA duas ou mais juntas, mesmo que pareçam combinar (isso deixa a pergunta confusa/empilhada); (2) só encaixe se ficar GRAMATICALMENTE NATURAL, como conectivo entre duas partes da pergunta, nunca como assunto principal (elas não descrevem uma cena); (3) se, depois de tentar, nenhuma encaixar de forma natural e fluente, é melhor não usar nenhuma do que produzir uma pergunta estranha ou confusa - a fluência final vem antes de garantir esse grupo representado. ";

            // A lista acima já exclui os conectivos recém-usados, MAS eles
            // ainda podem estar soltos no pool geral de frases (campo
            // "frases fornecidas" mais abaixo) - sem essa proibição
            // explícita, a IA às vezes pegava um deles de lá mesmo assim,
            // ignorando a lista "sugerida" (confirmado com dado real: 13 de
            // 20 perguntas repetiam "So far" mesmo depois da 1ª correção só
            // sugerir alternativas, sem proibir o que já tinha sido usado).
            if (!empty($conectivosUsadosRecentemente)) {
                $listaProibidos = implode(', ', array_map(fn($c) => "\"{$c}\"", $conectivosUsadosRecentemente));
                $systemPrompt .= "PROIBIDO usar {$listaProibidos} dessa vez, mesmo que apareçam soltos entre as frases fornecidas mais abaixo - já foram usados nas últimas perguntas desse mesmo aluno, use outro conectivo da lista acima no lugar. ";
            }
        }

        if ($ehIniciante) {
            // Gerado JUNTO com a pergunta (mesma chamada, sem custo extra de
            // API) pra poder mostrar como dica ANTES do aluno responder -
            // diferente de "resposta_ideal" em avaliarESalvarResposta, que só
            // existe DEPOIS de responder.
            $systemPrompt .= "Gere também o campo \"exemplo_resposta\": um exemplo de resposta simples pra essa "
                . "pergunta, no MESMO nível iniciante (mesmas regras rígidas acima: 1 oração, presente/passado "
                . "simples, vocabulário básico), em {$idiomaNome}. ";
            $systemPrompt .= 'Responda em JSON: {"pergunta": "...", "traducao": "...", "exemplo_resposta": "..."}';
        } else {
            $systemPrompt .= 'Responda em JSON: {"pergunta": "...", "traducao": "..."}';
        }

        // A IA nem sempre respeita o limite de caracteres à primeira tentativa -
        // tenta encurtar a MESMA pergunta (até MAX_TENTATIVAS_GERACAO vezes)
        // em vez de truncar o texto cru, que corta a pergunta no meio (ex:
        // "...and I'll stay focused to", sem terminar o pensamento).
        $question = null;
        $traducao = null;
        $exemploResposta = null;

        for ($tentativa = 1; $tentativa <= self::MAX_TENTATIVAS_GERACAO; $tentativa++) {
            $resultado = $chat->completar([
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => "Frases:\n" . $phrasesText],
            ], true, 400);

            if ($resultado['erro']) {
                return ["success" => false, "message" => "Não foi possível gerar a pergunta: " . $resultado['mensagem']];
            }

            $decodificado = json_decode($resultado['texto'], true);

            if (!is_array($decodificado) || empty($decodificado['pergunta'])) {
                return ["success" => false, "message" => "Resposta inválida da IA."];
            }

            $questionCandidata = trim((string) $decodificado['pergunta'], "\" \n\r\t");
            $traducaoCandidata = trim((string) ($decodificado['traducao'] ?? ''), "\" \n\r\t");
            $exemploRespostaCandidata = $ehIniciante ? trim((string) ($decodificado['exemplo_resposta'] ?? ''), "\" \n\r\t") : null;

            if (mb_strlen($questionCandidata) > $maxPergunta) {
                $encurtada = self::encurtarPergunta($chat, $questionCandidata, $idiomaNome, $idiomaNativoNome, $maxPergunta);
                if ($encurtada !== null) {
                    $questionCandidata = $encurtada['pergunta'];
                    $traducaoCandidata = $encurtada['traducao'];
                }
            }

            // Além do tamanho, a pergunta precisa terminar de fato com "?" - o
            // limite de caracteres é bem menor que o da frase do dia, então o
            // corte no encurtamento tem mais chance de comer o final e deixar a
            // pergunta incompleta. Confere aqui em vez de confiar só no prompt.
            $terminaComInterrogacao = mb_substr(rtrim($questionCandidata), -1) === '?';

            // O prompt já pede "no máximo 2 frases-fonte", mas isso é só uma
            // instrução de linguagem natural - confirmado com 50 gerações
            // reais (Frase do Dia) que 16% delas ainda combinavam 3+ fontes,
            // principalmente quando as frases do pool são do mesmo tema e
            // "encaixam bem" juntas. Verifica de verdade em vez de confiar só
            // na instrução.
            $excedeuFontes = count(RotacaoFrasesIA::frasesFonteDetectadas($phrasesOriginais, $questionCandidata)) > 2;

            if (mb_strlen($questionCandidata) <= $maxPergunta && $terminaComInterrogacao && !$excedeuFontes) {
                $question = $questionCandidata;
                $traducao = self::truncarPreservandoPalavras($traducaoCandidata, $limiteTraducao);
                $exemploResposta = $exemploRespostaCandidata ?: null;
                break;
            }

            // Guarda a última tentativa como fallback caso nenhuma acerte o limite -
            // mantém a pergunta completa (mesmo que um pouco fora do limite) em vez
            // de truncar no meio, o que deixaria o final sem sentido.
            $question = $questionCandidata;
            $traducao = $traducaoCandidata;
            $exemploResposta = $exemploRespostaCandidata ?: null;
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
            INSERT INTO perguntas_ia (user_id, status_id, question, question_traducao, idioma_nativo, idioma_aprender, categoria_ids_escolhidos, exemplo_resposta)
            SELECT :user_id, 0, :question, :traducao, ir.idioma_nativo, ir.idioma_aprender, :categoria_ids, :exemplo_resposta
            FROM idioma_referencia ir WHERE ir.id_user = :user_id2
        ");
        $stmt->execute([':user_id' => $user_id, ':question' => $question, ':traducao' => $traducao, ':categoria_ids' => $categoriaIdsStr, ':exemplo_resposta' => $exemploResposta, ':user_id2' => $user_id]);
        // Captura o id JÁ AQUI - ver comentário equivalente em
        // FraseDoDia::obterFraseDoDia (lastInsertId() depois de
        // registrarUsadas() retorna 0, confirmado isolado).
        $novoId = (int) $pdo->lastInsertId();

        // Marca quais frases do pool foram de fato usadas nesta geração,
        // pra elas saírem de circulação por um tempo (ver RotacaoFrasesIA).
        RotacaoFrasesIA::registrarUsadas($pdo, $user_id, $phrasesOriginais, $question);

        return [
            "success" => true,
            "id" => $novoId,
            "question" => $question,
            "traducao" => $traducao,
            "exemplo_resposta" => $exemploResposta,
            // Contra TODO o catálogo elegível do usuário, não só o pool de até
            // 50 frases usado nesta geração - senão o destaque nunca marca
            // palavra conhecida que só aparece em frases de fora do pool
            // sorteado desta vez (mesmo catálogo já usado no ramo de
            // pendência acima, em getPendente/$todasFrases - eram
            // inconsistentes, reportado pelo usuário como "não mostra todas
            // as palavras que já estudo").
            "question_destacada" => self::destacarPalavrasConhecidas($question, self::getTodasFrasesElegiveis($pdo, $user_id), $idiomaNome),
        ];
    }

    // Marca no texto gerado quais TRECHOS (2+ palavras/caracteres seguidos)
    // vêm de uma frase que o aluno já estuda - o frontend usa isso pra
    // destacar visualmente. Não marca palavras soltas isoladas (artigo,
    // preposição etc. bateriam com qualquer frase por coincidência e não diz
    // nada sobre o que o aluno realmente está estudando) - só quando o texto
    // gerado reaproveita um pedaço de verdade de alguma frase dele. Idiomas
    // CJK (sem espaço entre palavras) usam granularidade de caractere; os
    // demais, de palavra.
    private static function destacarPalavrasConhecidas(string $texto, array $phrases, string $idiomaNome): array
    {
        $cjk = false;
        foreach (['chin', 'japon', 'corean'] as $termo) {
            if (mb_stripos($idiomaNome, $termo) !== false) {
                $cjk = true;
                break;
            }
        }

        return $cjk
            ? self::destacarTrechosPorCaractere($texto, $phrases)
            : self::destacarTrechosPorPalavra($texto, $phrases);
    }

    // Constrói o conjunto de todos os n-gramas (sequências contíguas de 2+
    // palavras, até MAX_TAMANHO_TRECHO) presentes nas frases do aluno, pra
    // busca O(1) por trecho candidato.
    // A IA costuma gerar contrações com apóstrofo tipográfico (U+2019, "I’ll")
    // enquanto as frases que o aluno digitou usam o apóstrofo reto (U+0027,
    // "I'll") - sem normalizar, as duas formas tokenizam igual mas nunca batem
    // como string, quebrando o destaque de qualquer trecho com contração. Só
    // usado nas chaves de comparação, nunca no texto exibido.
    private static function normalizarApostrofo(string $texto): string
    {
        return str_replace('’', "'", $texto);
    }

    private static function construirNGramasPalavras(array $phrases): array
    {
        $ngramas = [];

        foreach ($phrases as $frase) {
            preg_match_all('/[\p{L}\p{N}\'’]+/u', self::normalizarApostrofo(mb_strtolower($frase)), $m);
            $palavras = $m[0];
            $total = count($palavras);
            $maxTam = min(self::MAX_TAMANHO_TRECHO, $total);

            for ($tam = self::MIN_TAMANHO_TRECHO_PALAVRAS; $tam <= $maxTam; $tam++) {
                for ($ini = 0; $ini <= $total - $tam; $ini++) {
                    $trecho = array_slice($palavras, $ini, $tam);

                    if (self::trechoValidoPorPalavra($trecho)) {
                        $ngramas[implode(' ', $trecho)] = true;
                    }
                }
            }
        }

        return $ngramas;
    }

    // Evita destacar trechos formados só por palavras funcionais curtas
    // (artigos, preposições, pronomes, conjunções - "and I", "on the",
    // "because the") que batem por coincidência gramatical com praticamente
    // qualquer frase, sem dizer nada de real sobre o vocabulário do aluno.
    // Bigramas são mais rigorosos (exigem as DUAS palavras de conteúdo,
    // senão "and I"/"on the" passariam) - trechos de 3+ palavras já bastam
    // ter uma, já que o resto tem mais chance de ser conectivo/artigo
    // natural da frase em vez de coincidência pura.
    private static function trechoValidoPorPalavra(array $palavras): bool
    {
        if (count($palavras) === 2) {
            foreach ($palavras as $palavra) {
                if (mb_strlen($palavra) < self::TAMANHO_MIN_PALAVRA_CONTEUDO) {
                    return false;
                }
            }
            return true;
        }

        foreach ($palavras as $palavra) {
            if (mb_strlen($palavra) >= self::TAMANHO_MIN_PALAVRA_CONTEUDO) {
                return true;
            }
        }
        return false;
    }

    private static function destacarTrechosPorPalavra(string $texto, array $phrases): array
    {
        $ngramas = self::construirNGramasPalavras($phrases);

        // preserva separadores (espaços/pontuação) como tokens próprios, pra
        // devolver o texto completo pro frontend renderizar
        $tokens = preg_split('/([\p{L}\p{N}\'’]+)/u', $texto, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        $palavrasTexto = [];
        foreach ($tokens as $i => $token) {
            if (preg_match('/^[\p{L}\p{N}\'’]+$/u', $token) === 1) {
                // normaliza o apóstrofo só pra comparação - o texto original (com o
                // apóstrofo tipográfico que a IA costuma usar) continua intacto no
                // token exibido pro usuário.
                $palavrasTexto[] = ['indiceToken' => $i, 'palavra' => self::normalizarApostrofo(mb_strtolower($token))];
            }
        }

        $destacado = array_fill(0, count($tokens), false);
        $totalPalavras = count($palavrasTexto);
        $i = 0;

        // busca gulosa: em cada posição, tenta o maior trecho possível antes
        // de desistir e avançar uma palavra - garante que "eu gosto de viajar
        // muito" destaque o trecho inteiro, não só pedaços de 2 em 2.
        while ($i < $totalPalavras) {
            $encontrou = false;
            $maxTam = min(self::MAX_TAMANHO_TRECHO, $totalPalavras - $i);

            for ($tam = $maxTam; $tam >= 2; $tam--) {
                $palavras = array_map(fn($p) => $p['palavra'], array_slice($palavrasTexto, $i, $tam));
                $bateu = isset($ngramas[implode(' ', $palavras)]);

                // Se não bateu em cheio, tenta de novo removendo UMA palavra curta
                // (gramatical - artigo, preposição etc.) de dentro do trecho. A IA
                // às vezes reescreve a frase do aluno inserindo uma palavra assim
                // pra soar mais natural/correto (ex: frase do aluno "go for walk",
                // texto gerado "go for a walk") - sem essa tolerância, essa
                // reaproveitagem legítima nunca seria reconhecida, mesmo sendo
                // claramente a mesma frase de origem.
                if (!$bateu && $tam >= 3) {
                    foreach ($palavras as $idx => $palavra) {
                        if (mb_strlen($palavra) >= self::TAMANHO_MIN_PALAVRA_CONTEUDO) {
                            continue;
                        }
                        $reduzido = $palavras;
                        unset($reduzido[$idx]);
                        if (isset($ngramas[implode(' ', $reduzido)])) {
                            $bateu = true;
                            break;
                        }
                    }
                }

                if ($bateu) {
                    $primeiroIndice = $palavrasTexto[$i]['indiceToken'];
                    $ultimoIndice = $palavrasTexto[$i + $tam - 1]['indiceToken'];

                    for ($t = $primeiroIndice; $t <= $ultimoIndice; $t++) {
                        $destacado[$t] = true;
                    }

                    $i += $tam;
                    $encontrou = true;
                    break;
                }
            }

            if (!$encontrou) {
                $i++;
            }
        }

        $resultado = [];
        foreach ($tokens as $idx => $token) {
            $resultado[] = ['texto' => $token, 'destaque' => $destacado[$idx]];
        }
        return $resultado;
    }

    private static function destacarTrechosPorCaractere(string $texto, array $phrases): array
    {
        $ngramas = [];

        foreach ($phrases as $frase) {
            $caracteres = preg_split('//u', $frase, -1, PREG_SPLIT_NO_EMPTY);
            $caracteres = array_values(array_filter($caracteres, fn($c) => preg_match('/\p{L}/u', $c) === 1));
            $total = count($caracteres);
            $maxTam = min(self::MAX_TAMANHO_TRECHO, $total);

            for ($tam = 2; $tam <= $maxTam; $tam++) {
                for ($ini = 0; $ini <= $total - $tam; $ini++) {
                    $ngramas[implode('', array_slice($caracteres, $ini, $tam))] = true;
                }
            }
        }

        $tokens = preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY);
        $destacado = array_fill(0, count($tokens), false);
        $totalTokens = count($tokens);
        $i = 0;

        while ($i < $totalTokens) {
            $encontrou = false;
            $maxTam = min(self::MAX_TAMANHO_TRECHO, $totalTokens - $i);

            for ($tam = $maxTam; $tam >= 2; $tam--) {
                $trecho = implode('', array_slice($tokens, $i, $tam));

                if (isset($ngramas[$trecho])) {
                    for ($t = $i; $t < $i + $tam; $t++) {
                        $destacado[$t] = true;
                    }

                    $i += $tam;
                    $encontrou = true;
                    break;
                }
            }

            if (!$encontrou) {
                $i++;
            }
        }

        $resultado = [];
        foreach ($tokens as $idx => $token) {
            $resultado[] = ['texto' => $token, 'destaque' => $destacado[$idx]];
        }
        return $resultado;
    }

    // Encurta uma pergunta longa demais em vez de truncar o texto cru - truncar
    // corta no meio de uma oração, o que é pior que a pergunta ficar um pouco
    // fora do limite. Pedir pra IA reescrever mais curta preserva o sentido e
    // garante que a pergunta termine de forma gramaticalmente completa.
    private static function encurtarPergunta(OpenAiChat $chat, string $pergunta, string $idiomaNome, string $idiomaNativoNome, int $maxPergunta): ?array
    {
        $tamanhoAtual = mb_strlen($pergunta);

        $prompt = "A pergunta a seguir, em {$idiomaNome}, tem {$tamanhoAtual} caracteres e está longa demais. "
            . "Reescreva ela removendo um detalhe, mantendo o sentido principal, até ficar com no máximo "
            . "{$maxPergunta} caracteres no total. A pergunta reescrita precisa continuar sendo uma pergunta "
            . "completa, terminando com \"?\" (nunca cortada no meio), e continuar em {$idiomaNome} (nunca mude de "
            . "idioma). Também gere a tradução em {$idiomaNativoNome}. Pergunta original: \"{$pergunta}\". "
            . 'Responda em JSON: {"pergunta": "...", "traducao": "..."}';

        $resultado = $chat->completar([
            ['role' => 'system', 'content' => $prompt],
        ], true, 400);

        if ($resultado['erro']) {
            return null;
        }

        $decodificado = json_decode($resultado['texto'], true);

        if (!is_array($decodificado) || empty($decodificado['pergunta'])) {
            return null;
        }

        return [
            'pergunta' => trim((string) $decodificado['pergunta'], "\" \n\r\t"),
            'traducao' => trim((string) ($decodificado['traducao'] ?? ''), "\" \n\r\t"),
        ];
    }

    // mb_substr corta no meio de uma palavra quando o texto passa do limite -
    // isso deixava traduções cortadas de forma feia. Corta no último espaço
    // antes do limite. Chinês/japonês não usam espaço entre palavras, então
    // cai pra pontuação (。！？，、e equivalentes ocidentais) nesses casos.
    // Mesma lógica usada em FraseDoDia::truncarPreservandoPalavras.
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

    // Usado quando a tentativa não chega a gerar nota (áudio vazio ou
    // conteúdo impróprio) - mesmo assim consome uma tentativa e uma chamada
    // de IA de verdade (transcrição), então tem que contar pro limite de
    // MAX_TENTATIVAS_POR_PERGUNTA, senão dá pra ficar gravando áudio vazio
    // pra sempre sem nunca fechar a pergunta.
    // Mapeia o nome do idioma (ex: "Inglês") pra sigla ISO-639-1 (ex: "en") -
    // hint pro Whisper na transcrição do áudio de resposta (ver comentário em
    // OpenAiTranscribe::transcrever).
    private static function siglaIdioma(PDO $pdo, string $nomeIdioma): ?string
    {
        $stmt = $pdo->prepare("SELECT sigla FROM idiomas WHERE idioma = :nome LIMIT 1");
        $stmt->execute([':nome' => $nomeIdioma]);
        return $stmt->fetch(PDO::FETCH_ASSOC)['sigla'] ?? null;
    }

    private static function registrarTentativaSemNota(PDO $pdo, int $perguntaId, int $tentativaAtual, string $transcricao): bool
    {
        $esgotou = $tentativaAtual >= self::MAX_TENTATIVAS_POR_PERGUNTA;

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("
            UPDATE perguntas_ia
            SET status_id = :status_id, tentativas = :tentativas, transcricao = :transcricao
            WHERE id = :id
        ");
        $stmt->execute([
            ':status_id' => $esgotou ? 1 : 0,
            ':tentativas' => $tentativaAtual,
            ':transcricao' => $transcricao,
            ':id' => $perguntaId,
        ]);

        return $esgotou;
    }

    public static function responder(
        PDO $pdo,
        OpenAiChat $chat,
        OpenAiTranscribe $transcribe,
        int $user_id,
        int $perguntaId,
        string $caminhoAudio,
        string $mimeType,
        string $idiomaNome,
        string $idiomaNativoNome
    ): array {
        $row = self::buscarPerguntaPendente($pdo, $perguntaId, $user_id);

        if (!$row) {
            return ["success" => false, "message" => "Pergunta não encontrada ou já respondida."];
        }

        $tentativaAtual = (int) $row['tentativas'] + 1;

        $nomeArquivo = "audio." . self::extensaoParaMime($mimeType);
        $transcricaoResult = $transcribe->transcrever($caminhoAudio, $nomeArquivo, $mimeType, self::siglaIdioma($pdo, $idiomaNome));

        if ($transcricaoResult['erro']) {
            return ["success" => false, "message" => "Não foi possível transcrever o áudio: " . $transcricaoResult['mensagem']];
        }

        $transcricao = $transcricaoResult['texto'];

        // A API pode responder 200 com texto vazio (áudio silencioso, baixo
        // demais, ruído só) - sem essa checagem isso seguia pra correção com
        // uma transcrição vazia, gerando um feedback sem sentido.
        if (trim($transcricao) === '') {
            $esgotou = self::registrarTentativaSemNota($pdo, $perguntaId, $tentativaAtual, $transcricao);

            return [
                "success" => false,
                "audio_vazio" => true,
                "pode_tentar_novamente" => !$esgotou,
                "message" => $esgotou
                    ? "Não conseguimos identificar sua fala nas últimas tentativas. Vamos pra próxima pergunta."
                    : "Não conseguimos identificar sua fala no áudio. Tente gravar de novo, falando mais perto do microfone."
            ];
        }

        $nivelNome = Nivel::obterNomeDoUsuario($pdo, $user_id);

        return self::avaliarESalvarResposta($pdo, $chat, $perguntaId, $row, $tentativaAtual, $transcricao, $idiomaNome, $idiomaNativoNome, true, $nivelNome);
    }

    // Mesmo fluxo de avaliação do áudio, mas pra quem prefere digitar a
    // resposta em vez de gravar (botão "Digitar" na tela de Perguntas) - sem
    // etapa de transcrição, o texto digitado já é a resposta final.
    public static function responderTexto(
        PDO $pdo,
        OpenAiChat $chat,
        int $user_id,
        int $perguntaId,
        string $respostaTexto,
        string $idiomaNome,
        string $idiomaNativoNome
    ): array {
        $row = self::buscarPerguntaPendente($pdo, $perguntaId, $user_id);

        if (!$row) {
            return ["success" => false, "message" => "Pergunta não encontrada ou já respondida."];
        }

        $respostaTexto = trim($respostaTexto);

        if ($respostaTexto === '') {
            return ["success" => false, "message" => "Digite uma resposta."];
        }

        $tentativaAtual = (int) $row['tentativas'] + 1;

        $nivelNome = Nivel::obterNomeDoUsuario($pdo, $user_id);

        return self::avaliarESalvarResposta($pdo, $chat, $perguntaId, $row, $tentativaAtual, $respostaTexto, $idiomaNome, $idiomaNativoNome, false, $nivelNome);
    }

    private static function buscarPerguntaPendente(PDO $pdo, int $perguntaId, int $user_id): ?array
    {
        $stmt = $pdo->prepare("SELECT question, tentativas FROM perguntas_ia WHERE id = :id AND user_id = :user_id AND status_id = 0");
        $stmt->execute([':id' => $perguntaId, ':user_id' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private static function avaliarESalvarResposta(
        PDO $pdo,
        OpenAiChat $chat,
        int $perguntaId,
        array $row,
        int $tentativaAtual,
        string $resposta,
        string $idiomaNome,
        string $idiomaNativoNome,
        bool $ehAudio,
        ?string $nivelNome = null
    ): array {
        $question = $row['question'];
        $ehIniciante = $nivelNome !== null && mb_stripos($nivelNome, 'iniciante') !== false;

        // Mesma checagem já aplicada em frases/categorias - a resposta é
        // texto que o próprio usuário produziu, sem moderação nenhuma antes disso.
        if (verificarConteudoImproprio($resposta)) {
            $esgotou = self::registrarTentativaSemNota($pdo, $perguntaId, $tentativaAtual, $resposta);

            return [
                "success" => false,
                "pode_tentar_novamente" => !$esgotou,
                "message" => "A resposta contém conteúdo impróprio."
            ];
        }

        // Foco da correção muda conforme a origem: quem grava está treinando
        // fala (a transcrição pode trazer hesitação/texto desconexo, e erros
        // de pronúncia às vezes aparecem como palavras estranhas/erradas na
        // transcrição); quem digita está treinando escrita de verdade
        // (ortografia, gramática, concordância avaliadas com precisão, sem
        // margem pra "ruído de transcrição").
        if ($ehAudio) {
            $tipoResposta = "ORAL (transcrita automaticamente a partir do áudio)";
            $focoAvaliacao = "Avalie principalmente se a resposta faz sentido pra pergunta e a fluência/gramática da "
                . "fala. Como o texto vem de transcrição automática, palavras estranhas ou fora de contexto podem "
                . "indicar erro de pronúncia do aluno (e não erro de digitação) - quando notar isso, mencione no "
                . "feedback como possível problema de pronúncia daquela palavra, sem penalizar tanto quanto um erro "
                . "gramatical real.";
        } else {
            $tipoResposta = "ESCRITA (digitada pelo próprio aluno)";
            $focoAvaliacao = $ehIniciante
                ? "Avalie a escrita olhando primeiro se a resposta faz sentido pra pergunta e comunica a ideia com "
                    . "clareza - erros pequenos e esperados de quem está começando (artigo errado ou faltando, "
                    . "preposição errada, concordância verbal/nominal simples) não devem pesar muito na nota, "
                    . "mencione-os no feedback de forma encorajadora mas sem tratá-los como erro grave."
                : "Avalie com rigor a escrita: ortografia, gramática, concordância (verbal e nominal), "
                    . "pontuação e uso correto das palavras, além de se a resposta faz sentido pra pergunta. Como o "
                    . "aluno digitou a resposta, não há motivo pra tolerância com erros - aponte no feedback os erros "
                    . "de escrita mais importantes de forma específica.";
        }

        $instrucaoNivelAvaliacao = $ehIniciante
            ? "O aluno está no nível INICIANTE (A1/A2) - priorize se ele conseguiu comunicar a ideia com clareza "
                . "acima de perfeição gramatical. Erros pequenos e esperados nesse nível (artigo, preposição, tempo "
                . "verbal simples, concordância) devem reduzir pouco a nota, não muito - reserve nota baixa pra "
                . "quando a resposta realmente não faz sentido ou não responde ao que foi perguntado. O feedback "
                . "deve ser encorajador, apontando o erro sem fazer parecer grave. "
            : "";

        // Testado direto na API: gpt-5-nano confundia resposta curta/incompleta
        // com idioma errado (ex: pergunta "How old are you?", resposta "25" -
        // vinha "não está em inglês", mesmo sem nenhuma palavra em outro
        // idioma). A exceção de números/nomes próprios abaixo existe só pra
        // corrigir esse falso positivo - testado várias vezes que sem ela o
        // nano reincide, e que a exceção sozinha (sem manter "automaticamente
        // incorreta" pra palavras de outro idioma) deixava passar respostas
        // realmente em português.
        $systemPrompt = "Você é um professor de idiomas avaliando a resposta {$tipoResposta} de um aluno. Vai receber a "
            . "pergunta e a resposta do aluno. "
            . $instrucaoNivelAvaliacao
            . "REQUISITO OBRIGATÓRIO: o aluno precisa responder em {$idiomaNome} (o mesmo idioma da pergunta) - se a "
            . "resposta tiver palavras de outro idioma (verbos, artigos, conectivos, substantivos etc, incluindo do "
            . "idioma nativo do aluno), ela é automaticamente incorreta (nota baixa, no máximo 3, correto=false), "
            . "mesmo que o conteúdo em si responda bem à pergunta, e o feedback deve deixar claro que a resposta "
            . "precisa ser em {$idiomaNome}. EXCEÇÃO: números, nomes próprios e datas sozinhos (ex: \"25\", \"John\", "
            . "\"3 pm\") não têm idioma - nesse caso NÃO conte como idioma errado nem penalize por estar "
            . "\"incompleta\"/sem frase completa, avalie normalmente o conteúdo. IMPORTANTE: erro gramatical NÃO é a "
            . "mesma coisa que idioma errado - uma frase com concordância ruim, tempo verbal errado, artigo faltando "
            . "ou mal construída, mas formada 100% por palavras de {$idiomaNome}, continua no idioma CERTO (só com "
            . "nota baixa pela qualidade gramatical); só conte como idioma errado quando existir de fato uma palavra "
            . "de outro idioma no meio da frase. Nunca escreva no feedback que a resposta \"não está em {$idiomaNome}\" "
            . "ou \"contém palavras de outro idioma\" se isso não for literalmente verdade - descreva o problema real "
            . "(gramática, clareza, não responder à pergunta) em vez disso. Se estiver no idioma certo, avalie "
            . "se responde à pergunta e sua qualidade. {$focoAvaliacao} Dê nota de 0 "
            . "a 10, se está correto, e explique os principais erros em {$idiomaNativoNome} (máx 200 caracteres). "
            . "REVISÃO FINAL antes de responder: o campo \"feedback\" tem que estar INTEIRAMENTE em "
            . "{$idiomaNativoNome} do início ao fim - a única exceção é citar literalmente um trecho da resposta "
            . "do aluno como exemplo do erro; NUNCA escreva a explicação em si (a parte que você está dizendo, "
            . "não citando) em {$idiomaNome} ou em qualquer outro idioma. "
            . "Além disso, gere também o campo \"resposta_ideal\": um exemplo de resposta boa pra essa pergunta (1 a 3 "
            . "frases, máx 300 caracteres), SEMPRE em {$idiomaNome} (mesmo idioma da pergunta), mesmo quando a "
            . "resposta do aluno já estiver correta - serve de referência pro aluno comparar. "
            . 'Responda em JSON: {"nota": 0-10, "correto": true ou false, "feedback": "...", "resposta_ideal": "..."}';

        // JÁ FOI CORTADO NO MEIO DA FRASE 2x por um orçamento de tokens
        // curto demais pra "feedback" + "resposta_ideal" no mesmo JSON (900
        // ainda não era suficiente numa resposta mais longa) - 1600 é folga
        // grande o bastante pra nunca faltar espaço pros dois campos em uso
        // normal (custo extra é zero, max_tokens é só um teto, não é cobrado
        // o que não é gerado).
        $correcaoResult = $chat->completar([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => "Pergunta: {$question}\nResposta do aluno: {$resposta}"],
        ], true, 1600);

        if ($correcaoResult['erro']) {
            // Falha técnica pontual da API (ex: resposta vazia por estouro de
            // reasoning tokens) - geralmente some ao tentar de novo. Motivo
            // real só vai pro log; correcao_indisponivel deixa o front
            // mostrar mensagem amigável traduzida em vez do texto cru daqui
            // (só em português - mesmo cuidado já tomado nos outros campos
            // estruturados de erro).
            error_log("[perguntas-ia] falha ao corrigir: " . $correcaoResult['mensagem']);
            return ["success" => false, "correcao_indisponivel" => true, "message" => $correcaoResult['mensagem']];
        }

        $correcao = json_decode($correcaoResult['texto'], true);

        if (!is_array($correcao) || !isset($correcao['nota'])) {
            error_log("[perguntas-ia] JSON de correção inválido: " . $correcaoResult['texto']);
            return ["success" => false, "correcao_indisponivel" => true, "message" => "Resposta inválida da IA."];
        }

        $nota = max(0, min(10, (int) $correcao['nota']));
        $correto = (bool) ($correcao['correto'] ?? false);
        // 300 e depois 500 já cortaram no meio da explicação mesmo com a IA
        // respeitando o pedido de "máx 200/300 caracteres" no prompt - o
        // texto tá em português (mais verboso que o pedido em caracteres
        // sugere) e faz parte de um JSON com outro campo grande do lado.
        // 2000 é só uma trava de sanidade contra a IA enlouquecer (repetição
        // infinita etc) - não deve cortar NADA em uso normal, nunca mais.
        $feedback = self::truncarPreservandoPalavras((string) ($correcao['feedback'] ?? ''), 2000);
        $respostaIdeal = self::truncarPreservandoPalavras((string) ($correcao['resposta_ideal'] ?? ''), 2000);

        // Só marca como respondida (e conta pro limite) quando a resposta é
        // boa o suficiente, OU quando já esgotou as tentativas dessa pergunta
        // (não adianta deixar tentar de novo pra sempre - gasta tokens de IA
        // à toa numa pergunta que o aluno não está conseguindo acertar).
        // Enquanto isso não acontece, status_id continua 0 - getPendente()
        // devolve a mesma pergunta de novo, sem gastar uma tentativa do plano.
        $passou = $nota >= 5 && $correto;
        $esgotouTentativas = $tentativaAtual >= self::MAX_TENTATIVAS_POR_PERGUNTA;
        $statusFinal = ($passou || $esgotouTentativas) ? 1 : 0;

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("
            UPDATE perguntas_ia
            SET status_id = :status_id, tentativas = :tentativas, transcricao = :transcricao, nota = :nota, feedback = :feedback, resposta_ideal = :resposta_ideal
            WHERE id = :id
        ");
        $stmt->execute([
            ':status_id' => $statusFinal,
            ':tentativas' => $tentativaAtual,
            ':transcricao' => $resposta,
            ':nota' => $nota,
            ':feedback' => $feedback,
            ':resposta_ideal' => $respostaIdeal,
            ':id' => $perguntaId,
        ]);

        $podeTentarNovamente = !$passou && !$esgotouTentativas;

        return [
            "success" => true,
            "transcricao" => $resposta,
            "nota" => $nota,
            "correto" => $correto,
            "feedback" => $feedback,
            "pode_tentar_novamente" => $podeTentarNovamente,
            // Só manda a resposta ideal quando o treino dessa pergunta acabou
            // (acertou ou esgotou as tentativas) - antes disso mostraria o
            // "gabarito" pro aluno enquanto ele ainda pode tentar de novo.
            "resposta_ideal" => $podeTentarNovamente ? null : $respostaIdeal,
        ];
    }

    private static function extensaoParaMime(string $mimeType): string
    {
        $mapa = [
            'audio/webm' => 'webm',
            'audio/ogg' => 'ogg',
            'audio/mp4' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/mp3' => 'mp3',
            'audio/wav' => 'wav',
            'audio/x-wav' => 'wav',
        ];

        return $mapa[$mimeType] ?? 'webm';
    }
}
