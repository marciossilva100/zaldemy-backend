-- Executar manualmente no banco de produção antes do deploy do fix de
-- "treino de IA muito difícil pro iniciante" (DailyQuestionOpenAI.php).
-- Guarda um exemplo de resposta simples, gerado JUNTO com a pergunta (só
-- pro nível iniciante, sem custo extra de API - mesma chamada que já gera
-- "question"/"question_traducao"), pra mostrar como dica opcional ANTES do
-- aluno responder. Precisa ser persistido (não só devolvido na hora) porque
-- o fluxo de pendente (getPendente, reabre a mesma pergunta se o aluno saiu
-- e voltou no mesmo dia sem responder) lê o registro direto do banco, sem
-- gerar de novo.
ALTER TABLE `perguntas_ia` ADD COLUMN `exemplo_resposta` TEXT NULL AFTER `categoria_ids_escolhidos`;
