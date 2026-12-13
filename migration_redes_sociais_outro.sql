-- Corrige bug: a tela "Como você conheceu a gente" (ReferenciaUsuário.jsx)
-- tem a opção "Outro" (enviarCanal('outro')), mas a tabela redes_sociais
-- nunca teve uma linha "Outro" - quem clica nessa opção recebe sempre
-- "Rede social não encontrada" e fica travado no último passo do
-- onboarding pra sempre (step nunca avança pro 3, notificação de cadastro
-- nunca dispara). Confirmado no backup de produção de 10/12: usuário
-- Ademir Alecrim (id 214) tem nível e interesses já definidos, só faltando
-- esse clique final - consistente com ter escolhido "Outro" e travado.
INSERT INTO `redes_sociais` (`nome`) VALUES ('Outro');
