-- Concessionárias comuns de energia, água, gás e telefonia (classificação automática).
UPDATE categorias
   SET palavras_chave = CONCAT(palavras_chave, ',enel,eletropaulo,cemig,copel,light servicos de eletricidade,celesc,coelba,neoenergia,energisa,cpfl,equatorial,sabesp,copasa,sanepar,cedae,embasa,comgas,naturgy,vivo,claro,tim s.a,oi s.a,net servicos')
 WHERE nome = 'Contas e serviços' AND palavras_chave NOT LIKE '%enel%';
