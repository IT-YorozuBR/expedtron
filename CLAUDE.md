# CLAUDE.md — expedtron, branch `homolog` (versão com carregamentos)

PHP puro + SQLite, servido por Apache/Docker. Uma página = um arquivo `.php`
na raiz. Sem build, sem Composer.

## ⚠️ Repositório, branches e deploy (leia primeiro)

Detalhes e comandos em **`FLUXO_GIT.md`**. Resumo:
- Esta pasta (`expedtron-homolog`) é a branch **`homolog`** = versão **nova**
  (carregamentos/caminhões, NF-e por XML/EDI, assinatura do líder, QR da
  cancela). A **produção** é a branch `main`, na pasta irmã `expedtron-producao`.
  Uma pasta por branch; não trocar de branch aqui.
- Repo **público**. `.db`, `exemplos/` (XML/EDI reais de NF-e) e arquivos com
  IP da VM **não** vão para o Git. Nada de `git add -f` em banco.
- Antes de ir para produção: testar com **cópia do banco de produção**
  (as migrações de esquema rodam sozinhas em runtime) e fazer backup na VM.
- Não dar `push` para `main`, tag nem deploy sem o usuário pedir.
- Correção feita na `main`? Trazer com `git merge main` aqui.
- A pasta `expedtron` (original) é só backup (`snapshot-pre-reorganizacao`).

## Onde está a documentação do sistema

- `DOCUMENTACAO_SISTEMA.md` — visão geral, perfis, fluxo do carregamento, QR.
- `FLUXO_BIPAGEM_COM_LOTE.md`, `FLUXO_LOTES.md`, `FLUXO_FILA_CANCELA.md`.
- `SECURITY_REVIEW.md`.
(`FLUXO_LOTES.md` diz que bipar "não precisa de login" — desatualizado:
o código exige `exigir_login()`.)

## ⚠️ Fila da cancela — um caminhão por vez (NÃO REGREDIR)

Só dá para vincular bipagens a um caminhão se nenhum outro estiver em
andamento; ele solta a fila quando o **QR de FECHAR é gerado**. Vale para
**todos os perfis, inclusive admin** (já quebrou por isenção de admin em
`motivo_fila_qr_bloqueada()`, `auth.php`). Ver `FLUXO_FILA_CANCELA.md`.
Teste de regressão: `php testes/teste_fila_cancela.php` (rodar ao mexer em
`auth.php`, `preencher_caminhao.php`, `lote_bipagens.php`, `qr_cancela.php`).
Todo vínculo bipagem→lote de caminhão passa por `adicionar_bipagens_lote()`.

## Banco

`ValidacaoPN.db` **não é versionado**; a cópia na pasta é local. Em Docker o
caminho vem de `DB_PATH`. Tudo é criado/migrado em runtime por
`get_auth_conn()` (`auth.php`). Bipagem de teste suja só o `.db` local —
avise o usuário e informe os `id`s inseridos.

## Rodar local

`php -S 127.0.0.1:8899` na pasta (PHP em `C:\php-8.5.1-nts-Win32-vs17-x64`).
Login é obrigatório em todas as telas; para testar, criar usuário admin
temporário com `criar_usuario()` (auth.php) e removê-lo depois. No Git Bash
não há `pkill`: usar `netstat -ano | grep :8899` + `taskkill //PID <pid> //F`.

## Pastas

Raiz = app. `testes/` = scripts de teste/seed. `etiquetas_teste/` = etiquetas
de exemplo. `exemplos/` = XML/EDI reais (**ignorado pelo git**, só local).

> Este CLAUDE.md é novo (30/11/2026). O da `main` tem o detalhe das regras de
> bipagem/Colômbia/clientes, que valem aqui também (mesmo código-base).
