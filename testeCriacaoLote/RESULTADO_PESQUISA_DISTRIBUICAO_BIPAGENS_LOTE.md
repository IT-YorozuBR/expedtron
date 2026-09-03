# Resultado da pesquisa — como WMS de grandes empresas resolvem isso

Complemento de [`PESQUISA_DISTRIBUICAO_BIPAGENS_LOTE.md`](./PESQUISA_DISTRIBUICAO_BIPAGENS_LOTE.md),
com o retorno da pesquisa de campo (feita via Claude web). Cada seção
responde a uma das perguntas-guia do documento original.

## 1. Escolher o lote antes de bipar é o padrão

O modelo "primeiro estabelece-se o contexto, depois bipa" é dominante em
WMS com operador humano móvel:

- **Ongoing WMS**: pedidos são preparados no desktop, aparecem no coletor,
  e o operador seleciona um pedido pra trabalhar antes de bipar — com
  teclas pra limpar a leitura atual, pular um item sugerido ou cancelar e
  trocar de pedido.
- **Starshipit WMS**: um *job* corresponde a um pedido; ao iniciar, o
  sistema trava o operador naquele modo/equipamento, impedindo que o
  material seja separado no carrinho/tote errado ou misturado com outro
  job.
- **JASCI**: o operador seleciona o PO no menu do coletor; ao final pode
  continuar bipando, escolher "New PO" pra trocar, ou sair com recebimento
  parcial.

**O detalhe mais interessante — como o contexto é escolhido**: no **Oracle
WMS Cloud**, o carregamento não usa dropdown. O operador bipa a doca no
campo de localização; como a carga já está registrada naquela doca, o
sistema reconhece e preenche o número da carga sozinho — a partir daí é só
bipar etiqueta atrás de etiqueta até o sistema avisar que a carga está
completa. **O contexto vem de um scan de contexto, não de uma seleção em
tela.** Vale considerar: imprimir um código do lote na ordem de
carregamento e deixar o operador bipá-lo pra "entrar no lote" é mais rápido
e menos sujeito a erro do que um `<select>`.

O mesmo Oracle também tem o caminho manual explícito: no módulo RF "Assign
to Load", o operador bipa o número da carga e depois bipa o pedido/LPN que
será atribuído a ela — equivalente RF do nosso `lote_bipagens.php`.

**Análogo brasileiro quase exato**: o WMS da Senior tem "Onda de Expedição
por Carga" (agrupa pedidos/notas por localidade de entrega). Na
Conferência por Carga via coletor, dá pra informar a onda/tarefa pra
iniciar — **aceitando qualquer tipo de código de barras, inclusive
produtos que não pertençam àquela conferência** (relevante pra seção 2).

**Sobre a ambiguidade**: onde a atribuição é automática, funciona por um de
dois motivos — a peça carrega identidade própria (LPN, série, etiqueta de
transporte), ou já houve alocação a montante (a wave reservou aquele
estoque específico pro pedido). **Nosso caso não tem nenhum dos dois**: a
etiqueta de produção só carrega Part Number. Por isso descartar
distribuição automática por FIFO estava certo.

O caso mais próximo de "sistema decide sozinho" é o **put-to-light**: o
operador bipa um item, o sistema consulta a qual pedido ele pertence e
acende o compartimento certo. Mas na ambiguidade, a leitura acende os
módulos em **todos** os locais onde aquele item é necessário — nem o
hardware mais caro decide sozinho, delega ao humano.

## 2. Leitura que não pertence ou que excede a quantidade

Três padrões, do mais rígido ao mais frouxo:

1. **Bloqueio duro** — SAP EWM por padrão recusa: tentar criar uma
   warehouse task com overpicking retorna erro dizendo que o warehouse
   request não pode ser sobre-separado.
2. **Tolerância configurável** — percentual de over-delivery no documento
   de referência, ativado via customizing.
3. **Exceção codificada com ajuste automático** — o mais parecido com
   nossa "pool". O EWM usa códigos de exceção: cenário clássico de uma
   delivery de 100 caixas onde o operador separa 102 (caixas pré-embaladas,
   não fracionáveis) — resolve com o código de exceção `DIFS`, que ajusta
   automaticamente a quantidade da delivery no nível do item. No sentido
   inverso, um *pick denial* reduz a quantidade da delivery e grava um
   código de exceção, disparando confirmação da mudança pro ERP (que pode
   gerar uma nova delivery pra quantidade faltante).

**Princípio recorrente**: a leitura anômala vira uma **exceção registrada,
nunca um silêncio**. Um scan não mapeado deve criar uma exceção, não
selecionar silenciosamente o item mais parecido — softwares de
put-to-light tratam isso explicitamente como exceção ("SKU escaneado que
não é encontrado no pedido").

> **Tradução pro nosso caso**: a pool é uma escolha defensável, mas precisa
> ser **audível e visível no ato**. Um `LIBERADO` verde idêntico ao caso
> vinculado faz o operador achar que a peça entrou no lote quando na
> verdade caiu na pool. Recomendação: um terceiro estado visual/sonoro —
> `LIBERADO (fora do lote X)` — e um contador de "peças na pool nesta
> sessão" no rodapé da tela. Isso muda o problema: o líder deixa de
> reconstruir o passado e passa a resolver um punhado de exceções
> sinalizadas.

## 3. Terminologia — estávamos buscando na prateleira errada

Achado mais útil da pesquisa: *wave/batch picking*, *cartonização* e
*pick-to-light* são vocabulário de **separação de estoque** — e não
separamos estoque. O que fazemos se chama **shipment verification / load
confirm**: a família de processos que confere o que está fisicamente indo
pro caminhão contra o que foi prometido.

No JD Edwards, por exemplo, confirmar uma carga registra as quantidades
reais de produto embarcadas; cargas são compostas de um ou mais shipments;
e existe **carton reconciliation** — é possível exigir que o sistema
verifique que os cartons passaram por reconciliação, garantindo que os
detalhes do shipment e dos cartons contenham quantidades idênticas antes da
confirmação do embarque. É literalmente o nosso "quanto falta pro lote",
com nome de mercado.

**Termos que rendem mais em buscas futuras**: `load confirm`, `ship
confirm`, `shipment verification`, `outbound audit`, `carton
reconciliation`, "conferência de carga", "onda de expedição por carga". Da
lista original, só `LPN` segue central.

**Caminho de evolução da indústria automotiva**: nossa etiqueta de
expedição é gerada na hora de embalar — momento em que o destino já é
conhecido. É exatamente aí que o padrão **Odette/VDA/AIAG** age: o número
único de pallet/remessa é impresso na etiqueta em Code 128, permitindo
identificação globalmente única do pacote/remessa; na chegada, o OEM bipa
as etiquetas e compara com o ASN, reconhecendo qualquer divergência
imediatamente. **Se um dia a etiqueta de expedição passar a carregar o
identificador do lote/NF, a bipagem se auto-atribui e a seleção de lote
vira opcional.** Não precisa ser agora, mas a seleção manual é o degrau
intermediário, não o destino final.

## 4. Concorrência

Resposta "decepcionante e libertadora": WMS grandes não disputam saldo,
porque **o saldo já foi consumido antes**. A wave aloca estoque específico
e cria *tasks*; o operador consome uma task pré-atribuída, não um contador
compartilhado.

- **NetSuite WMS**: pick tasks são atribuídas/reatribuídas a pickers
  específicos, em massa, pra ondas em status pendente ou liberada.
- **Starshipit**: job em execução fica travado ao operador e ao
  equipamento (já citado na seção 1).
- **JASCI**: no recebimento, operadores bipam sua estação de trabalho
  designada, com **detecção de colisão** pra evitar conflitos quando
  vários usuários recebem ao mesmo tempo.

**Duas consequências práticas pro nosso caso**:

1. **Materializar o esperado em unidades.** Em vez de `qtd_esperada` +
   cálculo de saldo por diferença, considerar uma linha por peça esperada
   (ou um contador com `UPDATE ... WHERE consumido < esperado` verificando
   o rowcount, dentro de transação). A corrida some porque o consumo vira
   escrita condicional, não *read-then-write*.
2. **Travar o lote a uma sessão** enquanto alguém bipa nele reduz a
   colisão a quase zero antes de qualquer sofisticação de banco — é o que
   o mercado faz.

## 5. UX de coletor

Padrão consolidado: **contexto → checklist → progresso → som/cor no
feedback**. Detalhes que mais importam:

- **Desabilitar o scanner sempre que houver elemento sobreposto na tela**
  (diálogo de erro, confirmação, menu), e desligá-lo em telas onde não se
  espera leitura — reduz "dirty scans" (scanner captura um dado novo, mas
  o app ainda está processando a leitura anterior). **Relevante pra nós**:
  se a bipagem `REJEITADO` ou "fora do lote" abrir um modal, as próximas
  leituras do operador — que já está bipando em ritmo — se perdem
  silenciosamente.
- **Feedback instantâneo e redundante**: checkmark verde exibido
  imediatamente após o item bipado; cor + som + contador atualizado, sem
  exigir toque.
- **Botões de escape**: os três que importam (do Ongoing) são limpar
  leitura atual, pular, e sair pra trocar de pedido. Nossa tela precisa de
  um "trocar lote" e um "sair do lote" bem grandes.
- **Sessão persistente**: o lote selecionado deve sobreviver a refresh e
  perda de rede — nada pior que o operador bipar 40 peças achando que está
  no lote e o `<select>` ter voltado pro vazio.

## 6. Nível de automação típico: híbrido, mas no lugar certo

A automação real acontece **a montante** (alocação, wave, ASN); no ato da
leitura, quase todo sistema exige que o humano estabeleça o contexto e
depois valida cada scan contra ele. Isso é, na prática: **100% manual na
escolha do contexto + 100% automático na atribuição individual** —
exatamente nossa proposta da seção 4 do documento original.

**Único acréscimo híbrido a considerar**: quando o operador esquece de
selecionar o lote — se uma bipagem `LIBERADO` cai na pool e existe
**exatamente um** lote aberto esperando aquele PN com saldo, mostrar
sugestão de um clique ("vincular ao lote NF-1234?"). Se houver dois ou
mais, não sugerir nada — deixa na pool. Captura o ganho fácil sem
reintroduzir o palpite automático que já descartamos.

## 7. Duas observações adicionais

- **Etiqueta dupla** não tem análogo direto na literatura de WMS — lá isso
  seria um fator de conversão de unidade de medida (2 leituras = 1 EA). O
  caminho mais limpo é resolver a fusão das duas leituras **antes** de
  tentar o vínculo com o lote, mantendo a peça num estado intermediário até
  completar o par.
- **Lotes sem itens esperados**: excluí-los do seletor é a decisão certa —
  sem lista esperada não há picking list nem regra de saldo; permitir
  seleção só criaria um caminho onde tudo vincula sem validação nenhuma.

## 8. Decisões que isso sugere pro nosso desenho

Juntando a pesquisa com o desenho já discutido:

| Decisão | Como a pesquisa influencia |
|---|---|
| Como escolher o lote | Seletor em tela é aceitável (é o "caminho manual explícito" que o próprio Oracle também oferece), mas vale considerar, no futuro, bipar um código do lote impresso na ordem de carregamento em vez de um `<select>` — mais rápido, menos erro. |
| Leitura fora do lote / excedente | Não tratar como igual ao caso vinculado. Precisa de estado visual distinto (`LIBERADO (fora do lote)`), nunca silencioso. |
| Concorrência | Resolver como escrita condicional (`UPDATE ... WHERE saldo > 0`, checando rowcount) dentro de transação, em vez de checar-depois-escrever. |
| Etiqueta dupla | Resolver a mesclagem das duas leituras antes de decidir o vínculo ao lote — a peça só "existe" pra fins de lote depois de completar o par. |
| Lotes sem itens esperados | Fora do seletor, confirmado. |
| Automação além da seleção manual | Sugestão de vínculo de 1 clique só no caso sem ambiguidade (exatamente 1 lote esperando aquele PN) quando a bipagem cair na pool — não é uma decisão automática, é uma sugestão que o líder confirma. |
| Terminologia pra manter documentação futura alinhada ao mercado | Chamar isso de "conferência de carga" / *shipment verification* / *load confirm* em vez de "distribuição de bipagens", se quisermos usar termos que batem com o vocabulário de mercado. |

---

Próximo passo natural: desenhar a transação de consumo de saldo (ponto 4) e
a modelagem de estados da bipagem (livre / vinculada / fora-do-lote /
pendente-de-par-duplo), antes de mexer em código.
