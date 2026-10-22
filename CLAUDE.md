# CLAUDE.md — Sistema de Validação de Expedição (YAB / expedtron)

Notas para sessões futuras. Descreve a arquitetura, as peculiaridades já
conhecidas e as mudanças feitas por sessões anteriores do Claude.

## Visão geral

- App PHP puro (sem framework), servido por Apache. Uma página = um arquivo
  `.php` na raiz. Sem build step, sem Composer.
- Banco: **SQLite** único, `ValidacaoPN.db`. Em produção/Docker o caminho vem
  da env `DB_PATH` (`/var/www/data/ValidacaoPN.db`, fora da pasta pública);
  sem env, cai em `__DIR__ . '/ValidacaoPN.db'` (a cópia versionada na raiz).
- **`ValidacaoPN.db` está commitado no git** e vem com dados reais. Qualquer
  bipagem de teste feita localmente suja esse arquivo — avise o usuário e
  informe os `id`s inseridos para ele poder limpar.
- Frontend: Bootstrap 5 + Font Awesome via CDN. Zero JS de build.
- Planilhas `.xlsx` são lidas "na mão" (ZipArchive + XML), sem biblioteca —
  ver `parts_yorozu.php` e `codigos_equivalencia.php`. Há sempre um
  *snapshot* embutido em PHP para quando o `.xlsx` / ZipArchive falha.

## Como rodar

### Docker (produção)
`docker-compose.yml` builda a imagem `php:8.2-apache`, monta `./data` em
`/var/www/data` e conecta na rede externa `nginx-proxy-manager_default`.
Requer essa rede já existir na VM.

### Local para inspeção rápida (sem Docker)
Não há ambiente de dev pronto. O que funcionou numa sessão anterior:

```bash
# PHP local existe em C:\php-8.5.1-nts-Win32-vs17-x64\php
php -S 127.0.0.1:8899          # servidor embutido na raiz do projeto
```

- **Login é obrigatório em todas as telas** (inclusive `Expedicao.php`).
  Não há senha conhecida dos usuários reais. Para testar, criar um usuário
  admin temporário e removê-lo no fim:
  ```php
  php -r 'require "auth.php"; get_auth_conn()->prepare("DELETE FROM usuarios WHERE usuario=?")->execute(["claudetest"]); criar_usuario("claudetest","claudetest123","admin");'
  ```
- Não há CSRF token — dá para dirigir o fluxo via `curl` com cookie jar
  (`-c/-b`), fazendo POST em `login.php` e depois em `Expedicao.php`.
- **Windows/Git Bash:** `pkill` não existe. Matar o servidor com
  `netstat -ano | grep :8899` + `taskkill //PID <pid> //F`. Sessões
  anteriores deixaram servidores `php -S` órfãos por causa disso — conferir
  a porta antes de subir outro.
- Editar arquivos dispara aviso git `LF will be replaced by CRLF` — normal
  neste repo, ignorar.

## Autenticação e papéis (`auth.php`)

- Tabela `usuarios`, senha com `password_hash`. Coluna `tipo`:
  - `comum` — só bipa (`Expedicao.php`).
  - `lider` — também vê lotes, dashboard, leituras, logs, etiqueta dupla.
  - `admin` — tudo + gestão de usuários.
  - `is_admin` é legado, mantido em sincronia com `tipo` por compatibilidade.
- Guardas: `exigir_login()` (Expedicao), `exigir_lider()` (lotes,
  dashboard, leituras, logs, confirmar_lote, assinar_lote, lote_bipagens,
  partnumbers_duplos), `exigir_admin()` (usuarios).
- Admin padrão `admin`/`admin123` **só** é criado se a tabela estiver vazia.
  No banco versionado a tabela **não** está vazia, então essa senha não vale.
- `FLUXO_LOTES.md` diz que a bipagem "não precisa de login" — **desatualizado**,
  o código tem `exigir_login()`. O resto do FLUXO_LOTES.md (estados do lote
  `criado → aguardando_assinatura → assinado`, log de movimentações) está
  implementado e é fiel.

## Esquema do banco — pontos não óbvios

Tudo é criado/migrado em runtime por `get_auth_conn()` (auth.php) e pelo
bloco de conexão no topo de `Expedicao.php` (`ALTER TABLE ... ADD COLUMN`
idempotente, índices criados só se ausentes).

### `validacoes` (cada bipagem)
Colunas relevantes: `part_number1`, `part_number2`, `resultado`
(`LIBERADO` / `REJEITADO` / `DUPLICADO`), `usuario`, `codigo_expedicao`,
`lote_nome` (NULL = livre), `etiqueta_producao`, `etiqueta_producao_2`,
`etiquetas_lidas` (default 1), `eh_etiqueta_dupla` (default 0),
`elegivel_lote` (default 1).

- **`elegivel_lote = 0`**: dados históricos importados de outro sistema. Só
  `elegivel_lote = 1` aparece para montar lote e pode entrar em lote (ver
  `criar_lote()` / `adicionar_bipagens_lote()`).
- **Índice único parcial** `idx_validacoes_etiqueta_producao_unica_v2` sobre
  `etiqueta_producao` WHERE `resultado='LIBERADO' AND etiqueta_producao<>''
  AND eh_etiqueta_dupla=0`. É o *backstop* contra corrida de duas leituras
  da mesma etiqueta física quase simultâneas. Criado em try/catch: se já
  houver duplicata na base, a criação falha e o sistema segue sem a trava
  (fica logado).
- **Etiqueta dupla** (`partnumbers_etiqueta_dupla`, tela
  `partnumbers_duplos.php`): part numbers com 2 etiquetas físicas por peça.
  A 2ª leitura do mesmo PN pelo mesmo usuário, com a bipagem ainda livre e
  `etiquetas_lidas < 2`, é **mesclada** na 1ª (incrementa `etiquetas_lidas`,
  grava `etiqueta_producao_2`) em vez de virar bipagem nova — para não
  inflar a contagem no lote. Essas linhas ficam fora do índice único acima
  de propósito (o mesmo código pode aparecer legitimamente em 2 peças).

### Lotes
`lotes` (`status`: `criado`/`aguardando_assinatura`/`assinado`; +placa,
motorista, data_expedicao, numero_nota, volume, assinatura_*),
`lote_movimentacoes` (auditoria de cada mudança de status),
`logs` (antes era arquivo texto, migrado para tabela).

- Nome do lote: `ddmmyy-hhmm`, com sufixo `-2`, `-3`… em colisão no minuto.
- Lote `assinado` fica **travado** — nenhuma função de edição aceita.
- Exclusão de lote (`excluir_lote`): líder só apaga o que criou; admin apaga
  qualquer um; nunca um lote `assinado`. Bipagens voltam a `lote_nome = NULL`.
- Mesma `numero_nota` não pode estar em dois lotes ao mesmo tempo.

### `part_number_clientes` (ajuste manual de cliente por PN)
`codigo` (PK, **normalizado** — `normalizar_codigo_parts_yorozu`, só A-Z0-9
maiúsculo), `cliente`, `atualizado_por`, `atualizado_em`. Criada na migração
de `get_auth_conn()`. Editada só por admin em `clientes_partnumbers.php`.
Tem **prioridade** sobre planilha / equivalência / heurística na
identificação de cliente — ver `cliente_da_bipagem()` abaixo.

## Fluxo de bipagem (`Expedicao.php`)

Dois passos via POST, com estado em `$_SESSION`:

1. `action=ler_etiqueta_producao`, campo `etiqueta_producao`.
   - Normaliza (upper, sem espaços). Mínimo **13 caracteres**, exceto se for
     exatamente um código de equivalência conhecido (fluxo Colômbia curto —
     ver abaixo).
   - `extrair_part_number_etiqueta_producao()`: etiqueta longa tem layout
     fixo, PN começa no índice 3. Detecta pelo sufixo: 11 chars terminando
     em `AY` (Yorozu) ou 10 chars terminando em `R` (Renault); fallback 10.
   - `etiqueta_producao_fora_do_padrao()` — **ver "Mudanças" abaixo**.
   - Guarda `$_SESSION['etiqueta_producao'] = [codigo_completo, part_number,
     origem_colombia]`.
2. `action=validar_etiqueta_expedicao`, campo `codigo_expedicao`.
   - `validar_part_number_etiqueta_expedicao()` procura o PN esperado dentro
     do código de expedição; se não achar direto, tenta pelo **equivalente**
     (mapa Renault↔Yorozu) e, se casar, marca `origem = 'COLOMBIA'`.
   - Sucesso → grava `validacoes` com `resultado='LIBERADO'`,
     `part_number1 = PN esperado (produção)`,
     `part_number2 = PN encontrado na expedição`.

Respostas são via redirect (PRG) + `$_SESSION['aviso']` / modal — o corpo do
POST não traz o resultado, tem que seguir o redirect ou ler o banco.

## Fluxo Colômbia (equivalência Renault ↔ Yorozu)

`codigos_equivalencia.php`. Planilha `codigos_yorozu_colombia.xlsx`
(colunas PART NO RENAULT / PART NO YOROZU) → `carregar_mapa_equivalencia()`
monta um mapa **bidirecional normalizado** (`ABC123R` ⇄ `54401X999AY`).
Snapshot embutido em `mapa_equivalencia_snapshot()` como fallback.

Como uma bipagem cai no fluxo Colômbia:
- Etiqueta de **produção** = etiqueta longa normal com o PN **Renault**
  (termina em `R`). O sistema extrai o Renault.
- Etiqueta de **expedição** traz o código **Yorozu** (termina em `AY`).
  O Renault não aparece literalmente lá → validação usa o mapa de
  equivalência → `origem = COLOMBIA`.
- Grava: `part_number1 = <Renault>`, `part_number2 = <Yorozu>`,
  `resultado = LIBERADO`.
- (Variante "código curto": bipar direto um código de equivalência com < 13
  chars, com ou sem prefixo de letras solto tipo `P758258276R`. Aí
  `origem_colombia = true` já no passo 1 e `etiqueta_producao` fica NULL — o
  código curto não serve para unicidade.)

`leitura_eh_colombia($pn1, $pn2, $mapa)` = true se `pn1` está no mapa OU se
`mapa[pn1] === pn2`.

### ⚠️ A ordem `part_number1` / `part_number2` VARIA no fluxo Colômbia
Não assuma que `part_number1` é sempre o Renault. Depende de qual etiqueta
trouxe qual código:

| Etiqueta de produção bipada | `part_number1` | `part_number2` |
|---|---|---|
| Yorozu (`B6A55511Y163AY…`) → expedição traz Renault (`P555103574R`) | `55511Y163AY` (Yorozu) | `555103574R` (Renault) |
| Renault (`B81758258276R…`) → expedição traz Yorozu | `758258276R` (Renault) | `54401V206AY` (Yorozu) |

Na base real de produção (`kimberly.ribeiro`, lote `020926-1239`) a esmagadora
maioria é o **1º caso** — `part_number1` = **Yorozu**. O
`ETIQUETAS_TESTE_COLOMBIA.txt` monta o 2º caso. Qualquer código que dependa de
"qual coluna é o Renault" tem que decidir pelo **sufixo** (`AY` = Yorozu,
`R` = Renault), nunca pela posição.

`pn_exibicao_lote($pn1, $pn2, $mapa)` — **só exibição**, não muda nada no
banco nem no payload do lote (que usa `id`s de bipagem). Separa os dois
códigos pelo sufixo (não pela coluna); o que faltar (ex: `pn2 = '-'` em linha
DUPLICADO) é resolvido pelo mapa. Retorna:

| chave | conteúdo |
|---|---|
| `part_number` | nosso código **Yorozu** (`AY`) |
| `part_number_cliente` | código do **cliente / Renault** (`R`) — é o badge principal no fluxo Colômbia |
| `eh_colombia` | bool |

## Telas de lote — exibição do Part Number

`lotes.php` (criar lote) e `lote_bipagens.php` (editar lote existente)
agrupam bipagens livres por `part_number1` **cru** (`agrupar_por_part_number`
em `paginacao.php` — key = `part_number1`, sem tradução).

Cada uma tem sua **própria cópia** quase idêntica do helper de badge —
`lotes_badge_pn_producao()` e `lote_bipagens_badge_pn_producao()`. Ao mexer
em um, mexer no outro. (Candidato a virar função compartilhada em
`codigos_equivalencia.php`, ainda não feito.)

Formato atual do badge de "Part Number Produção" para linha/grupo Colômbia
(igual independente da ordem em que os códigos ficaram salvos):

```
[ 554B41657R ]  [ 🇨🇴 COLÔMBIA: 55511Y862AY ]
   ^ part_number_cliente (Renault, badge escuro principal)
                    ^ selo amarelo: "🇨🇴 COLÔMBIA" + ": " + part_number (nosso Yorozu)
```

- Se `part_number === part_number_cliente`, o selo fica só `🇨🇴 COLÔMBIA`
  (sem `: código`).
- Linhas **não**-Colômbia: badge escuro com `part_number1`, sem selo —
  inalterado.
- A coluna separada "Part Number Expedição" continua mostrando
  `part_number2` cru (pode ser o Renault OU o Yorozu, conforme o caso).

## Mudanças feitas por sessões anteriores

### `Expedicao.php` — bloqueio de etiqueta longa (etiqueta dupla no mesmo bipe)
`etiqueta_producao_fora_do_padrao($etiqueta)`:
- **Agora é só por comprimento**: `strlen > 32` → retorna motivo; senão `null`.
- Removidas as checagens antigas ("quantos `M\d{6,}` (números de série)" e
  "termina em número de série").
- **Bloqueio sempre ativo** — não depende mais da env
  `BLOQUEAR_ETIQUETA_FORA_PADRAO` (removida). Quando dispara (e não é código
  curto Colômbia): log `warning` "BLOQUEADA", `$_SESSION['aviso']`, grava
  linha `resultado='DUPLICADO'` e `break` (nem valida expedição).
- Motivação: coletor mandando duas leituras coladas no mesmo bipe passava
  pela checagem de duplicidade e a peça era contada em dobro.
- Arquivo de teste: `ETIQUETAS_TESTE_LIMITE_CARACTERES.txt`
  (PN `TESTE1234R`, o de 48 chars deve bloquear).

### `Expedicao.php` — etiqueta de terceiros (formato com `|`)
Fabricante terceiro que só passa pela empresa e é enviado direto. A etiqueta
vale como etiqueta de **produção** (passo 1). Exemplo:
`|552867LR0B|100.00|L19063|SEQ:242423|1|000038`.
- `extrair_part_number_etiqueta_terceiros($etiqueta)`: regex estrita
  `|PN|qtd|lote|SEQ:n|n|n` (`|` inicial/final opcional). Só aceita os PNs da
  constante `PARTNUMBERS_ETIQUETA_TERCEIROS` (`552867LR0B`, `552877LR0B`);
  para liberar outro PN, acrescentar nessa lista. Retorna o PN ou `false`.
- `extrair_part_number_etiqueta_producao()` consulta essa função primeiro.
- Essas etiquetas têm ~46 caracteres, então **ficam isentas** do bloqueio
  `strlen > 32` de `etiqueta_producao_fora_do_padrao()` — só se casarem com o
  formato estrito.
- O código completo (com `SEQ`) é único por peça: checagem de duplicidade e
  índice único funcionam normalmente. Expedição valida o PN contido no código
  bipado, como nas demais (premissa: a etiqueta de expedição traz o PN).
- Testado só a função de extração; fluxo completo não foi exercitado.

### `Expedicao.php` — exportação Excel com nota e horário da expedição
`gerar_relatorio_exportacao()` agora faz `LEFT JOIN lotes` em `validacoes`.
- Aba de bipagens: novas colunas **Nº da Nota**, **Dia da Expedição** e
  **Horário da Expedição** (após "Lote"). Horário = `substr(assinado_em, 11, 8)`.
- Aba de lotes: novas colunas **Horário da Expedição** e **Nº da Nota**.
- Sem lote / sem dado → `-`.

### Etiqueta dupla com "permitir duplicadas" (`Expedicao.php`)
Na raiz, a checagem "etiqueta já liberada" também vale para PN de etiqueta
dupla, e o código dessas linhas fica em `etiqueta_producao` (fora do índice
único). Essa mudança **não** está na versão de `para_producao/`.

### Pastas de deploy parcial
- `expedicao.php antigo/Expedicao.php` — cópia de 05/10, estado anterior.
- `para_producao/expedicao.php` — o `Expedicao.php` de 05/10 + **só** etiqueta de
  terceiros + colunas do Excel (sem as mudanças de etiqueta dupla acima).
  Em produção o arquivo se chama `Expedicao.php` (E maiúsculo, Apache/Linux
  diferencia) — renomear ao enviar.

### `codigos_equivalencia.php` — `pn_exibicao_lote()`
Antes retornava só `['part_number' => <Yorozu>, 'eh_colombia' => bool]` e
decidia o Yorozu olhando só `part_number1`. Agora separa Yorozu × Renault
pelo **sufixo** de cada código (`AY` / `R`), varrendo `pn1` **e** `pn2`, com
o mapa de equivalência preenchendo o que faltar. Retorna `part_number`
(Yorozu) + `part_number_cliente` (Renault) + `eh_colombia`. Só exibição.

### `lotes.php` e `lote_bipagens.php` — badge do PN Produção (Colômbia)
Mostram **os dois códigos**: badge principal = `part_number_cliente`
(Renault), selo = `🇨🇴 COLÔMBIA: <part_number>` (nosso Yorozu). Antes
mostrava só o Yorozu + selo `🇨🇴 COLÔMBIA` sem código.

> Histórico de idas e vindas nessa tela (para não reverter sem querer):
> v1 mostrava só o Yorozu; v2 principal=Renault + `Yorozu: xxx`; v3
> principal=Yorozu + `COLÔMBIA: <Renault>`; v4 principal=Renault +
> `🇨🇴 COLÔMBIA: <Yorozu>` mas keyado em `part_number1` (quebrava quando
> `part_number1` era o Yorozu — caso mais comum na base real);
> **v5 (atual)** = v4 porém separando os códigos por sufixo, então o
> resultado é o mesmo nos dois sentidos de gravação.

### Identificação de cliente por part number (`parts_yorozu.php`)
Planilha `Parts Yorozu.xlsx` (colunas PART NUMBER / DESCRIÇÃO / CLIENTE,
~44 itens; clientes reais **RENAULT / NISSAN / HONDA**) + snapshot embutido
(`mapa_identificacao_yorozu_snapshot()`, fallback se o `.xlsx` não abrir).

- Clientes: **RENAULT**, **RENAULT COLÔMBIA** (`CLIENTE_RENAULT_COLOMBIA` —
  código Yorozu do fluxo Colômbia, termina em `AY`), **NISSAN**, **HONDA**.
- `cliente_da_bipagem($pn1, $pn2)` — resolve o cliente de uma bipagem na
  ordem: **(0)** ajuste manual `part_number_clientes` em qualquer dos dois
  códigos → **(1)** planilha (match exato **ou por prefixo** nos dois
  sentidos, p/ código truncado tipo `50200T14M0` vs `50200T14M010M1`) →
  **(2)** mapa de equivalência Colômbia (troca pelo equivalente e tenta a
  planilha) → **(3)** heurística por sufixo: **`AY$` = RENAULT COLÔMBIA**
  (tem prioridade — numa bipagem Colômbia um lado é `…AY` e o outro é o
  Renault `…R`), `\d{9}R$`=Renault, `[A-Z]{2}0[A-Z0-9]$`=Nissan,
  `M0…`/`T\d+M0`=Honda. `null` se nada casar.
  Opera sobre `validacoes.part_number1/2` **já extraídos** — não passar
  etiqueta longa crua (a comparação de override é exata).
- `classificar_cliente_codigo($codigo)` — versão de **um** código só, devolve
  `['cliente'=>…, 'origem'=>'manual|planilha|equivalencia|heuristica|nenhum']`.
  Usada na tela de ajuste. É mais pessimista que `cliente_da_bipagem` no
  fluxo Colômbia: um código Yorozu `…AY` isolado não resolve (o par
  `…AY` + `…R` resolve pelo lado Renault) — daí a utilidade de fixar o
  cliente na mão.
- `salvar_override_cliente_pn($codigo, $cliente, $usuario)` — grava/atualiza;
  `$cliente` vazio **remove** o override (volta ao automático). Só grava se
  mudou.

### `dashboard.php` — coluna e filtro de Cliente
- Nova coluna **Cliente** na tabela e no modal: badge por cliente
  (RENAULT amarelo, RENAULT COLÔMBIA verde-azulado `.cli-colombia`, NISSAN
  vermelho, HONDA azul); badge preto **`⚠ MISTO`** quando o lote tem
  montadoras diferentes; `—` sem identificação. No modal, as linhas de
  bipagem que destoam num lote misto ficam realçadas.
- `dashboard_lote_e_misto()` colapsa **RENAULT + RENAULT COLÔMBIA na mesma
  família** (mesma montadora, só muda o programa): um lote só com esses dois
  **não** é misto, mas os dois badges continuam aparecendo. Usada no badge,
  no filtro `__misto__` e no realce do modal.
- Novo filtro **Cliente** (`?cliente=`): nomes de cliente + `__misto__`
  ("mais de um") + `__sem__` ("sem identificação"). Aplicado à listagem,
  paginação/contagem e à exportação Excel.
- `$clientes_por_lote` é calculado em PHP (1 query agregada sobre
  `validacoes` + `cliente_da_bipagem`), porque a identificação não dá para
  fazer em SQL. Lotes sem bipagem entram como `[]`.

### `clientes_partnumbers.php` — tela de ajuste manual (só admin, `exigir_admin()`)
Lista todos os part numbers já lidos (distintos por código normalizado,
varrendo `part_number1` **e** `part_number2`), com nº de bipagens/lotes,
cliente atual, origem, e um `<select>` por linha
(`« automático »` / RENAULT / NISSAN / HONDA / clientes já usados /
`Outro…` + input livre). Um `<form>` só, botão "Salvar alterações" grava
tudo de uma vez via `salvar_override_cliente_pn()`. Filtros `q` e `origem`.
Valor vindo do `<select>` (lista do servidor) é gravado como está; só o texto
do "Outro…" é higienizado (maiúsculo, só `\p{L}\p{N}` + espaço/hífen, máx.
40 — preserva o "Ô" de RENAULT COLÔMBIA). Link no header de `dashboard.php`
(só se `usuario_e_admin()`) e de `usuarios.php`.

## Dados / arquivos de teste na raiz

`ETIQUETAS_TESTE_*.txt` — pares de etiquetas para exercitar cada fluxo
(Colômbia, PN específico, limite de caracteres). Podem ser apagados.

Bipagens de teste do fluxo Colômbia inseridas em sessões anteriores
(part_number1 = Renault, part_number2 = Yorozu — ou seja, o 2º caso da tabela
de direção acima):
- ids **4529–4537** (3 PNs × 3 peças) — já jogadas no lote de teste `090926-1055`.
- ids **4538–4552** (5 PNs × 3 peças) — livres.
Para limpar: `DELETE FROM validacoes WHERE id BETWEEN 4529 AND 4552;` (apagar
o lote `090926-1055` antes, se ainda existir).

Existe também `bipagens_teste_colombia.sql` (no scratchpad da sessão, não no
repo) gerado para popular outro banco: 24 linhas com `usuario =
'TESTE-COLOMBIA'`, limpáveis por esse campo.

## Diretórios a ignorar

`backup/`, `bkb/`, `testeCriacaoLote/` são cópias antigas/paralelas de
arquivos do projeto. **Não são carregadas em produção** — não editar,
não usar como referência do estado atual. Buscas (`grep -r`) vão bater
nesses; filtrar para a raiz.
