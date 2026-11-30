# Fila da cancela — um caminhão por vez

> **Regra de negócio (não mudar sem decisão explícita do usuário):**
> só se pode preencher (vincular bipagens a) um caminhão se **nenhum outro
> caminhão estiver em andamento**. O caminhão em andamento deixa de segurar a
> fila **no momento em que o QR de FECHAR dele é gerado**.
>
> Vale para **todos os perfis, inclusive admin**.

## Linha do tempo de um caminhão

| Momento | Segura a fila? |
|---|---|
| Caminhão criado (upload de XML / zona de carga), nenhuma bipagem vinculada | **Não** |
| 1ª bipagem vinculada a qualquer nota dele | **Sim** (`EM_ANDAMENTO`) |
| Todas as notas completas, QR de ABRIR ainda não gerado | **Sim** (`ABRIR` pendente) |
| QR de ABRIR gerado, QR de FECHAR ainda não | **Sim** (`FECHAR` pendente) |
| **QR de FECHAR gerado** (ou ciclo encerrado, `qr_finalizado_em`) | **Não — fila liberada** |

## Dono da fila

Se mais de um caminhão está segurando a fila (ex.: dado legado de quando o
admin era isento), o **dono** é o de **menor id**. O dono continua podendo
receber bipagem; os demais esperam. Sem essa distinção, dois caminhões em
andamento bloqueariam um ao outro (impasse).

## Onde está no código

Tudo em `auth.php`:

- `FILA_QR_PRIMEIRO_CAMINHAO` — só caminhões com id >= esse valor entram na
  regra (os anteriores nunca geraram QR).
- `caminhao_com_qr_pendente($excluir_id)` — primeiro caminhão que segura a
  fila e o que falta (`EM_ANDAMENTO` / `ABRIR` / `FECHAR`).
- `motivo_fila_qr_bloqueada($caminhao_id)` — devolve o texto do bloqueio ou
  `null`. **Não tem exceção por perfil.** Calcula o dono com
  `caminhao_com_qr_pendente(0)`.
- `adicionar_bipagens_lote()` — único caminho que grava `validacoes.lote_nome`
  em lote de caminhão; chama `motivo_fila_qr_bloqueada()` antes de gravar.
  `lote_bipagens.php` e `preencher_caminhao.php` passam por ele.
- `preencher_caminhao.php` também mostra o bloqueio na tela
  (`pc_motivo_bloqueio()`).

**Qualquer tela/função nova que vincule bipagem a lote de caminhão DEVE passar
por `adicionar_bipagens_lote()` (ou chamar `motivo_fila_qr_bloqueada()`).**

## Histórico (para não repetir o erro)

- Uma versão anterior tinha `if (usuario_e_admin() || ...) return null;` em
  `motivo_fila_qr_bloqueada()`. Como os testes são feitos como admin, a regra
  "não funcionava": os caminhões #31 (Renault, 5 bipagens) e #32 (Nissan, 16
  bipagens) ficaram em andamento ao mesmo tempo. Isenção removida em 05/11/2026.
- Não reintroduzir isenção por perfil. Se um dia for necessário um "destravar
  na mão", criar uma ação explícita e registrada em log, não uma exceção
  silenciosa.

## Teste de regressão

```bash
php testes/teste_fila_cancela.php
```

Roda numa cópia temporária do banco (não toca `ValidacaoPN.db`), para os
perfis `lider` e `admin`, e cobre: carga sem bipagem não segura a fila; carga
em andamento bloqueia a outra; o dono segue liberado; impasse de duas cargas
legadas; QR de FECHAR libera a fila. Rodar sempre que mexer em `auth.php`,
`preencher_caminhao.php`, `lote_bipagens.php` ou `qr_cancela.php`.
