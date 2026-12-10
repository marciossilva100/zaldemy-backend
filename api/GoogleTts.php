<?php

class GoogleTts {

    private $apiKey;
    private $cacheDir;

    const ENDPOINT = "https://texttospeech.googleapis.com/v1/text:synthesize";

    // Vozes "amigáveis" - as MESMAS 4 chaves já usadas com a OpenAI
    // (shimmer/nova = femininas, onyx/echo = masculinas, ver
    // Configuracoes::VOZES_TTS_VALIDAS) - não precisou mudar nada no banco
    // nem no front, só o que cada chave resolve pra aqui dentro. Ao
    // contrário da OpenAI (mesmo nome de voz pra qualquer idioma), o
    // catálogo do Google é por idioma, então cada idioma tem seu próprio
    // mapa. Nomes confirmados via GET /v1/voices com a chave de API real
    // em 01/12/2026 (não chutados de busca - o catálogo muda com
    // frequência). 7 idiomas (zh, ru, ar, nl, tr, pl, lt) ainda não têm
    // camada "Neural2" no catálogo do Google - usam "Chirp3-HD" (geração
    // MAIS NOVA, não uma versão inferior).
    const VOZES_POR_IDIOMA = [
        'pt' => ['shimmer' => 'pt-BR-Neural2-A',        'nova' => 'pt-BR-Neural2-C',        'onyx' => 'pt-BR-Neural2-B',        'echo' => 'pt-BR-Neural2-B'],
        'en' => ['shimmer' => 'en-US-Neural2-C',        'nova' => 'en-US-Neural2-E',        'onyx' => 'en-US-Neural2-A',        'echo' => 'en-US-Neural2-D'],
        'es' => ['shimmer' => 'es-ES-Neural2-A',        'nova' => 'es-ES-Neural2-E',        'onyx' => 'es-ES-Neural2-F',        'echo' => 'es-ES-Neural2-G'],
        'fr' => ['shimmer' => 'fr-FR-Neural2-F',        'nova' => 'fr-FR-Neural2-F',        'onyx' => 'fr-FR-Neural2-G',        'echo' => 'fr-FR-Neural2-G'],
        'de' => ['shimmer' => 'de-DE-Neural2-G',        'nova' => 'de-DE-Neural2-G',        'onyx' => 'de-DE-Neural2-H',        'echo' => 'de-DE-Neural2-H'],
        'it' => ['shimmer' => 'it-IT-Neural2-A',        'nova' => 'it-IT-Neural2-E',        'onyx' => 'it-IT-Neural2-F',        'echo' => 'it-IT-Neural2-F'],
        'zh' => ['shimmer' => 'cmn-CN-Chirp3-HD-Achernar', 'nova' => 'cmn-CN-Chirp3-HD-Aoede', 'onyx' => 'cmn-CN-Chirp3-HD-Achird', 'echo' => 'cmn-CN-Chirp3-HD-Algenib'],
        'ja' => ['shimmer' => 'ja-JP-Neural2-B',        'nova' => 'ja-JP-Neural2-B',        'onyx' => 'ja-JP-Neural2-C',        'echo' => 'ja-JP-Neural2-D'],
        'ru' => ['shimmer' => 'ru-RU-Chirp3-HD-Aoede',     'nova' => 'ru-RU-Chirp3-HD-Kore',   'onyx' => 'ru-RU-Chirp3-HD-Charon',  'echo' => 'ru-RU-Chirp3-HD-Fenrir'],
        'ar' => ['shimmer' => 'ar-XA-Chirp3-HD-Achernar',  'nova' => 'ar-XA-Chirp3-HD-Aoede',  'onyx' => 'ar-XA-Chirp3-HD-Achird',  'echo' => 'ar-XA-Chirp3-HD-Algenib'],
        'hi' => ['shimmer' => 'hi-IN-Neural2-A',        'nova' => 'hi-IN-Neural2-D',        'onyx' => 'hi-IN-Neural2-B',        'echo' => 'hi-IN-Neural2-C'],
        'ko' => ['shimmer' => 'ko-KR-Neural2-A',        'nova' => 'ko-KR-Neural2-B',        'onyx' => 'ko-KR-Neural2-C',        'echo' => 'ko-KR-Neural2-C'],
        'nl' => ['shimmer' => 'nl-NL-Chirp3-HD-Achernar',  'nova' => 'nl-NL-Chirp3-HD-Aoede',  'onyx' => 'nl-NL-Chirp3-HD-Achird',  'echo' => 'nl-NL-Chirp3-HD-Algenib'],
        'tr' => ['shimmer' => 'tr-TR-Chirp3-HD-Achernar',  'nova' => 'tr-TR-Chirp3-HD-Aoede',  'onyx' => 'tr-TR-Chirp3-HD-Achird',  'echo' => 'tr-TR-Chirp3-HD-Algenib'],
        'pl' => ['shimmer' => 'pl-PL-Chirp3-HD-Achernar',  'nova' => 'pl-PL-Chirp3-HD-Aoede',  'onyx' => 'pl-PL-Chirp3-HD-Achird',  'echo' => 'pl-PL-Chirp3-HD-Algenib'],
        'lt' => ['shimmer' => 'lt-LT-Chirp3-HD-Achernar',  'nova' => 'lt-LT-Chirp3-HD-Aoede',  'onyx' => 'lt-LT-Chirp3-HD-Achird',  'echo' => 'lt-LT-Chirp3-HD-Algenib'],
    ];

    const IDIOMA_PADRAO = 'pt';
    const VOZ_PADRAO = 'nova';

    // Heterônimos do inglês (ver histórico em TreinoPalavras.jsx) - agora
    // resolvidos com fonema IPA de verdade via SSML <phoneme>, substituindo
    // o truque de respelling que existia no front. Chave = palavra isolada
    // (comparada em minúsculo), valor = IPA do sentido mais comum em frases
    // do dia a dia.
    const HETERONIMOS_IPA = [
        'live' => 'lɪv',  // verbo "morar" - não o adjetivo "ao vivo" (laɪv)
        'read' => 'riːd', // presente - não o passado (rɛd)
        'lead' => 'liːd', // verbo "liderar" - não o metal (lɛd)
    ];

    public function __construct($apiKey) {
        $this->apiKey = $apiKey;
        // Pasta NOVA (não cache_openai_tts1hd/) de propósito - motor
        // diferente, nunca misturar o cache de um com o do outro (mesmo
        // motivo já documentado na pasta antiga).
        $this->cacheDir = __DIR__ . "/../cache_google_tts/";

        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0777, true);
        }
    }

    private function resolverVoz(string $idioma, string $vozPreferida): string {
        $mapa = self::VOZES_POR_IDIOMA[$idioma] ?? self::VOZES_POR_IDIOMA[self::IDIOMA_PADRAO];
        return $mapa[$vozPreferida] ?? $mapa[self::VOZ_PADRAO];
    }

    // languageCode é só os 2 primeiros segmentos do nome da voz
    // ("pt-BR-Neural2-A" -> "pt-BR", "cmn-CN-Chirp3-HD-Achernar" -> "cmn-CN")
    // - a API exige os dois campos (voice.name e voice.languageCode)
    // consistentes entre si.
    private function languageCodeDaVoz(string $vozNome): string {
        $partes = explode('-', $vozNome);
        return $partes[0] . '-' . $partes[1];
    }

    // Só entra em SSML quando o texto é EXATAMENTE uma palavra conhecida da
    // lista de heterônimos (comparação em minúsculo, sem pontuação de
    // borda) - qualquer outra coisa (frase, palavra desconhecida) vai como
    // texto puro, sem risco de "inventar" fonema pra algo que não está na
    // lista.
    private function montarInput(string $texto): array {
        $textoLimpo = trim($texto);
        $semPontuacao = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $textoLimpo);
        $chave = mb_strtolower($semPontuacao ?: $textoLimpo, 'UTF-8');

        if (isset(self::HETERONIMOS_IPA[$chave])) {
            $ipa = self::HETERONIMOS_IPA[$chave];
            $textoEscapado = htmlspecialchars($textoLimpo, ENT_QUOTES | ENT_XML1, 'UTF-8');
            return ["ssml" => "<speak><phoneme alphabet=\"ipa\" ph=\"{$ipa}\">{$textoEscapado}</phoneme></speak>"];
        }

        return ["text" => $texto];
    }

    // Velocidade é SEMPRE 1.0 aqui, mesmo motivo já documentado em
    // OpenAiTts::gerarAudio - 100% do controle de velocidade fica no
    // cliente (audio.playbackRate), nunca "assado" dentro do áudio gerado.
    public function gerarAudio($texto, $idioma = "pt", $usarCache = true, $vozPreferida = null) {

        $vozPreferida = in_array($vozPreferida, ['shimmer', 'nova', 'onyx', 'echo'], true) ? $vozPreferida : self::VOZ_PADRAO;
        $vozNome = $this->resolverVoz($idioma, $vozPreferida);

        // Pasta própria, hash com a chave AMIGÁVEL (shimmer/nova/onyx/echo),
        // não o nome real da voz do Google - mantém a mesma forma de hash
        // já usada em OpenAiTts (texto+idioma+voz).
        $hash = md5($texto . $idioma . $vozPreferida);
        $file = $this->cacheDir . $hash . ".wav";

        // =========================
        // 🔥 CACHE HIT
        // =========================
        if ($usarCache && file_exists($file)) {
            return [
                "erro" => false,
                "audio" => file_get_contents($file),
                "cache" => true
            ];
        }

        // =========================
        // 🌐 CHAMADA API
        // =========================
        $data = [
            "input" => $this->montarInput($texto),
            "voice" => [
                "languageCode" => $this->languageCodeDaVoz($vozNome),
                "name" => $vozNome
            ],
            // LINEAR16 (não MP3) - o retorno já vem com cabeçalho WAV
            // completo, mantendo o mesmo Content-Type: audio/wav que o
            // controller/tts.php já espera, sem precisar de nenhuma
            // conversão.
            "audioConfig" => [
                "audioEncoding" => "LINEAR16"
            ]
        ];

        $ch = curl_init(self::ENDPOINT);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => [
                "Content-Type: application/json",
                // Cabeçalho (não ?key= na URL) de propósito - não fica
                // registrado em logs de URL/proxy.
                "X-Goog-Api-Key: {$this->apiKey}"
            ],
            CURLOPT_TIMEOUT => 60
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $erroCurl = curl_error($ch);
            return [
                "erro" => true,
                "mensagem" => $erroCurl
            ];
        }

        // =========================
        // ❌ ERRO HTTP
        // =========================
        if ($httpCode !== 200) {
            return [
                "erro" => true,
                "mensagem" => "Erro HTTP {$httpCode}",
                "resposta" => $response
            ];
        }

        $json = json_decode($response, true);

        if (!isset($json["audioContent"])) {
            return [
                "erro" => true,
                "mensagem" => "Resposta sem audioContent",
                "resposta" => $response
            ];
        }

        $audio = base64_decode($json["audioContent"]);

        if ($audio === false || $audio === "") {
            return [
                "erro" => true,
                "mensagem" => "Falha ao decodificar áudio"
            ];
        }

        // =========================
        // 💾 SALVAR CACHE
        // =========================
        if ($usarCache) {
            file_put_contents($file, $audio);
        }

        return [
            "erro" => false,
            "audio" => $audio,
            "cache" => false
        ];
    }
}
