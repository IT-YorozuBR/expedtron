# Sistema de Validação de Expedição (YAB) — documentação das partes

PHP puro (sem framework, sem Composer) servido por Apache, com banco SQLite
(`ValidacaoPN.db`). Uma página = um arquivo `.php`. Esta pasta
(`testeCriacaoLote/`) é a versão com **carregamentos (caminhões)**, notas
importadas por XML/EDI, assinaturas e QR da cancela.

## Perfis de acesso

| Perfil | O que pode |
|---|---|
| `comum` | Só bipar (`Expedicao.php`). |
| `lider` | Também vê lotes, dashboard, leituras, logs, gera QR da cancela e finaliza caminhões. |
| `admin` | Tudo + usuários, ajuste de cliente por part number, linha do tempo e atalhos de QR. |

## Fluxo de um carregamento

1. **Importar a nota** (`upload_xml.php` / `upload_edi.php`): cria o caminhão
   (carregamento) e um lote por nota, com os part numbers e quantidades esperados.
2. **Bipar** (`Expedicao.php`): cada peça vira uma linha em `validacoes`.
3. **Preencher** (`preencher_caminhao.php`, botão *Preencher Todos* no dashboard):
   vincula as bipagens livres mais recentes aos part numbers que faltam em cada nota.
4. **Confirmar dados** (`confirmar_caminhao.php`): placa, motorista e data de
   expedição. Só libera com todas as notas completas.
5. **Assinatura do motorista** (`assinar_lote.php`): lote `criado → aguardando_assinatura → assinado`.
6. **Assinatura do líder** (`assinar_lote_lider.php`): lote vira `finalizado`.
   Com todas as notas finalizadas o caminhão fica `pronto`.
7. **Finalizar caminhão** (`confirmar_caminhao.php`, com aviso próprio antes):
   caminhão `completo`. A partir daqui o QR de **abrir** deixa de ficar disponível
   e o de **fechar** é liberado.
8. **QR da cancela** (`qr_cancela.php`): ver seção abaixo.

Status do caminhão: `aberto → pronto → completo`.

## QR da cancela (`qr_cancela.php`, regras em `auth.php`)

- Conteúdo do QR: `ABRIR <ciclo>` ou `FECHAR <ciclo>`. O id do ciclo é único por
  caminhão e igual para abrir e fechar.
- **Abrir**: só com todas as notas completas.
- **Fechar**: só com o caminhão `completo`. Pode ser gerado mesmo sem ter gerado o abrir.
- **Ciclo encerrado**: quando outro caminhão emite seu primeiro QR, o ciclo dos
  anteriores é encerrado (`caminhoes.qr_finalizado_em`) e nem abrir nem fechar
  deles ficam disponíveis (admin continua vendo).
- **Fechar suspenso**: assim que outro caminhão está liberado para abrir (todas
  as notas completas, QR de abrir ainda não gerado), o fechar dos anteriores
  fica desabilitado, antes mesmo do ciclo ser encerrado.
- Cada emissão grava uma linha em `caminhao_qr_logs`, com `evento`:
  `GERADO` (primeira vez), `REEXIBIDO` (tela aberta de novo) ou `ENCERRADO`.
- O histórico do QR só aparece para admin. O sistema **não** recebe a leitura
  real da cancela física (não há integração).

## Telas

| Arquivo | Para que serve |
|---|---|
| `index.php` | Ponto de entrada; manda para `Expedicao.php`/login. |
| `login.php` / `logout.php` | Autenticação. |
| `Expedicao.php` | Bipagem em dois passos (etiqueta de produção → etiqueta de expedição), exportação Excel, menu geral. |
| `dashboard.php` | Lista de lotes agrupados por carregamento: status, cliente, filtros, exportação Excel, botões de cada etapa. Ordena por urgência (assinaturas e caminhão pronto/fechar no topo; fechar suspenso no fim). Mostra QR já gerado (✓), barra azul no carregamento em andamento, selo "Tudo preenchido" e atalhos de admin. |
| `linha_do_tempo.php` | **Admin.** Lista de carregamentos (mais recente primeiro) com part numbers; ao clicar, dados do carregamento, notas (expansíveis) e a linha do tempo com data/hora de cada evento, bipagens e QR. |
| `lotes.php` | Criação manual de lote a partir de bipagens livres. |
| `lote_bipagens.php` | Edição das bipagens de um lote existente. |
| `upload_xml.php` | Importa NF-e (XML) → caminhão + lote por nota. |
| `upload_edi.php` | Importa pedido EDI (TSV) → lote esperado. |
| `preencher_caminhao.php` | Preenchimento automático das bipagens de todas as notas do caminhão (com conferência antes de gravar). |
| `confirmar_lote.php` | Confirma dados de um lote avulso (sem caminhão). |
| `confirmar_caminhao.php` | Confirma dados do caminhão, finaliza (com aviso) e, para admin, corrige placa/motorista/data. |
| `assinar_lote.php` | Assinatura do motorista. |
| `assinar_lote_lider.php` | Assinatura do líder (finaliza). |
| `qr_cancela.php` | Gera/mostra o QR de abrir ou fechar a cancela; histórico (admin). |
| `leituras.php` | Todas as bipagens, com filtros. |
| `logs.php` | Logs do sistema (tabela `logs`). |
| `partnumbers_duplos.php` | Part numbers com duas etiquetas físicas por peça. |
| `clientes_partnumbers.php` | **Admin.** Ajuste manual do cliente por part number. |
| `usuarios.php` | **Admin.** Gestão de usuários. |
| `redirecionar.php` | Redireciona o endereço antigo para o oficial. |

## Bibliotecas e utilitários

| Arquivo | O que faz |
|---|---|
| `auth.php` | Conexão e migrações do SQLite, usuários e papéis, lotes, caminhões, assinaturas, movimentações, QR da cancela e fila da cancela. |
| `codigos_equivalencia.php` | Mapa Renault ↔ Yorozu (fluxo Colômbia) e `pn_exibicao_lote()`. |
| `parts_yorozu.php` | Identificação do cliente (RENAULT / RENAULT COLÔMBIA / NISSAN / HONDA) por part number. |
| `paginacao.php` | Controles de paginação. |
| `xlsx_writer.php` | Gera `.xlsx` com várias abas sem biblioteca. |
| `backup_db.php` | Cópia consistente do banco (`VACUUM INTO`), usada pelo backup. |

## Tabelas principais (SQLite)

- `validacoes` — cada bipagem (`LIBERADO` / `REJEITADO` / `DUPLICADO`), com `lote_nome` (NULL = livre).
- `lotes` — uma nota; `status`: `criado`, `aguardando_assinatura`, `assinado`, `finalizado`; ligado a `caminhoes` por `caminhao_id`.
- `lote_itens_esperados` — part numbers e quantidades do pedido/nota.
- `lote_movimentacoes` — auditoria de cada mudança de um lote (base da linha do tempo).
- `caminhoes` — carregamento: status, placa, motorista, data, confirmação, finalização e ciclo do QR (`qr_ciclo_id`, `qr_finalizado_em`).
- `caminhao_qr_logs` — cada emissão de QR (ação, ciclo, usuário, data/hora, evento).
- `usuarios`, `logs`, `part_number_clientes`, `partnumbers_etiqueta_dupla`.

## Docs relacionados

`FLUXO_LOTES.md`, `FLUXO_BIPAGEM_COM_LOTE.md`, `SECURITY_REVIEW.md` e o `CLAUDE.md` da raiz.
