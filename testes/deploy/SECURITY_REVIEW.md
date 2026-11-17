# Análise de Segurança — Expedtron

Data: 2026-08-12

## Crítico

1. **`ValidacaoPN.db` exposto na raiz web**
   Sem `.htaccess`/regra de bloqueio para `*.db`. Referenciado em `auth.php:11` e `Expedicao.php:27`.
   Se o servidor serve arquivos estáticos do diretório, `GET /ValidacaoPN.db` baixa o banco inteiro (hashes de senha, bipagens, assinaturas em base64, logs) sem autenticação.
   **Fix:** mover o arquivo para fora do document root, ou adicionar regra de deny (`.htaccess`: `<Files "*.db"><RequireAll>Require all denied</RequireAll></Files>`; nginx: `location ~ \.db$ { deny all; }`).

2. **`logs.php` sem checagem de autenticação**
   `logs.php:1-6` não chama `exigir_login()`/`exigir_lider()` como as demais páginas admin (`lotes.php`, `dashboard.php`, `leituras.php`, `usuarios.php`). Só verifica login para exibir o nome do usuário (linha 94), mas a query e a página renderizam para qualquer visitante.
   Expõe log completo do sistema, incluindo mensagens de erro internas (ex: `Expedicao.php:81`).
   **Fix:** adicionar `exigir_lider();` logo após o `require_once auth.php`.

## Alto

3. **Credencial padrão `admin`/`admin123`**
   `auth.php:47-52` — criada automaticamente na primeira execução, sem forçar troca. Se nunca rotacionada, é takeover admin imediato.
   **Fix:** gerar senha aleatória no primeiro setup, ou exigir troca antes de liberar o sistema.

4. **Nenhuma proteção CSRF**
   Nenhum token CSRF em nenhum formulário POST (`usuarios.php` criar/excluir usuário/trocar senha, `lotes.php`, `confirmar_lote.php`, `assinar_lote.php`) nem nas ações via GET que mudam estado (`Expedicao.php:484-490` `?limpar=1` chama `session_destroy()`; `Expedicao.php:493-510` `?exportar=1`).
   **Fix:** token CSRF por sessão (campo hidden + `hash_equals()`) em todo formulário; converter ações GET que mudam estado para POST.

5. **XSS via interpolação PHP→JS sem escape**
   `Expedicao.php:1474-1487` — `part_number_encontrado` (de `extrair_part_number_etiqueta_producao()`, `Expedicao.php:104-128`) é interpolado cru dentro de uma string JS. O fallback da função (`Expedicao.php:118-119`) retorna substring sem filtro quando o sufixo não bate com os regex esperados. `strtoupper()` server-side não impede quebra de string/payloads case-insensitive.
   **Fix:** usar `json_encode()` (ou `htmlspecialchars(..., ENT_QUOTES)`) ao interpolar em `<script>`; restringir o fallback a `[A-Z0-9]`.

## Médio

6. **Sem proteção contra força bruta no login** (`login.php` + `auth.php:174-184`, sem rate limit/lockout).
7. **Cookie de sessão sem hardening** — nenhum `session_set_cookie_params()`/`HttpOnly`/`Secure`/`SameSite` explícito antes de `session_start()` (`auth.php:7-9`, `Expedicao.php:12`).
8. **Upload de assinatura sem validação** — `assinar_lote.php` → `auth.php:347-374` aceita qualquer string base64 sem checar formato/tamanho.
9. **Checagem morta em `usuarios.php:51-55`** — compara `$_SESSION['usuario_id']`, que nunca é setado (login só seta `usuario` e `tipo`). Funciona hoje por causa de outra checagem (comparação por username), mas é uma armadilha para refatorações futuras.

## Baixo

10. Sem headers de segurança (`X-Frame-Options`, CSP, `X-Content-Type-Options`).
11. Assets de CDN (Bootstrap/FontAwesome) sem Subresource Integrity.
12. Mensagens de erro verbosas nos logs, agravadas pelo item #2 até ser corrigido.

## Pontos positivos confirmados

- Todas as queries usam PDO com prepared statements — sem SQL injection.
- Senhas com `password_hash()`/bcrypt.
- `session_regenerate_id(true)` após login (evita session fixation).
- Sem uso de `eval`, `exec`, `include` dinâmico, `unserialize`.
- Saída HTML majoritariamente escapada com `htmlspecialchars()`.

## Prioridade sugerida

1. e 2. (críticos, exploração trivial) → 3, 4, 5 (altos) → resto conforme disponibilidade.
