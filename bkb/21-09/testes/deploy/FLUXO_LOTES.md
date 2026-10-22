# Fluxo de Lotes — Bipagem → Aprovação → Assinatura

Este documento descreve o novo fluxo planejado para o sistema de expedição, desde a bipagem das notas até a assinatura do motorista. **Ainda não implementado** — serve como referência para alinhamento antes do desenvolvimento.

## Visão geral

```
Funcionário bipa    Usuário cria lote   Usuário confirma dados   Motorista assina
     notas       →   (bipagens livres) →  do carregamento     →   (fim do fluxo)
  (já existe)          (já existe)             (novo)                (novo)
```

Cada mudança de status do lote é registrada em um log de movimentações, identificando qual usuário a realizou (ver seção [Log de movimentações](#log-de-movimentações)).

## Etapas

### 1. Bipagem (já existe)
O funcionário bipa a etiqueta de produção e a etiqueta de expedição em `Expedicao.php`. Cada bipagem é registrada na tabela `validacoes`, com resultado `LIBERADO` ou `REJEITADO`. Só bipagens `LIBERADO` seguem para o restante do fluxo.

### 2. Criação do lote (já existe)
Um usuário logado acessa `lotes.php`, seleciona bipagens `LIBERADO` que ainda não pertencem a nenhum lote, e cria um lote. O lote recebe um nome único no formato `ddmmyy-hhmm`. Fica registrado qual usuário criou o lote.

**Status do lote neste ponto:** `criado`

### 3. Aprovação / confirmação do lote (novo)
**Qualquer usuário logado** — não precisa ser quem criou o lote — pode preencher o formulário de confirmação, vinculando ao lote:

| Campo | Tipo |
|---|---|
| Placa do caminhão | Texto livre |
| Nome do motorista | Texto livre |
| Data de expedição | Data |
| Volume carregado | Texto/número livre |

Sem cadastro prévio de motoristas ou placas — os dados são digitados a cada lote. Fica registrado qual usuário fez essa confirmação.

**Status do lote após essa etapa:** `aguardando_assinatura`

### 4. Assinatura do motorista (novo)
O lote passa para uma tela de assinatura, onde o motorista:
- Desenha a assinatura em um canvas (touch/mouse).
- Digita o nome (confirmação adicional ao desenho).

Ao confirmar, a assinatura (imagem) e o nome ficam registrados junto ao lote. Fica registrado qual usuário logado estava coletando a assinatura (o motorista em si não tem login).

**Status do lote após essa etapa:** `assinado` (fluxo finalizado)

### 5. Lote finalizado
Um lote `assinado` fica **travado**: nenhum dado do lote (bipagens, dados de expedição, assinatura) pode mais ser editado. Serve como registro definitivo do carregamento.

## Estados do lote (resumo)

```
criado → aguardando_assinatura → assinado
```

- **criado**: lote existe, agrupando bipagens, mas sem dados de expedição.
- **aguardando_assinatura**: dados de expedição preenchidos (placa, motorista, data, volume), esperando assinatura.
- **assinado**: assinatura coletada, lote travado/finalizado.

## Papéis

- **Funcionário**: bipa notas (não precisa de login — conforme já implementado, `Expedicao.php` é acessível sem autenticação).
- **Usuário logado**: qualquer pessoa com login pode criar o lote, confirmar os dados de expedição e coletar a assinatura. Não há perfis separados por etapa nem exigência de ser o mesmo usuário em todas as etapas — qualquer um pode agir em qualquer etapa disponível do lote.
- **Motorista**: não tem login no sistema; assina numa tela/dispositivo entregue pelo usuário logado no momento da coleta da assinatura.

## Log de movimentações

Toda mudança de status de um lote é registrada em um histórico de movimentações, contendo no mínimo:

| Campo | Descrição |
|---|---|
| Lote | Qual lote foi afetado |
| Ação | Ex.: `criado`, `confirmado` (dados de expedição), `assinado` |
| Usuário | Qual usuário logado executou a ação |
| Data/Hora | Quando a ação ocorreu |

Isso cobre inclusive os dois passos que já existem hoje (criação do lote e, no futuro, qualquer edição), garantindo rastreabilidade completa de quem fez o quê em cada lote — não só o estado atual, mas o histórico de todas as movimentações.

Esse histórico deve ficar visível na tela do lote (dashboard), mostrando a linha do tempo de ações.

## Impacto no relatório (exportação Excel)

A aba "Lotes" do relatório exportado passa a incluir, além do que já existe (nome, criado em, usuário, quantidade de bipagens, liberados, rejeitados):

- Status do lote (`criado` / `aguardando_assinatura` / `assinado`)
- Placa do caminhão
- Nome do motorista
- Data de expedição
- Volume carregado
- Se foi assinado (sim/não) e quando

A imagem da assinatura em si não entra no Excel — fica armazenada no banco para consulta na tela do sistema (dashboard), não faz sentido incorporá-la a uma planilha.

## Impacto no dashboard

`dashboard.php` passa a exibir o status de cada lote, com uma ação contextual:

- Lote `criado` → botão "Confirmar Dados de Expedição"
- Lote `aguardando_assinatura` → botão "Coletar Assinatura"
- Lote `assinado` → visualização somente leitura de tudo (bipagens, dados de expedição, assinatura)

## Pontos em aberto / decisões já tomadas

| Decisão | Resposta |
|---|---|
| Quem aprova/confirma o lote | Qualquer usuário logado, não precisa ser quem criou o lote |
| Como é a assinatura | Canvas desenhado + nome digitado |
| Cadastro de motorista/placa | Não há — texto livre a cada lote |
| Lote assinado pode ser reaberto? | Não — fica travado permanentemente |
| Rastreabilidade | Toda movimentação (criação, confirmação, assinatura) é logada com o usuário responsável |
