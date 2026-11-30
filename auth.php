<?php
// ===== AUTENTICAÇÃO E CONTROLE DE ACESSO =====
// Arquivo compartilhado por login.php, logout.php, usuarios.php e pela
// tela principal de expedição. Cria a tabela de usuários (se necessário)
// e fornece funções de sessão/permissão.

date_default_timezone_set('America/Sao_Paulo');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Mapa de equivalência de códigos (Renault<->Yorozu), usado por
// progresso_itens_esperados_lote() abaixo para casar part numbers de um
// pedido EDI com os códigos efetivamente bipados.
require_once __DIR__ . '/codigos_equivalencia.php';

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
    // 'elegivel_lote': se a leitura pode aparecer nas telas de criar/editar lote.
    // Também criada no init de Expedicao.php; garantida aqui para telas que não
    // passam por lá (leituras.php, onde o admin desabilita leituras em massa).
    $nomes_colunas_validacoes = array_column($colunas_validacoes, 'name');
    if (!in_array('elegivel_lote', $nomes_colunas_validacoes, true)) {
        $conn->exec("ALTER TABLE validacoes ADD COLUMN elegivel_lote INTEGER NOT NULL DEFAULT 1");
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
        // Origem do lote: 'manual' (criado em lotes.php a partir de bipagens já
        // feitas) ou 'edi' (criado a partir de upload de pedido EDI, ver
        // upload_edi.php e lote_itens_esperados abaixo) - só para exibição.
        'origem' => "TEXT NOT NULL DEFAULT 'manual'",
        // Título amigável para exibição (ex.: "3 janela 27/08 · 544015RA0A, 555015RA0D"),
        // montado na importação de NF-e a partir do texto "{num} janela {data}" do
        // <infCpl> + os part numbers. 'nome' continua sendo o código único interno.
        'titulo' => "TEXT",
        // Caminhão ao qual este lote pertence (ver tabela 'caminhoes' abaixo) -
        // só preenchido para lotes criados pelo upload de XML/NF-e, onde vários
        // arquivos sobem juntos e formam a mesma carga física. NULL para lotes
        // manuais (lotes.php) e de EDI, que continuam sem esse agrupamento.
        'caminhao_id' => "INTEGER",
        // 1 = lote de NF-e da Renault que ainda está na "zona de carga" (ver
        // montar_carga.php): foi importado mas ninguém montou a carga/caminhão
        // dele ainda. Fica fora do dashboard até entrar num caminhão.
        'aguardando_carga' => "INTEGER NOT NULL DEFAULT 0",
        // Assinatura do LÍDER (usuário já logado, diferente do motorista que não
        // tem login) que finaliza o lote depois da assinatura do motorista - ver
        // status 'finalizado' e assinar_lote_lider() abaixo.
        'lider_assinatura_imagem' => "TEXT",
        'finalizado_por' => "TEXT",
        'finalizado_em' => "TEXT",
    ];
    foreach ($colunas_lotes_novas as $nome_coluna => $definicao) {
        if (!in_array($nome_coluna, $nomes_colunas_lotes, true)) {
            $conn->exec("ALTER TABLE lotes ADD COLUMN $nome_coluna $definicao");
        }
    }

    // Caminhão: agrupa os lotes criados a partir de um mesmo upload de XML/NF-e
    // (vários arquivos sobem juntos = mesma carga física). Preparação para uma
    // futura automação (CLP liberando uma catraca) quando todas as notas do
    // caminhão estiverem finalizadas - por enquanto só guarda o estado, sem
    // nenhuma integração externa. Placa/motorista/data de expedição vivem aqui
    // (digitados uma vez por caminhão) em vez de repetidos em cada lote/nota.
    $conn->exec("CREATE TABLE IF NOT EXISTS caminhoes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        criado_em TEXT NOT NULL,
        usuario TEXT NOT NULL
    )");
    $colunas_caminhoes = $conn->query("PRAGMA table_info(caminhoes)")->fetchAll(PDO::FETCH_ASSOC);
    $nomes_colunas_caminhoes = array_column($colunas_caminhoes, 'name');
    $colunas_caminhoes_novas = [
        // 'aberto' enquanto algum lote ainda não foi finalizado pelo líder;
        // 'pronto' quando o último lote finaliza, aguardando a ação manual
        // de finalizar_caminhao(); 'completo' depois dessa confirmação -
        // ver atualizar_status_caminhao_se_pronto() e finalizar_caminhao().
        'status' => "TEXT NOT NULL DEFAULT 'aberto'",
        'placa' => "TEXT",
        'motorista' => "TEXT",
        'data_expedicao' => "TEXT",
        'confirmado_por' => "TEXT",
        'confirmado_em' => "TEXT",
        // Usuário que clicou em "Finalizar Caminhão" (finalizar_caminhao()).
        'finalizado_por' => "TEXT",
        'completo_em' => "TEXT",
        // Montadora da carga (RENAULT / NISSAN / HONDA): uma carga nunca mistura
        // empresas - ver upload_xml.php e montar_carga_com_lotes().
        'cliente' => "TEXT",
    ];
    foreach ($colunas_caminhoes_novas as $nome_coluna => $definicao) {
        if (!in_array($nome_coluna, $nomes_colunas_caminhoes, true)) {
            $conn->exec("ALTER TABLE caminhoes ADD COLUMN $nome_coluna $definicao");
        }
    }

    // Cancela física: ciclo de QR codes "ABRIR <id>" / "FECHAR <id>" lidos pelo
    // CLP. 'qr_ciclo_id' é o id único do ciclo do caminhão (gerado na 1ª vez
    // que um QR é emitido, nunca reaproveitado - índice único abaixo).
    // 'caminhao_qr_logs' registra cada emissão de QR para rastreabilidade.
    if (!in_array('qr_ciclo_id', $nomes_colunas_caminhoes, true)) {
        $conn->exec("ALTER TABLE caminhoes ADD COLUMN qr_ciclo_id TEXT");
    }
    if (!in_array('qr_finalizado_em', $nomes_colunas_caminhoes, true)) {
        $conn->exec("ALTER TABLE caminhoes ADD COLUMN qr_finalizado_em TEXT");
    }
    $conn->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_caminhoes_qr_ciclo_id ON caminhoes(qr_ciclo_id) WHERE qr_ciclo_id IS NOT NULL");
    $conn->exec("CREATE TABLE IF NOT EXISTS caminhao_qr_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        caminhao_id INTEGER NOT NULL,
        acao TEXT NOT NULL,
        ciclo_id TEXT NOT NULL,
        conteudo TEXT NOT NULL,
        usuario TEXT NOT NULL,
        gerado_em TEXT NOT NULL
    )");
    $conn->exec("CREATE INDEX IF NOT EXISTS idx_caminhao_qr_logs_caminhao ON caminhao_qr_logs(caminhao_id)");
    $nomes_colunas_qr_logs = array_column($conn->query("PRAGMA table_info(caminhao_qr_logs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('observacao', $nomes_colunas_qr_logs, true)) {
        $conn->exec("ALTER TABLE caminhao_qr_logs ADD COLUMN observacao TEXT");
    }
    // 'evento' distingue a 1ª emissão do QR ('GERADO') das vezes em que a tela
    // foi aberta de novo para o mesmo código ('REEXIBIDO') e do encerramento
    // do ciclo ('ENCERRADO'). Linhas antigas ficam NULL.
    if (!in_array('evento', $nomes_colunas_qr_logs, true)) {
        $conn->exec("ALTER TABLE caminhao_qr_logs ADD COLUMN evento TEXT");
    }

    // Itens esperados de um lote criado a partir de um pedido EDI (ver
    // upload_edi.php): quantidade pedida por part number, para comparar com o
    // que foi efetivamente bipado (ver progresso_itens_esperados_lote()) antes
    // de liberar a confirmação dos dados de expedição. Lotes criados
    // manualmente (fluxo antigo) não têm linhas aqui.
    $conn->exec("CREATE TABLE IF NOT EXISTS lote_itens_esperados (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lote_id INTEGER NOT NULL,
        part_number TEXT NOT NULL,
        quantidade_esperada INTEGER NOT NULL,
        numero_caixas TEXT,
        ran_no TEXT,
        delivery_note_no TEXT,
        criado_em TEXT NOT NULL
    )");
    $indices_existentes_itens_esperados = array_column(
        $conn->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'lote_itens_esperados'")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!in_array('idx_lote_itens_esperados_lote', $indices_existentes_itens_esperados, true)) {
        $conn->exec("CREATE INDEX idx_lote_itens_esperados_lote ON lote_itens_esperados(lote_id)");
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

    // Dados extraídos do XML da NF-e quando o lote nasce de um upload_xml.php
    // (1 linha por lote). Só informativo: aparece na linha do tempo e no título
    // do carregamento (janela/dia). Lotes antigos podem não ter linha aqui.
    $conn->exec("CREATE TABLE IF NOT EXISTS lote_dados_nfe (
        lote_id INTEGER PRIMARY KEY,
        chave_acesso TEXT,
        serie TEXT,
        natureza_operacao TEXT,
        emitida_em TEXT,
        saida_em TEXT,
        emitente TEXT,
        cnpj_emitente TEXT,
        destinatario TEXT,
        cnpj_destinatario TEXT,
        cidade_destinatario TEXT,
        transportadora TEXT,
        peso_bruto TEXT,
        peso_liquido TEXT,
        valor_nf TEXT,
        fatura TEXT,
        janela_numero TEXT,
        janela_data TEXT,
        informacoes_complementares TEXT
    )");

    $colunas_dados_nfe = array_column($conn->query("PRAGMA table_info(lote_dados_nfe)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('cliente', $colunas_dados_nfe, true)) {
        // Montadora do destinatário (RENAULT / NISSAN / HONDA), ver nfe_detectar_cliente() em upload_xml.php.
        $conn->exec("ALTER TABLE lote_dados_nfe ADD COLUMN cliente TEXT");
    }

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
    // Com a bipagem guiada por lote (ver Expedicao.php), a 1ª leitura de uma
    // peça de etiqueta dupla pode já nascer vinculada a um lote na MESMA
    // requisição - então uma bipagem vinculada também pode ser a 1ª leitura
    // ainda "em andamento" da mesma peça física, e não só uma livre. Mas
    // aceitar qualquer bipagem vinculada sem limite de tempo reabriria um
    // risco pior: mesclar com uma peça antiga e SEM relação nenhuma, já
    // vinculada a um lote fazia tempo (mesmo problema de fundo que o
    // comentário em ETIQUETAS_TESTE_544015RA0A.txt já documenta pro
    // agrupamento por Part Number + usuário, sem o código da etiqueta).
    // Por isso: sem lote (lote_nome IS NULL), aceita sem limite de tempo -
    // comportamento original, inalterado. COM lote, só aceita se foi bipada
    // há poucos minutos - suficiente pra cobrir o intervalo real entre a 1ª
    // e a 2ª leitura da mesma peça, sem alcançar bipagens antigas.
    $stmt = $conn->prepare("
        SELECT * FROM validacoes
        WHERE part_number1 = ? AND usuario = ? AND resultado = 'LIBERADO'
          AND etiquetas_lidas < 2
        ORDER BY id DESC LIMIT 5
    ");
    $stmt->execute([$part_number, $usuario]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $registro) {
        if ($registro['lote_nome'] === null) {
            return $registro;
        }
        $momento = strtotime($registro['data'] . ' ' . $registro['hora']);
        if ($momento !== false && (time() - $momento) <= 180) {
            return $registro;
        }
    }
    return null;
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
    $nome = gerar_nome_unico_lote($conn);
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

        if (!empty($dados_nfe)) {
            salvar_dados_nfe_lote($lote_id, $dados_nfe, $conn);
        }

        registrar_movimentacao_lote($lote_id, 'criado', $usuario, $conn);

        $conn->commit();
    } catch (PDOException $e) {
        $conn->rollBack();
        return "Erro ao criar o lote. Tente novamente.";
    }

    return ['id' => $lote_id, 'nome' => $nome, 'criado_em' => $criado_em];
}

// Gera um nome de lote único no formato ddmmyy-hhmm; se já existir nesse
// minuto, recebe um sufixo -2, -3... Compartilhado por criar_lote() e
// criar_lote_a_partir_de_itens_esperados().
function gerar_nome_unico_lote($conn) {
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
    return $nome;
}

// Cria um caminhão (agrupador de lotes vindos de um mesmo upload de XML/NF-e
// - ver upload_xml.php). Nasce 'aberto'; vira 'pronto' quando o último lote
// vinculado a ele for finalizado pelo líder (ver
// atualizar_status_caminhao_se_pronto()), e só vira 'completo' depois da
// confirmação manual em finalizar_caminhao(). Retorna o id do caminhão criado.
function criar_caminhao($usuario, $cliente = '') {
    $conn = get_auth_conn();
    $criado_em = date('Y-m-d H:i:s');
    $cliente = trim((string)$cliente);
    $stmt = $conn->prepare("INSERT INTO caminhoes (criado_em, usuario, status, cliente) VALUES (?, ?, 'aberto', ?)");
    $stmt->execute([$criado_em, $usuario, $cliente !== '' ? $cliente : null]);
    return (int)$conn->lastInsertId();
}

// Busca um caminhão pelo id. Retorna array associativo ou null se não existir.
function buscar_caminhao($caminhao_id) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT * FROM caminhoes WHERE id = ?");
    $stmt->execute([$caminhao_id]);
    $caminhao = $stmt->fetch(PDO::FETCH_ASSOC);
    return $caminhao !== false ? $caminhao : null;
}

// Só dá para acrescentar uma nota (upload_xml.php?caminhao_id=) a um caminhão
// que ainda está 'aberto' e cujos dados (placa/motorista/data) ainda não foram
// confirmados: depois disso os lotes já foram confirmados/assinados e um lote
// novo ficaria fora desse fluxo. Retorna true ou uma string com o motivo.
// Montadora (cliente) da carga, ou '' se não identificada.
function cliente_do_caminhao($caminhao_id) {
    $cam = buscar_caminhao($caminhao_id);
    return trim((string)($cam['cliente'] ?? ''));
}

function caminhao_aceita_nova_nota($caminhao_id) {
    $caminhao = buscar_caminhao($caminhao_id);
    if ($caminhao === null) {
        return "Caminhão #$caminhao_id não encontrado.";
    }
    if ($caminhao['status'] !== 'aberto' || !empty($caminhao['placa'])) {
        return "O caminhão #$caminhao_id já teve os dados confirmados (ou está pronto/finalizado) e não aceita novas notas.";
    }
    return true;
}

// Lista os lotes vinculados a um caminhão, na ordem em que foram criados
// (mesma ordem das notas no upload original).
function listar_lotes_do_caminhao($caminhao_id) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT * FROM lotes WHERE caminhao_id = ? ORDER BY id ASC");
    $stmt->execute([$caminhao_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Rótulo de exibição de um caminhão: lista as notas dos lotes que o compõem
// (ex.: "3 nota(s): 92957, 92958, 92959"). Calculado na hora em vez de
// guardado, para nunca ficar desatualizado se um lote for excluído/editado.
function titulo_caminhao($caminhao_id) {
    $lotes = listar_lotes_do_caminhao($caminhao_id);
    if (empty($lotes)) {
        return "Caminhão #$caminhao_id (sem notas)";
    }
    $rotulos = array_map(function ($lote) {
        $nota = trim((string)($lote['numero_nota'] ?? ''));
        return $nota !== '' ? $nota : titulo_lote($lote);
    }, $lotes);
    $titulo = count($lotes) . ' nota(s): ' . implode(', ', $rotulos);

    // Janela e dia vindos do XML (ex.: "3 janela 27/08") vão na frente do título.
    $janelas = [];
    foreach ($lotes as $lote) {
        $j = janela_do_lote($lote);
        if ($j !== '') {
            $janelas[$j] = true;
        }
    }
    if (!empty($janelas)) {
        $titulo = implode(' / ', array_keys($janelas)) . ' · ' . $titulo;
    }
    // A montadora (RENAULT / NISSAN / HONDA) sempre vem na frente.
    $cliente_cam = trim((string)(buscar_caminhao($caminhao_id)['cliente'] ?? ''));
    return $cliente_cam !== '' ? $cliente_cam . ' · ' . $titulo : $titulo;
}

// "{n} janela {dd/mm}" de um lote: do que foi gravado a partir do XML
// (lote_dados_nfe) ou, em lotes mais antigos, do prefixo do título do lote.
function janela_do_lote($lote) {
    $stmt = get_auth_conn()->prepare("SELECT janela_numero, janela_data FROM lote_dados_nfe WHERE lote_id = ?");
    $stmt->execute([$lote['id']]);
    $d = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($d && trim((string)$d['janela_data']) !== '') {
        return trim($d['janela_numero'] . ' janela ' . $d['janela_data']);
    }
    if (preg_match('/^(\d+\s+janela\s+\d{1,2}\/\d{1,2}(?:\/\d{2,4})?)/i', (string)($lote['titulo'] ?? ''), $m)) {
        return $m[1];
    }
    return '';
}

// Rótulo (texto + classe de badge) exibido para o status de um caminhão.
// Compartilhado por dashboard.php.
function rotulo_status_caminhao($status) {
    switch ($status) {
        case 'pronto': return ['Pronto para Finalizar', 'bg-warning text-dark'];
        case 'completo': return ['Completo — Liberado', 'bg-success'];
        default: return ['Em andamento', 'bg-secondary'];
    }
}

// Confere se todos os lotes de um caminhão já foram finalizados (assinatura
// do líder) e, se sim, marca o caminhão como 'pronto' - fica aguardando a
// ação manual de finalizar_caminhao() (feita pelo líder/admin em
// confirmar_caminhao.php) antes de virar 'completo' de verdade, o estado
// que no futuro um CLP vai consultar para liberar a catraca. Chamada de
// dentro de assinar_lote_lider() a cada lote finalizado; guard
// 'status = aberto' deixa a chamada idempotente (seguro repetir).
function atualizar_status_caminhao_se_pronto($caminhao_id) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT COUNT(*) FROM lotes WHERE caminhao_id = ? AND status != 'finalizado'");
    $stmt->execute([$caminhao_id]);
    if ((int)$stmt->fetchColumn() > 0) {
        return;
    }

    $conn->prepare("UPDATE caminhoes SET status = 'pronto' WHERE id = ? AND status = 'aberto'")
        ->execute([$caminhao_id]);

    log_message('info', "Caminhão #$caminhao_id pronto para finalizar - todos os lotes finalizados, aguardando confirmação manual.");
}

// Finaliza de vez um caminhão 'pronto' (todos os lotes já finalizados pelo
// líder) - ação manual, feita por qualquer líder/admin (mesma permissão de
// exigir_lider() nas outras telas de lote), que marca o momento em que a
// carga está realmente liberada. É esse status ('completo') que, no futuro,
// um CLP vai consultar para abrir a catraca. Retorna true em caso de
// sucesso, ou uma string com o erro.
function finalizar_caminhao($caminhao_id, $usuario) {
    $conn = get_auth_conn();
    $completo_em = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("UPDATE caminhoes SET status = 'completo', finalizado_por = ?, completo_em = ? WHERE id = ? AND status = 'pronto'");
    $stmt->execute([$usuario, $completo_em, $caminhao_id]);

    if ($stmt->rowCount() === 0) {
        return "Este caminhão não está pronto para finalizar (ainda tem nota sem assinatura do líder, ou já foi finalizado).";
    }

    log_message('info', "Usuário '$usuario' finalizou o caminhão #$caminhao_id.");

    return true;
}

// Todas as notas do caminhão com bipagem completa? Condição para liberar o
// QR de ABRIR a cancela.
function caminhao_todas_notas_completas($caminhao_id) {
    $lotes = listar_lotes_do_caminhao($caminhao_id);
    if (empty($lotes)) {
        return false;
    }
    foreach ($lotes as $lote) {
        if (!lote_esperado_completo($lote['id'])) {
            return false;
        }
    }
    return true;
}

// Gera (e registra em caminhao_qr_logs) o conteúdo do QR da cancela:
// "ABRIR <ciclo>" ou "FECHAR <ciclo>". O id do ciclo é criado na primeira
// emissão e é o mesmo para ABRIR e FECHAR do mesmo caminhão; cada caminhão
// tem o seu, e nunca se repete (índice único em caminhoes + conferência no
// histórico de logs). ABRIR exige todas as notas completas; FECHAR exige o
// caminhão finalizado ('completo') e que o ABRIR já tenha sido emitido.
// $admin_override (só admin): ignora essas travas, para contornar algum
// problema. $novo_ciclo (só admin): descarta o id atual e cria um novo, usado
// por ABRIR e FECHAR dali em diante; o id antigo continua no histórico.
// Retorna ['conteudo'=>..., 'ciclo_id'=>...] ou uma string com o motivo da recusa.
function gerar_qr_cancela($caminhao_id, $acao, $usuario, $admin_override = false, $novo_ciclo = false) {
    $acao = strtoupper($acao);
    if (!in_array($acao, ['ABRIR', 'FECHAR'], true)) {
        return "Ação inválida.";
    }
    if (($admin_override || $novo_ciclo) && !usuario_e_admin()) {
        return "Apenas administradores podem gerar um QR fora das regras ou trocar o código.";
    }
    $caminhao = buscar_caminhao($caminhao_id);
    if ($caminhao === null) {
        return "Caminhão não encontrado.";
    }
    if (!$admin_override) {
        if ($acao === 'ABRIR' && !empty($caminhao['qr_finalizado_em'])) {
            return "O QR de abertura deste caminhão não está mais disponível: outro carregamento foi iniciado em {$caminhao['qr_finalizado_em']}.";
        }
        if ($acao === 'ABRIR' && !caminhao_todas_notas_completas($caminhao_id)) {
            return "O QR de abertura só é liberado quando todas as notas do caminhão estão com a bipagem completa.";
        }
        if ($acao === 'FECHAR') {
            if ($caminhao['status'] !== 'completo') {
                return "O QR de fechamento só é liberado depois de finalizar o caminhão.";
            }
            // Sem ciclo ainda (ABRIR nunca emitido): o FECHAR gera o id do ciclo.
            if (!empty($caminhao['qr_finalizado_em'])) {
                return "O QR de fechamento deste caminhão não está mais disponível: outro carregamento foi iniciado em {$caminhao['qr_finalizado_em']}.";
            }
            if (fechar_qr_suspenso($caminhao_id)) {
                return "O QR de fechamento deste caminhão não está mais disponível: outro caminhão já foi liberado para abrir.";
            }
        }
    }

    $conn = get_auth_conn();
    $ciclo_id = $caminhao['qr_ciclo_id'];
    $observacao = $admin_override ? 'admin' : '';
    $iniciou_carregamento = empty($ciclo_id);
    if (empty($ciclo_id) || $novo_ciclo) {
        $ciclo_id = null;
        for ($i = 0; $i < 10; $i++) {
            $candidato = strtoupper(bin2hex(random_bytes(5)));
            // Nunca reaproveita um id já emitido, mesmo de um ciclo descartado.
            $stmt = $conn->prepare("SELECT 1 FROM caminhao_qr_logs WHERE ciclo_id = ?");
            $stmt->execute([$candidato]);
            if ($stmt->fetchColumn()) {
                continue;
            }
            try {
                $conn->prepare("UPDATE caminhoes SET qr_ciclo_id = ? WHERE id = ?")->execute([$candidato, $caminhao_id]);
            } catch (PDOException $e) {
                continue; // colisão no índice único: tenta outro
            }
            $ciclo_id = $candidato;
            break;
        }
        if ($ciclo_id === null) {
            return "Não foi possível gerar o id único do ciclo.";
        }
        if ($novo_ciclo) {
            $observacao = 'novo código (admin)';
            // Código novo é reemissão: volta a valer para o líder também.
            $conn->prepare("UPDATE caminhoes SET qr_finalizado_em = NULL WHERE id = ?")->execute([$caminhao_id]);
        }
    }
    // Primeiro QR deste caminhão (ABRIR, ou FECHAR se o ABRIR foi pulado) =
    // carregamento novo começando: o QR de FECHAR dos anteriores deixa de ser
    // disponibilizado.
    if ($iniciou_carregamento) {
        encerrar_qr_cancela_anteriores($caminhao_id, $usuario);
    }

    $conteudo = $acao . ' ' . $ciclo_id;
    // Mesmo código já emitido antes = a tela foi só aberta de novo.
    $stmt = $conn->prepare("SELECT 1 FROM caminhao_qr_logs WHERE ciclo_id = ? AND acao = ? AND evento IN ('GERADO', 'REEXIBIDO') LIMIT 1");
    $stmt->execute([$ciclo_id, $acao]);
    $evento = $stmt->fetchColumn() ? 'REEXIBIDO' : 'GERADO';
    $conn->prepare("INSERT INTO caminhao_qr_logs (caminhao_id, acao, ciclo_id, conteudo, usuario, gerado_em, observacao, evento) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$caminhao_id, $acao, $ciclo_id, $conteudo, $usuario, date('Y-m-d H:i:s'), $observacao, $evento]);
    log_message('info', "Usuário '$usuario' gerou o QR da cancela '$conteudo' para o caminhão #$caminhao_id" . ($observacao !== '' ? " ($observacao)" : '') . ".");

    return ['conteudo' => $conteudo, 'ciclo_id' => $ciclo_id];
}

// Encerra o ciclo da cancela dos caminhões já finalizados cujo QR de FECHAR
// ainda estava disponível, quando outro carregamento é iniciado (o QR de
// ABRIR de $novo_caminhao_id foi gerado pela primeira vez). Tira o QR de
// FECHAR de circulação para líderes (o admin continua vendo) e registra o
// encerramento de cada um em caminhao_qr_logs.
function encerrar_qr_cancela_anteriores($novo_caminhao_id, $usuario) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT id, qr_ciclo_id FROM caminhoes WHERE id != ? AND status = 'completo' AND qr_ciclo_id IS NOT NULL AND qr_finalizado_em IS NULL");
    $stmt->execute([$novo_caminhao_id]);
    $agora = date('Y-m-d H:i:s');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cam) {
        $conn->prepare("UPDATE caminhoes SET qr_finalizado_em = ? WHERE id = ?")->execute([$agora, $cam['id']]);
        $conn->prepare("INSERT INTO caminhao_qr_logs (caminhao_id, acao, ciclo_id, conteudo, usuario, gerado_em, observacao, evento) VALUES (?, 'FINALIZAR', ?, ?, ?, ?, ?, 'ENCERRADO')")
            ->execute([$cam['id'], $cam['qr_ciclo_id'], "FINALIZAR {$cam['qr_ciclo_id']}", $usuario, $agora, "ciclo encerrado: próximo carregamento (caminhão #$novo_caminhao_id)"]);
        log_message('info', "Ciclo da cancela '{$cam['qr_ciclo_id']}' do caminhão #{$cam['id']} encerrado: caminhão #$novo_caminhao_id iniciou o carregamento.");
    }
}

// Caminhões já liberados para ABRIR (todas as notas completas) mas cujo QR de
// ABRIR ainda não foi gerado, ou seja, a vez de um novo carregamento. Enquanto
// existir algum, o QR de FECHAR dos caminhões anteriores fica suspenso (ver
// fechar_qr_suspenso()) - antes mesmo de o ABRIR ser gerado, que é quando o
// ciclo antigo é de fato encerrado (encerrar_qr_cancela_anteriores()).
// Só vale a partir de FILA_QR_PRIMEIRO_CAMINHAO.
function caminhoes_liberados_para_abrir() {
    static $ids = null;
    if ($ids !== null) {
        return $ids;
    }
    $ids = [];
    $stmt = get_auth_conn()->prepare("SELECT id FROM caminhoes WHERE id >= ? AND status != 'completo' AND (qr_ciclo_id IS NULL OR qr_ciclo_id = '') ORDER BY id ASC");
    $stmt->execute([FILA_QR_PRIMEIRO_CAMINHAO]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (caminhao_todas_notas_completas((int)$id)) {
            $ids[] = (int)$id;
        }
    }
    return $ids;
}

// O QR de FECHAR do caminhão $caminhao_id está suspenso porque outro caminhão
// já está liberado para abrir?
function fechar_qr_suspenso($caminhao_id) {
    foreach (caminhoes_liberados_para_abrir() as $id) {
        if ($id !== (int)$caminhao_id) {
            return true;
        }
    }
    return false;
}

// ===== FILA DA CANCELA =====
// Um carregamento por vez: enquanto um caminhão segura a fila, não dá para
// vincular bipagens a outro (nem pelo preenchimento automático). Um caminhão
// segura a fila desde a primeira bipagem vinculada às notas dele - mesmo sem o
// QR de ABRIR gerado - até o QR de FECHAR ser gerado (ou o ciclo ser
// encerrado, qr_finalizado_em). Só valem caminhões a partir de
// FILA_QR_PRIMEIRO_CAMINHAO (os anteriores nunca geraram QR). Admin não é barrado.
const FILA_QR_PRIMEIRO_CAMINHAO = 21;

// A regra é fixa (antes era um switch de admin, 'fila_qr_ativa').
function fila_qr_ativa() {
    return true;
}

// Primeiro caminhão (que não seja $excluir_id) que ainda segura a fila, ou
// null. Devolve ['id'=>..., 'qr'=>'EM_ANDAMENTO'|'ABRIR'|'FECHAR']: o que falta
// para liberar - terminar o carregamento, gerar o ABRIR ou gerar o FECHAR.
function caminhao_com_qr_pendente($excluir_id = 0) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT * FROM caminhoes WHERE id >= ? AND id != ? ORDER BY id ASC");
    $stmt->execute([FILA_QR_PRIMEIRO_CAMINHAO, (int)$excluir_id]);
    $stmt_fechar = $conn->prepare("SELECT COUNT(*) FROM caminhao_qr_logs WHERE caminhao_id = ? AND acao = 'FECHAR'");
    $stmt_bip = $conn->prepare("SELECT COUNT(*) FROM validacoes v JOIN lotes l ON l.nome = v.lote_nome WHERE l.caminhao_id = ?");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cam) {
        if (!empty($cam['qr_finalizado_em'])) {
            continue;
        }
        $stmt_fechar->execute([$cam['id']]);
        if ((int)$stmt_fechar->fetchColumn() > 0) {
            continue;
        }
        if ($cam['status'] === 'completo' || caminhao_todas_notas_completas((int)$cam['id'])) {
            return ['id' => (int)$cam['id'], 'qr' => empty($cam['qr_ciclo_id']) ? 'ABRIR' : 'FECHAR'];
        }
        $stmt_bip->execute([$cam['id']]);
        if ((int)$stmt_bip->fetchColumn() > 0) {
            return ['id' => (int)$cam['id'], 'qr' => 'EM_ANDAMENTO'];
        }
    }
    return null;
}

// Motivo (string) pelo qual NÃO se pode vincular bipagens ao caminhão
// $caminhao_id agora, ou null se pode. Admin nunca é barrado.
function motivo_fila_qr_bloqueada($caminhao_id) {
    // A regra vale para TODOS, inclusive admin (antes o admin era isento, e foi
    // assim que dois caminhões acabaram em andamento ao mesmo tempo - ver
    // FLUXO_FILA_CANCELA.md). Só caminhões anteriores a FILA_QR_PRIMEIRO_CAMINHAO
    // ficam fora (nunca geraram QR).
    if ((int)$caminhao_id < FILA_QR_PRIMEIRO_CAMINHAO) {
        return null;
    }
    // DONO DA FILA: o primeiro caminhão (menor id) que segura a fila. Ele pode
    // continuar sendo preenchido; todos os outros esperam. Sem essa distinção,
    // dois caminhões já em andamento bloqueariam um ao outro (impasse).
    $pend = caminhao_com_qr_pendente(0);
    if ($pend === null || $pend['id'] === (int)$caminhao_id) {
        return null;
    }
    if ($pend['qr'] === 'EM_ANDAMENTO') {
        return "O caminhão #{$pend['id']} já está sendo preenchido. Termine esse carregamento (finalize e gere o QR de fechar) antes de começar outro (regra da fila da cancela).";
    }
    return "Antes de preencher este caminhão, gere o QR de {$pend['qr']} do caminhão #{$pend['id']} (regra da fila da cancela).";
}

// Histórico de QR codes emitidos para um caminhão (mais recente primeiro).
function listar_qr_logs_caminhao($caminhao_id) {
    $stmt = get_auth_conn()->prepare("SELECT * FROM caminhao_qr_logs WHERE caminhao_id = ? ORDER BY id DESC");
    $stmt->execute([$caminhao_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Edita placa/motorista/data de expedição de um caminhão já 'pronto' ou
// 'completo' - só admin pode chamar (checagem reforçada aqui, além do
// exigir_admin() em confirmar_caminhao.php), para corrigir erro de
// digitação depois que todos os lotes já foram assinados/finalizados, sem
// precisar desfazer nada. Nesses dois estados o fluxo normal
// (confirmar_dados_caminhao(), que reaproveita confirmar_dados_lote() por
// lote) não funciona mais - os lotes já estão 'finalizado', fora da faixa
// de status que confirmar_dados_lote() aceita - então esta é a única forma
// de corrigir esses dados depois desse ponto. Não muda o status do
// caminhão nem dos lotes. Propaga os três campos para cada lote do
// caminhão também, já que o dashboard exibe placa/motorista/data a partir
// do próprio lote (duplicados na confirmação, ver confirmar_dados_caminhao()).
// Retorna true em caso de sucesso, ou uma string com o erro.
function editar_dados_caminhao_admin($caminhao_id, $usuario, $placa, $motorista, $data_expedicao) {
    if (!usuario_e_admin()) {
        return "Apenas administradores podem editar um caminhão já pronto/finalizado.";
    }

    $placa = trim($placa);
    $motorista = trim($motorista);
    $data_expedicao = trim($data_expedicao);

    if ($placa === '' || $motorista === '' || $data_expedicao === '') {
        return "Preencha placa, motorista e data de expedição.";
    }

    $conn = get_auth_conn();

    $stmt = $conn->prepare("UPDATE caminhoes SET placa = ?, motorista = ?, data_expedicao = ? WHERE id = ? AND status IN ('pronto', 'completo')");
    $stmt->execute([$placa, $motorista, $data_expedicao, $caminhao_id]);

    if ($stmt->rowCount() === 0) {
        return "Este caminhão não está pronto/finalizado (use a confirmação normal) ou não foi encontrado.";
    }

    $conn->prepare("UPDATE lotes SET placa = ?, motorista = ?, data_expedicao = ? WHERE caminhao_id = ?")
        ->execute([$placa, $motorista, $data_expedicao, $caminhao_id]);

    log_message('info', "Admin '$usuario' editou os dados do caminhão #$caminhao_id já pronto/finalizado.");

    return true;
}

// Cria um lote "esperado" a partir de itens de um pedido EDI (ver
// upload_edi.php), antes de qualquer bipagem existir. Diferente de
// criar_lote(), não mexe em `validacoes` - o lote nasce sem nenhuma bipagem
// vinculada; elas são associadas depois via adicionar_bipagens_lote() (tela
// lote_bipagens.php), conforme forem sendo feitas em Expedicao.php.
//
// $itens: lista de ['part_number', 'quantidade', 'numero_caixas', 'ran_no',
// 'delivery_note_no']. Linhas sem part_number ou com quantidade <= 0 são
// ignoradas. Se todo item tiver o mesmo 'delivery_note_no', ele é pré-gravado
// como numero_nota do lote (reaproveitado por confirmar_lote.php), com a
// mesma checagem de duplicidade usada em confirmar_dados_lote().
// Retorna ['id' => ..., 'nome' => ..., 'criado_em' => ...] em caso de
// sucesso, ou uma string com o erro.
// Título de exibição do lote: usa 'titulo' quando preenchido (ver importação
// de NF-e), senão cai no código único 'nome'.
function titulo_lote($lote) {
    $titulo = trim((string)($lote['titulo'] ?? ''));
    return $titulo !== '' ? $titulo : (string)($lote['nome'] ?? '');
}

// Grava (ou substitui) os dados da NF-e de um lote em lote_dados_nfe. Só as
// chaves conhecidas são usadas; o resto é ignorado.
function salvar_dados_nfe_lote($lote_id, array $dados, $conn = null) {
    $conn = $conn ?: get_auth_conn();
    $campos = ['chave_acesso', 'serie', 'natureza_operacao', 'emitida_em', 'saida_em', 'emitente', 'cnpj_emitente',
        'destinatario', 'cnpj_destinatario', 'cidade_destinatario', 'transportadora', 'peso_bruto', 'peso_liquido',
        'valor_nf', 'fatura', 'janela_numero', 'janela_data', 'informacoes_complementares', 'cliente'];
    $valores = [(int)$lote_id];
    foreach ($campos as $campo) {
        $valores[] = isset($dados[$campo]) ? (string)$dados[$campo] : null;
    }
    $conn->prepare("INSERT OR REPLACE INTO lote_dados_nfe (lote_id, " . implode(', ', $campos) . ") VALUES (?" . str_repeat(', ?', count($campos)) . ")")
        ->execute($valores);
}

// Lotes de NF-e da Renault importados e ainda sem caminhão (zona de carga).
function listar_lotes_aguardando_carga() {
    return get_auth_conn()->query("
        SELECT l.*, d.chave_acesso, d.serie, d.natureza_operacao, d.emitida_em, d.saida_em, d.emitente, d.cnpj_emitente, d.destinatario, d.cnpj_destinatario,
               d.cidade_destinatario, d.transportadora, d.peso_bruto, d.peso_liquido, d.valor_nf, d.fatura, d.janela_numero, d.janela_data,
               d.informacoes_complementares, d.cliente,
               (SELECT COALESCE(SUM(quantidade_esperada),0) FROM lote_itens_esperados i WHERE i.lote_id = l.id) AS pecas
        FROM lotes l LEFT JOIN lote_dados_nfe d ON d.lote_id = l.id
        WHERE l.aguardando_carga = 1 AND l.caminhao_id IS NULL
        ORDER BY l.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

// Monta a carga (caminhão) da Renault manualmente com os lotes escolhidos na
// zona de carga. Retorna o id do caminhão ou uma string com o erro.
function montar_carga_com_lotes(array $lote_ids, $usuario) {
    $lote_ids = array_values(array_unique(array_filter(array_map('intval', $lote_ids))));
    if (empty($lote_ids)) {
        return "Selecione ao menos uma nota para montar a carga.";
    }
    $conn = get_auth_conn();
    $conn->beginTransaction();
    try {
        $in = implode(',', array_fill(0, count($lote_ids), '?'));
        $stmt = $conn->prepare("SELECT COUNT(*) FROM lotes WHERE id IN ($in) AND aguardando_carga = 1 AND caminhao_id IS NULL");
        $stmt->execute($lote_ids);
        if ((int)$stmt->fetchColumn() !== count($lote_ids)) {
            $conn->rollBack();
            return "Alguma das notas selecionadas já foi colocada em outra carga. Atualize a página.";
        }
        $stmt_cli = $conn->prepare("SELECT DISTINCT d.cliente FROM lote_dados_nfe d WHERE d.lote_id IN ($in)");
        $stmt_cli->execute($lote_ids);
        $clientes = array_values(array_filter($stmt_cli->fetchAll(PDO::FETCH_COLUMN)));
        if (count($clientes) > 1) {
            $conn->rollBack();
            return "Não é permitido montar uma carga com empresas diferentes (" . implode(', ', $clientes) . ").";
        }
        $caminhao_id = criar_caminhao($usuario, $clientes[0] ?? '');
        $up = $conn->prepare("UPDATE lotes SET caminhao_id = ?, aguardando_carga = 0 WHERE id IN ($in)");
        $up->execute(array_merge([$caminhao_id], $lote_ids));
        $conn->commit();
    } catch (PDOException $e) {
        $conn->rollBack();
        return "Erro ao montar a carga. Tente novamente.";
    }
    log_message('info', "Usuário '$usuario' montou a carga (caminhão #$caminhao_id) da Renault com " . count($lote_ids) . " nota(s).");
    return $caminhao_id;
}

function criar_lote_a_partir_de_itens_esperados(array $itens, $usuario, $titulo = null, $caminhao_id = null, array $dados_nfe = []) {
    $itens_validos = [];
    foreach ($itens as $item) {
        $part_number = trim((string)($item['part_number'] ?? ''));
        $quantidade = (int)($item['quantidade'] ?? 0);
        if ($part_number === '' || $quantidade <= 0) {
            continue;
        }
        $itens_validos[] = [
            'part_number' => $part_number,
            'quantidade' => $quantidade,
            'numero_caixas' => trim((string)($item['numero_caixas'] ?? '')),
            'ran_no' => trim((string)($item['ran_no'] ?? '')),
            'delivery_note_no' => trim((string)($item['delivery_note_no'] ?? '')),
        ];
    }

    if (empty($itens_validos)) {
        return "Nenhum item válido para criar o lote (verifique part number e quantidade).";
    }

    // Um mesmo part number pode aparecer em mais de uma linha do pedido/nota
    // (ex.: duas linhas de 32 peças cada do mesmo código, cada uma com seu
    // próprio RAN/item do pedido) - NÃO funde essas linhas: cada uma vira sua
    // própria linha em lote_itens_esperados, preservando a rastreabilidade
    // original. O total de bipagem exigido pra aquele part number continua
    // sendo a soma de todas as linhas - ver a distribuição por linha em
    // progresso_itens_esperados_lote().
    $conn = get_auth_conn();

    // Se todos os itens selecionados compartilham o mesmo número de nota
    // (o caso comum, já que o agrupamento em upload_edi.php é por
    // Delivery Note No), pré-grava como numero_nota do lote.
    $notas_distintas = array_unique(array_column($itens_validos, 'delivery_note_no'));
    $numero_nota = (count($notas_distintas) === 1 && $notas_distintas[0] !== '') ? $notas_distintas[0] : null;

    if ($numero_nota !== null) {
        $stmt_dup = $conn->prepare("SELECT nome FROM lotes WHERE numero_nota = ?");
        $stmt_dup->execute([$numero_nota]);
        $lote_duplicado = $stmt_dup->fetchColumn();
        if ($lote_duplicado !== false) {
            return "O número da nota \"$numero_nota\" já está em uso pelo lote $lote_duplicado.";
        }
    }

    $nome = gerar_nome_unico_lote($conn);
    $criado_em = date('Y-m-d H:i:s');

    $conn->beginTransaction();
    try {
        $titulo_limpo = ($titulo !== null && trim((string)$titulo) !== '') ? trim((string)$titulo) : null;
        $stmt = $conn->prepare("INSERT INTO lotes (nome, criado_em, usuario, status, origem, numero_nota, titulo, caminhao_id) VALUES (?, ?, ?, 'criado', 'edi', ?, ?, ?)");
        $stmt->execute([$nome, $criado_em, $usuario, $numero_nota, $titulo_limpo, $caminhao_id]);
        $lote_id = (int)$conn->lastInsertId();

        $stmt_item = $conn->prepare("
            INSERT INTO lote_itens_esperados (lote_id, part_number, quantidade_esperada, numero_caixas, ran_no, delivery_note_no, criado_em)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($itens_validos as $item) {
            $stmt_item->execute([
                $lote_id, $item['part_number'], $item['quantidade'],
                $item['numero_caixas'], $item['ran_no'], $item['delivery_note_no'], $criado_em,
            ]);
        }

        if (!empty($dados_nfe)) {
            salvar_dados_nfe_lote($lote_id, $dados_nfe, $conn);
        }

        registrar_movimentacao_lote($lote_id, 'criado', $usuario, $conn);

        $conn->commit();
    } catch (PDOException $e) {
        $conn->rollBack();
        return "Erro ao criar o lote. Tente novamente.";
    }

    log_message('info', "Usuário '$usuario' criou o lote '$nome' a partir de pedido EDI (" . count($itens_validos) . " part number(s))");

    return ['id' => $lote_id, 'nome' => $nome, 'criado_em' => $criado_em];
}

// Normaliza um código de part number para comparação (remove tudo que não é
// letra/número, uppercase) - mesma regra usada em normalizar_codigo_etiqueta_dupla().
//
// Códigos TRUNCADOS: a etiqueta de produção de alguns itens (ex.: Honda) sai com
// o PN completo + número de série colados, então extrair_part_number_etiqueta_producao()
// grava só 10 caracteres ("50200T14M0"), enquanto a nota fiscal traz o código
// inteiro, com espaço ("50200T14 M010M1" -> "50200T14M010M1"). Para as duas
// pontas casarem, se o código normalizado (>= 10 chars) for prefixo de EXATAMENTE
// um código completo conhecido (planilha Parts Yorozu + itens esperados de
// lotes/notas), devolve esse código completo. Se já for um código conhecido
// inteiro, ou houver mais de um candidato (ambíguo), não mexe.
function normalizar_part_number_comparacao($codigo) {
    $n = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)$codigo));
    if (strlen($n) < 10) {
        return $n;
    }
    $conhecidos = codigos_completos_conhecidos_pn();
    if (isset($conhecidos[$n])) {
        return $n;
    }
    $achado = null;
    foreach ($conhecidos as $k => $_) {
        if (strlen($k) > strlen($n) && strncmp($k, $n, strlen($n)) === 0) {
            if ($achado !== null) {
                return $n; // ambíguo
            }
            $achado = $k;
        }
    }
    return $achado ?? $n;
}

// Códigos completos (normalizados) usados para completar PN truncado - ver
// normalizar_part_number_comparacao(). Cache por requisição.
function codigos_completos_conhecidos_pn() {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    try {
        require_once __DIR__ . '/parts_yorozu.php';
        foreach (array_keys(carregar_mapa_identificacao_yorozu()) as $k) {
            $k = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)$k));
            if ($k !== '') { $cache[$k] = true; }
        }
    } catch (Throwable $e) {
        // sem planilha/snapshot: segue só com os itens esperados
    }
    try {
        $rows = get_auth_conn()->query("SELECT DISTINCT part_number FROM lote_itens_esperados")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $pn) {
            $k = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)$pn));
            if ($k !== '') { $cache[$k] = true; }
        }
    } catch (Throwable $e) {
    }
    return $cache;
}

// Compara os itens esperados de um lote (de um pedido EDI/NF-e, ver
// criar_lote_a_partir_de_itens_esperados()) com o que já foi efetivamente
// bipado e vinculado a esse lote (validacoes.lote_nome), casando part numbers
// via normalização e, se necessário, o mapa de equivalência Renault<->Yorozu
// (carregar_mapa_equivalencia(), em codigos_equivalencia.php) - o código do
// pedido/nota e o código lido na bipagem podem estar em padrões diferentes.
//
// Uma bipagem não carrega referência de qual linha do pedido ela atende -
// só sabemos o part number. Por isso, quando o mesmo part number tem mais de
// uma linha esperada (ver comentário em criar_lote_a_partir_de_itens_esperados()
// sobre não fundir essas linhas), o total bipado daquele part number é
// distribuído entre as linhas na ordem em que foram cadastradas (a mesma
// ordem em que apareciam no arquivo importado): a 1ª linha só é considerada
// completa depois de preencher sua quantidade, e o que sobrar "transborda"
// pra próxima linha do mesmo part number. Matematicamente o total exigido é
// o mesmo de somar tudo numa linha só - a diferença é só na exibição, que
// preserva as linhas originais do pedido em vez de uma única linha agregada.
//
// Retorna uma lista de itens com 'part_number', 'esperado', 'bipado',
// 'completo'. Lote sem itens esperados (fluxo manual) retorna [].
function progresso_itens_esperados_lote($lote_id) {
    $conn = get_auth_conn();

    $stmt = $conn->prepare("SELECT * FROM lote_itens_esperados WHERE lote_id = ? ORDER BY part_number ASC, id ASC");
    $stmt->execute([$lote_id]);
    $itens_esperados = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($itens_esperados)) {
        return [];
    }

    $lote = buscar_lote($lote_id);
    if ($lote === null) {
        return [];
    }

    $stmt_bipadas = $conn->prepare("SELECT part_number1 FROM validacoes WHERE lote_nome = ? AND resultado = 'LIBERADO'");
    $stmt_bipadas->execute([$lote['nome']]);
    $codigos_bipados = $stmt_bipadas->fetchAll(PDO::FETCH_COLUMN);

    $saldo_bipado = [];
    foreach ($codigos_bipados as $codigo) {
        $normalizado = normalizar_part_number_comparacao($codigo);
        $saldo_bipado[$normalizado] = ($saldo_bipado[$normalizado] ?? 0) + 1;
    }

    $mapa_equivalencia = carregar_mapa_equivalencia();

    $progresso = [];
    foreach ($itens_esperados as $item) {
        $normalizado = normalizar_part_number_comparacao($item['part_number']);
        $equivalente = $mapa_equivalencia[$normalizado] ?? null;

        // Usa o saldo do próprio código; se não tiver nenhuma bipagem com
        // esse código mas houver saldo no código equivalente (Renault<->Yorozu),
        // consome dali.
        $chave_saldo = $normalizado;
        if (($saldo_bipado[$chave_saldo] ?? 0) === 0 && $equivalente !== null && ($saldo_bipado[$equivalente] ?? 0) > 0) {
            $chave_saldo = $equivalente;
        }

        $esperado = (int)$item['quantidade_esperada'];
        $disponivel = $saldo_bipado[$chave_saldo] ?? 0;
        $usado = min($disponivel, $esperado);
        $saldo_bipado[$chave_saldo] = $disponivel - $usado;

        $progresso[] = [
            'part_number' => $item['part_number'],
            'esperado' => $esperado,
            'bipado' => $usado,
            'completo' => $usado >= $esperado,
        ];
    }

    return $progresso;
}

// Indica se um lote está pronto para avançar para a confirmação dos dados de
// expedição: lotes sem itens esperados (fluxo manual) sempre estão prontos;
// lotes vindos de EDI só quando toda linha de lote_itens_esperados tiver
// bipagem suficiente (ver progresso_itens_esperados_lote()).
function lote_esperado_completo($lote_id) {
    $progresso = progresso_itens_esperados_lote($lote_id);
    foreach ($progresso as $item) {
        if (!$item['completo']) {
            return false;
        }
    }
    return true;
}

// Adiciona bipagens (validações LIBERADAS e ainda sem lote) a um lote já
// existente, desde que o lote não esteja assinado (finalizado/travado).
// Retorna true em caso de sucesso, ou uma string com o erro.
// $detalhe (opcional, por referência): ['solicitadas' => n, 'gravadas' => n,
// 'indisponivel' => bool]. 'gravadas' é o rowCount real do UPDATE (pode ser
// menor que o enviado se outro usuário já tomou alguma bipagem); 'indisponivel'
// é true quando NENHUMA das enviadas estava mais livre.
function adicionar_bipagens_lote($lote_id, array $ids, $usuario, &$detalhe = null) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ids = array_filter($ids, function ($id) { return $id > 0; });
    $detalhe = ['solicitadas' => count($ids), 'gravadas' => 0, 'indisponivel' => false];

    if (empty($ids)) {
        return "Nenhuma bipagem selecionada.";
    }

    $lote = buscar_lote($lote_id);
    if ($lote === null) {
        return "Lote não encontrado.";
    }
    $pos_assinatura = $lote['status'] === 'finalizado';
    if ($pos_assinatura && !usuario_e_admin()) {
        return "Este lote já foi finalizado e não pode mais ser alterado.";
    }
    if ($lote['caminhao_id'] !== null && ($motivo_fila = motivo_fila_qr_bloqueada((int)$lote['caminhao_id'])) !== null) {
        return $motivo_fila;
    }

    $conn = get_auth_conn();
    $ids = array_values($ids);

    // Se o lote veio de XML/EDI (tem itens esperados cadastrados), não deixa
    // vincular bipagem de part number que não faz parte do que foi cadastrado -
    // casando por normalização e pelo mapa de equivalência Renault<->Yorozu.
    $stmt_esp = $conn->prepare("SELECT part_number FROM lote_itens_esperados WHERE lote_id = ?");
    $stmt_esp->execute([$lote_id]);
    $pns_esperados = $stmt_esp->fetchAll(PDO::FETCH_COLUMN);

    if (!empty($pns_esperados)) {
        $mapa_equivalencia = carregar_mapa_equivalencia();
        $esperados_norm = [];
        foreach ($pns_esperados as $pn_esp) {
            $n = normalizar_part_number_comparacao($pn_esp);
            $esperados_norm[$n] = true;
            if (isset($mapa_equivalencia[$n])) {
                $esperados_norm[$mapa_equivalencia[$n]] = true;
            }
        }

        $ph_sel = implode(',', array_fill(0, count($ids), '?'));
        $stmt_sel = $conn->prepare("SELECT part_number1, part_number2 FROM validacoes WHERE id IN ($ph_sel)");
        $stmt_sel->execute($ids);
        $fora = [];
        foreach ($stmt_sel->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $n1 = normalizar_part_number_comparacao($b['part_number1']);
            $n2 = normalizar_part_number_comparacao($b['part_number2']);
            if (!isset($esperados_norm[$n1]) && !isset($esperados_norm[$n2])) {
                $fora[] = $b['part_number1'];
            }
        }
        if (!empty($fora)) {
            return "Estas bipagens não fazem parte dos itens cadastrados neste lote (NF-e/XML): " . implode(', ', array_unique($fora)) . ".";
        }

        // Não deixa passar da quantidade pedida: por part number (equivalentes
        // Renault<->Yorozu contam como o mesmo), o que já está no lote + o que
        // está sendo adicionado não pode exceder o total esperado.
        $canon = function ($codigo) use ($mapa_equivalencia) {
            $n = normalizar_part_number_comparacao($codigo);
            if ($n === '') { return ''; }
            return isset($mapa_equivalencia[$n]) ? min($n, $mapa_equivalencia[$n]) : $n;
        };
        $esperado_por = [];
        $rotulo_por = [];
        $stmt_q = $conn->prepare("SELECT part_number, quantidade_esperada FROM lote_itens_esperados WHERE lote_id = ?");
        $stmt_q->execute([$lote_id]);
        foreach ($stmt_q->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $c = $canon($it['part_number']);
            $esperado_por[$c] = ($esperado_por[$c] ?? 0) + (int)$it['quantidade_esperada'];
            $rotulo_por[$c] = $rotulo_por[$c] ?? $it['part_number'];
        }
        $classificar = function ($b) use ($canon, $esperado_por) {
            foreach ([$b['part_number1'], $b['part_number2']] as $cod) {
                $c = $canon($cod);
                if ($c !== '' && isset($esperado_por[$c])) { return $c; }
            }
            return null;
        };

        $qtd_por = [];
        $stmt_ja = $conn->prepare("SELECT part_number1, part_number2 FROM validacoes WHERE lote_nome = ? AND resultado = 'LIBERADO'");
        $stmt_ja->execute([$lote['nome']]);
        foreach ($stmt_ja->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $c = $classificar($b);
            if ($c !== null) { $qtd_por[$c] = ($qtd_por[$c] ?? 0) + 1; }
        }
        $stmt_novas = $conn->prepare("SELECT part_number1, part_number2 FROM validacoes WHERE id IN ($ph_sel) AND lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1");
        $stmt_novas->execute($ids);
        foreach ($stmt_novas->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $c = $classificar($b);
            if ($c !== null) { $qtd_por[$c] = ($qtd_por[$c] ?? 0) + 1; }
        }
        $excedeu = [];
        foreach ($qtd_por as $c => $qtd) {
            if ($qtd > $esperado_por[$c]) {
                $excedeu[] = $rotulo_por[$c] . " (pedido {$esperado_por[$c]}, ficaria com $qtd)";
            }
        }
        if (!empty($excedeu)) {
            return "Quantidade maior que a pedida neste lote: " . implode('; ', $excedeu) . ".";
        }
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("UPDATE validacoes SET lote_nome = ? WHERE id IN ($placeholders) AND lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1");
    $stmt->execute(array_merge([$lote['nome']], $ids));

    $qtd = $stmt->rowCount();
    if ($qtd === 0) {
        $detalhe['indisponivel'] = true;
        return "Nenhuma das bipagens selecionadas estava disponível (pode já ter sido movida por outro usuário).";
    }
    $detalhe['gravadas'] = $qtd;

    registrar_movimentacao_lote($lote_id, $pos_assinatura ? 'bipagem_adicionada_admin' : 'bipagem_adicionada', $usuario);
    log_message('info', "Usuário '$usuario' adicionou $qtd bipagem(ns) (ids: " . implode(',', $ids) . ") ao lote '{$lote['nome']}'" . ($pos_assinatura ? ' [lote já finalizado - edição admin]' : ''));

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
    $pos_assinatura = $lote['status'] === 'finalizado';
    if ($pos_assinatura && !usuario_e_admin()) {
        return "Este lote já foi finalizado e não pode mais ser alterado.";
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
    log_message('info', "Usuário '$usuario' removeu a bipagem #$validacao_id ({$bipagem['part_number1']} / {$bipagem['part_number2']}) do lote '{$lote['nome']}'" . ($pos_assinatura ? ' [lote já finalizado - edição admin]' : ''));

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
// assinatura do motorista) - uma vez 'finalizado' (assinatura do líder), o
// lote está travado e nem chega a esta função (ver confirmar_lote.php).
// Retorna true em caso de sucesso, ou uma string com o erro.
function confirmar_dados_lote($lote_id, $usuario, $placa, $motorista, $data_expedicao, $numero_nota, $volume) {
    // Lote vindo de pedido EDI (ver criar_lote_a_partir_de_itens_esperados()):
    // só libera a confirmação depois que a bipagem cobrir a quantidade pedida
    // de cada part number - checagem no servidor, além da tela em
    // confirmar_lote.php, contra reenvio manual do formulário.
    if (!lote_esperado_completo($lote_id)) {
        return "Este lote ainda tem itens do pedido sem bipagem suficiente. Complete a bipagem antes de confirmar os dados de expedição.";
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
// Edita os dados de expedição (placa, motorista, data, nota, volume) de um
// lote JÁ ASSINADO/FINALIZADO - só admin pode chamar (checagem reforçada aqui, além do
// exigir_admin() em confirmar_lote.php), para corrigir erro de digitação
// depois que o motorista (ou o líder) já assinou, sem desfazer a assinatura.
// Diferente de confirmar_dados_lote(), não mexe no status do lote (continua
// 'assinado' ou 'finalizado') nem exige que esteja em 'criado'/'aguardando_assinatura'.
// Retorna true em caso de sucesso, ou uma string com o erro.
function editar_dados_lote_admin($lote_id, $usuario, $placa, $motorista, $data_expedicao, $numero_nota, $volume) {
    if (!usuario_e_admin()) {
        return "Apenas administradores podem editar um lote já assinado/finalizado.";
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
        WHERE id = ? AND status IN ('assinado', 'finalizado')
    ");
    $stmt->execute([$placa, $motorista, $data_expedicao, $numero_nota, $volume, $lote_id]);

    if ($stmt->rowCount() === 0) {
        return "Este lote não está assinado/finalizado (use a confirmação normal) ou não foi encontrado.";
    }

    registrar_movimentacao_lote($lote_id, 'editado_admin', $usuario);
    log_message('info', "Admin '$usuario' editou os dados de expedição do lote #$lote_id já assinado/finalizado.");

    return true;
}

        return "Este lote não está mais aguardando confirmação (pode já ter sido assinado ou processado por outro usuário).";
    }

    registrar_movimentacao_lote($lote_id, 'confirmado', $usuario);

    return true;
}

// Confirma (ou edita) os dados de expedição de TODOS os lotes de um caminhão
// de uma vez - placa/motorista/data de expedição são do caminhão (a carga
// física), não de cada nota, então são digitados uma única vez aqui em vez
// de repetidos em confirmar_dados_lote() por lote. Volume continua por nota
// ($volumes_por_lote[$lote_id]), já que cada nota pode carregar uma
// quantidade diferente.
//
// Se qualquer lote do caminhão ainda não tiver a bipagem completa (pedido
// EDI/XML - ver lote_esperado_completo()), NENHUM lote é confirmado: melhor
// barrar tudo de uma vez do que deixar o caminhão parcialmente confirmado,
// o que confundiria o operador na tela de assinatura. Retorna true em caso
// de sucesso, ou uma string com o erro (incluindo a lista de notas
// pendentes, se for esse o motivo).
function confirmar_dados_caminhao($caminhao_id, $usuario, $placa, $motorista, $data_expedicao, array $volumes_por_lote) {
    $placa = trim($placa);
    $motorista = trim($motorista);
    $data_expedicao = trim($data_expedicao);

    if ($placa === '' || $motorista === '' || $data_expedicao === '') {
        return "Preencha placa, motorista e data de expedição.";
    }

    $lotes = listar_lotes_do_caminhao($caminhao_id);
    if (empty($lotes)) {
        return "Caminhão sem nenhum lote vinculado.";
    }

    $notas_pendentes = [];
    foreach ($lotes as $lote) {
        if (!lote_esperado_completo($lote['id'])) {
            $notas_pendentes[] = titulo_lote($lote);
        }
    }
    if (!empty($notas_pendentes)) {
        return "Ainda falta bipagem suficiente nestas notas: " . implode(', ', $notas_pendentes) . ". Complete a bipagem de todas antes de confirmar o caminhão.";
    }

    $conn = get_auth_conn();
    $confirmado_em = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("
        UPDATE caminhoes
        SET placa = ?, motorista = ?, data_expedicao = ?, confirmado_por = ?, confirmado_em = ?
        WHERE id = ?
    ");
    $stmt->execute([$placa, $motorista, $data_expedicao, $usuario, $confirmado_em, $caminhao_id]);

    // Cada lote é confirmado individualmente reaproveitando confirmar_dados_lote()
    // (mesma checagem de nota duplicada, mesmo registro de movimentação) - sem
    // envolver tudo numa única transação: se um lote falhar no meio do loop
    // (ex.: outro usuário mexeu nele nesse instante), esta tela é reeditável e
    // pode ser reenviada, então uma falha parcial é recuperável, não catastrófica.
    $erros = [];
    foreach ($lotes as $lote) {
        $volume = trim((string)($volumes_por_lote[$lote['id']] ?? ''));
        $resultado = confirmar_dados_lote($lote['id'], $usuario, $placa, $motorista, $data_expedicao, $lote['numero_nota'], $volume);
        if ($resultado !== true) {
            $erros[] = titulo_lote($lote) . ': ' . $resultado;
        }
    }

    if (!empty($erros)) {
        return "Caminhão atualizado, mas houve erro em algumas notas: " . implode(' | ', $erros);
    }

    return true;
}

// Registra a assinatura do motorista. Não trava mais o lote sozinha - falta
// ainda a assinatura do líder (ver assinar_lote_lider() abaixo) para
// finalizar de verdade, deixando uma janela para corrigir uma bipagem entre
// as duas assinaturas caso o líder note algum problema antes de contra-
// assinar. Retorna true em caso de sucesso, ou uma string com o erro.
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

// Registra a assinatura do LÍDER (usuário já logado no sistema, diferente do
// motorista que não tem login - por isso não precisa de um campo de nome
// separado, o próprio usuário logado já identifica quem assinou em
// 'finalizado_por'), finalizando e travando o lote de vez. Exige que o
// motorista já tenha assinado (status 'assinado'). Se o lote pertencer a um
// caminhão (ver criar_caminhao()), confere também se esse era o último lote
// pendente do caminhão - se sim, marca o caminhão como 'completo'.
// Retorna true em caso de sucesso, ou uma string com o erro.
function assinar_lote_lider($lote_id, $usuario_lider, $imagem_base64) {
    if (trim((string)$imagem_base64) === '') {
        return "Assinatura não capturada. Desenhe a assinatura antes de confirmar.";
    }

    $conn = get_auth_conn();
    $finalizado_em = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("
        UPDATE lotes
        SET status = 'finalizado', lider_assinatura_imagem = ?, finalizado_por = ?, finalizado_em = ?
        WHERE id = ? AND status = 'assinado'
    ");
    $stmt->execute([$imagem_base64, $usuario_lider, $finalizado_em, $lote_id]);

    if ($stmt->rowCount() === 0) {
        return "Este lote não está mais aguardando assinatura do líder (pode já ter sido finalizado, ou ainda não foi assinado pelo motorista).";
    }

    registrar_movimentacao_lote($lote_id, 'finalizado', $usuario_lider);

    $lote = buscar_lote($lote_id);
    if ($lote !== null && $lote['caminhao_id'] !== null) {
        atualizar_status_caminhao_se_pronto((int)$lote['caminhao_id']);
    }

    return true;
}

// Assina de uma vez TODOS os lotes (notas) de um caminhão com uma única
// assinatura do motorista - o motorista assina uma vez só, e a mesma imagem
// vale para cada nota do caminhão. Exige que todos os lotes estejam
// 'aguardando_assinatura'; é tudo ou nada (transação), para não deixar o
// caminhão com metade das notas assinadas. Reaproveita assinar_lote() por
// lote (mesma checagem de status e mesmo registro de movimentação).
// Retorna true em caso de sucesso, ou uma string com o erro.
function assinar_caminhao($caminhao_id, $usuario, $imagem_base64) {
    $caminhao = buscar_caminhao($caminhao_id);
    if ($caminhao === null) {
        return "Caminhão não encontrado.";
    }
    $lotes = listar_lotes_do_caminhao($caminhao_id);
    if (empty($lotes)) {
        return "Caminhão sem nenhum lote vinculado.";
    }
    foreach ($lotes as $lote) {
        if ($lote['status'] !== 'aguardando_assinatura') {
            return "A nota " . titulo_lote($lote) . " não está aguardando assinatura (pode já ter sido assinada, ou ainda não foi confirmada).";
        }
    }

    $conn = get_auth_conn();
    $conn->beginTransaction();
    foreach ($lotes as $lote) {
        $resultado = assinar_lote($lote['id'], $usuario, $caminhao['motorista'], $imagem_base64);
        if ($resultado !== true) {
            $conn->rollBack();
            return $resultado;
        }
    }
    $conn->commit();
    log_message('info', "Caminhão #$caminhao_id: " . count($lotes) . " nota(s) assinada(s) pelo motorista com uma única assinatura (usuário '$usuario')");

    return true;
}

// Mesma ideia de assinar_caminhao(), para a assinatura do LÍDER: uma única
// assinatura finaliza todas as notas do caminhão. Exige todos os lotes
// 'assinado' (pelo motorista); tudo ou nada.
function assinar_caminhao_lider($caminhao_id, $usuario_lider, $imagem_base64) {
    $lotes = listar_lotes_do_caminhao($caminhao_id);
    if (empty($lotes)) {
        return "Caminhão sem nenhum lote vinculado.";
    }
    foreach ($lotes as $lote) {
        if ($lote['status'] !== 'assinado') {
            return "A nota " . titulo_lote($lote) . " não está aguardando a assinatura do líder (ainda não assinada pelo motorista, ou já finalizada).";
        }
    }

    $conn = get_auth_conn();
    $conn->beginTransaction();
    foreach ($lotes as $lote) {
        $resultado = assinar_lote_lider($lote['id'], $usuario_lider, $imagem_base64);
        if ($resultado !== true) {
            $conn->rollBack();
            return $resultado;
        }
    }
    $conn->commit();
    log_message('info', "Caminhão #$caminhao_id: " . count($lotes) . " nota(s) finalizada(s) pelo líder '$usuario_lider' com uma única assinatura");

    return true;
}

// Exclui um lote ainda não finalizado (não concluído). As bipagens que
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
    if ($lote['status'] === 'finalizado') {
        return "Este lote já foi finalizado (concluído) e não pode mais ser excluído.";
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
        case 'finalizado': return ['Finalizado', 'bg-dark'];
        default: return ['Criado', 'bg-secondary'];
    }
}

// Rótulo (texto + classe de badge) exibido para cada ação da linha do tempo
// de movimentações de um lote (ver registrar_movimentacao_lote()).
function rotulo_acao_movimentacao($acao) {
    switch ($acao) {
        case 'confirmado': return ['Dados de expedição confirmados', 'bg-primary'];
        case 'editado_admin': return ['Dados editados por admin (pós-assinatura)', 'bg-dark'];
        case 'bipagem_adicionada_admin': return ['Bipagem(ns) adicionada(s) por admin (pós-assinatura)', 'bg-dark'];
        case 'bipagem_removida_admin': return ['Bipagem removida por admin (pós-assinatura)', 'bg-dark'];
        case 'assinado': return ['Assinado pelo motorista', 'bg-success'];
        case 'finalizado': return ['Assinado pelo líder (finalizado)', 'bg-dark'];
        case 'bipagem_adicionada': return ['Bipagem(ns) adicionada(s)', 'bg-info'];
        case 'bipagem_removida': return ['Bipagem removida', 'bg-warning text-dark'];
        default: return ['Lote criado', 'bg-secondary'];
    }
}

// Lotes que podem ser escolhidos como contexto na tela de bipagem
// (Expedicao.php, bipagem guiada por lote): só faz sentido oferecer lotes
// ainda 'criado' (não travados) e que tenham uma lista de itens esperados
// (origem EDI/XML) - sem essa lista não há o que exibir como picking list
// nem saldo pra decidir o vínculo automático (ver
// saldo_disponivel_pn_no_lote()), então lotes manuais ficam de fora.
function listar_lotes_elegiveis_bipagem() {
    $conn = get_auth_conn();
    return $conn->query("
        SELECT l.* FROM lotes l
        WHERE l.status = 'criado'
          AND EXISTS (SELECT 1 FROM lote_itens_esperados WHERE lote_id = l.id)
        ORDER BY l.criado_em DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

// Quanto ainda falta vincular de um Part Number específico dentro de um
// lote - versão agregada (soma todas as linhas de lote_itens_esperados que
// casam com esse PN, direto ou por equivalência Renault<->Yorozu) usada
// pela bipagem guiada por lote (ver Expedicao.php) para decidir, no
// momento do INSERT, se uma bipagem cabe no saldo do lote selecionado ou
// se deve cair na pool. Diferente de progresso_itens_esperados_lote()
// (que distribui o saldo linha a linha, preservando a ordem original só
// para exibição), aqui só o total importa - por isso não reaproveita
// aquela função, e sim uma soma direta mais simples e mais barata de
// rodar a cada bipagem.
//
// Aceita uma conexão opcional (usada por Expedicao.php para rodar dentro
// da MESMA transação/conexão do INSERT da bipagem - essencial para a
// checagem ser atômica contra bipagens concorrentes, ver comentário em
// Expedicao.php). Sem isso, cai na conexão padrão de auth.php.
//
// Retorna negativo se o Part Number não é esperado neste lote (nenhuma
// linha bate - esperado_total fica 0, então qualquer vínculo já vinculado
// force o resultado abaixo de zero) ou se já foi vinculada bipagem além do
// esperado (uso esperado: quem chama decide desfazer o vínculo nesse caso).
// IMPORTANTE: não retorna 0 antecipadamente quando esperado_total é 0 -
// isso seria ambíguo com "esperado exatamente preenchido" (saldo 0, que
// também deve contar como "não cabe mais nenhuma"), então os dois casos
// (não esperado / já completo) precisam cair no mesmo resultado negativo
// aqui, e é isso que a subtração faz sozinha ao contar a própria bipagem
// recém-inserida em $vinculadas_total.
function saldo_disponivel_pn_no_lote($lote_id, $part_number, $conn = null) {
    $conn = $conn ?? get_auth_conn();

    $normalizado = normalizar_part_number_comparacao($part_number);
    $mapa_equivalencia = carregar_mapa_equivalencia();
    $equivalente = $mapa_equivalencia[$normalizado] ?? null;

    $stmt_esperados = $conn->prepare("SELECT part_number, quantidade_esperada FROM lote_itens_esperados WHERE lote_id = ?");
    $stmt_esperados->execute([$lote_id]);
    $esperado_total = 0;
    foreach ($stmt_esperados->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $normalizado_item = normalizar_part_number_comparacao($item['part_number']);
        if ($normalizado_item === $normalizado || $normalizado_item === $equivalente) {
            $esperado_total += (int)$item['quantidade_esperada'];
        }
    }

    $lote = buscar_lote($lote_id);
    if ($lote === null) {
        return -1;
    }

    $stmt_vinculadas = $conn->prepare("SELECT part_number1 FROM validacoes WHERE lote_nome = ? AND resultado = 'LIBERADO'");
    $stmt_vinculadas->execute([$lote['nome']]);
    $vinculadas_total = 0;
    foreach ($stmt_vinculadas->fetchAll(PDO::FETCH_COLUMN) as $codigo) {
        $normalizado_codigo = normalizar_part_number_comparacao($codigo);
        if ($normalizado_codigo === $normalizado || $normalizado_codigo === $equivalente) {
            $vinculadas_total++;
        }
    }

    return $esperado_total - $vinculadas_total;
}

// Busca um lote pelo id. Retorna array associativo ou null se não existir.
function buscar_lote($lote_id) {
    $conn = get_auth_conn();
    $stmt = $conn->prepare("SELECT * FROM lotes WHERE id = ?");
    $stmt->execute([$lote_id]);
    $lote = $stmt->fetch(PDO::FETCH_ASSOC);
    return $lote !== false ? $lote : null;
}
