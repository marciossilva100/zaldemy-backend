<?php

class FraseDoDia
{
    // Premium: 1 frase nova por dia. Limitado: 1 vitalícia (amostra grátis,
    // mesmo padrão do audio_ia_uso). Free: bloqueado. Em ambos os planos, a
    // MESMA frase pode ser respondida até MAX_TENTATIVAS_POR_FRASE vezes
    // antes de contar pro limite (ver responder()) - só esgota de verdade
    // (e passa a valer pro histórico/limite) depois da última tentativa.
    const LIMITE_DIARIO_PREMIUM = 1;
    const LIMITE_VITALICIO_LIMITADO = 1;
    const MAX_TENTATIVAS_POR_FRASE = 2;
    const MAX_TENTATIVAS_GERACAO = 5;

    // Limite de frases enviadas pro prompt da IA - mandar tudo que o usuário
    // já tem cadastrado gastaria tokens/tempo de processamento à toa,
    // principalmente pra quem tem centenas de frases. Reduzido de 50 pra 10
    // (mesmo motivo de DailyQuestionController::MAX_FRASES_PROMPT): com 50,
    // categorias com até 50 frases elegíveis (a maioria) sempre mandavam a
    // lista inteira e sem mudar pra IA.
    const MAX_FRASES_PROMPT = 10;

    // Tamanho máximo de trecho (palavras ou caracteres, conforme o idioma)
    // considerado ao montar/buscar os n-gramas do destaque de vocabulário -
    // suficiente pra capturar frases inteiras curtas sem custo quadrático
    // alto em frases muito longas.
    const MAX_TAMANHO_TRECHO = 10;

    // Trecho mínimo de 1 palavra - uma frase do aluno pode ser uma única
    // palavra (ex: "Trip"), e essa palavra sozinha ainda é vocabulário real
    // dele; excluir tamanho 1 do destaque deixava esse tipo de frase
    // estruturalmente impossível de ser reconhecida, não importa o que a IA
    // escrevesse. trechoValidoPorPalavra já filtra o tamanho 1 pela regra de
    // "palavra de conteúdo" (TAMANHO_MIN_PALAVRA_CONTEUDO) - só uma palavra
    // isolada longa o bastante conta, palavras gramaticais curtas ("it",
    // "on") continuam de fora. Bigramas têm regra mais rígida (ver
    // trechoValidoPorPalavra): só valem se AMBAS as palavras forem "de
    // conteúdo", senão pares puramente gramaticais ("and I", "on the")
    // bateriam com praticamente qualquer frase por coincidência - mas um
    // bigrama de duas palavras de conteúdo de verdade ("stay calm", "make
    // sense") é um reaproveitamento genuíno. Trechos de 3+ palavras já
    // bastam ter uma palavra de conteúdo.
    const MIN_TAMANHO_TRECHO_PALAVRAS = 1;
    const TAMANHO_MIN_PALAVRA_CONTEUDO = 4;

    // Chinês, japonês e coreano usam caracteres muito mais densos em
    // significado que os idiomas alfabéticos - 200-220 caracteres nesses
    // idiomas equivaleria a um texto MUITO mais longo/complexo (e o cartão
    // do flashcard estouraria). Usa uma faixa bem menor pra manter a frase
    // com complexidade equivalente. Mesma lógica em DailyQuestionOpenAI.
    // Iniciante recebe uma faixa bem menor - a faixa padrão (200-220) exige
    // pelo menos duas orações ligadas por conectivo (ver systemPrompt), o
    // que é complexidade demais pra quem ainda tá começando, mesmo com
    // vocabulário simples. Avançado recebe uma faixa um pouco maior - testado
    // na prática, com a mesma faixa do intermediário a IA gerava frases quase
    // idênticas em tamanho e complexidade pros dois níveis; um pouco mais de
    // espaço ajuda a instrução de vocabulário/estrutura mais elaborada (ver
    // systemPrompt) a se manifestar de verdade, não só na teoria do prompt.
    // Sem distinção de plano de propósito - a Frase do Dia do limitado é uma
    // amostra VITALÍCIA única (usa 1 vez na vida, nunca mais até virar
    // premium, ver LIMITE_VITALICIO_LIMITADO) - diferente de Perguntas/
    // Tradução Reversa (cota DIÁRIA, se repete todo dia pro limitado), não
    // existe exposição de custo recorrente aqui que justifique encurtar o
    // texto ou limitar a voz natural só dessa única vez (pedido explícito
    // do usuário - ver também CONTEXTOS_AUDIO_SEM_LIMITE_QUALQUER_PLANO em
    // controller/tts.php, que libera a voz natural sem cota pra qualquer
    // plano nessa tela específica).
    private static function faixaCaracteresPara(string $idiomaNome, ?string $nivelNome = null): array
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
        $ehAvancado = $nivelNome !== null && mb_stripos($nivelNome, 'avan') !== false;

        // Reduzido de [90,110]/[30,45] - o próprio prompt (ver $systemPrompt
        // abaixo) reconhecia que uma frase de 1 oração só "SEMPRE fica curta
        // demais" pra esse teto, ou seja, o iniciante nunca recebia uma frase
        // de verdade curta. Reportado como "muito grande" pro A1/A2 real.
        if ($ehIniciante) {
            return $ehCjk ? [16, 22] : [45, 60];
        }

        if ($ehAvancado) {
            return $ehCjk ? [90, 110] : [230, 260];
        }

        return $ehCjk ? [60, 90] : [200, 220];
    }

    // Tradução tende a ficar um pouco mais longa que o original (idiomas
    // alfabéticos) ou seguir a mesma densidade (CJK) - dá uma margem
    // proporcional ao máximo já calculado pro idioma, em vez de um número
    // fixo que corta traduções em idiomas CJK bem antes da hora ou trunca
    // sem folga nenhuma nos idiomas alfabéticos.
    private static function limiteTraducaoPara(string $idiomaNome, ?string $nivelNome = null): int
    {
        [, $max] = self::faixaCaracteresPara($idiomaNome, $nivelNome);

        return (int) round($max * 1.3);
    }

    public static function contarHoje(PDO $pdo, int $user_id): int
    {
        $sql = "SELECT COUNT(*) as total FROM frase_dia_ia
                WHERE user_id = :user_id AND status_id = 1
                  AND DATE(data_criacao) = CURDATE()";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    }

    public static function contarTotal(PDO $pdo, int $user_id): int
    {
        $sql = "SELECT COUNT(*) as total FROM frase_dia_ia
                WHERE user_id = :user_id AND status_id = 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    }

    // O limitado pode continuar vendo/respondendo a frase pendente no mesmo
    // dia em que ela foi gerada (a amostra vitalícia só é "gasta" de verdade
    // quando ele responde), mas se voltar em outro dia sem ter respondido,
    // a amostra é considerada perdida - senão a amostra grátis ficaria
    // disponível pra sempre, bastando nunca responder.
    private static function temPendenteExpirada(PDO $pdo, int $user_id): bool
    {
        $sql = "SELECT COUNT(*) as total FROM frase_dia_ia
                WHERE user_id = :user_id AND status_id = 0
                  AND DATE(data_criacao) < CURDATE()";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'] > 0;
    }

    // Pendência de HOJE em outro par de idiomas (ex: gerou a frase em
    // português->inglês e trocou pra português->francês antes de responder)
    // - sem essa checagem, o limite diário/vitalício só conta quando a frase
    // é respondida (status_id = 1), e getPendente() só olha o par ATUAL, então
    // trocar de par repetidamente antes de responder deixava acumular 1
    // pendente por par sem nenhuma contar pro limite.
    private static function getPendenteOutroPar(PDO $pdo, int $user_id): ?array
    {
        $sql = "SELECT inat.sigla AS idioma_nativo_sigla, iapr.sigla AS idioma_aprender_sigla
                FROM frase_dia_ia f
                LEFT JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprender
                    AND ir.id_user = :user_id1
                LEFT JOIN idiomas inat ON inat.id = f.idioma_nativo
                LEFT JOIN idiomas iapr ON iapr.id = f.idioma_aprender
                WHERE f.user_id = :user_id2 AND f.status_id = 0
                  AND DATE(f.data_criacao) = CURDATE()
                  AND ir.id IS NULL
                ORDER BY f.id DESC LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id1' => $user_id, ':user_id2' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function verificarAcesso(PDO $pdo, int $user_id, int $plano): ?array
    {
        if (($plano === 1 || $plano === 3) && ($pendenteOutroPar = self::getPendenteOutroPar($pdo, $user_id))) {
            return [
                "success" => false,
                "pendente_outro_par" => true,
                "idioma_nativo_sigla" => $pendenteOutroPar['idioma_nativo_sigla'],
                "idioma_aprender_sigla" => $pendenteOutroPar['idioma_aprender_sigla'],
            ];
        }

        if ($plano === 1) {
            if (self::contarHoje($pdo, $user_id) >= self::LIMITE_DIARIO_PREMIUM) {
                return ["success" => false, "limite_atingido" => true, "message" => "Você já fez a frase do dia de hoje. Volte amanhã!"];
            }
            // Mesmo gate de contarFrasesEstudadas() aplicado lá embaixo em
            // obterFraseDoDia() - sem repetir aqui, o selo "disponível hoje"
            // (Home/ModalIA) aparecia mesmo sem nenhuma frase estudada no
            // par de idioma atual (ex: acabou de trocar o idioma nativo),
            // só pra bloquear depois que o aluno já tinha entrado na tela.
            if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
                return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear a frase do dia."];
            }
            return null;
        }

        if ($plano === 3) {
            if (self::contarTotal($pdo, $user_id) >= self::LIMITE_VITALICIO_LIMITADO || self::temPendenteExpirada($pdo, $user_id)) {
                return ["success" => false, "limite_atingido" => true, "message" => "Você já usou sua amostra grátis da frase do dia. Vire premium para ter acesso diário."];
            }
            if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
                return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear a frase do dia."];
            }
            return null;
        }

        return ["success" => false, "premium_necessario" => true, "message" => "A frase do dia é um recurso exclusivo do plano Premium."];
    }

    // O seletor de categoria só faz sentido ANTES de gerar a frase de hoje -
    // se já existe uma pendente (gerada hoje, ainda não respondida) ou o
    // aluno já bateu o limite diário, mostrar o seletor de novo não muda
    // nada (a escolha de categoria só é usada na hora de gerar conteúdo
    // novo). Pedido do usuário: essa tela só aparece 1x por dia.
    public static function precisaEscolherCategoria(PDO $pdo, int $user_id, int $plano): bool
    {
        if (self::verificarAcesso($pdo, $user_id, $plano) !== null) {
            return false;
        }

        return self::getPendente($pdo, $user_id) === null;
    }

    // Só considera pendente de HOJE - uma pendência esquecida de um dia
    // anterior (ex: usuário nunca voltou pra usar a 2ª tentativa) não pode
    // ficar bloqueando a geração da frase nova do premium pra sempre. Pro
    // limitado isso nunca chega a importar aqui: uma pendência de dia
    // anterior já é barrada antes, em verificarAcesso() (temPendenteExpirada).
    // Só considera pendente do PAR DE IDIOMAS ATUAL do usuário (JOIN com
    // idioma_referencia) - sem isso, trocar de idioma aprendendo no mesmo
    // dia (ex: inglês -> lituano) continuava devolvendo a frase pendente
    // antiga, gerada no idioma anterior, porque a tabela não guardava qual
    // par de idiomas gerou cada linha (reportado: "treino permite acessar
    // com frases em inglês mesmo com o idioma da Home setado pra outro").
    private static function getPendente(PDO $pdo, int $user_id): ?array
    {
        $sql = "SELECT f.id, f.frase, f.frase_traducao
                FROM frase_dia_ia f
                INNER JOIN idioma_referencia ir
                    ON ir.idioma_nativo = f.idioma_nativo
                    AND ir.idioma_aprender = f.idioma_aprender
                    AND ir.id_user = :user_id
                WHERE f.user_id = :user_id AND f.status_id = 0
                  AND DATE(f.data_criacao) = CURDATE()
                ORDER BY f.id DESC LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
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
                FROM frase_dia_ia f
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
    // significa que o aluno já estudou aquele conteúdo. Mesma checagem usada
    // em DailyQuestionOpenAI::contarFrasesEstudadas.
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

    // $phrases: frases do próprio usuário no par de idioma atual (mesmo
    // filtro usado em Perguntas) - a frase gerada usa palavras/temas
    // parecidos com o que o aluno já estuda, em vez de ser genérica. Sem
    // frases suficientes, bloqueia (mesmo padrão de Perguntas) em vez de
    // gerar algo genérico que não cumpriria a promessa de personalização.
    // Gera também a tradução pro idioma nativo - a tela funciona como um
    // flashcard (frente = frase gerada, verso = tradução).
    public static function obterFraseDoDia(PDO $pdo, OpenAiChat $chat, int $user_id, string $idiomaNome, string $idiomaNativoNome, array $phrases = [], ?string $nivelNome = null, ?array $categoriaIds = null): array
    {
        $nivelNome = $nivelNome ?? Nivel::nomeParaPrompt(null);
        $pendente = self::getPendente($pdo, $user_id);

        if ($pendente && !empty($pendente['frase_traducao'])) {
            $todasFrases = self::getTodasFrasesElegiveis($pdo, $user_id);

            return [
                "success" => true,
                "id" => (int) $pendente['id'],
                "frase" => $pendente['frase'],
                "traducao" => $pendente['frase_traducao'],
                "frase_destacada" => self::destacarPalavrasConhecidas($pendente['frase'], $todasFrases, $idiomaNome),
            ];
        }

        // Pendência órfã (gerada antes da coluna frase_traducao existir) - descarta
        // e gera uma nova em vez de mostrar um flashcard sem verso.
        if ($pendente) {
            $pdo->prepare("DELETE FROM frase_dia_ia WHERE id = :id")->execute([':id' => $pendente['id']]);
        }

        if (self::contarFrasesEstudadas($pdo, $user_id) < 3) {
            return ["success" => false, "conteudo_insuficiente" => true, "message" => "Treine pelo menos 3 frases nos flashcards para desbloquear a frase do dia."];
        }

        // Só filtra frases vazias - NÃO exige mais de 1 palavra nem um total
        // mínimo aqui: quem já passou no gate de contarFrasesEstudadas() tem
        // conteúdo suficiente pra IA usar, mesmo que as frases individuais
        // sejam curtas (ex: só "Trip"). O prompt (via $vocabularioEscasso)
        // já lida com pouco vocabulário sem precisar bloquear o recurso.
        $phrases = array_values(array_filter($phrases, fn($p) => trim($p) !== ''));

        // $phrases já vem limitado (getFrasesDoUsuario) e ordenado por
        // prioridade de treino - embaralha só a ordem de apresentação, sem
        // mudar quais frases entram.
        shuffle($phrases);

        // Mesma lista (já filtrada e embaralhada) usada no prompt e no
        // destaque - o destaque só deve marcar o que a IA realmente viu.
        $phrasesOriginais = $phrases;

        [$min, $max] = self::faixaCaracteresPara($idiomaNome, $nivelNome);
        $limiteTraducao = self::limiteTraducaoPara($idiomaNativoNome, $nivelNome);
        // truncarPreservandoPalavras (não mb_substr cru) - um corte no meio
        // de uma palavra dava matéria-prima quebrada pra IA (ex: aluno
        // iniciante com frase longa cadastrada, cortada em "...visitin"),
        // mesmo a IA lidando bem com isso na prática, nunca deveria mandar
        // palavra cortada como entrada.
        $phrasesText = implode("\n", array_map(fn($p) => self::truncarPreservandoPalavras($p, $max), $phrases));

        // Quando o aluno tem pouco vocabulário estudado (ex: acabou de passar
        // no gate de 3 frases treinadas, todas curtas), exigir 80% de uso desse
        // vocabulário bate de frente com o requisito de tamanho da frase -
        // forçaria repetir sempre as mesmas poucas palavras de forma forçada.
        // Relaxa a exigência de vocabulário nesse caso, priorizando uma frase
        // natural e no tamanho certo.
        $totalPalavrasEstudadas = array_sum(array_map('str_word_count', $phrases));
        $vocabularioEscasso = $totalPalavrasEstudadas < 40;

        $instrucaoVocabulario = $vocabularioEscasso
            ? "O aluno ainda tem pouco vocabulário estudado. Use o que fizer sentido das frases dele a seguir, mas "
                . "tem liberdade de completar com palavras comuns do idioma pra formar uma frase natural e completa - "
                . "não force repetir sempre as mesmas palavras só pra bater um percentual; priorize soar natural e "
                . "ficar no tamanho certo."
            // Testado direto na API: a versão anterior pedia pra usar o
            // MÁXIMO de trechos possível, e mesmo com os avisos de coerência
            // logo depois, a IA continuava colando frases de temas de vida
            // totalmente diferentes (ex: "nasci no Brasil" + "amo
            // computadores" + "vou pra academia toda manhã" + "preciso de
            // motivação" numa lista só de fatos soltos ligados por "e"/
            // "então" - reportado pelo usuário como falta de sentido/coesão).
            // Trocado o incentivo de "usar o máximo" por "coerência antes de
            // quantidade" (mesmo princípio já corrigido em
            // DailyQuestionOpenAI.php) - testado de novo com o mesmo lote de
            // frases desconexas, sem repetir esse tipo de mistura.
            //
            // Efeito colateral descoberto depois (usuário reportou só ver
            // conteúdo de uma categoria específica): "prefira usar só 1
            // frase como base" fazia a IA ancorar quase sempre num tema só
            // por geração. Trocado pra "combine quando for plausível" - mas
            // essa mudança ficou CONTRADITÓRIA com a instrução de tamanho
            // (ver $systemPrompt abaixo), que dizia "nunca acrescente um
            // segundo assunto sem relação" bem ao lado de "sempre que for
            // plausível, combine temas diferentes" - duas instruções
            // puxando o modelo pra direções opostas na mesma resposta.
            // Resultado: o EXATO bug original voltou (usuário reportou de
            // novo o mesmo exemplo "nasci no Brasil" + "amo computadores" +
            // "entender como funciona" + "motivação" + "inspirar outros").
            // Reconciliado com um teto numérico explícito (mesma técnica que
            // funcionou em TraducaoReversaOpenAI::obterTexto): no máximo 2
            // frases-fonte por frase, nunca 3+, e a instrução de tamanho
            // (abaixo) e de mistura de categoria (aqui) agora dizem a MESMA
            // coisa em vez de coisas opostas. Testado com o lote exato do
            // bug reportado (17 gerações, ver commit) sem reproduzir mais o
            // encadeamento de 3+ fatos soltos.
            : "Monte a frase usando trechos das frases que o aluno já estuda a seguir - elas são a matéria-prima "
                . "principal da frase, não apenas uma referência solta de vocabulário. LIMITE RÍGIDO: NUNCA use "
                . "trechos de mais de 2 frases-fonte diferentes na mesma frase final - mesmo que o aluno tenha "
                . "várias frases de temas variados disponíveis, combine no máximo 2 delas, e só quando as duas "
                . "realmente formarem uma cena real única (ex: uma situação sobre compras pode mencionar algo de "
                . "saúde, tipo comprar remédio numa farmácia, antes de uma viagem). ESSE LIMITE DE 2 VALE TAMBÉM "
                . "QUANDO AS FRASES SÃO DO MESMO TEMA/CATEGORIA - frases sobre o mesmo assunto (ex: várias sobre "
                . "cozinhar) encaixam fácil umas nas outras justamente por serem parecidas, o que é uma armadilha: "
                . "\"I slice vegetables thin for the salad... I want to taste the dish to adjust the seasoning... "
                . "before I clean the counter and organize the kitchen\" está ERRADO mesmo sendo tudo sobre "
                . "culinária e mesmo soando fluente - são 3 frases-fonte diferentes encadeadas, não 2. Escolha só "
                . "as 2 melhores (ou 1) desse mesmo grupo temático, nunca 3 ou mais, mesmo que combinem bem entre "
                . "si. Se nenhum par de 2 frases "
                . "combinar bem, use só 1 frase-fonte como base (nunca 0, nunca 3+) - coerência sempre vem antes de "
                . "quantidade de trechos ou de variar categorias. O conteúdo (tema, ação, situação) tem que vir "
                . "claramente do que está nessas frases, não de uma ideia nova inventada do zero. As "
                . "frases do aluno vêm de conversas soltas e diferentes entre si - "
                . "muitas só fazem sentido dentro do contexto original delas (ex: uma resposta a alguém específico, "
                . "uma instrução dirigida a outra pessoa, um assunto que não tem nada a ver com outra frase da "
                . "lista). NUNCA encadeie 3 ou mais frases-fonte sobre assuntos de vida diferentes (ex: onde "
                . "nasceu + hobby + academia + objetivo de aprendizado + motivação + sonho futuro) numa lista de "
                . "fatos colados por 'e'/'porque'/'então' - isso é ERRADO mesmo que cada fato individual esteja "
                . "gramaticalmente correto e mesmo que ajude a bater o tamanho pedido; vira uma lista de fatos "
                . "soltos sem lógica entre si, não uma frase natural. CUIDADO ESPECIAL: quando as frases do aluno "
                . "forem afirmações soltas sobre a vida/identidade dele (onde nasceu, do que gosta, no que "
                . "trabalha, o que deseja), a tentação natural é escrever uma frase de AUTOAPRESENTAÇÃO "
                . "encadeando várias delas com 'e' (ex: \"Nasci no Brasil e amo trabalhar com computadores, e "
                . "estou tentando entender como funciona porque preciso de motivação para continuar e espero "
                . "inspirar outras pessoas.\") - isso é o MESMO erro de listar fatos soltos, só disfarçado de "
                . "gênero de texto válido. Escolha só 1 (ou, seguindo o limite acima, no máximo 2) desses fatos e "
                . "elabore uma cena curta e específica em torno dele, em vez de listar quem a pessoa é. A frase "
                . "final tem que soar como se fosse "
                . "dita por UM narrador, sobre UMA única cena que ele quer contar. Se um trecho só encaixar "
                . "ajustando pessoa gramatical ou tempo verbal pra combinar com o resto, ajuste; se não der pra "
                . "encaixar sem parecer forçado, não use esse trecho.";

        $ehIniciante = mb_stripos($nivelNome, 'iniciante') !== false;

        $systemPrompt = "Você é um professor de idiomas escrevendo uma frase de exemplo em {$idiomaNome} pra um aluno "
            . "de nível {$nivelNome}. Ajuste o vocabulário e a complexidade gramatical da frase pro nível dele - "
            . "intermediário pode incluir conectivos e tempos verbais variados; avançado precisa se destacar "
            . "claramente do intermediário: use vocabulário menos comum (não óbvio, nada de palavras básicas de "
            . "novo), expressões idiomáticas ou phrasal verbs quando fizer sentido, oração subordinada (relativa, "
            . "condicional ou concessiva) e variação de tempo/modo verbal - não apenas mais uma oração colada com "
            . "'e'/'porque'. "
            . ($ehIniciante ? "REGRAS RÍGIDAS pro iniciante (nível A1/A2 real, não confundir com intermediário): "
                . "(1) só presente simples ou passado simples - NUNCA tempos compostos/perfeitos, condicionais, ou "
                . "futuro com estruturas elaboradas; (2) UMA ÚNICA oração, sem nenhum conectivo de subordinação "
                . "(porque/que/embora/se/quando e equivalentes) - pra chegar no tamanho pedido, elabore com MAIS "
                . "DETALHE na MESMA oração (advérbios de tempo/lugar/frequência, um complemento extra), nunca "
                . "ligando uma 2ª oração; (3) só vocabulário do dia a dia mais comum (objetos, ações e lugares "
                . "básicos) - PROIBIDO phrasal verbs, expressões idiomáticas ou termos técnicos/abstratos. " : "")
            . "REQUISITO MAIS IMPORTANTE: a frase precisa ter entre {$min} e {$max} caracteres, contando espaços e "
            . "pontuação - conte os caracteres mentalmente antes de responder e, se estiver fora dessa faixa, "
            . "reescreva até acertar. Frases curtas de uma oração só (tipo 'I like coffee.') SEMPRE ficam curtas "
            . "demais. IMPORTANTE: pra chegar no tamanho certo, a PRIMEIRA opção é sempre elaborar com MAIS "
            . "DETALHE sobre a MESMA cena/ideia central (quando, onde, por quê, como a pessoa se sente, o que ela "
            . "pretende fazer a respeito) - essa é a forma mais segura de crescer a frase sem perder coerência. "
            . "Só recorra a combinar com uma 2ª frase-fonte (ver regra de limite mais abaixo) se elaborar detalhe "
            . "não bastar pra atingir o tamanho, e nunca vá além dessas 2 frases-fonte só pra ganhar caracteres. "
            . "Uma frase mais longa mas sobre UMA cena só é sempre melhor que uma frase no tamanho certo que "
            . "mistura vários assuntos de vida sem relação. A frase deve ser natural e do dia a dia, adequada pra um aluno ler em "
            . "voz alta como exercício de pronúncia, e tem que ser inteiramente uma afirmação (declarativa) do "
            . "início ao fim - nenhuma oração dentro da frase pode ser uma pergunta, nem mesmo uma pergunta "
            . "retórica ou tag question (tipo 'certo?', 'não é?'); o texto final não pode conter nenhum ponto de "
            . "interrogação. "
            . "{$instrucaoVocabulario} Gramaticalmente correta. Não repita estruturas óbvias como 'My name is'. "
            . "Revise mentalmente a frase final antes de responder pra garantir que ela é SEM REDUNDÂNCIA - nunca "
            . "use duas palavras/expressões diferentes fazendo o mesmo papel na mesma frase (ex: \"and then... "
            . "afterward\" repete a mesma ideia de sequência temporal duas vezes; o mesmo vale pra cortesia "
            . "duplicada, tipo \"please\" no início E no fim). Escolha só uma. Revise também o MODO VERBAL de cada "
            . "oração, não só o tempo, de acordo com as regras gramaticais PRÓPRIAS de {$idiomaNome} - erro comum "
            . "em línguas que têm modo subjuntivo: usar indicativo (futuro/presente) numa oração que a conjunção "
            . "exige subjuntivo. Exemplo do erro em português (só pra ilustrar o TIPO de erro, aplique a regra "
            . "equivalente de {$idiomaNome} se ela existir nesse idioma): depois de \"para que\", \"embora\", "
            . "\"caso\", \"a menos que\", o verbo tem que ir pro subjuntivo (\"para que você chegue lá\", NUNCA "
            . "\"para que você chegará lá\"). Se {$idiomaNome} não tiver esse conceito de modo subjuntivo, ignore "
            . "esse exemplo e revise só as regras de modo/tempo verbal que existem de fato nesse idioma. "
            . "O campo \"frase\" tem que conter SÓ a frase final em si, ESCRITA INTEIRAMENTE EM {$idiomaNome} do "
            . "início ao fim (nunca troque de idioma no meio nem responda em outro idioma) - nunca inclua "
            . "comentários, explicações ou qualquer menção de como/por que você combinou as frases do aluno. "
            . "Produza também a tradução dela em {$idiomaNativoNome} (campo \"traducao\") - natural e idiomática, "
            . "não literal palavra por palavra, mas fiel ao sentido. CUIDADO: mantenha a MESMA pessoa gramatical "
            . "(narrador) em TODOS os verbos da tradução, sem trocar no meio - se a frase original é toda narrada "
            . "em primeira pessoa (\"I slice... I taste... I clean\"), a tradução tem que estar inteira em "
            . "primeira pessoa também (\"eu fatio... eu provo... eu limpo\"), nunca um verbo isolado indo pra "
            . "outra pessoa/conjugação por engano (ex: \"eu fatiou\" está ERRADO - é 3ª pessoa misturada numa "
            . "frase em 1ª pessoa; o certo é \"eu fatiei\"). Revise cada verbo da tradução antes de responder. "
            . "CUIDADO TAMBÉM COM TEMPO VERBAL MISTURADO SEM MOTIVO: se duas orações da tradução se referem à "
            . "MESMA linha do tempo (ex: duas ações futuras dentro da mesma cena), use a MESMA forma verbal nas "
            . "duas, nunca registros diferentes pra expressar o mesmo tempo (ex: em português, \"vou à loja e "
            . "comprarei pão\" está ERRADO - mistura o futuro perifrástico \"vou\" com o futuro simples "
            . "\"comprarei\" pra duas ações da mesma cena futura; o certo é escolher só uma forma pras duas: "
            . "\"vou à loja e compro pão\" ou \"irei à loja e comprarei pão\"). Aplique esse mesmo cuidado de "
            . "consistência em {$idiomaNativoNome}, usando as formas verbais que esse idioma realmente tem "
            . "disponíveis pra expressar a mesma ideia de tempo. "
            . 'Responda em JSON: {"frase": "...", "traducao": "..."}';

        $userContent = "Frases que o aluno já estuda:\n" . $phrasesText;

        // O prompt já pede a faixa certa de caracteres, mas a IA nem sempre
        // obedece à risca - tenta de novo (até MAX_TENTATIVAS_GERACAO vezes)
        // até a frase cair de fato nessa faixa, em vez de confiar só na
        // instrução.
        $frase = null;
        $traducao = null;

        for ($tentativa = 1; $tentativa <= self::MAX_TENTATIVAS_GERACAO; $tentativa++) {
            $resultado = $chat->completar([
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userContent],
            ], true, 400);

            if ($resultado['erro']) {
                return ["success" => false, "message" => "Não foi possível gerar a frase: " . $resultado['mensagem']];
            }

            $decodificado = json_decode($resultado['texto'], true);

            if (!is_array($decodificado) || empty($decodificado['frase'])) {
                return ["success" => false, "message" => "Resposta inválida da IA."];
            }

            $fraseCandidata = trim((string) $decodificado['frase'], "\" \n\r\t");
            $traducaoCandidata = trim((string) ($decodificado['traducao'] ?? ''), "\" \n\r\t");

            // Se saiu curta ou longa demais, tenta ajustar a MESMA frase (tarefa
            // mais fácil pro modelo acertar do que gerar já com o tamanho certo
            // do zero) antes de desistir e regenerar tudo de novo.
            if (mb_strlen($fraseCandidata) < $min) {
                $expandida = self::expandirFrase($chat, $fraseCandidata, $idiomaNome, $idiomaNativoNome, $min, $max);
                if ($expandida !== null) {
                    $fraseCandidata = $expandida['frase'];
                    $traducaoCandidata = $expandida['traducao'];
                }
            } elseif (mb_strlen($fraseCandidata) > $max) {
                $encurtada = self::encurtarFrase($chat, $fraseCandidata, $idiomaNome, $idiomaNativoNome, $min, $max);
                if ($encurtada !== null) {
                    $fraseCandidata = $encurtada['frase'];
                    $traducaoCandidata = $encurtada['traducao'];
                }
            }

            // Além do tamanho, a frase nunca pode virar pergunta (nem retórica/tag
            // question) no meio - o prompt já pede isso, mas confere aqui também
            // em vez de confiar só na instrução.
            $temInterrogacao = mb_strpos($fraseCandidata, '?') !== false;

            // O prompt já pede "no máximo 2 frases-fonte", mas isso é só uma
            // instrução de linguagem natural - confirmado com 50 gerações
            // reais que 16% delas ainda combinavam 3+ fontes, principalmente
            // quando as frases do pool são do mesmo tema e "encaixam bem"
            // juntas. Verifica de verdade em vez de confiar só na instrução.
            $excedeuFontes = count(RotacaoFrasesIA::frasesFonteDetectadas($phrasesOriginais, $fraseCandidata)) > 2;

            if (mb_strlen($fraseCandidata) >= $min && mb_strlen($fraseCandidata) <= $max && !$temInterrogacao && !$excedeuFontes) {
                $frase = $fraseCandidata;
                $traducao = self::truncarPreservandoPalavras($traducaoCandidata, $limiteTraducao);
                break;
            }

            // Guarda a última tentativa como fallback caso nenhuma acerte a faixa
            // exata - mantém a frase completa (mesmo que um pouco fora da faixa)
            // em vez de truncar no meio de uma oração, o que deixaria o final sem
            // sentido. A tradução também não é truncada pelo mesmo motivo.
            $frase = $fraseCandidata;
            $traducao = $traducaoCandidata;
        }

        // Garante a conexão viva antes de escrever - o loop acima pode ter
        // levado dezenas de segundos em chamadas à OpenAI, tempo suficiente
        // pra hospedagem derrubar uma conexão MySQL ociosa (ver
        // garantirConexaoViva() em server.php).
        garantirConexaoViva($pdo);

        // Grava junto o par de idiomas atual (via subquery em idioma_referencia)
        // pra getPendente() conseguir filtrar por ele depois - ver comentário lá.
        // categoria_ids_escolhidos: só preenche quando o aluno escolheu à mão
        // (null em geração automática) - ver obterCategoriaEscolhidaHoje.
        $categoriaIdsStr = !empty($categoriaIds) ? implode(',', $categoriaIds) : null;
        $stmt = $pdo->prepare("
            INSERT INTO frase_dia_ia (user_id, frase, frase_traducao, status_id, idioma_nativo, idioma_aprender, categoria_ids_escolhidos)
            SELECT :user_id, :frase, :traducao, 0, ir.idioma_nativo, ir.idioma_aprender, :categoria_ids
            FROM idioma_referencia ir WHERE ir.id_user = :user_id2
        ");
        $stmt->execute([':user_id' => $user_id, ':frase' => $frase, ':traducao' => $traducao, ':categoria_ids' => $categoriaIdsStr, ':user_id2' => $user_id]);
        // Captura o id JÁ AQUI - RotacaoFrasesIA::registrarUsadas() abaixo faz
        // seu próprio INSERT/DELETE na mesma conexão, e lastInsertId() reflete
        // só a última instrução executada (não a última que gerou auto-
        // increment na sessão) - chamar lastInsertId() depois disso retornava
        // 0 sempre que a rotação detectava alguma frase usada (confirmado
        // isolado: INSERT->1, depois de um INSERT+DELETE em outra tabela->0).
        $novoId = (int) $pdo->lastInsertId();

        // Marca quais frases do pool foram de fato usadas nesta geração,
        // pra elas saírem de circulação por um tempo (ver RotacaoFrasesIA).
        RotacaoFrasesIA::registrarUsadas($pdo, $user_id, $phrasesOriginais, $frase);

        return [
            "success" => true,
            "id" => $novoId,
            "frase" => $frase,
            "traducao" => $traducao,
            // Contra TODO o catálogo elegível do usuário, não só o pool de até
            // 50 frases usado nesta geração - senão o destaque nunca marca
            // palavra conhecida que só aparece em frases de fora do pool
            // sorteado desta vez (mesmo catálogo já usado no ramo de
            // pendência acima, em getPendente/$todasFrases - eram
            // inconsistentes, reportado pelo usuário como "não mostra todas
            // as palavras que já estudo").
            "frase_destacada" => self::destacarPalavrasConhecidas($frase, self::getTodasFrasesElegiveis($pdo, $user_id), $idiomaNome),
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

    // A IA costuma gerar contrações com apóstrofo tipográfico (U+2019, "I’ll")
    // enquanto as frases que o aluno digitou usam o apóstrofo reto (U+0027,
    // "I'll") - sem normalizar, as duas formas tokenizam igual mas nunca batem
    // como string, quebrando o destaque de qualquer trecho com contração. Só
    // usado nas chaves de comparação, nunca no texto exibido.
    private static function normalizarApostrofo(string $texto): string
    {
        return str_replace('’', "'", $texto);
    }

    // Constrói o conjunto de todos os n-gramas (sequências contíguas de 2+
    // palavras, até MAX_TAMANHO_TRECHO) presentes nas frases do aluno, pra
    // busca O(1) por trecho candidato.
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

            for ($tam = $maxTam; $tam >= self::MIN_TAMANHO_TRECHO_PALAVRAS; $tam--) {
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

    // mb_substr corta no meio de uma palavra quando o texto passa do limite -
    // isso deixava traduções cortadas de forma feia (ex: "vale a pen" em vez
    // de "vale a pena..."). Corta no último espaço antes do limite. Chinês/
    // japonês não usam espaço entre palavras, então cai pra pontuação (。！？，、
    // e equivalentes ocidentais) como ponto de corte nesses casos.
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

    // Expande uma frase curta demais em vez de descartar e gerar tudo de novo -
    // pedir pra IA completar um texto existente até um tamanho é uma tarefa
    // mais confiável do que pedir pra acertar o tamanho certo já na primeira
    // geração.
    private static function expandirFrase(OpenAiChat $chat, string $frase, string $idiomaNome, string $idiomaNativoNome, int $min, int $max): ?array
    {
        $tamanhoAtual = mb_strlen($frase);

        $prompt = "A frase a seguir, em {$idiomaNome}, tem {$tamanhoAtual} caracteres e está curta demais. Reescreva "
            . "ela adicionando um detalhe ou uma oração extra (ligada por 'e', 'porque', 'quando', 'mas', 'já que', "
            . "etc.), mantendo o sentido original, até ficar com EXATAMENTE entre {$min} e {$max} caracteres no total. "
            . "A frase reescrita tem que continuar em {$idiomaNome} (nunca mude de idioma). Também gere a tradução "
            . "em {$idiomaNativoNome}. Frase original: \"{$frase}\". "
            . 'Responda em JSON: {"frase": "...", "traducao": "..."}';

        $resultado = $chat->completar([
            ['role' => 'system', 'content' => $prompt],
        ], true, 400);

        if ($resultado['erro']) {
            return null;
        }

        $decodificado = json_decode($resultado['texto'], true);

        if (!is_array($decodificado) || empty($decodificado['frase'])) {
            return null;
        }

        return [
            'frase' => trim((string) $decodificado['frase'], "\" \n\r\t"),
            'traducao' => trim((string) ($decodificado['traducao'] ?? ''), "\" \n\r\t"),
        ];
    }

    // Encurta uma frase longa demais em vez de truncar o texto cru - truncar
    // corta no meio de uma oração (ex: "...and I'll stay focused to", sem
    // terminar o pensamento), o que é pior que a frase ficar um pouco fora da
    // faixa de tamanho. Pedir pra IA reescrever mais curta preserva o sentido
    // e garante que a frase termine de forma gramaticalmente completa.
    private static function encurtarFrase(OpenAiChat $chat, string $frase, string $idiomaNome, string $idiomaNativoNome, int $min, int $max): ?array
    {
        $tamanhoAtual = mb_strlen($frase);

        $prompt = "A frase a seguir, em {$idiomaNome}, tem {$tamanhoAtual} caracteres e está longa demais. Reescreva "
            . "ela removendo um detalhe ou uma oração, mantendo o sentido principal, até ficar com EXATAMENTE entre "
            . "{$min} e {$max} caracteres no total. A frase reescrita precisa terminar de forma completa (nunca "
            . "cortada no meio de uma oração) e continuar em {$idiomaNome} (nunca mude de idioma). Também gere a "
            . "tradução em {$idiomaNativoNome}. Frase original: "
            . "\"{$frase}\". "
            . 'Responda em JSON: {"frase": "...", "traducao": "..."}';

        $resultado = $chat->completar([
            ['role' => 'system', 'content' => $prompt],
        ], true, 400);

        if ($resultado['erro']) {
            return null;
        }

        $decodificado = json_decode($resultado['texto'], true);

        if (!is_array($decodificado) || empty($decodificado['frase'])) {
            return null;
        }

        return [
            'frase' => trim((string) $decodificado['frase'], "\" \n\r\t"),
            'traducao' => trim((string) ($decodificado['traducao'] ?? ''), "\" \n\r\t"),
        ];
    }

    // Usado quando a tentativa não chega a gerar nota (áudio vazio ou
    // conteúdo impróprio) - mesmo assim consome uma tentativa e uma chamada
    // de IA de verdade (transcrição), então tem que contar pro limite de
    // MAX_TENTATIVAS_POR_FRASE, senão dá pra ficar gravando áudio vazio pra
    // sempre sem nunca fechar a frase (gastando tokens à toa).
    private static function registrarTentativaSemNota(PDO $pdo, int $fraseId, int $tentativaAtual, string $transcricao): bool
    {
        $esgotou = $tentativaAtual >= self::MAX_TENTATIVAS_POR_FRASE;

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("
            UPDATE frase_dia_ia
            SET status_id = :status_id, tentativas = :tentativas, transcricao = :transcricao
            WHERE id = :id
        ");
        $stmt->execute([
            ':status_id' => $esgotou ? 1 : 0,
            ':tentativas' => $tentativaAtual,
            ':transcricao' => $transcricao,
            ':id' => $fraseId,
        ]);

        return $esgotou;
    }

    public static function responder(
        PDO $pdo,
        OpenAiChat $chat,
        OpenAiTranscribe $transcribe,
        int $user_id,
        int $fraseId,
        string $caminhoAudio,
        string $mimeType,
        string $idiomaNome,
        string $idiomaNativoNome
    ): array {
        $stmt = $pdo->prepare("SELECT frase, tentativas FROM frase_dia_ia WHERE id = :id AND user_id = :user_id AND status_id = 0");
        $stmt->execute([':id' => $fraseId, ':user_id' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ["success" => false, "message" => "Frase não encontrada ou já respondida."];
        }

        $frase = $row['frase'];
        $tentativaAtual = (int) $row['tentativas'] + 1;

        // O nome do arquivo enviado pra API precisa ter a extensão certa pro
        // formato ser detectado corretamente - um mp3 com nome "audio.webm"
        // falha na transcrição.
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
            $esgotou = self::registrarTentativaSemNota($pdo, $fraseId, $tentativaAtual, $transcricao);

            return [
                "success" => false,
                "audio_vazio" => true,
                "pode_tentar_novamente" => !$esgotou,
                "message" => $esgotou
                    ? "Não conseguimos identificar sua fala nas últimas tentativas."
                    : "Não conseguimos identificar sua fala no áudio. Tente gravar de novo, falando mais perto do microfone."
            ];
        }

        // Mesma checagem já aplicada em frases/categorias - a transcrição é
        // texto que o próprio usuário falou, sem moderação nenhuma antes disso.
        if (verificarConteudoImproprio($transcricao)) {
            $esgotou = self::registrarTentativaSemNota($pdo, $fraseId, $tentativaAtual, $transcricao);

            return [
                "success" => false,
                "pode_tentar_novamente" => !$esgotou,
                "message" => "O áudio contém conteúdo impróprio."
            ];
        }

        $nivelNome = Nivel::obterNomeDoUsuario($pdo, $user_id);
        $ehIniciante = mb_stripos($nivelNome, 'iniciante') !== false;
        $instrucaoNivelLeitura = $ehIniciante
            ? "O aluno está no nível INICIANTE (A1/A2) - seja mais generoso na nota de pronúncia e fluência: "
                . "hesitação, ritmo mais lento ou uma pequena pausa entre palavras são esperados nesse nível e não "
                . "devem pesar muito na nota, reserve nota baixa só pra divergência clara (palavra trocada/omitida) "
                . "ou erro grosseiro de pronúncia. Feedback encorajador. "
            : "";

        $systemPrompt = "Você é um professor de idiomas avaliando a leitura em voz alta de um aluno. "
            . "Vai receber a frase original (em {$idiomaNome}) e a transcrição de voz-pra-texto do que o aluno disse. "
            . $instrucaoNivelLeitura
            . "REQUISITO OBRIGATÓRIO: o aluno precisa ler em {$idiomaNome} - se a transcrição estiver em outro idioma "
            . "(por exemplo, se ele leu a tradução em vez da frase original), a leitura é automaticamente incorreta "
            . "(nota no máximo 3 em todos os campos), e o feedback de pronúncia deve deixar claro que ele leu no "
            . "idioma errado. IMPORTANTE: isso só vale quando a transcrição tem de fato PALAVRAS de outro idioma - "
            . "erro de pronúncia, hesitação, palavra trocada/omitida/mal reconhecida pelo transcritor de voz NÃO é a "
            . "mesma coisa que ler no idioma errado, mesmo que o resultado pareça estranho; nunca escreva no feedback "
            . "que o aluno \"leu no idioma errado\" ou \"não leu em {$idiomaNome}\" se a transcrição continua sendo "
            . "palavras de {$idiomaNome}, só mal pronunciadas/reconhecidas. Se estiver no idioma certo, divergências "
            . "entre a frase original e a transcrição podem indicar erro de pronúncia, palavra trocada/omitida ou "
            . "hesitação - avalie gramática, pronúncia (com base na divergência da transcrição) e fluência normalmente. "
            . "Dê nota de 0 a 10 e feedback curto (máx 150 caracteres cada campo) em {$idiomaNativoNome}, gentil e "
            . "específico. "
            . "REVISÃO FINAL antes de responder: os 3 campos de feedback têm que estar INTEIRAMENTE em "
            . "{$idiomaNativoNome} do início ao fim - a única exceção é citar literalmente um trecho da "
            . "transcrição do aluno como exemplo do erro; NUNCA escreva a explicação em si (a parte que você está "
            . "dizendo, não citando) em {$idiomaNome} ou em qualquer outro idioma. "
            . 'Responda em JSON: {"nota": 0-10, "feedback_gramatica": "...", "feedback_pronuncia": "...", "feedback_fluencia": "..."}';

        // JÁ FOI CORTADO NO MEIO DA FRASE por um orçamento de tokens curto
        // demais pra 3 campos de feedback no mesmo JSON (500, depois 900,
        // ainda não bastava) - 1600 é folga grande o bastante pra nunca
        // faltar espaço pros 3 em uso normal (custo extra é zero, max_tokens
        // é só um teto, não é cobrado o que não é gerado).
        $correcaoResult = $chat->completar([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => "Frase original: {$frase}\nTranscrição: {$transcricao}"],
        ], true, 1600);

        if ($correcaoResult['erro']) {
            // Falha técnica pontual da API (ex: resposta vazia por estouro de
            // reasoning tokens) - geralmente some ao tentar de novo. O motivo
            // real só vai pro log do servidor; o campo correcao_indisponivel
            // deixa o front mostrar uma mensagem amigável e traduzida em vez
            // do texto cru daqui (que é só português, quebraria os outros 15
            // idiomas do app - mesmo cuidado já tomado nos outros campos
            // estruturados de erro).
            error_log("[frase-do-dia] falha ao corrigir: " . $correcaoResult['mensagem']);
            return ["success" => false, "correcao_indisponivel" => true, "message" => $correcaoResult['mensagem']];
        }

        $correcao = json_decode($correcaoResult['texto'], true);

        if (!is_array($correcao) || !isset($correcao['nota'])) {
            error_log("[frase-do-dia] JSON de correção inválido: " . $correcaoResult['texto']);
            return ["success" => false, "correcao_indisponivel" => true, "message" => "Resposta inválida da IA."];
        }

        $nota = max(0, min(10, (int) $correcao['nota']));
        // 250 e depois 400 já cortaram no meio da frase mesmo com a IA já
        // instruída a ficar em ~150 caracteres por campo - texto em
        // português tende a ser mais verboso que o pedido sugere. 2000 é só
        // uma trava de sanidade contra a IA enlouquecer, não deve cortar
        // NADA em uso normal, nunca mais.
        $fbGramatica = self::truncarPreservandoPalavras((string) ($correcao['feedback_gramatica'] ?? ''), 2000);
        $fbPronuncia = self::truncarPreservandoPalavras((string) ($correcao['feedback_pronuncia'] ?? ''), 2000);
        $fbFluencia = self::truncarPreservandoPalavras((string) ($correcao['feedback_fluencia'] ?? ''), 2000);

        // Mesmo padrão do Perguntas (avaliarESalvarResposta): só fecha a
        // frase (status_id=1, passa a valer pro histórico/limite diário ou
        // vitalício) quando a tentativa atual esgota o total permitido -
        // antes disso, status_id continua 0 e getPendente() devolve essa
        // mesma frase de novo, deixando o usuário tentar melhorar a nota.
        $esgotouTentativas = $tentativaAtual >= self::MAX_TENTATIVAS_POR_FRASE;

        garantirConexaoViva($pdo);

        $stmt = $pdo->prepare("
            UPDATE frase_dia_ia
            SET status_id = :status_id, tentativas = :tentativas, transcricao = :transcricao, nota = :nota,
                feedback_gramatica = :fg, feedback_pronuncia = :fp, feedback_fluencia = :ff
            WHERE id = :id
        ");
        $stmt->execute([
            ':status_id' => $esgotouTentativas ? 1 : 0,
            ':tentativas' => $tentativaAtual,
            ':transcricao' => $transcricao,
            ':nota' => $nota,
            ':fg' => $fbGramatica,
            ':fp' => $fbPronuncia,
            ':ff' => $fbFluencia,
            ':id' => $fraseId,
        ]);

        return [
            "success" => true,
            "transcricao" => $transcricao,
            "nota" => $nota,
            "feedback_gramatica" => $fbGramatica,
            "feedback_pronuncia" => $fbPronuncia,
            "feedback_fluencia" => $fbFluencia,
            "pode_tentar_novamente" => !$esgotouTentativas,
        ];
    }

    // Botão "Finalizar" no feedback (ver comentário no controller) - fecha
    // a frase pendente já avaliada (nota/feedback de responder() continuam
    // os mesmos, só status_id vira 1) sem exigir esgotar as tentativas.
    // Exige nota já preenchida - sem isso o botão não deveria nem aparecer
    // (só existe na tela de resultado, que só existe depois de responder()
    // ter rodado pelo menos uma vez).
    public static function finalizarPendente(PDO $pdo, int $user_id): array
    {
        $stmt = $pdo->prepare("
            UPDATE frase_dia_ia
            SET status_id = 1
            WHERE user_id = :user_id AND status_id = 0 AND nota IS NOT NULL
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([':user_id' => $user_id]);

        if ($stmt->rowCount() === 0) {
            return ["success" => false, "message" => "Nenhuma frase pendente com nota pra finalizar."];
        }

        return ["success" => true];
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

    // Nome do idioma que o usuário está aprendendo, pro prompt de geração.
    // Frases do próprio usuário, só do par de idioma (nativo/aprendendo)
    // ATUAL - mesmo filtro usado em DailyQuestionController::getUserPhrases,
    // pra não misturar frases de um idioma que o usuário já trocou.
    // Máximo de categorias que o aluno pode escolher à mão - reduzido de 2
    // pra 1 (pedido do usuário): misturar categorias gerava frases sem
    // coesão/concordância, sem assunto único de verdade.
    const MAX_CATEGORIAS_ESCOLHA_MANUAL = 1;

    // $categoriaIds: null/vazio = comportamento padrão (sorteia entre as
    // categorias elegíveis, ver balancearPorCategoria). Quando informado (só
    // 1 categoria, nunca mais que MAX_CATEGORIAS_ESCOLHA_MANUAL),
    // restringe a busca só a ela e divide o pool IGUALMENTE entre as
    // escolhidas (ver dividirIgualmenteEntreCategorias) - pedido do usuário
    // pra poder escolher o assunto da frase em vez de deixar sempre por
    // conta do sorteio, sem que uma das categorias escolhidas afogue a
    // outra só por ter mais frases cadastradas.
    public static function getFrasesDoUsuario(PDO $pdo, int $user_id, ?array $categoriaIds = null): array
    {
        $frases = self::buscarFrasesPorEstagio($pdo, $user_id, true, $categoriaIds);

        // O gate que libera o recurso (contarFrasesEstudadas) conta pelo
        // histórico (já alcançou id_treino>=2 alguma vez), mas essa busca
        // usa o estágio ATUAL da frase - se as frases regrediram todas de
        // volta pro estágio 1 depois de já terem liberado o recurso, essa
        // busca podia vir vazia mesmo com o gate liberado. Cai pra buscar
        // sem esse filtro (mantendo a priorização por estágio) em vez de
        // gerar conteúdo sem vocabulário nenhum do aluno.
        if (count($frases) < 3) {
            $frases = self::buscarFrasesPorEstagio($pdo, $user_id, false, $categoriaIds);
        }

        return $frases;
    }

    // Lista só as categorias DE VERDADE elegíveis - mesmo critério exigido
    // pela busca principal (id_treino >= 2, ver buscarFrasesPorEstagio) -
    // não o filtro relaxado do fallback. Sem isso, o seletor mostrava
    // categoria que na prática não contribuía nada pro pool (a busca com
    // id_treino >= 2 ignora ela, e o fallback só entra em cena se o TOTAL
    // ficar abaixo de 3, não resolve uma categoria específica escolhida
    // ficar vazia) - o aluno escolhia 2 categorias e só 1 aparecia de
    // verdade na frase, sem aviso nenhum. Sem exigência de tamanho mínimo
    // de frase - tinha um filtro de "pelo menos 3 palavras" aqui que
    // buscarFrasesPorEstagio() nunca teve, então uma categoria só com
    // frases curtas (ex: conectivos como "however"/"instead"/"although")
    // tinha conteúdo perfeitamente elegível pra gerar, mas nunca aparecia
    // pra escolher (reportado com dado real: categoria nova, id_treino/
    // status corretos, 0 linhas na listagem por causa só dessa exigência).
    public static function listarCategoriasElegiveis(PDO $pdo, int $user_id): array
    {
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

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
    // espaço" de outra na hora de montar os candidatos.
    // Testado com dados reais (6 categorias elegíveis, uma com 451 frases
    // em id_treino=4 e as outras 5 com 1-15 frases em id_treino=2/3): antes,
    // só 2 das 6 apareciam nos candidatos; depois, as 6.
    // Era "id_treino DESC, RAND()" - trocado pra RAND() puro junto da
    // redução de MAX_FRASES_PROMPT (mesmo motivo de DailyQuestionController):
    // a prioridade fazia as mesmas frases do estágio mais alto sempre
    // encherem as N vagas sozinhas, repetindo o mesmo pool toda geração.
    private static function buscarFrasesPorEstagio(PDO $pdo, int $user_id, bool $exigirTreinoMinimo, ?array $categoriaIds = null): array
    {
        $categoriaIds = !empty($categoriaIds) ? array_slice(array_map('intval', $categoriaIds), 0, self::MAX_CATEGORIAS_ESCOLHA_MANUAL) : null;

        // IN (...) com os ids literais (já forçados pra int acima, não vem
        // direto de input do usuário sem passar por isso) - mais simples que
        // gerar N placeholders nomeados só pra um filtro opcional de no
        // máximo 2 valores.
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

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $linhasBrutas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Filtro de tamanho mínimo (>= 3 palavras) só no SORTEIO AUTOMÁTICO,
        // não quando o aluno escolheu a(s) categoria(s) à mão. Motivo do
        // filtro em si: uma categoria cheia de fragmentos/palavras soltas
        // (ex: listas de vocabulário tipo "*Motivation", "don't give up" sem
        // contexto) conta como "grande" no balanceamento por categoria sem
        // oferecer matéria-prima usável de verdade (confirmado com dados
        // reais de produção: categoria com 451 itens, 383 sem nem pontuação
        // final, e a IA só usava ela em ~20% das gerações mesmo dominando o
        // pool numericamente) - faz sentido no SORTEIO, onde a categoria
        // "venceu" sem o aluno pedir por ela. Mas obterFraseDoDia() nunca
        // exigiu isso pra gerar (frase do dia é só 1 frase final, tolera
        // frase-fonte curta de propósito, ver comentário lá) - aplicar o
        // mesmo filtro ANTES de dividirIgualmenteEntreCategorias() fazia uma
        // categoria escolhida À MÃO pelo aluno (ex: só conectivos curtos
        // como "however"/"instead"/"although") ficar com ZERO frases no
        // pool, mesmo sendo a escolha explícita dele - bug real reportado:
        // escolheu 2 categorias, "não pegou nenhuma frase" de uma delas.
        if ($categoriaIds !== null) {
            $linhas = $linhasBrutas;
        } else {
            $linhas = array_values(array_filter(
                $linhasBrutas,
                fn($linha) => str_word_count($linha['texto_traduzido']) >= 3
            ));
        }

        // Afasta do pool as frases usadas como fonte nas últimas gerações
        // (dos 3 treinos de IA, ver RotacaoFrasesIA) - sem isso, frases de
        // categorias pequenas cabem quase sempre no sorteio de 50 e a IA
        // repete a mesma frase "fácil" toda vez que ela está disponível
        // (confirmado com dados reais: 1 frase em 36-40% de 50 gerações).
        // Só filtra se sobrar pelo menos 3 depois - com pouco vocabulário,
        // é melhor repetir do que gerar sem matéria-prima nenhuma.
        $excluir = array_flip(RotacaoFrasesIA::textosParaExcluir($pdo, $user_id));
        $semRecentes = array_values(array_filter(
            $linhas,
            fn($linha) => !isset($excluir[$linha['texto_traduzido']])
        ));
        if (count($semRecentes) >= 3) {
            $linhas = $semRecentes;
        }

        // Categoria(s) escolhida(s) à mão pelo aluno: divide o pool
        // IGUALMENTE entre elas, em vez do balanceamento proporcional de
        // sempre - o sorteio automático (balancearPorCategoria) deixa a
        // categoria maior contribuir mais, o que é o comportamento certo
        // quando é o sistema que está sorteando entre várias elegíveis, mas
        // não faz sentido aqui: se o aluno escolheu 2 categorias de
        // propósito, ele espera as duas representadas, não uma afogando a
        // outra só por ter mais frases cadastradas.
        if ($categoriaIds !== null) {
            return self::dividirIgualmenteEntreCategorias($linhas, $categoriaIds);
        }

        return self::balancearPorCategoria($linhas);
    }

    private static function dividirIgualmenteEntreCategorias(array $linhas, array $categoriaIds): array
    {
        $porCategoria = [];
        foreach ($linhas as $linha) {
            $porCategoria[$linha['categoria_id']][] = $linha['texto_traduzido'];
        }

        $categoriasComConteudo = array_filter($categoriaIds, fn($id) => !empty($porCategoria[$id]));
        if (empty($categoriasComConteudo)) {
            return [];
        }

        $cota = (int) ceil(self::MAX_FRASES_PROMPT / count($categoriasComConteudo));

        // Testado direto contra dado real (2 categorias bem desiguais: 438 x
        // 11 frases) - a 1ª versão preenchia a vaga que sobrava da categoria
        // pequena com o excedente da categoria grande, e voltava a dar 32x5
        // em vez de perto de 25x25: exatamente o afogamento que essa divisão
        // deveria evitar. Corrigido: cada categoria contribui NO MÁXIMO sua
        // cota, sem completar a vaga sobrando com a outra - se uma categoria
        // escolhida for pequena, o pool final fica menor que 50 (perto de
        // 2x o tamanho da menor), mas a PROPORÇÃO entre as escolhidas fica
        // preservada, que é o que o aluno pediu ao escolher as duas.
        $selecionadas = [];

        foreach ($categoriasComConteudo as $categoriaId) {
            $frasesCategoria = $porCategoria[$categoriaId];
            shuffle($frasesCategoria);
            $selecionadas = array_merge($selecionadas, array_slice($frasesCategoria, 0, $cota));
        }

        shuffle($selecionadas);
        return $selecionadas;
    }

    // Agrupa por categoria (cada uma já vem ordenada por prioridade de
    // treino, graças ao ORDER BY da query acima) e intercala 1 frase de
    // cada categoria por volta, até bater o limite final - garante que
    // nenhuma categoria domine o pool só por ter mais frases (ou frases
    // mais adiantadas no treino) que as outras. Mesmo algoritmo de
    // TiroCerteiro::buscarFrasesPorEstagio.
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
    const MINIMO_GARANTIDO_POR_CATEGORIA = 2;

    // Isolado com teste direto na API (não só teoria): o que causa frase sem
    // coesão/assuntos misturados não é o TAMANHO do pool, é quantas
    // categorias DIFERENTES entram na mesma geração. Comparando pools do
    // MESMO tamanho (16 frases), variando só o número de categorias: 8
    // categorias diferentes → 8 de 8 gerações misturaram 3-4 assuntos sem
    // relação (mesmo com a regra de "máximo 2 fontes" no prompt); 3
    // categorias diferentes (mesmo tamanho de pool) → maioria coerente. O
    // garantido-por-categoria antigo (aplicado a TODAS as categorias
    // elegíveis) forçava justamente essa alta diversidade por geração -
    // reduzido aqui: sorteia só MAX_CATEGORIAS_POR_GERACAO categorias por
    // vez (categorias diferentes ainda aparecem ao longo de várias
    // gerações/dias, só não todas de uma vez na mesma frase).
    const MAX_CATEGORIAS_POR_GERACAO = 3;

    private static function balancearPorCategoria(array $linhas): array
    {
        $porCategoria = [];
        foreach ($linhas as $linha) {
            $porCategoria[$linha['categoria_id']][] = $linha['texto_traduzido'];
        }

        $idsCategorias = array_keys($porCategoria);
        shuffle($idsCategorias);
        $idsCategorias = array_slice($idsCategorias, 0, self::MAX_CATEGORIAS_POR_GERACAO);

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

    // Usado só pra recalcular o destaque de uma frase PENDENTE (já gerada,
    // ainda não respondida) - reabrir a tela sorteia um novo lote aleatório de
    // até 50 frases via getFrasesDoUsuario(), quase certamente diferente do
    // lote que gerou o texto original (ex: usuário com 664 frases no par tem
    // ~7% de chance de cada frase repetir no sorteio), fazendo o destaque
    // sumir mesmo com a frase gerada reaproveitando vocabulário de verdade.
    // Sem LIMIT porque isso é só computação local (n-gramas), não vai pra IA -
    // o limite de 50 existe só pra não gastar tokens à toa na geração.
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

    public static function getIdiomaAprendendo(PDO $pdo, int $user_id): string
    {
        $sql = "SELECT i.idioma
                FROM idioma_referencia ir
                JOIN idiomas i ON i.id = ir.idioma_aprender
                WHERE ir.id_user = :user_id
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $idioma = $stmt->fetch(PDO::FETCH_ASSOC)['idioma'] ?? null;

        return $idioma ?: 'inglês';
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

    public static function getIdiomaNativo(PDO $pdo, int $user_id): string
    {
        $sql = "SELECT i.idioma
                FROM idioma_referencia ir
                JOIN idiomas i ON i.id = ir.idioma_nativo
                WHERE ir.id_user = :user_id
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $user_id]);
        $idioma = $stmt->fetch(PDO::FETCH_ASSOC)['idioma'] ?? null;

        return $idioma ?: 'português';
    }

    // Nível de proficiência do usuário NO PAR DE IDIOMA ativo agora
    // (Nivel::registrar, por par) - usado no prompt pra ajustar a
    // complexidade da frase gerada.
    public static function getNivelNome(PDO $pdo, int $user_id): string
    {
        return Nivel::obterNomeDoUsuario($pdo, $user_id);
    }
}
