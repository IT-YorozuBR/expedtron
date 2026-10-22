# Sistema de Validação de Expedição (YAB / expedtron)

App PHP puro (sem framework, sem build) que valida, por bipagem, se a etiqueta
de produção bate com a etiqueta de expedição, e agrupa as bipagens em lotes
assinados para o caminhão.

## Como funciona

1. **Etiqueta de produção** — o sistema extrai o Part Number (PN).
2. **Etiqueta de expedição** — precisa conter o PN esperado (ou o equivalente
   Renault ↔ Yorozu, no fluxo Colômbia).
3. Resultado gravado em `validacoes`: `LIBERADO`, `REJEITADO` ou `DUPLICADO`.
4. Bipagens liberadas entram em um **lote** (`criado → aguardando_assinatura →
   assinado`). Lote assinado fica travado.

### Formatos de etiqueta aceitos
- Etiqueta longa padrão (Yorozu `…AY` / Renault `…R`), até 32 caracteres.
- Código curto de equivalência (fluxo Colômbia).
- **Terceiros**, com campos separados por `|`, ex.:
  `|552877LR0B|100.00|L19065|SEQ:242434|1|000038`. Só PNs da constante
  `PARTNUMBERS_ETIQUETA_TERCEIROS` em `Expedicao.php`.

## Perfis
- `comum` — só bipa.
- `lider` — também lotes, dashboard, leituras, logs, etiqueta dupla.
- `admin` — tudo + usuários e ajuste de cliente por part number.

## Executar

**Docker (produção):** `docker compose up -d --build`. Monta `./data` em
`/var/www/data` (banco em `DB_PATH`) e usa a rede externa
`nginx-proxy-manager_default`.

**Local:** `php -S 127.0.0.1:8899` na raiz do projeto.

## Atenção
- `ValidacaoPN.db` está versionado e contém dados reais; bipagens de teste
  locais o alteram.
- No Linux o nome do arquivo é case-sensitive: em produção é `Expedicao.php`.
- `backup/`, `bkb/` e `testeCriacaoLote/` são cópias antigas, não são usadas.

Detalhes de arquitetura, esquema do banco e histórico de mudanças:
[`CLAUDE.md`](CLAUDE.md) e [`FLUXO_LOTES.md`](FLUXO_LOTES.md).
