# Fluxo de trabalho com Git e deploy (expedtron)

Guia para pessoas **e** para sessões futuras do Claude. Vale para as duas
branches; o mesmo arquivo existe em `main` e `homolog`.

## 1. Mapa: branches e pastas

Um repositório (`github.com/IT-YorozuBR/expedtron`), duas branches de longa
duração, **cada uma numa pasta própria** no PC (git worktree):

| Pasta no PC (`C:\Users\lucas.g\projetos\in0112\`) | Branch | O que é |
|---|---|---|
| `expedtron-producao` | `main` | Versão **em produção**: bipagem, lotes manuais, dashboard. (Era `para_producao/`.) |
| `expedtron-homolog`  | `homolog` | Versão **nova**: carregamentos/caminhões, NF-e por XML/EDI, assinatura do líder, QR da cancela. (Era `testeCriacaoLote/`.) |
| `expedtron` (pasta original) | `snapshot-pre-reorganizacao` | **Backup** de tudo como estava antes da reorganização (30/11/2026). Só local. **Não editar, não dar push.** |

Regras de ouro:
- **Uma pasta = uma branch.** Não troque de branch dentro da pasta (nada de
  `git checkout homolog` em `expedtron-producao`). Para mudar de versão,
  abra a outra pasta.
- **Nunca copie arquivos entre as pastas à mão.** O que vale numa branch vai
  para a outra só por `git merge`.
- Antes de qualquer coisa: `git branch --show-current` deve bater com a pasta.

## 2. O que NÃO vai para o Git (e por quê)

O repositório é **público**. O `.gitignore` bloqueia:
- `*.db`, `*.sqlite` — bancos têm dados reais. **Nunca** `git add -f` um `.db`.
  Cada pasta tem a sua cópia local de `ValidacaoPN.db` só para rodar/testar.
- `/exemplos/` (homolog) — XML/EDI reais de NF-e.
- `/COMANDOS_*.txt`, `puxar_banco_proxmox.ps1`, `sync_db_proxmox.sh` (main) —
  citam IP interno/usuário da VM. Ficam só na máquina.
- `/backups/`, `/data/`.

Antes de `git add`, se criou arquivo novo com dado real (nota, senha, IP,
planilha de cliente), confira com `git status` que ele não vai junto.

## 3. Dia a dia: alterar e dar commit

```powershell
cd C:\Users\lucas.g\projetos\in0112\expedtron-homolog   # ou expedtron-producao
git branch --show-current        # confirme a branch
git status                       # veja o que mudou
git add Expedicao.php lotes.php  # prefira arquivos nomeados a "git add ."
git commit -m "Descreve o que mudou e por que"
git push                         # envia para o GitHub (só a branch da pasta)
```

- Aviso `LF will be replaced by CRLF` é normal neste repo, ignorar.
- Rodar local sem Docker: `php -S 127.0.0.1:8899` na pasta (ver `CLAUDE.md`).
  Bipagem de teste suja o `.db` **local** (que não vai para o Git).
- Commits feitos pelo Claude terminam com a linha `Co-Authored-By:` que a
  sessão indicar.

## 4. Correção urgente em produção

```powershell
# 1) corrige e sobe na main
cd ...\expedtron-producao
git add <arquivos>; git commit -m "Corrige ..."; git push

# 2) leva a mesma correção para a homolog, para ela não ficar para trás
cd ...\expedtron-homolog
git merge main
#    se der conflito: resolva, depois  git add <arquivos>; git commit
git push
```

Faça o passo 2 **sempre**, na mesma sessão. Se esperar semanas, o conflito
cresce.

## 5. Levar a homolog para produção ("virar a chave")

Só depois de validar a homolog **com uma cópia do banco de produção**
(a homolog cria tabelas novas sozinha ao abrir: `get_auth_conn()` faz as
migrações em runtime — por isso o teste com cópia do banco real importa).

```powershell
cd ...\expedtron-homolog
git merge main && git push                 # homolog em dia com a main

cd ...\expedtron-producao
git merge homolog                          # main recebe a versão nova
git tag -a v2026.MM.DD -m "Carregamentos em producao"
git push origin main --tags
```

A partir daí `main` e `homolog` ficam iguais; continue desenvolvendo na
`homolog` e repetindo este ciclo. A tag permite voltar atrás (item 7).

## 6. Deploy na VM (Docker)

A VM de produção roda `docker compose` em `/root/expedtron`
(IP e usuário: nos `COMANDOS_*.txt` locais da pasta `expedtron-producao`).
O banco real vive em `./data/ValidacaoPN.db` **na VM**, fora do Git e fora da
imagem (`DB_PATH=/var/www/data/ValidacaoPN.db`).

**Rotina de atualização (depois do setup do item 6.1):**
```bash
cd /root/expedtron
cp data/ValidacaoPN.db /root/ValidacaoPN.prod-antes-$(date +%Y%m%d-%H%M).db   # BACKUP
git pull origin main
docker compose up -d --build
docker logs --tail 30 expedtron          # sem erro; abrir o sistema e testar login/bipagem
```

**6.1 Setup único — a confirmar.** Não foi verificado se a pasta da VM já é
um clone git (até aqui o deploy era por `scp`). Se não for, fazer **uma vez**,
com backup do banco antes (`data/` está no `.gitignore`, então o `git`
não encosta nele):
```bash
cd /root/expedtron
cp data/ValidacaoPN.db /root/ValidacaoPN.antes-git.db
git init && git remote add origin https://github.com/IT-YorozuBR/expedtron.git
git fetch origin && git checkout -f -B main origin/main
docker compose up -d --build
```
O repo é público, então o clone por HTTPS não pede senha.

Detalhes que valem lembrar:
- O nome do arquivo é `Expedicao.php` (E maiúsculo): Apache/Linux diferencia.
- A rede `nginx-proxy-manager_default` precisa existir na VM.
- Trocar o **banco** da produção é outro procedimento (`COMANDOS_MIGRAR_BANCO.txt`),
  e substitui tudo. Não faz parte do deploy de código.

## 6.2 Ambiente de homologação na mesma VM

Dois ambientes lado a lado, com nomes que não colidem:

| | Produção | Homologação |
|---|---|---|
| Branch | `main` | `homolog` |
| Pasta na VM | `/root/expedtron` | `/root/expedtron-homolog` |
| Container | `expedtron` | `expedtron-homolog` |
| Endereço | o atual da produção | mesmo nome com `-homolog` (ex.: `exped-homolog.<dominio-interno>`) |
| Banco | `/root/expedtron/data/` | `/root/expedtron-homolog/data/` (outro arquivo) |
| `.env` | não precisa | `CONTAINER_NAME=expedtron-homolog` |

(Os nomes internos reais não ficam neste arquivo porque o repo é público;
estão nos `COMANDOS_*.txt` locais.)

Criar (uma vez):
```bash
cd /root
git clone -b homolog https://github.com/IT-YorozuBR/expedtron.git expedtron-homolog
cd expedtron-homolog
cp .env.example .env                 # já traz CONTAINER_NAME=expedtron-homolog
mkdir -p data
# banco de teste: cópia do de produção (dados reais -> manter só na rede interna)
cp /root/expedtron/data/ValidacaoPN.db data/ValidacaoPN.db
chown 33:33 data/ValidacaoPN.db && chmod 664 data/ValidacaoPN.db
docker compose up -d --build
docker logs --tail 30 expedtron-homolog
```
No Nginx Proxy Manager: novo *Proxy Host* com o endereço de homologação
-> host `expedtron-homolog`, porta `80` (mesma rede `nginx-proxy-manager_default`).
Pedir ao DNS interno o nome de homologação apontando para a mesma VM.

Atualizar a homologação: `cd /root/expedtron-homolog && git pull && docker compose up -d --build`.

Cuidados:
- Confirme se o leitor da **cancela** aceita QR gerado na homologação
  (`ABRIR <ciclo>`): QR de homolog pode abrir a cancela real.
- Bipagens/lotes de homolog ficam só no banco de homolog; refazer a cópia
  do banco de produção quando quiser dados frescos (parar o container antes).
- Nunca aponte a homologação para o banco de produção.

## 7. Voltar atrás (rollback)

Código: na VM, `git checkout <tag-anterior>` e `docker compose up -d --build`
(depois `git checkout main` para voltar a acompanhar a main).
Banco: restaurar o backup feito antes do deploy
(`docker compose stop expedtron; cp -f /root/ValidacaoPN.prod-antes-....db data/ValidacaoPN.db; docker compose start expedtron`).
Se a versão nova já migrou o esquema do banco, **volte código e banco juntos**.

## 8. Para sessões do Claude

- Descubra a pasta/branch: `git branch --show-current`. `main` = produção,
  `homolog` = carregamentos. Não use `snapshot-pre-reorganizacao`.
- **Não faça `git push`, `merge` para `main`, tag nem deploy sem o usuário
  pedir** — o repo é público e a `main` é produção.
- Nunca adicione `.db`, XML/EDI de nota, ou arquivo com IP/credencial.
- Mudou algo em `main`? Lembre o usuário (ou faça, se pedido) do
  `git merge main` na homolog.
- Mudança de esquema do banco: migração idempotente em runtime (padrão atual
  do projeto), nunca assumir banco vazio.
- Ao alterar comportamento relevante, atualize o `CLAUDE.md` da branch.
