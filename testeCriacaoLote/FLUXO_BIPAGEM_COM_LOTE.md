# Fluxo — Bipagem com lote selecionado (picking list)

Especificação do que vamos implementar, juntando a ideia original com o que
a pesquisa de mercado confirmou/ajustou (ver
[`PESQUISA_DISTRIBUICAO_BIPAGENS_LOTE.md`](./PESQUISA_DISTRIBUICAO_BIPAGENS_LOTE.md)
e [`RESULTADO_PESQUISA_DISTRIBUICAO_BIPAGENS_LOTE.md`](./RESULTADO_PESQUISA_DISTRIBUICAO_BIPAGENS_LOTE.md)).
**Passos 1-5 da seção 7 já implementados** em `Expedicao.php`/`auth.php`. O
passo 6 (sugestão de 1 clique em `lote_bipagens.php`) segue pendente,
opcional.

## Visão geral

```
Operador escolhe    Tela vira checklist    Bipa normalmente     Vínculo ao lote
   o lote        →   (o que falta do    →  (produção +      →   acontece na hora
 (contexto)          lote selecionado)      expedição)           (ou vai pra pool)
```

Tudo isso acontece dentro de `Expedicao.php` — não é uma tela nova, é um
modo novo da mesma tela, que já existe pro operador de chão de fábrica.

## 0. O que NÃO muda

- Quem não selecionar nenhum lote continua exatamente no fluxo de hoje:
  bipa produção + expedição, `LIBERADO`/`REJEITADO` como sempre, bipagem
  fica livre (`lote_nome IS NULL`) pro líder montar o lote depois em
  `lote_bipagens.php`.
- A regra de validação em si (PN da produção precisa aparecer na etiqueta
  de expedição) não muda em nada.
- `lotes.php` / `lote_bipagens.php` continuam existindo do jeito que são
  hoje — servem pra resolver a "pool" (bipagens que sobraram sem lote).

## 1. Seleção do lote (contexto)

- No topo de `Expedicao.php`, um seletor mostra só os lotes elegíveis:
  `status = 'criado'` **e** que têm `lote_itens_esperados` (lotes de
  origem EDI/XML). Lotes manuais (sem lista esperada) ficam de fora — sem
  lista, não tem o que validar nem o que mostrar como checklist.
- Ao escolher, grava `$_SESSION['lote_bipagem_id']` — fica **persistente**
  entre leituras e sobrevive a refresh da página (não é um estado de
  formulário, é sessão, igual já se faz com `etiqueta_producao`).
- Dois botões sempre visíveis quando há lote selecionado: **"Trocar
  lote"** (volta pro seletor) e **"Sair do lote"** (limpa a seleção, volta
  ao fluxo livre de hoje).

## 2. Checklist (picking list) do lote selecionado

- Reaproveita `progresso_itens_esperados_lote($lote_id)` (já existe em
  `auth.php`) pra montar a lista: Part Number, quantidade esperada,
  quantidade já vinculada, o que falta.
- Atualiza a cada bipagem (a página já é recarregada a cada ação POST,
  então isso é natural — sem precisar de AJAX).
- Serve de guia: o operador vê visualmente o que ainda falta bipar daquele
  lote.

## 3. O que acontece ao bipar, com lote selecionado

A leitura da etiqueta de produção não muda (extração do PN, checagem de
etiqueta repetida, etc. — tudo igual a hoje). A diferença entra na hora de
validar a etiqueta de expedição e decidir o resultado:

### 3.1. Resultado `REJEITADO` ou `DUPLICADO`
Sem mudança nenhuma — nunca é vinculado a lote, com ou sem seleção.

### 3.2. Resultado `LIBERADO`

1. **Etiqueta dupla primeiro.** Se o Part Number exige 2 leituras
   (`partnumber_tem_etiqueta_dupla`), a mesclagem da 2ª leitura acontece
   **antes** de decidir o vínculo ao lote — ajusta `buscar_bipagem_livre_recente()`
   pra achar a bipagem da 1ª leitura independente de já ter `lote_nome`
   preenchido (hoje ela exige `lote_nome IS NULL`, o que quebraria assim
   que a 1ª leitura já nascer vinculada). A peça só é considerada "pronta"
   pra fins de vínculo depois de completar o par.

2. **Tentativa de vínculo automático** (só se houver lote selecionado na
   sessão), dentro de uma única transação (`BEGIN IMMEDIATE` — serializa
   escritores concorrentes no SQLite, mesmo padrão de robustez que já
   existe em `criar_lote_a_partir_de_itens_esperados()`):
   - Verifica se o Part Number bipado está em `lote_itens_esperados` do
     lote selecionado, aplicando a mesma normalização/equivalência
     Renault↔Yorozu já usada em `progresso_itens_esperados_lote()`.
   - Se está E ainda há saldo (`vinculadas_deste_pn < esperado`): grava a
     bipagem já com `lote_nome` preenchido, como parte da mesma transação
     que confirma o saldo. O consumo é uma escrita condicional
     (`UPDATE`/`INSERT` que só "vinga" se o saldo realmente ainda existir
     no momento do commit), não um cálculo prévio seguido de escrita
     separada — é isso que evita a corrida entre duas bipagens quase
     simultâneas do mesmo PN pro mesmo lote.
   - Se não está na lista, ou o saldo já foi atingido, ou a transação
     perde a corrida pra outra bipagem concorrente: cai no passo 3.

3. **Pool com aviso visível.** Se o vínculo automático não aconteceu (por
   qualquer um dos motivos acima), a bipagem é gravada normalmente como
   `LIBERADO`, mas sem `lote_nome` — cai na pool de sempre. A tela, porém,
   **não mostra o mesmo verde de sempre**: mostra um estado visual
   diferente, algo como `LIBERADO (fora do lote selecionado)`, deixando
   claro que a peça foi validada mas não entrou automaticamente no lote.
   Isso segue o padrão que a pesquisa apontou (nunca tratar leitura
   anômala como silenciosa).

4. **Contador de pool na sessão.** Enquanto um lote está selecionado, a
   tela mantém (em `$_SESSION`) uma contagem de quantas leituras dessa
   sessão de bipagem caíram na pool (motivo 3), exibida no rodapé — dá
   visibilidade imediata de quantas exceções o líder vai precisar resolver
   depois, sem precisar ir em outra tela conferir.

## 4. Depois da bipagem

- O líder resolve a pool normalmente em `lote_bipagens.php` — só que
  agora ela deve ficar bem menor, contendo só o que realmente não coube em
  nenhum lote selecionado (ou bipagens de operadores que não usaram essa
  seleção).
- **Sugestão de 1 clique (opcional, avaliar depois do resto pronto)**:
  quando uma bipagem cai na pool e existe **exatamente um** lote aberto
  esperando aquele PN com saldo, `lote_bipagens.php` pode destacar essa
  bipagem com um botão de vínculo direto ("vincular ao lote X?"), sem
  vincular sozinho. Havendo mais de um candidato, nenhuma sugestão — fica
  como está hoje, decisão manual sem atalho.

## 5. Estados possíveis de uma bipagem (resumo)

| Estado | `resultado` | `lote_nome` | Quando acontece |
|---|---|---|---|
| Rejeitada | `REJEITADO` | sempre `NULL` | PN não bate com a expedição |
| Duplicada | `DUPLICADO` | sempre `NULL` | releitura de etiqueta já liberada |
| Livre (pool) | `LIBERADO` | `NULL` | sem lote selecionado, **ou** lote selecionado mas PN fora da lista/saldo esgotado/corrida perdida |
| Vinculada | `LIBERADO` | preenchido | lote selecionado, PN esperado, saldo disponível no momento da escrita |

O estado "fora do lote selecionado" (item 3 da seção 3.2) não é um estado
novo no banco — é a mesma linha "Livre", só que a tela sabe, **no momento
da resposta daquela requisição específica**, que era esperado vínculo e
não aconteceu, então mostra o aviso diferenciado antes de voltar ao estado
normal de tela.

## 6. Coisas que ficam de fora deste primeiro fluxo (não implementar agora)

- Bipar um código de barras do próprio lote pra "entrar" nele (em vez de
  `<select>`) — é o padrão mais avançado que a Oracle usa (scan de
  contexto), mas exige imprimir/gerar esse código na criação do lote.
  Fica como evolução futura, não bloqueia a primeira versão.
- Etiqueta de expedição carregar o identificador do lote/nota (padrão
  Odette/VDA/AIAG) — tornaria a seleção manual opcional no futuro, mas
  depende de mudar como a etiqueta de expedição é gerada, fora do nosso
  controle imediato.
- Som/feedback sonoro na leitura — vale considerar se o dispositivo usado
  em campo suportar, mas não é essencial pra a primeira versão funcionar.

## 7. Ordem de implementação sugerida

1. Seletor de lote + sessão persistente + botões de trocar/sair (sem
   nenhuma lógica de vínculo ainda — só fixar o contexto).
2. Checklist reaproveitando `progresso_itens_esperados_lote()`.
3. Ajuste em `buscar_bipagem_livre_recente()` pra não depender de
   `lote_nome IS NULL` (pré-requisito pra não quebrar etiqueta dupla).
4. Transação de consumo de saldo + vínculo automático no `INSERT` de
   `LIBERADO`.
5. Estado visual "fora do lote" + contador de pool na sessão.
6. (Opcional, depois) sugestão de 1 clique em `lote_bipagens.php` pro caso
   sem ambiguidade.
