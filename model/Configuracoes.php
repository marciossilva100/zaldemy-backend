<?php

class Configuracoes
{
    // Reduzido de 4 pra 2 opções na UI (decisão explícita do usuário, junto
    // da migração pra Google Cloud TTS - ver api/GoogleTts.php) - "nova"
    // (feminina) e "echo" (masculina). "shimmer"/"onyx" continuam válidos
    // aqui só pra não quebrar quem ainda tiver um desses dois salvo antes
    // da migration_voz_tts_binaria.sql rodar em produção; a UI não oferece
    // mais eles.
    const VOZES_TTS_VALIDAS = ['shimmer', 'nova', 'onyx', 'echo'];
    const VOZ_TTS_PADRAO = 'nova';

    const VELOCIDADES_TTS_VALIDAS = [0.75, 1.00, 1.25, 1.50];
    const VELOCIDADE_TTS_PADRAO = 1.00;

    public static function setConfiguracoes(PDO $pdo, $user_id): array
    {
        // verificar se já existe configuração para o usuário
        $sql = "SELECT id
                FROM configuracoes
                WHERE user_id = :user_id
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        $existe = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!empty($existe['id'])) {
            return [
                'success' => true,
                'message' => 'Configuração já existente.'
            ];
        }

        // inserir configuração padrão
        $sql = "INSERT INTO configuracoes
                (quantidade_frases_aprender, user_id, voz_tts, velocidade_tts, velocidade_tts_padrao, velocidade_card_frente, velocidade_card_verso, velocidade_voz_natural_ia)
                VALUES
                (:quantidade_frases_aprender, :user_id, :voz_tts, :velocidade_tts, :velocidade_tts_padrao, :velocidade_card_frente, :velocidade_card_verso, :velocidade_voz_natural_ia)";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':quantidade_frases_aprender', 8, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':voz_tts', self::VOZ_TTS_PADRAO, PDO::PARAM_STR);
        $stmt->bindValue(':velocidade_tts', self::VELOCIDADE_TTS_PADRAO);
        $stmt->bindValue(':velocidade_tts_padrao', self::VELOCIDADE_TTS_PADRAO);
        $stmt->bindValue(':velocidade_card_frente', self::VELOCIDADE_TTS_PADRAO);
        $stmt->bindValue(':velocidade_card_verso', self::VELOCIDADE_TTS_PADRAO);
        $stmt->bindValue(':velocidade_voz_natural_ia', self::VELOCIDADE_TTS_PADRAO);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Configuração criada com sucesso.'
        ];
    }

    public static function getConfiguracoes(PDO $pdo, $user_id): array
    {
        // garante que existe uma configuração antes de buscar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "SELECT quantidade_frases_aprender, voz_tts, velocidade_tts, velocidade_tts_padrao, velocidade_card_frente, velocidade_card_verso, velocidade_voz_natural_ia
                FROM configuracoes
                WHERE user_id = :user_id
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        $configuracao = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'quantidade_frases_aprender' => (int) ($configuracao['quantidade_frases_aprender'] ?? 8),
            'voz_tts' => $configuracao['voz_tts'] ?? self::VOZ_TTS_PADRAO,
            // Velocidade da voz natural (OpenAI) e da voz padrão (Google) são
            // independentes - antes compartilhavam a mesma coluna/preferência.
            'velocidade_tts' => isset($configuracao['velocidade_tts']) ? (float) $configuracao['velocidade_tts'] : self::VELOCIDADE_TTS_PADRAO,
            'velocidade_tts_padrao' => isset($configuracao['velocidade_tts_padrao']) ? (float) $configuracao['velocidade_tts_padrao'] : self::VELOCIDADE_TTS_PADRAO,
            // Velocidade por lado do cartão (frente = idioma nativo, verso =
            // idioma aprendendo) - vale em todo o app com cartão de flip
            // (Flashcards, DigitarTexto etc.), EXCETO os treinos de IA logo
            // abaixo, que têm sua própria configuração.
            'velocidade_card_frente' => isset($configuracao['velocidade_card_frente']) ? (float) $configuracao['velocidade_card_frente'] : self::VELOCIDADE_TTS_PADRAO,
            'velocidade_card_verso' => isset($configuracao['velocidade_card_verso']) ? (float) $configuracao['velocidade_card_verso'] : self::VELOCIDADE_TTS_PADRAO,
            // Velocidade da voz natural especificamente nos treinos de IA
            // (Frase do Dia, Perguntas, Tradução Reversa) - não é por lado de
            // cartão lá (pedido explícito do usuário), é sempre voz natural
            // (nunca cai pro padrão/Google por escolha, só se a API falhar).
            'velocidade_voz_natural_ia' => isset($configuracao['velocidade_voz_natural_ia']) ? (float) $configuracao['velocidade_voz_natural_ia'] : self::VELOCIDADE_TTS_PADRAO,
        ];
    }

    public static function getVozTts(PDO $pdo, $user_id): string
    {
        $sql = "SELECT voz_tts FROM configuracoes WHERE user_id = :user_id LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        $voz = $stmt->fetch(PDO::FETCH_ASSOC)['voz_tts'] ?? null;

        return in_array($voz, self::VOZES_TTS_VALIDAS, true) ? $voz : self::VOZ_TTS_PADRAO;
    }

    public static function getVelocidadeTts(PDO $pdo, $user_id): float
    {
        $sql = "SELECT velocidade_tts FROM configuracoes WHERE user_id = :user_id LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        $velocidade = $stmt->fetch(PDO::FETCH_ASSOC)['velocidade_tts'] ?? null;
        $velocidade = $velocidade !== null ? (float) $velocidade : null;

        return in_array($velocidade, self::VELOCIDADES_TTS_VALIDAS, true) ? $velocidade : self::VELOCIDADE_TTS_PADRAO;
    }

    public static function atualizarVozTts(PDO $pdo, $user_id, $voz): array
    {
        if (!in_array($voz, self::VOZES_TTS_VALIDAS, true)) {
            return [
                'success' => false,
                'message' => 'Voz inválida.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET voz_tts = :voz_tts
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':voz_tts', $voz, PDO::PARAM_STR);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Voz atualizada com sucesso.',
            'voz_tts' => $voz
        ];
    }

    public static function atualizarVelocidadeTts(PDO $pdo, $user_id, $velocidade): array
    {
        $velocidade = (float) $velocidade;

        if (!in_array($velocidade, self::VELOCIDADES_TTS_VALIDAS, true)) {
            return [
                'success' => false,
                'message' => 'Velocidade inválida.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET velocidade_tts = :velocidade_tts
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':velocidade_tts', $velocidade);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Velocidade atualizada com sucesso.',
            'velocidade_tts' => $velocidade
        ];
    }

    // Velocidade da voz padrão (Google) - independente da voz natural acima.
    // Só é lida/aplicada no cliente (audioPlayer.js via audio.playbackRate,
    // já que a API do Google não aceita parâmetro de velocidade); o backend
    // só guarda a preferência pra sincronizar entre dispositivos/sessões.
    public static function atualizarVelocidadeTtsPadrao(PDO $pdo, $user_id, $velocidade): array
    {
        $velocidade = (float) $velocidade;

        if (!in_array($velocidade, self::VELOCIDADES_TTS_VALIDAS, true)) {
            return [
                'success' => false,
                'message' => 'Velocidade inválida.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET velocidade_tts_padrao = :velocidade_tts_padrao
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':velocidade_tts_padrao', $velocidade);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Velocidade atualizada com sucesso.',
            'velocidade_tts_padrao' => $velocidade
        ];
    }

    // Velocidade por lado do cartão nos Flashcards - independente das duas
    // acima (voz natural/padrão, que continuam controlando as outras telas).
    // Aplica na reprodução não importa qual voz tocar, ver
    // audioPlayer.js::aplicarVelocidade.
    public static function atualizarVelocidadeCardFrente(PDO $pdo, $user_id, $velocidade): array
    {
        $velocidade = (float) $velocidade;

        if (!in_array($velocidade, self::VELOCIDADES_TTS_VALIDAS, true)) {
            return [
                'success' => false,
                'message' => 'Velocidade inválida.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET velocidade_card_frente = :velocidade_card_frente
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':velocidade_card_frente', $velocidade);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Velocidade atualizada com sucesso.',
            'velocidade_card_frente' => $velocidade
        ];
    }

    public static function atualizarVelocidadeCardVerso(PDO $pdo, $user_id, $velocidade): array
    {
        $velocidade = (float) $velocidade;

        if (!in_array($velocidade, self::VELOCIDADES_TTS_VALIDAS, true)) {
            return [
                'success' => false,
                'message' => 'Velocidade inválida.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET velocidade_card_verso = :velocidade_card_verso
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':velocidade_card_verso', $velocidade);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Velocidade atualizada com sucesso.',
            'velocidade_card_verso' => $velocidade
        ];
    }

    // Velocidade da voz natural especificamente nos treinos de IA - não é
    // por lado de cartão lá (pedido explícito do usuário), é uma
    // configuração própria, independente de velocidade_card_frente/verso.
    public static function atualizarVelocidadeVozNaturalIa(PDO $pdo, $user_id, $velocidade): array
    {
        $velocidade = (float) $velocidade;

        if (!in_array($velocidade, self::VELOCIDADES_TTS_VALIDAS, true)) {
            return [
                'success' => false,
                'message' => 'Velocidade inválida.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET velocidade_voz_natural_ia = :velocidade_voz_natural_ia
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':velocidade_voz_natural_ia', $velocidade);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Velocidade atualizada com sucesso.',
            'velocidade_voz_natural_ia' => $velocidade
        ];
    }

    public static function atualizarQuantidadeFrasesAprender(PDO $pdo, $user_id, $quantidade): array
    {
        $quantidade = (int) $quantidade;

        if ($quantidade < 1 || $quantidade > 8) {
            return [
                'success' => false,
                'message' => 'A quantidade deve ser um número entre 1 e 8.'
            ];
        }

        // garante que existe uma configuração antes de atualizar
        self::setConfiguracoes($pdo, $user_id);

        $sql = "UPDATE configuracoes
                SET quantidade_frases_aprender = :quantidade_frases_aprender
                WHERE user_id = :user_id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':quantidade_frases_aprender', $quantidade, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'success' => true,
            'message' => 'Quantidade atualizada com sucesso.',
            'quantidade_frases_aprender' => $quantidade
        ];
    }

}
