<?php
// Notas: pesquisa nota por nota (NF-e importadas / lotes com itens esperados).
//  - Lista com filtros (nº da nota, part number, lote, placa, destinatário, cliente,
//    status, situação da bipagem) e paginação.
//  - ?id=<lote_id> abre o detalhe de uma nota: dados da NF-e, itens pedidos x bipados
//    e as bipagens vinculadas.
// Somente leitura - não altera nada. Acesso: líder ou admin.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
require_once __DIR__ . '/codigos_equivalencia.php';
require_once __DIR__ . '/parts_yorozu.php';
exigir_lider();

$conn = get_auth_conn();

function nt_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }

// Dois modelos convivem no banco:
//  - NF-e / EDI: lote criado a partir da nota (tem itens esperados) -> mostra pedido x bipado;
//  - ANTIGO (manual): lote montado so com bipagens, e o n. da nota digitado na confirmacao
//    (sem itens esperados, sem dados da NF-e) -> mostra o que foi bipado, sem "esperado".
// Todo lote e uma "nota"; o modelo e so informado na tela.

// Resumo esperado x bipado de um lote (usa a mesma regra de casamento do restante do sistema,
// inclusive PN truncado / equivalência Renault<->Yorozu).
function nt_resumo_progresso($lote_id) {
    $itens = progresso_itens_esperados_lote($lote_id);
    $esp = 0; $bip = 0;
    foreach ($itens as $it) { $esp += (int)$it['esperado']; $bip += (int)$it['bipado']; }
    return ['itens' => $itens, 'esperado' => $esp, 'bipado' => $bip, 'completo' => !empty($itens) && $bip >= $esp];
}

// =========================================================== DETALHE
$id_detalhe = (int)($_GET['id'] ?? 0);
if ($id_detalhe > 0) {
    $stmt = $conn->prepare("SELECT l.*, d.*, l.id AS lote_id, c.status AS cam_status, c.placa AS cam_placa, c.motorista AS cam_motorista
                            FROM lotes l
                            LEFT JOIN lote_dados_nfe d ON d.lote_id = l.id
                            LEFT JOIN caminhoes c ON c.id = l.caminhao_id
                            WHERE l.id = ?");
    $stmt->execute([$id_detalhe]);
    $nota = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$nota) {
        header('Location: notas_busca.php');
        exit;
    }
    $prog = nt_resumo_progresso($id_detalhe);
    $modelo_antigo = empty($prog['itens']);
    $stmt_b = $conn->prepare("SELECT id, part_number1, part_number2, usuario, data, hora, etiqueta_producao FROM validacoes WHERE lote_nome = ? AND resultado = 'LIBERADO' ORDER BY id");
    $stmt_b->execute([$nota['nome']]);
    $bipagens = $stmt_b->fetchAll(PDO::FETCH_ASSOC);
    list($rotulo_status, $classe_status) = rotulo_status_lote($nota['status']);
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nota <?php echo nt_h($nota['numero_nota'] ?: $nota['nome']); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color:#f8f9fa; font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif; }
        .header { background-color:#2c3e50; color:#fff; padding:20px 0; margin-bottom:30px; }
        .header .container { flex-wrap:wrap; row-gap:10px; }
        .card { border:none; border-radius:10px; box-shadow:0 2px 10px rgba(0,0,0,.1); }
        dt { font-size:.75rem; text-transform:uppercase; color:#6c757d; }
        dd { margin-bottom:.75rem; }
        .mono { font-family:'Courier New',monospace; }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-file-invoice"></i> Nota <?php echo nt_h($nota['numero_nota'] ?: '(sem número)'); ?></h1>
                <div style="color:#bdc3c7;">Lote <?php echo nt_h($nota['nome']); ?></div>
            </div>
            <div>
                <a href="notas_busca.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Notas</a>
                <a href="dashboard.php" class="btn btn-outline-light"><i class="fas fa-chart-bar"></i> Dashboard</a>
            </div>
        </div>
    </div>

    <div class="container pb-5">
        <div class="row g-3 mb-3">
            <div class="col-lg-6">
                <div class="card h-100"><div class="card-body">
                    <h2 class="h6 mb-3">Dados da nota</h2>
                    <dl class="row mb-0">
                        <dt class="col-5">Nº da nota</dt><dd class="col-7"><?php echo nt_h($nota['numero_nota'] ?: '-'); ?></dd>
                        <dt class="col-5">Status do lote</dt><dd class="col-7"><span class="badge <?php echo $classe_status; ?>"><?php echo nt_h($rotulo_status); ?></span></dd>
                        <dt class="col-5">Cliente</dt><dd class="col-7"><?php echo nt_h($nota['cliente'] ?: '-'); ?></dd>
                        <dt class="col-5">Destinatário</dt><dd class="col-7"><?php echo nt_h($nota['destinatario'] ?: '-'); ?><?php echo !empty($nota['cidade_destinatario']) ? ' · ' . nt_h($nota['cidade_destinatario']) : ''; ?></dd>
                        <dt class="col-5">Janela</dt><dd class="col-7"><?php echo ($nota['janela_numero'] ?? '') !== '' ? nt_h($nota['janela_numero'] . ' janela ' . $nota['janela_data']) : '-'; ?></dd>
                        <dt class="col-5">Emitida em</dt><dd class="col-7"><?php echo nt_h($nota['emitida_em'] ?: '-'); ?></dd>
                        <dt class="col-5">Transportadora</dt><dd class="col-7"><?php echo nt_h($nota['transportadora'] ?: '-'); ?></dd>
                        <dt class="col-5">Valor da NF</dt><dd class="col-7"><?php echo nt_h($nota['valor_nf'] ?: '-'); ?></dd>
                        <dt class="col-5">Chave de acesso</dt><dd class="col-7 mono small" style="word-break:break-all;"><?php echo nt_h($nota['chave_acesso'] ?: '-'); ?></dd>
                    </dl>
                </div></div>
            </div>
            <div class="col-lg-6">
                <div class="card h-100"><div class="card-body">
                    <h2 class="h6 mb-3">Carregamento / expedição</h2>
                    <dl class="row mb-0">
                        <dt class="col-5">Caminhão</dt>
                        <dd class="col-7"><?php echo $nota['caminhao_id'] ? '#' . (int)$nota['caminhao_id'] . ' (' . nt_h($nota['cam_status']) . ')' : '-'; ?></dd>
                        <dt class="col-5">Placa</dt><dd class="col-7"><?php echo nt_h($nota['placa'] ?: ($nota['cam_placa'] ?: '-')); ?></dd>
                        <dt class="col-5">Motorista</dt><dd class="col-7"><?php echo nt_h($nota['motorista'] ?: ($nota['cam_motorista'] ?: '-')); ?></dd>
                        <dt class="col-5">Data da expedição</dt><dd class="col-7"><?php echo nt_h($nota['data_expedicao'] ?: '-'); ?></dd>
                        <dt class="col-5">Volume</dt><dd class="col-7"><?php echo nt_h($nota['volume'] ?: '-'); ?></dd>
                        <dt class="col-5">Criado por</dt><dd class="col-7"><?php echo nt_h($nota['usuario']); ?> em <?php echo nt_h($nota['criado_em']); ?></dd>
                        <dt class="col-5">Finalizado</dt><dd class="col-7"><?php echo !empty($nota['finalizado_em']) ? nt_h($nota['finalizado_em'] . ' por ' . $nota['finalizado_por']) : '-'; ?></dd>
                        <?php if (!empty($nota['assinado_em'])): ?>
                        <dt class="col-5">Assinado</dt><dd class="col-7"><?php echo nt_h($nota['assinado_em'] . ($nota['assinado_por'] ? ' por ' . $nota['assinado_por'] : '') . ($nota['assinatura_nome'] ? ' (' . $nota['assinatura_nome'] . ')' : '')); ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($nota['confirmado_em'])): ?>
                        <dt class="col-5">Dados confirmados</dt><dd class="col-7"><?php echo nt_h($nota['confirmado_em'] . ($nota['confirmado_por'] ? ' por ' . $nota['confirmado_por'] : '')); ?></dd>
                        <?php endif; ?>
                    </dl>
                    <?php if ($nota['status'] !== 'finalizado'): ?>
                    <a href="lote_bipagens.php?id=<?php echo (int)$id_detalhe; ?>" class="btn btn-sm btn-outline-primary mt-2"><i class="fas fa-pen-to-square"></i> Bipagens do lote</a>
                    <?php endif; ?>
                </div></div>
            </div>
        </div>

        <div class="card mb-3"><div class="card-body">
            <h2 class="h6 mb-3">Itens da nota
                <?php if ($modelo_antigo): ?>
                <span class="badge bg-secondary ms-2">Modelo antigo</span>
                <span class="badge bg-light text-dark border ms-1"><?php echo count($bipagens); ?> bipadas</span>
                <?php else: ?>
                <span class="badge <?php echo $prog['completo'] ? 'bg-success' : 'bg-warning text-dark'; ?> ms-2"><?php echo $prog['bipado']; ?>/<?php echo $prog['esperado']; ?> bipadas</span>
                <?php endif; ?>
            </h2>
            <?php if ($modelo_antigo): ?>
                <?php
                // Sem itens esperados: resume as bipagens por part number (e cliente identificado).
                $resumo_antigo = [];
                foreach ($bipagens as $b) {
                    $k = $b['part_number1'];
                    if (!isset($resumo_antigo[$k])) {
                        $resumo_antigo[$k] = ['qtd' => 0, 'cliente' => cliente_da_bipagem($b['part_number1'], $b['part_number2'])];
                    }
                    $resumo_antigo[$k]['qtd']++;
                }
                ksort($resumo_antigo);
                ?>
                <div class="text-muted small mb-2">Nota criada no modelo antigo (sem NF-e): não há quantidade pedida para comparar, só o que foi bipado.</div>
                <?php if (!empty($resumo_antigo)): ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped align-middle mb-0">
                        <thead><tr><th>Part number</th><th>Cliente</th><th class="text-center">Bipadas</th></tr></thead>
                        <tbody>
                        <?php foreach ($resumo_antigo as $pn => $r): ?>
                            <tr><td class="mono"><?php echo nt_h($pn); ?></td><td><?php echo nt_h($r['cliente'] ?: '-'); ?></td><td class="text-center"><?php echo (int)$r['qtd']; ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle mb-0">
                    <thead><tr><th>Part number</th><th class="text-center">Pedido</th><th class="text-center">Bipado</th><th>Situação</th></tr></thead>
                    <tbody>
                    <?php foreach ($prog['itens'] as $it): ?>
                        <tr>
                            <td class="mono"><?php echo nt_h($it['part_number']); ?></td>
                            <td class="text-center"><?php echo (int)$it['esperado']; ?></td>
                            <td class="text-center"><?php echo (int)$it['bipado']; ?></td>
                            <td><?php echo $it['completo'] ? '<span class="badge bg-success">Completo</span>' : '<span class="badge bg-warning text-dark">Faltam ' . ((int)$it['esperado'] - (int)$it['bipado']) . '</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div></div>

        <div class="card"><div class="card-body">
            <h2 class="h6 mb-3">Bipagens vinculadas <span class="badge bg-light text-dark border ms-1"><?php echo count($bipagens); ?></span></h2>
            <?php if (empty($bipagens)): ?>
                <div class="text-muted">Nenhuma bipagem vinculada a esta nota ainda.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle mb-0">
                    <thead><tr><th>#</th><th>PN produção</th><th>PN expedição</th><th>Etiqueta de produção</th><th>Usuário</th><th>Data / hora</th></tr></thead>
                    <tbody>
                    <?php foreach ($bipagens as $b): ?>
                        <tr>
                            <td><?php echo (int)$b['id']; ?></td>
                            <td class="mono"><?php echo nt_h($b['part_number1']); ?></td>
                            <td class="mono"><?php echo nt_h($b['part_number2']); ?></td>
                            <td class="mono small"><?php echo nt_h($b['etiqueta_producao'] ?: '-'); ?></td>
                            <td><?php echo nt_h($b['usuario']); ?></td>
                            <td><?php echo nt_h($b['data'] . ' ' . $b['hora']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div></div>
    </div>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
<?php
    exit;
}

// =========================================================== LISTA
$busca = trim($_GET['q'] ?? '');
$filtro_status = $_GET['status'] ?? '';
if (!in_array($filtro_status, ['criado', 'aguardando_assinatura', 'assinado', 'finalizado'], true)) { $filtro_status = ''; }
$filtro_cliente = trim($_GET['cliente'] ?? '');
$filtro_situacao = $_GET['situacao'] ?? '';
if (!in_array($filtro_situacao, ['completa', 'incompleta'], true)) { $filtro_situacao = ''; }
$filtro_modelo = $_GET['modelo'] ?? '';
if (!in_array($filtro_modelo, ['nfe', 'antigo'], true)) { $filtro_modelo = ''; }

$TEM_ITENS = "EXISTS (SELECT 1 FROM lote_itens_esperados i WHERE i.lote_id = l.id)";
$cond = ['1=1'];
$params = [];
if ($busca !== '') {
    // Busca livre: nº da nota, chave, lote, placa, destinatário, ou part number (ignorando
    // espaços - "50200T14 M010M1" acha digitando "50200T14M010M1" e vice-versa). Vale para os
    // dois modelos: itens da NF-e e, no modelo antigo, os part numbers bipados no lote.
    $like = '%' . $busca . '%';
    $like_sem_espaco = '%' . str_replace(' ', '', $busca) . '%';
    $cond[] = "(l.numero_nota LIKE ? OR l.nome LIKE ? OR l.titulo LIKE ? OR l.placa LIKE ? OR l.motorista LIKE ?
               OR d.chave_acesso LIKE ? OR d.destinatario LIKE ?
               OR EXISTS (SELECT 1 FROM lote_itens_esperados i WHERE i.lote_id = l.id
                          AND (i.delivery_note_no LIKE ? OR REPLACE(i.part_number, ' ', '') LIKE ?))
               OR EXISTS (SELECT 1 FROM validacoes v WHERE v.lote_nome = l.nome
                          AND (REPLACE(v.part_number1, ' ', '') LIKE ? OR REPLACE(v.part_number2, ' ', '') LIKE ?)))";
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like_sem_espaco, $like_sem_espaco, $like_sem_espaco);
}
if ($filtro_status !== '') { $cond[] = 'l.status = ?'; $params[] = $filtro_status; }
if ($filtro_modelo === 'nfe') { $cond[] = $TEM_ITENS; }
if ($filtro_modelo === 'antigo') { $cond[] = "NOT $TEM_ITENS"; }

$sql = "SELECT l.id, l.nome, l.titulo, l.status, l.numero_nota, l.caminhao_id, l.criado_em, l.placa, l.motorista, l.data_expedicao,
               d.cliente, d.destinatario, d.janela_numero, d.janela_data,
               $TEM_ITENS AS tem_itens
        FROM lotes l LEFT JOIN lote_dados_nfe d ON d.lote_id = l.id
        WHERE " . implode(' AND ', $cond) . " ORDER BY l.id DESC";
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$todas = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Quantidade bipada por lote (modelo antigo) e cliente identificado pelos part numbers
// bipados (a NF-e já traz o cliente; o modelo antigo não). Uma consulta agregada para tudo.
$qtd_por_lote = $conn->query("SELECT lote_nome, COUNT(*) FROM validacoes WHERE lote_nome IS NOT NULL AND resultado = 'LIBERADO' GROUP BY lote_nome")->fetchAll(PDO::FETCH_KEY_PAIR);
$cliente_por_lote = [];
$precisa_cliente = false;
foreach ($todas as $n) { if (!$n['tem_itens'] && empty($n['cliente'])) { $precisa_cliente = true; break; } }
if ($precisa_cliente) {
    $stmt_c = $conn->query("SELECT lote_nome, part_number1, part_number2 FROM validacoes
                            WHERE lote_nome IS NOT NULL AND resultado = 'LIBERADO'
                            GROUP BY lote_nome, part_number1, part_number2");
    foreach ($stmt_c->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cli = cliente_da_bipagem($r['part_number1'], $r['part_number2']);
        if ($cli !== null) { $cliente_por_lote[$r['lote_nome']][$cli] = true; }
    }
}

$por_id = [];
foreach ($todas as $n) {
    if ($n['tem_itens']) {
        $r = nt_resumo_progresso((int)$n['id']);
        $n['esperado'] = $r['esperado'];
        $n['bipado'] = $r['bipado'];
        $n['completo'] = $r['completo'];
        $n['clientes'] = $n['cliente'] ? [$n['cliente']] : [];
    } else {
        // Modelo antigo: não há quantidade pedida.
        $n['esperado'] = null;
        $n['bipado'] = (int)($qtd_por_lote[$n['nome']] ?? 0);
        $n['completo'] = null;
        $n['clientes'] = !empty($n['cliente']) ? [$n['cliente']] : array_keys($cliente_por_lote[$n['nome']] ?? []);
    }
    if ($filtro_cliente !== '' && !in_array($filtro_cliente, $n['clientes'], true)) { continue; }
    // "Completa/Incompleta" só faz sentido onde existe quantidade pedida (NF-e).
    if ($filtro_situacao === 'completa' && $n['completo'] !== true) { continue; }
    if ($filtro_situacao === 'incompleta' && $n['completo'] !== false) { continue; }
    $por_id[] = $n;
}
$total = count($por_id);
$total_antigo = count(array_filter($por_id, function ($n) { return !$n['tem_itens']; }));
$opcoes_tamanho_pagina = [10, 20, 50, 100];
$pg = paginacao_calcular($total, $opcoes_tamanho_pagina, 20);
$pagina = array_slice($por_id, $pg['offset'], $pg['tamanho_pagina']);

$clientes = $conn->query("SELECT DISTINCT cliente FROM lote_dados_nfe WHERE cliente IS NOT NULL AND cliente <> ''")->fetchAll(PDO::FETCH_COLUMN);
foreach ($cliente_por_lote as $cs_lote) { foreach (array_keys($cs_lote) as $c) { $clientes[] = $c; } }
$clientes = array_values(array_unique($clientes));
sort($clientes);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notas</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color:#f8f9fa; font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif; }
        .header { background-color:#2c3e50; color:#fff; padding:20px 0; margin-bottom:30px; }
        .header .container { flex-wrap:wrap; row-gap:10px; }
        .card { border:none; border-radius:10px; box-shadow:0 2px 10px rgba(0,0,0,.1); }
        .mono { font-family:'Courier New',monospace; }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-file-invoice"></i> Notas</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo nt_h(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="Expedicao.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Voltar</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container pb-5">
        <div class="card mb-3"><div class="card-body">
            <form method="get" class="row g-2 align-items-end">
                <div class="col-lg-3">
                    <label class="form-label small mb-1">Pesquisar</label>
                    <input type="text" name="q" value="<?php echo nt_h($busca); ?>" class="form-control" placeholder="Nº da nota, part number, lote, placa, destinatário, chave..." autofocus>
                </div>
                <div class="col-lg-2">
                    <label class="form-label small mb-1">Cliente</label>
                    <select name="cliente" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach ($clientes as $c): ?>
                        <option value="<?php echo nt_h($c); ?>" <?php echo $c === $filtro_cliente ? 'selected' : ''; ?>><?php echo nt_h($c); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-2">
                    <label class="form-label small mb-1">Status do lote</label>
                    <select name="status" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach (['criado', 'aguardando_assinatura', 'assinado', 'finalizado'] as $st): list($rt) = rotulo_status_lote($st); ?>
                        <option value="<?php echo $st; ?>" <?php echo $st === $filtro_status ? 'selected' : ''; ?>><?php echo nt_h($rt); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-2">
                    <label class="form-label small mb-1">Modelo</label>
                    <select name="modelo" class="form-select">
                        <option value="">Todos</option>
                        <option value="nfe" <?php echo $filtro_modelo === 'nfe' ? 'selected' : ''; ?>>NF-e (novo)</option>
                        <option value="antigo" <?php echo $filtro_modelo === 'antigo' ? 'selected' : ''; ?>>Antigo (manual)</option>
                    </select>
                </div>
                <div class="col-lg-2">
                    <label class="form-label small mb-1">Bipagem</label>
                    <select name="situacao" class="form-select">
                        <option value="">Todas</option>
                        <option value="completa" <?php echo $filtro_situacao === 'completa' ? 'selected' : ''; ?>>Completa</option>
                        <option value="incompleta" <?php echo $filtro_situacao === 'incompleta' ? 'selected' : ''; ?>>Incompleta</option>
                    </select>
                </div>
                <div class="col-lg-2 d-flex gap-2">
                    <button class="btn btn-primary flex-fill"><i class="fas fa-magnifying-glass"></i> Buscar</button>
                    <a href="notas_busca.php" class="btn btn-outline-secondary" title="Limpar filtros"><i class="fas fa-xmark"></i></a>
                </div>
            </form>
        </div></div>

        <div class="card"><div class="card-body">
            <div class="text-muted small mb-2"><?php echo $total; ?> nota(s) encontrada(s)<?php echo $total_antigo > 0 ? ' · ' . $total_antigo . ' do modelo antigo (sem NF-e)' : ''; ?></div>
            <?php if ($total === 0): ?>
                <div class="text-center text-muted py-4">Nenhuma nota encontrada.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Nota</th><th>Modelo</th><th>Cliente</th><th>Destinatário / Placa</th><th>Janela / Expedição</th>
                            <th>Caminhão</th><th>Lote</th><th>Status</th><th class="text-center">Bipadas</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pagina as $n): list($rs, $cs) = rotulo_status_lote($n['status']); ?>
                        <tr>
                            <td><a href="notas_busca.php?id=<?php echo (int)$n['id']; ?>" class="fw-bold text-decoration-none"><?php echo nt_h($n['numero_nota'] ?: '(sem número)'); ?></a></td>
                            <td><?php echo $n['tem_itens'] ? '<span class="badge bg-info text-dark">NF-e</span>' : '<span class="badge bg-secondary">Antigo</span>'; ?></td>
                            <td><?php echo nt_h(!empty($n['clientes']) ? implode(' / ', $n['clientes']) : '-'); ?></td>
                            <td class="small"><?php echo nt_h($n['destinatario'] ?: ($n['placa'] ?: '-')); ?></td>
                            <td class="small"><?php
                                if (($n['janela_numero'] ?? '') !== '') { echo nt_h($n['janela_numero'] . ' janela ' . $n['janela_data']); }
                                else { echo nt_h($n['data_expedicao'] ?: '-'); }
                            ?></td>
                            <td><?php echo $n['caminhao_id'] ? '#' . (int)$n['caminhao_id'] : '-'; ?></td>
                            <td class="mono small"><?php echo nt_h($n['nome']); ?></td>
                            <td><span class="badge <?php echo $cs; ?>"><?php echo nt_h($rs); ?></span></td>
                            <td class="text-center">
                                <?php if ($n['completo'] === null): ?>
                                <span class="badge bg-light text-dark border" title="Modelo antigo: sem quantidade pedida"><?php echo (int)$n['bipado']; ?></span>
                                <?php else: ?>
                                <span class="badge <?php echo $n['completo'] ? 'bg-success' : 'bg-warning text-dark'; ?>"><?php echo (int)$n['bipado']; ?>/<?php echo (int)$n['esperado']; ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end"><a href="notas_busca.php?id=<?php echo (int)$n['id']; ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-eye"></i> Ver</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div></div>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
    </div>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
