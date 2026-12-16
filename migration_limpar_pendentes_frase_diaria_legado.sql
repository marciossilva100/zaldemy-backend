-- Corrige efeito colateral da trava nova em
-- CategoriaFraseDiariaIA::categoriasElegiveis() (pedido do usuário 14/12):
-- "não pode gerar outra [frase diária de IA] até a outra ter sido
-- estudada". Antes dessa trava existir, o cron gerava 1 frase/dia sem
-- parar mesmo que o aluno nunca estudasse as anteriores - resultado:
-- TODAS as categorias com o recurso ligado (confirmado no backup de
-- produção de 10/12: 6 de 6) já tinham pelo menos 1 frase antiga
-- pendente (gerada_ia_diaria=1, id_treino<2) acumulada de antes da
-- trava existir. Com a trava ativa, isso bloqueia a geração de frase
-- nova pra sempre, até essa frase específica (que pode estar enterrada
-- entre centenas de outras) ser estudada - não é o comportamento
-- pretendido, só o estoque represado de antes da regra existir.
--
-- Esse UPDATE só tira a etiqueta "é frase diária de IA" das pendentes
-- JÁ ACUMULADAS até agora (não marca como estudada, não mexe em
-- id_treino/repetição espaçada, não apaga nada) - a frase continua
-- normalmente na categoria, só deixa de contar pro bloqueio. Rodar 1x
-- só. A trava em si continua sem limite de dias (decisão explícita do
-- usuário) pra qualquer frase gerada DAQUI PRA FRENTE.
UPDATE frases
SET gerada_ia_diaria = 0
WHERE gerada_ia_diaria = 1
AND id_treino < 2
AND status_id > 0;
