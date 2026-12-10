-- Executar manualmente no banco de produção/homologação antes do deploy da
-- migração de voz natural pra Google Cloud TTS (ver api/GoogleTts.php).
-- A UI em Configuracoes.jsx caiu de 4 pra 2 opções (feminina/masculina) -
-- quem já tinha escolhido "shimmer" (feminina) ou "onyx" (masculina) precisa
-- ser remapeado pro par equivalente ainda oferecido ("nova"/"echo"), senão a
-- tela de configurações mostra nenhum botão selecionado pra esse usuário.
UPDATE `configuracoes` SET `voz_tts` = 'nova' WHERE `voz_tts` = 'shimmer';
UPDATE `configuracoes` SET `voz_tts` = 'echo' WHERE `voz_tts` = 'onyx';
