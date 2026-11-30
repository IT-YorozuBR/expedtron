<?php
// ===== AUTENTICAÇÃO E CONTROLE DE ACESSO =====
// Arquivo compartilhado por login.php, logout.php, usuarios.php e pela
// tela principal de expedição. Cria a tabela de usuários (se necessário)
// e fornece funções de sessão/permissão.

date_default_timezone_set('America/Sao_Paulo');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Caminho do banco SQLite. Configurável via variável de ambiente DB_PATH
// (usada no Docker para gravar o banco num volume fora da pasta pública),
// com fallback para o caminho local de sempre em ambiente sem Docker.
define('DB_FILE_AUTH', getenv('DB_PATH') ?: (__DIR__ . '/ValidacaoPN.db'));

function get_auth_conn() {
    static $conn = null;
    if ($conn !== null) {
        return $conn;
    }
    $conn = new PDO("sqlite:" . DB_FILE_AUTH);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // SQLite só permite um escritor por vez - sem isto, uma 2ª conexão tentando
    // escrever enquanto outra segura o lock (ex: duas bipagens simultâneas)
    // fica esperando em silêncio por até 60s (padrão do PDO), estourando o
    // tempo máximo de execução do PHP (30s) com um timeout sem mensagem clara.
    // Com um limite mais curto, a espera fica previsível e gera um erro
    // tratável em vez de travar a tela.
    $conn->exec("PRAGMA busy_timeout = 5000");

    $conn->exec("CREATE TABLE IF NOT EXISTS usuarios (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        usuario TEXT UNIQUE NOT NULL,
        senha_hash TEXT NOT NULL,
        is_admin INTEGER NOT NULL DEFAULT 0,
        criado_em TEXT NOT NULL
    )");

    // Perfil de acesso: 'comum' (só bipa), 'lider' (também vê lotes/dashboard/
    // leituras/logs) ou 'admin' (tudo, incluindo gerenciar usuários). Coluna
    // 'is_admin' é mantida só por compatibilidade com bancos antigos; quem
    // manda agora é 'tipo'.
    $colunas_usuarios = $conn->query("PRAGMA table_info(usuarios)")->fetchAll(PDO::FETCH_ASSOC);
    $tem_tipo = false;
    foreach ($colunas_usuarios as $coluna) {
        if ($coluna['name'] === 'tipo') {
            $tem_tipo = true;
            break;
        }
    }
    if (!$tem_tipo) {
        $conn->exec("ALTER TABLE usuarios ADD COLUMN tipo TEXT NOT NULL DEFAULT 'comum'");
        // Migra quem já era admin pelo campo antigo para o novo perfil.
        $conn->exec("UPDATE usuarios SET tipo = 'admin' WHERE is_admin = 1");
    }

    // Cria o usuário admin padrão na primeira execução (se a tabela estiver vazia)
    $total = $conn->query("SELECT COUNT(*) FROM usuarios")->fetchColumn();
    if ($total == 0) {
        $stmt = $conn->prepare("INSERT INTO usuarios (usuario, senha_hash, is_admin, tipo, criado_em) VALUES (?, ?, 1, 'admin', ?)");
        $stmt->execute(['admin', password_hash('admin123', PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
    }

    // Garante que a tabela de validações (bipagens) existe, mesmo que este
    // arquivo seja carregado antes de Expedicao.php, e que ela tenha a
    // coluna de lote.
    $conn->exec("CREATE TABLE IF NOT EXISTS validacoes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        part_number1 TEXT,
        part_number2 TEXT,
        resultado TEXT,
        data TEXT,
        hora TEXT,
        usuario TEXT,
        codigo_expedicao TEXT,
        lote_nome TEXT
    )");
    $colunas_validacoes = $conn->query("PRAGMA table_info(validacoes)")->fetchAll(PDO::FETCH_ASSOC);
    $tem_lote_nome = false;
    foreach ($colunas_validacoes as $coluna) {
        if ($coluna['name'] === 'lote_nome') {
            $tem_lote_nome = true;
            break;
        }
    }
    if (!$tem_lote_nome) {
        $conn->exec("ALTER TABLE validacoes ADD COLUMN lote_nome TEXT");
    }

    // Bipagem "liberada" com o modo "permitir duplicadas" ligado (ver
    // permitir_duplicadas_ativo()): a etiqueta já tinha sido liberada antes e
    // mesmo assim foi aceita. O código vai em etiqueta_producao_duplicada, e não
    // em etiqueta_producao, para não colidir com o índice único das LIBERADAS.
    $nomes_validacoes = array_column($colunas_validacoes, 'name');
    if (!in_array('duplicidade_confirmada', $nomes_validacoes, true)) {
        $conn->exec("ALTER TABLE validacoes ADD COLUMN duplicidade_confirmada INTEGER NOT NULL DEFAULT 0");
    }
    if (!in_array('etiqueta_producao_duplicada', $nomes_validacoes, true)) {
        $conn->exec("ALTER TABLE validacoes ADD COLUMN etiqueta_producao_duplicada TEXT");
    }

    // Índices para as buscas mais frequentes em `validacoes`, que só cresce
    // (histórico de expedição não é limpo) - sem eles, cada consulta abaixo
    // faz uma varredura completa da tabela:
    // - (lote_nome, resultado): bipagens livres p/ montar lote (lotes.php,
    //   dashboard.php) e bipagens de um lote específico (lote_nome = ?).
    // - (part_number1, usuario, resultado): busca da bipagem livre recente
    //   pra mesclar a 2ª etiqueta de peças de etiqueta dupla (ver
    //   buscar_bipagem_livre_recente() abaixo), rodada a cada bipagem
    //   liberada de um part number cadastrado como etiqueta dupla.
    // Criados só se ainda não existirem (checagem via sqlite_master) para não
    // rodar DDL a cada requisição - get_auth_conn() é chamada em toda página.
    $indices_existentes_validacoes = array_column(
        $conn->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'validacoes'")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!in_array('idx_validacoes_lote_resultado', $indices_existentes_validacoes, true)) {
        $conn->exec("CREATE INDEX idx_validacoes_lote_resultado ON validacoes(lote_nome, resultado)");
    }
    if (!in_array('idx_validacoes_pn_usuario_resultado', $indices_existentes_validacoes, true)) {
        $conn->exec("CREATE INDEX idx_validacoes_pn_usuario_resultado ON validacoes(part_number1, usuario, resultado)");
    }

    $conn->exec("CREATE TABLE IF NOT EXISTS lotes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome TEXT UNIQUE NOT NULL,
        criado_em TEXT NOT NULL,
        usuario TEXT NOT NULL
    )");

    // Colunas do fluxo de confirmação/assinatura (ver FLUXO_LOTES.md), adicionadas
    // incrementalmente caso o banco já exista sem elas.
    $colunas_lotes = $conn->query("PRAGMA table_info(lotes)")->fetchAll(PDO::FETCH_ASSOC);
    $nomes_colunas_lotes = array_column($colunas_lotes, 'name');
    $colunas_lotes_novas = [
        'status' => "TEXT NOT NULL DEFAULT 'criado'",
        'placa' => "TEXT",
        'motorista' => "TEXT",
        'data_expedicao' => "TEXT",
        'numero_nota' => "TEXT",
        'volume' => "TEXT",
        'confirmado_por' => "TEXT",
        'confirmado_em' => "TEXT",
        'assinatura_nome' => "TEXT",
        'assinatura_imagem' => "TEXT",
        'assinado_por' => "TEXT",
        'assinado_em' => "TEXT",
    ];
    foreach ($colunas_lotes_novas as $nome_coluna => $definicao) {
        if (!in_array($nome_coluna, $nomes_colunas_lotes, true)) {
            $conn->exec("ALTER TABLE lotes ADD COLUMN $nome_coluna $definicao");
        }
    }

    // Log de movimentações: registra cada mudança de status de um lote e
    // qual usuário a realizou, para rastreabilidade completa (FLUXO_LOTES.md).
    $conn->exec("CREATE TABLE IF NOT EXISTS lote_movimentacoes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lote_id INTEGER NOT NULL,
        acao TEXT NOT NULL,
        usuario TEXT NOT NULL,
        data_hora TEXT NOT NULL
    )");

    // Logs do sistema (antes gravados em arquivo texto - migrado para o banco
    // para permitir paginação/busca sem precisar carregar tudo na memória).
    $conn->exec("CREATE TABLE IF NOT EXISTS logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nivel TEXT NOT NULL,
        mensagem TEXT NOT NULL,
        data_hora TEXT NOT NULL
    )");

    // Part numbers com etiqueta dupla: peças que têm duas etiquetas de
    // produção físicas, então geram duas bipagens para o mesmo item. A 2ª
    // bipagem do mesmo part number (mesmo usuário, pouco tempo depois) é
    // mesclada com a 1ª em vez de virar uma bipagem extra (ver
    // partnumber_tem_etiqueta_dupla() e buscar_bipagem_livre_recente()).
    $conn->exec("CREATE TABLE IF NOT EXISTS partnumbers_etiqueta_dupla (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        part_number TEXT UNIQUE NOT NULL,
        criado_em TEXT NOT NULL,
        usuario TEXT NOT NULL
    )");

    // Ajuste manual (só admin, tela clientes_partnumbers.php) do cliente de um
    // part number. Tem prioridade sobre a planilha Parts Yorozu.xlsx, o mapa
    // de equivalência e a heurística por sufixo (ver cliente_da_bipagem() em
    // parts_yorozu.php). `codigo` é sempre normalizado
    // (normalizar_codigo_parts_yorozu): só A-Z0-9, maiúsculo.
    $conn->exec("CREATE TABLE IF NOT EXISTS part_number_clientes (
        codigo TEXT PRIMARY KEY,
        cliente TEXT NOT NULL,
        atualizado_por TEXT,
        atualizado_em TEXT NOT NULL
    )");

    // Configurações gerais do sistema (chave/valor), alteráveis só por admin.
    $conn->exec("CREATE TABLE IF NOT EXISTS configuracoes (
        chave TEXT PRIMARY KEY,
        valor TEXT NOT NULL,
        atualizado_por TEXT,
        atualizado_em TEXT
    )");

    return $conn;
}

// ===== CONFIGURAÇÕES =====
function config_get($chave, $padrao = null) {
    $stmt = get_auth_conn()->prepare("SELECT valor FROM configuracoes WHERE chave = ?");
    $stmt->execute([$chave]);
    $valor = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $valor !== false ? $valor : $padrao;
}

function config_set($chave, $valor, $usuario) {
    get_auth_conn()->prepare("INSERT INTO configuracoes (chave, valor, atualizado_por, atualizado_em) VALUES (?, ?, ?, ?)
        ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor, atualizado_por = excluded.atualizado_por, atualizado_em = excluded.atualizado_em")
        ->execute([$chave, (string)$valor, $usuario, date('Y-m-d H:i:s')]);
}

// Modo "permitir duplicadas": quando ligado por um admin (botão no menu
// Sistema de Expedicao.php), a bipagem NÃO bloqueia mais a releitura de uma
// etiqueta de produção já liberada - nenhum aviso, a leitura segue normal.
// Necessário enquanto etiquetas diferentes saírem com o mesmo QR code.
function permitir_duplicadas_ativo() {
    return config_get('permitir_duplicadas', '0') === '1';
}

// ===== LOGS (gravados no banco, tabela `logs`) =====
// Compartilhado por todas as telas - qualquer ação relevante (bipagem,
// criação/edição de lote, etc.) deve passar por aqui para ficar rastreável
// em logs.php.
function log_message($level, $message) {
    $conn_logs = get_auth_conn();
    $stmt = $conn_logs->prepare("INSERT INTO logs (nivel, mensagem, data_hora) VALUES (?, ?, ?)");
    $stmt->execute([strtoupper($level), $message, date('Y-m-d H:i:s')]);
}

// ===== PART NUMBERS COM ETIQUETA DUPLA =====
// Peças cadastradas aqui têm duas etiquetas de produção físicas por item, e
// por isso são bipadas duas vezes. A 2ª bipagem do mesmo part number, feita
// pelo mesmo usuário logo em seguida, deve contar como uma única bipagem
// para não inflar a lista de "bipagens livres" usada para montar lotes.

function normalizar_codigo_etiqueta_dupla($codigo) {
    return strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)$codigo));
}

// Retorna a lista completa de part numbers cadastrados como etiqueta dupla.
function listar_partnumbers_etiqueta_dupla() {
    $conn = get_auth_conn();
    return $conn->query("SELECT * FROM partnumbers_etiqueta_dupla ORDER BY part_number ASC")->fetchAll(PDO::FETCH_ASSOC);
}

// Indica se um part number está cadastrado como etiqueta dupla.
function partnumber_tem_etiqueta_dupla($part_number) {
    static $cache = null;
    if ($cache === null) {
        $conn = get_auth_conn();
        $cache = array_fill_keys(
            $conn->query("SELECT part_number FROM partnumbers_etiqueta_dupla")->fetchAll(PDO::FETCH_COLUMN),
            true
        );
    }
    return isset($cache[normalizar_codigo_etiqueta_dupla($part_number)]);
}

// Cadastra um part number como etiqueta dupla. Retorna true em caso de
// sucesso, ou uma string com o erro.
function adicionar_partnumber_etiqueta_dupla($part_number, $usuario) {
    $normalizado = normalizar_codigo_etiqueta_dupla($part_number);
    if ($normalizado === '') {
        return "Informe um part number válido.";
    }

    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT COUNT(*) FROM partnumbers_etiqueta_dupla WHERE part_number = ?");
    $stmt->execute([$normalizado]);
    if ($stmt->fetchColumn() > 0) {
        return "Este part number já está cadastrado.";
    }

    $stmt = $conn->prepare("INSERT INTO partnumbers_etiqueta_dupla (part_number, criado_em, usuario) VALUES (?, ?, ?)");
    $stmt->execute([$normalizado, date('Y-m-d H:i:s'), $usuario]);

    log_message('info', "Usuário '$usuario' cadastrou o part number '$normalizado' como etiqueta dupla (2 etiquetas contam como 1 bipagem)");

    return true;
}

// Remove um part number da lista de etiqueta dupla. Retorna true em caso de
// sucesso, ou uma string com o erro.
function remover_partnumber_etiqueta_dupla($id, $usuario) {
    $id = (int)$id;
    $conn = get_auth_conn();

    $stmt = $conn->prepare("SELECT * FROM partnumbers_etiqueta_dupla WHERE id = ?");
    $stmt->execute([$id]);
    $registro = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($registro === false) {
        return "Registro não encontrado.";
    }

    $conn->prepare("DELETE FROM partnumbers_etiqueta_dupla WHERE id = ?")->execute([$id]);

    log_message('info', "Usuário '$usuario' removeu o part number '{$registro['part_number']}' da lista de etiqueta dupla");

    return true;
}

// Procura uma bipagem LIBERADA, ainda livre (sem lote), do mesmo part number
// e do mesmo usuário, que ainda não recebeu sua 2ª etiqueta (etiquetas_lidas
// < 2) - usada para mesclar a leitura da 2ª etiqueta de uma peça de etiqueta
// dupla em vez de criar uma bipagem extra. Sem limite de tempo: não importa
// quanto tempo passou entre a 1ª e a 2ª etiqueta, contanto que a bipagem
// ainda esteja livre (sem lote) e com menos de 2 etiquetas - continua sendo
// tratada como a mesma peça. Uma peça só agrupa até duas etiquetas: a
// proteção contra uma 3ª leitura é feita por CÓDIGO (não por contagem do
// part number inteiro) em Expedicao.php::ler_etiqueta_producao, para não
// bloquear peças diferentes que compartilham o mesmo part number. Retorna o
// registro (array) ou null.
function buscar_bipagem_livre_recente($part_number, $usuario) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("
        SELECT * FROM validacoes
        WHERE part_number1 = ? AND usuario = ? AND resultado = 'LIBERADO' AND lote_nome IS NULL
          AND etiquetas_lidas < 2
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([$part_number, $usuario]);
    $registro = $stmt->fetch(PDO::FETCH_ASSOC);
    return $registro !== false ? $registro : null;
}

function usuario_logado() {
    return $_SESSION['usuario'] ?? null;
}

function usuario_tipo() {
    return $_SESSION['tipo'] ?? null;
}

function usuario_e_admin() {
    return usuario_tipo() === 'admin';
}

// Líder ou admin: quem pode ver as telas além da bipagem (lotes, dashboard,
// leituras, logs). Usuário comum não passa por aqui.
function usuario_e_lider_ou_admin() {
    return in_array(usuario_tipo(), ['lider', 'admin'], true);
}

function exigir_login() {
    if (!usuario_logado()) {
        header('Location: login.php');
        exit;
    }
}

function exigir_admin() {
    exigir_login();
    if (!usuario_e_admin()) {
        header('Location: Expedicao.php');
        exit;
    }
}

function exigir_lider() {
    exigir_login();
    if (!usuario_e_lider_ou_admin()) {
        header('Location: Expedicao.php');
        exit;
    }
}

// Retorna o usuário (array) em caso de sucesso, ou false se credenciais inválidas
function autenticar($usuario, $senha) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT * FROM usuarios WHERE usuario = ?");
    $stmt->execute([$usuario]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row && password_verify($senha, $row['senha_hash'])) {
        return $row;
    }
    return false;
}

// Cria um novo usuário. Retorna true em caso de sucesso, ou uma string com o erro.
function criar_usuario($usuario, $senha, $tipo = 'comum') {
    $usuario = trim($usuario);

    if ($usuario === '' || $senha === '') {
        return "Usuário e senha são obrigatórios.";
    }
    if (strlen($senha) < 6) {
        return "A senha deve ter no mínimo 6 caracteres.";
    }
    if (!in_array($tipo, ['comum', 'lider', 'admin'], true)) {
        return "Perfil inválido.";
    }

    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT COUNT(*) FROM usuarios WHERE usuario = ?");
    $stmt->execute([$usuario]);
    if ($stmt->fetchColumn() > 0) {
        return "Já existe um usuário com esse nome.";
    }

    $stmt = $conn->prepare("INSERT INTO usuarios (usuario, senha_hash, is_admin, tipo, criado_em) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$usuario, password_hash($senha, PASSWORD_DEFAULT), $tipo === 'admin' ? 1 : 0, $tipo, date('Y-m-d H:i:s')]);

    return true;
}

// Altera o perfil (comum/lider/admin) de um usuário pelo id. Retorna true em
// caso de sucesso, ou uma string com o erro.
function alterar_tipo_usuario($id, $tipo) {
    if (!in_array($tipo, ['comum', 'lider', 'admin'], true)) {
        return "Perfil inválido.";
    }

    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT COUNT(*) FROM usuarios WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->fetchColumn() == 0) {
        return "Usuário não encontrado.";
    }

    $stmt = $conn->prepare("UPDATE usuarios SET tipo = ?, is_admin = ? WHERE id = ?");
    $stmt->execute([$tipo, $tipo === 'admin' ? 1 : 0, $id]);

    return true;
}

// Altera a senha de um usuário pelo id. Retorna true em caso de sucesso, ou uma string com o erro.
function alterar_senha($id, $nova_senha) {
    if (strlen($nova_senha) < 6) {
        return "A senha deve ter no mínimo 6 caracteres.";
    }

    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT COUNT(*) FROM usuarios WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->fetchColumn() == 0) {
        return "Usuário não encontrado.";
    }

    $stmt = $conn->prepare("UPDATE usuarios SET senha_hash = ? WHERE id = ?");
    $stmt->execute([password_hash($nova_senha, PASSWORD_DEFAULT), $id]);

    return true;
}

// Cria um lote com as bipagens (validações) informadas por id.
// Nome único no formato ddmmyy-hhmm; se já existir nesse minuto, recebe um sufixo -2, -3...
// Retorna ['nome' => ..., 'criado_em' => ...] em caso de sucesso, ou uma string com o erro.
function criar_lote(array $ids, $usuario) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ids = array_filter($ids, function ($id) { return $id > 0; });

    if (empty($ids)) {
        return "Nenhuma bipagem selecionada.";
    }

    $conn = get_auth_conn();

    $base = date('dmy') . '-' . date('Hi');
    $nome = $base;
    $stmt_existe = $conn->prepare("SELECT COUNT(*) FROM lotes WHERE nome = ?");
    $sufixo = 2;
    while (true) {
        $stmt_existe->execute([$nome]);
        if ($stmt_existe->fetchColumn() == 0) {
            break;
        }
        $nome = $base . '-' . $sufixo;
        $sufixo++;
    }

    $criado_em = date('Y-m-d H:i:s');

    $conn->beginTransaction();
    try {
        $stmt = $conn->prepare("INSERT INTO lotes (nome, criado_em, usuario, status) VALUES (?, ?, ?, 'criado')");
        $stmt->execute([$nome, $criado_em, $usuario]);
        $lote_id = (int)$conn->lastInsertId();

        // Só bipagens LIBERADAS e elegíveis podem entrar em um lote, mesmo que
        // o id de uma rejeitada ou de um dado histórico não elegível (ver
        // 'elegivel_lote' em Expedicao.php) seja enviado manualmente na requisição.
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("UPDATE validacoes SET lote_nome = ? WHERE id IN ($placeholders) AND lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1");
        $stmt->execute(array_merge([$nome], $ids));

        registrar_movimentacao_lote($lote_id, 'criado', $usuario, $conn);

        $conn->commit();
    } catch (PDOException $e) {
        $conn->rollBack();
        return "Erro ao criar o lote. Tente novamente.";
    }

    return ['id' => $lote_id, 'nome' => $nome, 'criado_em' => $criado_em];
}

// Adiciona bipagens (validações LIBERADAS e ainda sem lote) a um lote já
// existente, desde que o lote não esteja assinado (finalizado/travado).
// Retorna true em caso de sucesso, ou uma string com o erro.
function adicionar_bipagens_lote($lote_id, array $ids, $usuario) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ids = array_filter($ids, function ($id) { return $id > 0; });

    if (empty($ids)) {
        return "Nenhuma bipagem selecionada.";
    }

    $lote = buscar_lote($lote_id);
    if ($lote === null) {
        return "Lote não encontrado.";
    }
    $pos_assinatura = $lote['status'] === 'assinado';
    if ($pos_assinatura && !usuario_e_admin()) {
        return "Este lote já foi assinado e não pode mais ser alterado.";
    }

    $conn = get_auth_conn();
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("UPDATE validacoes SET lote_nome = ? WHERE id IN ($placeholders) AND lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1");
    $stmt->execute(array_merge([$lote['nome']], $ids));

    $qtd = $stmt->rowCount();
    if ($qtd === 0) {
        return "Nenhuma das bipagens selecionadas estava disponível (pode já ter sido movida por outro usuário).";
    }

    registrar_movimentacao_lote($lote_id, $pos_assinatura ? 'bipagem_adicionada_admin' : 'bipagem_adicionada', $usuario);
    log_message('info', "Usuário '$usuario' adicionou $qtd bipagem(ns) (ids: " . implode(',', $ids) . ") ao lote '{$lote['nome']}'" . ($pos_assinatura ? ' [lote já assinado - edição admin]' : ''));

    return true;
}

// Remove uma bipagem de um lote já existente (ela volta a ficar livre para
// entrar em outro lote), desde que o lote não esteja assinado.
// Retorna true em caso de sucesso, ou uma string com o erro.
function remover_bipagem_lote($lote_id, $validacao_id, $usuario) {
    $validacao_id = (int)$validacao_id;
    if ($validacao_id <= 0) {
        return "Bipagem inválida.";
    }

    $lote = buscar_lote($lote_id);
    if ($lote === null) {
        return "Lote não encontrado.";
    }
    $pos_assinatura = $lote['status'] === 'assinado';
    if ($pos_assinatura && !usuario_e_admin()) {
        return "Este lote já foi assinado e não pode mais ser alterado.";
    }

    $conn = get_auth_conn();

    $stmt = $conn->prepare("SELECT * FROM validacoes WHERE id = ? AND lote_nome = ?");
    $stmt->execute([$validacao_id, $lote['nome']]);
    $bipagem = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($bipagem === false) {
        return "Esta bipagem não pertence a este lote.";
    }

    $stmt = $conn->prepare("UPDATE validacoes SET lote_nome = NULL WHERE id = ?");
    $stmt->execute([$validacao_id]);

    registrar_movimentacao_lote($lote_id, $pos_assinatura ? 'bipagem_removida_admin' : 'bipagem_removida', $usuario);
    log_message('info', "Usuário '$usuario' removeu a bipagem #$validacao_id ({$bipagem['part_number1']} / {$bipagem['part_number2']}) do lote '{$lote['nome']}'" . ($pos_assinatura ? ' [lote já assinado - edição admin]' : ''));

    return true;
}

// Registra uma movimentação (mudança de status) de um lote, para o log de
// rastreabilidade. Aceita uma conexão opcional para poder ser chamada de
// dentro de uma transação já aberta por outra função.
function registrar_movimentacao_lote($lote_id, $acao, $usuario, $conn = null) {
    $conn = $conn ?? get_auth_conn();
    $stmt = $conn->prepare("INSERT INTO lote_movimentacoes (lote_id, acao, usuario, data_hora) VALUES (?, ?, ?, ?)");
    $stmt->execute([$lote_id, $acao, $usuario, date('Y-m-d H:i:s')]);
}

// Confirma (ou edita, se já confirmados antes) os dados de expedição de um
// lote (placa, motorista, data, nota, volume). Qualquer usuário logado pode
// fazer isso, não precisa ser quem criou o lote. Aceita tanto lotes ainda
// 'criado' (1ª confirmação) quanto 'aguardando_assinatura' (edição antes da
// assinatura do motorista) - uma vez 'assinado', o lote está travado e nem
// chega a esta função (ver confirmar_lote.php). Retorna true em caso de
// sucesso, ou uma string com o erro.
function confirmar_dados_lote($lote_id, $usuario, $placa, $motorista, $data_expedicao, $numero_nota, $volume) {
    $placa = trim($placa);
    $motorista = trim($motorista);
    $data_expedicao = trim($data_expedicao);
    $numero_nota = trim($numero_nota);
    $volume = trim($volume);

    if ($placa === '' || $motorista === '' || $data_expedicao === '' || $numero_nota === '' || $volume === '') {
        return "Preencha placa, motorista, data de expedição, número da nota e volume carregado.";
    }

    $conn = get_auth_conn();

    // Mesma nota não pode estar em dois lotes diferentes ao mesmo tempo -
    // evita confusão na hora de localizar/exportar o lote pela nota.
    $stmt_dup = $conn->prepare("SELECT nome FROM lotes WHERE numero_nota = ? AND id != ?");
    $stmt_dup->execute([$numero_nota, $lote_id]);
    $lote_duplicado = $stmt_dup->fetchColumn();
    if ($lote_duplicado !== false) {
        return "O número da nota \"$numero_nota\" já está em uso pelo lote $lote_duplicado.";
    }

    $confirmado_em = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("
        UPDATE lotes
        SET status = 'aguardando_assinatura', placa = ?, motorista = ?, data_expedicao = ?, numero_nota = ?, volume = ?,
            confirmado_por = ?, confirmado_em = ?
        WHERE id = ? AND status IN ('criado', 'aguardando_assinatura')
    ");
    $stmt->execute([$placa, $motorista, $data_expedicao, $numero_nota, $volume, $usuario, $confirmado_em, $lote_id]);

    if ($stmt->rowCount() === 0) {
        return "Este lote não está mais aguardando confirmação (pode já ter sido assinado ou processado por outro usuário).";
    }

    registrar_movimentacao_lote($lote_id, 'confirmado', $usuario);

    return true;
}

// Edita os dados de expedição (placa, motorista, data, nota, volume) de um
// lote JÁ ASSINADO - só admin pode chamar (checagem reforçada aqui, além do
// exigir_admin() em confirmar_lote.php), para corrigir erro de digitação
// depois que o motorista já assinou, sem precisar desfazer a assinatura.
// Diferente de confirmar_dados_lote(), não mexe no status do lote (continua
// 'assinado') nem exige que esteja em 'criado'/'aguardando_assinatura'.
// Retorna true em caso de sucesso, ou uma string com o erro.
function editar_dados_lote_admin($lote_id, $usuario, $placa, $motorista, $data_expedicao, $numero_nota, $volume) {
    if (!usuario_e_admin()) {
        return "Apenas administradores podem editar um lote já assinado.";
    }

    $placa = trim($placa);
    $motorista = trim($motorista);
    $data_expedicao = trim($data_expedicao);
    $numero_nota = trim($numero_nota);
    $volume = trim($volume);

    if ($placa === '' || $motorista === '' || $data_expedicao === '' || $numero_nota === '' || $volume === '') {
        return "Preencha placa, motorista, data de expedição, número da nota e volume carregado.";
    }

    $conn = get_auth_conn();

    $stmt_dup = $conn->prepare("SELECT nome FROM lotes WHERE numero_nota = ? AND id != ?");
    $stmt_dup->execute([$numero_nota, $lote_id]);
    $lote_duplicado = $stmt_dup->fetchColumn();
    if ($lote_duplicado !== false) {
        return "O número da nota \"$numero_nota\" já está em uso pelo lote $lote_duplicado.";
    }

    $stmt = $conn->prepare("
        UPDATE lotes
        SET placa = ?, motorista = ?, data_expedicao = ?, numero_nota = ?, volume = ?
        WHERE id = ? AND status = 'assinado'
    ");
    $stmt->execute([$placa, $motorista, $data_expedicao, $numero_nota, $volume, $lote_id]);

    if ($stmt->rowCount() === 0) {
        return "Este lote não está assinado (use a confirmação normal) ou não foi encontrado.";
    }

    registrar_movimentacao_lote($lote_id, 'editado_admin', $usuario);
    log_message('info', "Admin '$usuario' editou os dados de expedição do lote #$lote_id já assinado.");

    return true;
}

// Registra a assinatura do motorista, finalizando e travando o lote.
// Retorna true em caso de sucesso, ou uma string com o erro.
function assinar_lote($lote_id, $usuario, $nome_assinatura, $imagem_base64) {
    $nome_assinatura = trim($nome_assinatura);

    if ($nome_assinatura === '') {
        return "Informe o nome do motorista.";
    }
    if (trim((string)$imagem_base64) === '') {
        return "Assinatura não capturada. Desenhe a assinatura antes de confirmar.";
    }

    $conn = get_auth_conn();
    $assinado_em = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("
        UPDATE lotes
        SET status = 'assinado', assinatura_nome = ?, assinatura_imagem = ?, assinado_por = ?, assinado_em = ?
        WHERE id = ? AND status = 'aguardando_assinatura'
    ");
    $stmt->execute([$nome_assinatura, $imagem_base64, $usuario, $assinado_em, $lote_id]);

    if ($stmt->rowCount() === 0) {
        return "Este lote não está mais aguardando assinatura (pode já ter sido assinado por outro usuário, ou ainda não foi confirmado).";
    }

    registrar_movimentacao_lote($lote_id, 'assinado', $usuario);

    return true;
}

// Exclui um lote ainda não assinado (não concluído). As bipagens que
// pertenciam a ele voltam a ficar livres (lote_nome = NULL), disponíveis
// para entrar em outro lote - a exclusão remove só o agrupamento, não as
// bipagens em si. Permissão: o líder que criou o lote pode excluí-lo; o
// admin pode excluir qualquer lote (mesmo de outro usuário) - ver
// dashboard.php, que decide se mostra o botão. Aqui a checagem é reforçada
// no banco (defesa contra id/ação manipulados manualmente na requisição).
// Retorna true em caso de sucesso, ou uma string com o erro.
function excluir_lote($lote_id, $usuario, $eh_admin) {
    $lote = buscar_lote($lote_id);
    if ($lote === null) {
        return "Lote não encontrado.";
    }
    if ($lote['status'] === 'assinado') {
        return "Este lote já foi assinado (concluído) e não pode mais ser excluído.";
    }
    if (!$eh_admin && $lote['usuario'] !== $usuario) {
        return "Você só pode excluir lotes criados por você.";
    }

    $conn = get_auth_conn();
    $conn->beginTransaction();
    try {
        $conn->prepare("UPDATE validacoes SET lote_nome = NULL WHERE lote_nome = ?")->execute([$lote['nome']]);
        $conn->prepare("DELETE FROM lote_movimentacoes WHERE lote_id = ?")->execute([$lote_id]);
        $conn->prepare("DELETE FROM lotes WHERE id = ?")->execute([$lote_id]);
        $conn->commit();
    } catch (PDOException $e) {
        $conn->rollBack();
        return "Erro ao excluir o lote. Tente novamente.";
    }

    log_message('info', "Usuário '$usuario' excluiu o lote '{$lote['nome']}' (criado por '{$lote['usuario']}') - bipagens voltaram a ficar sem lote");

    return true;
}

// Marca/desmarca uma bipagem como elegível para entrar em lote
// ('elegivel_lote' - ver Expedicao.php), sem excluí-la: ela continua
// existindo e aparecendo em leituras.php/dashboard.php, só some das telas de
// criação/edição de lote (lotes.php, lote_bipagens.php) enquanto estiver
// desmarcada. Uso: admin quer tirar uma bipagem de circulação para montagem
// de lote (ex: erro de operação, peça retida) sem mexer no histórico.
// Só se aplica a bipagens ainda livres (sem lote) - uma vez em um lote, a
// elegibilidade não é mais relevante para ela. Retorna true em caso de
// sucesso, ou uma string com o erro.
function definir_elegibilidade_lote($id, $elegivel, $usuario) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("UPDATE validacoes SET elegivel_lote = ? WHERE id = ? AND lote_nome IS NULL AND resultado = 'LIBERADO'");
    $stmt->execute([$elegivel ? 1 : 0, (int)$id]);

    if ($stmt->rowCount() === 0) {
        return "Bipagem não encontrada, ou não está mais livre (sem lote) e liberada.";
    }

    $acao = $elegivel ? 'reincluiu' : 'ocultou';
    log_message('info', "Usuário '$usuario' $acao a bipagem #{$id} da criação de lote (elegivel_lote = " . ($elegivel ? 1 : 0) . ")");

    return true;
}

// Rótulo (texto + classe de badge) exibido para o status de um lote.
// Compartilhado por dashboard.php e lote_bipagens.php.
function rotulo_status_lote($status) {
    switch ($status) {
        case 'aguardando_assinatura': return ['Aguardando Assinatura', 'bg-primary'];
        case 'assinado': return ['Assinado', 'bg-success'];
        default: return ['Criado', 'bg-secondary'];
    }
}

// Rótulo (texto + classe de badge) exibido para cada ação da linha do tempo
// de movimentações de um lote (ver registrar_movimentacao_lote()).
function rotulo_acao_movimentacao($acao) {
    switch ($acao) {
        case 'confirmado': return ['Dados de expedição confirmados', 'bg-primary'];
        case 'assinado': return ['Assinado pelo motorista', 'bg-success'];
        case 'editado_admin': return ['Dados editados por admin (pós-assinatura)', 'bg-dark'];
        case 'bipagem_adicionada_admin': return ['Bipagem(ns) adicionada(s) por admin (pós-assinatura)', 'bg-dark'];
        case 'bipagem_removida_admin': return ['Bipagem removida por admin (pós-assinatura)', 'bg-dark'];
        case 'bipagem_adicionada': return ['Bipagem(ns) adicionada(s)', 'bg-info'];
        case 'bipagem_removida': return ['Bipagem removida', 'bg-warning text-dark'];
        default: return ['Lote criado', 'bg-secondary'];
    }
}

// Busca um lote pelo id. Retorna array associativo ou null se não existir.
function buscar_lote($lote_id) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT * FROM lotes WHERE id = ?");
    $stmt->execute([$lote_id]);
    $lote = $stmt->fetch(PDO::FETCH_ASSOC);
    return $lote !== false ? $lote : null;
}

// Selo de ressalva para bipagem LIBERADA que era duplicada e foi aceita: ou o
// operador confirmou no aviso do fluxo Colômbia (Expedicao.php), ou o modo
// "permitir duplicadas" estava ligado. Usado em Leituras, Criar/Editar Lote e Dashboard.
function badge_duplicidade_confirmada($bipagem) {
    if (empty($bipagem['duplicidade_confirmada'])) {
        return '';
    }
    $titulo = 'Etiqueta já liberada antes, aceita como duplicada (confirmada pelo operador ou modo "permitir duplicadas")';
    if (!empty($bipagem['etiqueta_producao_duplicada'])) {
        $titulo .= ' - Código: ' . $bipagem['etiqueta_producao_duplicada'];
    }
    return '<span class="badge bg-danger" title="' . htmlspecialchars($titulo) . '"><i class="fas fa-exclamation-triangle"></i> Duplicada aceita</span>';
}
