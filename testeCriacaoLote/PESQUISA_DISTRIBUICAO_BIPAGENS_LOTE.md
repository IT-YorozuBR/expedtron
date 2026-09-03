# Distribuição de bipagens para lotes — contexto para pesquisa

Este documento resume o sistema atual e a ideia em discussão, para servir de
base numa pesquisa (Claude web ou outra fonte) sobre como empresas maiores
resolvem esse mesmo problema em seus WMS (Warehouse Management System) /
sistemas de expedição.

## 1. O que o sistema faz hoje

É um sistema de validação de expedição de peças automotivas (fornecedor →
montadora). Cada peça física carrega duas etiquetas diferentes que precisam
ser lidas e casadas:

- **Etiqueta de produção**: código de barras colado na peça na linha de
  produção, contém o Part Number (entre outras informações).
- **Etiqueta de expedição**: código gerado/impresso na hora de embalar pra
  despacho, também contém o Part Number (formato livre, o PN pode estar em
  qualquer posição do código).

Um operador de chão de fábrica bipa as duas, sem precisar saber nada de
sistema: se o Part Number da etiqueta de produção aparece dentro do código
da etiqueta de expedição, a leitura é `LIBERADO` (peça pode ser despachada);
senão é `REJEITADO`. Cada bipagem vira uma linha na tabela `validacoes`.

Não há WMS por trás, não há estoque nem localização física rastreada — é
puramente validação de PN na hora do despacho.

## 2. Como nascem os "lotes" hoje

Um **lote** representa fisicamente uma carga que vai sair num caminhão. Ele
agrupa bipagens `LIBERADO` e depois recebe dados de expedição (placa,
motorista, data, volume) e a assinatura do motorista.

Hoje existem duas origens de lote:

- **Manual**: um usuário logado entra numa tela, vê a lista de bipagens
  `LIBERADO` ainda sem lote ("livres"), escolhe quais entram e cria o lote.
  Sem nenhuma noção de "o que deveria ter" — é só um agrupamento livre.
- **A partir de pedido (EDI ou XML de NF-e)**: o sistema lê um arquivo do
  pedido/nota fiscal (TSV de EDI, ou o XML padrão SEFAZ de uma NF-e) e
  extrai uma lista de "itens esperados" (Part Number + quantidade). O lote
  nasce já com essa lista (tabela `lote_itens_esperados`), mas **vazio de
  bipagens** — ainda precisa que as peças físicas sejam bipadas e depois
  vinculadas a esse lote.

## 3. O vínculo bipagem → lote hoje (o ponto em discussão)

Aqui está a lacuna: bipar uma peça (passo 1, no chão de fábrica) e vincular
essa bipagem a um lote específico (passo 2, feito por um usuário logado
numa tela separada, tipicamente um líder) são **dois momentos totalmente
desconectados**, sem relação temporal nem espacial:

1. O operador bipa a peça em `Expedicao.php` sem escolher lote nenhum — a
   bipagem fica "livre" (`lote_nome IS NULL` no banco).
2. Depois (minutos, horas, o turno inteiro?), um líder abre uma tela
   separada (`lote_bipagens.php`), vê a lista de bipagens livres agrupadas
   por Part Number, e marca manualmente quais pertencem a qual lote.

O sistema até calcula "quanto falta" pra cada lote (comparando os itens
esperados com as bipagens já vinculadas, com uma camada extra de
equivalência de código entre dois padrões de fornecedor/montadora), mas
esse cálculo só reflete a realidade se alguém já tiver feito o vínculo
manual — o que muitas vezes fica pra trás, faz o líder ter que reconstruir
manualmente "qual peça é de qual lote" só pelo Part Number, sem nenhuma
informação de contexto (nota, cliente, caminhão) carregada pela peça em si.

## 4. A ideia em discussão (ainda não implementada)

A mudança que estamos considerando: o **operador escolhe o lote antes de
começar a bipar** aquela leva de peças. Ao escolher, a tela de bipagem passa
a mostrar a lista de referências esperadas daquele lote (Part
Number/quantidade/quanto já foi bipado) — funcionando como uma lista de
separação (picking list) que guia o operador sobre o que ainda falta bipar.

Cada bipagem `LIBERADO` feita com um lote selecionado:

- Se o Part Number bipado está na lista do lote **e ainda falta** (saldo
  não esgotado) → vincula automaticamente a esse lote (sem precisar do
  passo manual do líder depois).
- Se o Part Number **não pertence** à lista do lote selecionado, ou a
  quantidade esperada daquele PN **já foi atingida** → a bipagem continua
  sendo válida (`LIBERADO` normalmente), mas **não** é vinculada a nenhum
  lote — cai numa "pool" de bipagens livres, do jeito que já funciona hoje,
  pro líder resolver manualmente depois.
- Se o operador não selecionar lote nenhum → comportamento idêntico ao
  atual (tudo cai na pool).

## 5. Pontos técnicos já identificados (internos, não é o foco da pesquisa)

Ficam registrados só pra dar contexto de maturidade da ideia:

- **Ambiguidade entre lotes concorrentes pelo mesmo Part Number**: dois
  lotes abertos podem esperar o mesmo PN (notas/pedidos diferentes). Sem
  informação física de "pra qual carga essa peça vai", o sistema não tem
  como decidir sozinho — por isso a escolha explícita do operador (que
  fisicamente sabe pra onde a peça está indo) resolve isso, ao contrário de
  uma distribuição automática por algoritmo (ex.: FIFO por lote mais
  antigo), que estava sendo considerada antes e foi descartada por esse
  motivo.
- **Concorrência/corrida**: duas bipagens do mesmo PN pro mesmo lote quase
  ao mesmo tempo (dois operadores, ou duas abas) precisam checar e consumir
  o "saldo restante" de forma atômica, pra não passar da quantidade
  esperada.
- **Etiqueta dupla**: alguns Part Numbers exigem 2 leituras da mesma
  etiqueta física de produção antes de considerar "uma peça" (mecanismo já
  existente, hoje depende de a bipagem ainda estar sem lote pra mesclar a
  2ª leitura — precisa ajustar se o vínculo passar a acontecer no ato).
- **Lotes sem lista de itens esperados** (origem manual, sem pedido/NF-e
  associado) não têm o que mostrar como picking list — provavelmente ficam
  de fora do seletor dessa funcionalidade.

## 6. O que queremos pesquisar

Como sistemas de expedição/WMS de empresas maiores (indústria automotiva ou
não) resolvem esse mesmo problema — vincular uma leitura física de código
de barras a um pedido/carga/onda de separação específica, no momento da
bipagem. Perguntas que guiam a pesquisa:

1. É comum o operador **escolher a onda/pedido/carga antes de bipar**
   (como estamos propondo), ou o padrão de mercado é o sistema **sugerir/
   inferir automaticamente** pra qual pedido uma peça bipada pertence?
   Quais critérios usam quando há ambiguidade (mais de um pedido esperando
   o mesmo item)?
2. Como é tratada uma leitura que **não pertence** ao pedido/onda
   selecionado, ou que **excede** a quantidade esperada — existe um
   conceito parecido com nossa "pool" (bipagem válida, mas não vinculada,
   pra decisão manual depois)? Como esse excedente costuma ser resolvido
   (devolução, redistribuição pra outro pedido, etc.)?
3. Termos de mercado relevantes pra buscar: **wave picking**, **pick-to-
   order** vs **pick-to-stock**, **batch picking**, **cartonization**,
   **LPN (License Plate Number)**, **sorting to shipment/lane**,
   **put-to-light / pick-to-light**, **directed picking**.
4. Como esses sistemas lidam com **concorrência** entre operadores
   trabalhando na mesma onda/pedido ao mesmo tempo, sem duplicar ou
   estourar quantidade.
5. Existe algum padrão de UX consolidado pra esse tipo de tela (operador
   escolhe pedido → sistema mostra checklist → vai riscando conforme
   bipa)? Como equipamentos de coletor de dados (RF gun) costumam
   apresentar isso, já que nossa tela de bipagem também é pensada pra uso
   rápido/repetitivo, não uma tela administrativa.
6. Qual o nível de automação típico: 100% manual (como estamos propondo),
   100% automático (sistema decide sozinho), ou híbrido (sugestão com
   confirmação de 1 clique)?

## 7. Fora de escopo desta pesquisa

Não estamos buscando um WMS completo (não há gestão de estoque, endereço de
armazenagem, nem múltiplos depósitos aqui) — o escopo é só o encontro entre
"leitura de código de barras" e "carga/lote/pedido específico" no momento
da bipagem, dentro de um fluxo já existente e relativamente simples.
