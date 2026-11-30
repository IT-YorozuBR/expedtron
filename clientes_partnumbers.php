<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/parts_yorozu.php';
require_once __DIR__ . '/codigos_equivalencia.php';
exigir_admin();

$conn = get_auth_conn();

// ===== SALVAR AJUSTES =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'salvar') {
    $escolhas = $_POST['cliente'] ?? [];
    $livres = $_POST['cliente_livre'] ?? [];
    $mudancas = 0;

    // Valores de <select> aceitos sem tratamento (vêm do servidor). Só o
    // texto do "Outro…" é higienizado.
    $clientes_ok = CLIENTES_YOROZU_CONHECIDOS;
    foreach (carregar_overrides_cliente_pn() as $c) {
        if ($c !== '' && !in_array($c, $clientes_ok, true)) {
            $clientes_ok[] = $c;
        }
    }

    if (is_array($escolhas)) {
        foreach ($escolhas as $codigo_norm => $valor) {
            $codigo_norm = normalizar_codigo_parts_yorozu((string)$codigo_norm);
            if ($codigo_norm === '') {
                continue;
            }
            $valor = (string)$valor;

            if ($valor === '__outro__') {
                // Texto livre: maiúsculo, só letras (com acento) / números /
                // espaço / hífen, no máx. 40. Guarda contra UTF-8 inválido.
                $livre = (string)($livres[$codigo_norm] ?? '');
                $livre = mb_strtoupper($livre, 'UTF-8');
                $limpo = preg_replace('/[^\p{L}\p{N} \-]/u', '', $livre);
                $livre = $limpo === null ? preg_replace('/[^A-Z0-9 \-]/', '', $livre) : $limpo;
                $valor = mb_substr(trim(preg_replace('/\s+/', ' ', $livre)), 0, 40, 'UTF-8');
            } elseif ($valor !== '' && !in_array($valor, $clientes_ok, true)) {
                // opção de select desconhecida (POST forjado) — ignora a linha
                continue;
            }

            if (salvar_override_cliente_pn($codigo_norm, $valor, usuario_logado())) {
                $mudancas++;
            }
        }
    }

    // limpa o cache estático de overrides desta request (não estritamente
    // necessário por causa do redirect, mas mantém o log coerente)
    carregar_overrides_cliente_pn(true);

    if ($mudancas > 0) {
        log_message('info', "clientes_partnumbers: $mudancas ajuste(s) de cliente por " . usuario_logado());
        $_SESSION['sucesso'] = "$mudancas part number(s) atualizado(s).";
    } else {
        $_SESSION['aviso'] = "Nenhuma alteração para salvar.";
    }

    $qs = http_build_query(array_filter([
        'q' => trim($_GET['q'] ?? ''),
        'origem' => trim($_GET['origem'] ?? ''),
    ], fn($v) => $v !== ''));
    header('Location: clientes_partnumbers.php' . ($qs ? "?$qs" : ''));
    exit;
}

$sucesso = $_SESSION['sucesso'] ?? null;
$aviso = $_SESSION['aviso'] ?? null;
unset($_SESSION['sucesso'], $_SESSION['aviso']);

// ===== FILTROS =====
$q = trim($_GET['q'] ?? '');
$origem_filtro = trim($_GET['origem'] ?? '');
if (!in_array($origem_filtro, ['manual', 'planilha', 'equivalencia', 'heuristica', 'nenhum'], true)) {
    $origem_filtro = '';
}

// ===== MONTA A LISTA DE PART NUMBERS JÁ LIDOS =====
// Agrupado pelo código normalizado (só A-Z0-9), varrendo os dois lados da
// bipagem (part_number1 e part_number2). Fluxo Colômbia grava códigos
// diferentes em cada lado, então os dois interessam.
$linhas_v = $conn->query("SELECT part_number1, part_number2, lote_nome, resultado FROM validacoes")->fetchAll(PDO::FETCH_ASSOC);

$pns = [];
foreach ($linhas_v as $r) {
    $codes = [];
    foreach (['part_number1', 'part_number2'] as $col) {
        $v = trim((string)($r[$col] ?? ''));
        if ($v === '' || $v === '-') {
            continue;
        }
        $n = normalizar_codigo_parts_yorozu($v);
        if ($n === '') {
            continue;
        }
        $codes[$n] = $v; // dedupe dentro da mesma linha (pn1 == pn2 é o caso comum)
    }
    foreach ($codes as $n => $raw) {
        if (!isset($pns[$n])) {
            $pns[$n] = ['raw' => $raw, 'bipagens' => 0, 'lotes' => [], 'liberadas' => 0, 'rejeitadas' => 0];
        }
        $pns[$n]['bipagens']++;
        if (!empty($r['lote_nome'])) {
            $pns[$n]['lotes'][$r['lote_nome']] = true;
        }
        if ($r['resultado'] === 'LIBERADO') {
            $pns[$n]['liberadas']++;
        } elseif ($r['resultado'] === 'REJEITADO') {
            $pns[$n]['rejeitadas']++;
        }
    }
}

$mapa_id = carregar_mapa_identificacao_yorozu();
$overrides = carregar_overrides_cliente_pn(true);

$itens = [];
foreach ($pns as $n => $dados) {
    $cls = classificar_cliente_codigo($n);
    $itens[] = [
        'norm' => $n,
        'raw' => $dados['raw'],
        'descricao' => $mapa_id[$n]['descricao'] ?? '',
        'bipagens' => $dados['bipagens'],
        'lotes' => count($dados['lotes']),
        'liberadas' => $dados['liberadas'],
        'rejeitadas' => $dados['rejeitadas'],
        'cliente' => $cls['cliente'],
        'origem' => $cls['origem'],
        'override' => $overrides[$n] ?? null,
    ];
}

// Ordena: primeiro os sem identificação (precisam de ação), depois por
// nº de bipagens desc, depois código.
$prio = ['nenhum' => 0, 'heuristica' => 1, 'equivalencia' => 2, 'planilha' => 3, 'manual' => 4];
usort($itens, function ($a, $b) use ($prio) {
    $pa = $prio[$a['origem']] ?? 9;
    $pb = $prio[$b['origem']] ?? 9;
    if ($pa !== $pb) {
        return $pa - $pb;
    }
    if ($a['bipagens'] !== $b['bipagens']) {
        return $b['bipagens'] - $a['bipagens'];
    }
    return strcmp($a['norm'], $b['norm']);
});

$total_pns = count($itens);
$total_sem = count(array_filter($itens, fn($i) => $i['origem'] === 'nenhum'));
$total_manual = count(array_filter($itens, fn($i) => $i['origem'] === 'manual'));

// aplica filtros de exibição
$itens_visiveis = array_values(array_filter($itens, function ($i) use ($q, $origem_filtro) {
    if ($origem_filtro !== '' && $i['origem'] !== $origem_filtro) {
        return false;
    }
    if ($q !== '') {
        $alvo = strtoupper($i['raw'] . ' ' . $i['norm'] . ' ' . $i['descricao'] . ' ' . (string)$i['cliente']);
        if (strpos($alvo, strtoupper($q)) === false) {
            return false;
        }
    }
    return true;
}));

// lista de clientes para os selects
$clientes_lista = CLIENTES_YOROZU_CONHECIDOS;
foreach ($overrides as $c) {
    if ($c !== '' && !in_array($c, $clientes_lista, true)) {
        $clientes_lista[] = $c;
    }
}

function badge_origem($origem) {
    $mapa = [
        'manual' => ['Manual', 'bg-dark'],
        'planilha' => ['Planilha', 'bg-info text-dark'],
        'equivalencia' => ['Equivalência', 'bg-primary'],
        'heuristica' => ['Heurística', 'bg-secondary'],
        'nenhum' => ['Não identificado', 'bg-warning text-dark'],
    ];
    [$txt, $cor] = $mapa[$origem] ?? ['?', 'bg-light text-dark'];
    return '<span class="badge ' . $cor . '">' . $txt . '</span>';
}

function cor_cliente_pn($cliente) {
    switch (mb_strtoupper((string)$cliente, 'UTF-8')) {
        case 'RENAULT': return 'bg-warning text-dark';
        case CLIENTE_RENAULT_COLOMBIA: return 'cli-colombia';
        case 'NISSAN': return 'bg-danger';
        case 'HONDA': return 'bg-primary';
        case '': return 'bg-light text-dark';
        default: return 'bg-success';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cliente por Part Number - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body {
            background-color: #f8f9fa;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .header {
            background-color: #2c3e50;
            color: white;
            padding: 20px 0;
            margin-bottom: 30px;
        }
        .header .container { flex-wrap: wrap; row-gap: 10px; }
        .header .container > div:last-child { display: flex; flex-wrap: wrap; gap: 8px; }
        .card { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .pn-codigo { font-family: 'Courier New', monospace; font-weight: bold; }
        .badge.cli-colombia { background-color: #16a085; color: #fff; }
        .pn-table { font-size: 0.9rem; background: white; }
        .pn-table thead th {
            background-color: #2c3e50; color: white; white-space: nowrap;
            font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.03em; border: none;
        }
        .pn-table tbody td { vertical-align: middle; }
        .barra-salvar {
            position: sticky; bottom: 0; z-index: 5;
            background: rgba(248,249,250,0.95); backdrop-filter: blur(3px);
            border-top: 1px solid #dee2e6; padding: 12px 0;
        }
        .col-cliente { min-width: 210px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-tags"></i> Cliente por Part Number</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?> (admin)</div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="usuarios.php" class="btn btn-outline-light me-2"><i class="fas fa-users-cog"></i> Usuários</a>
                <a href="Expedicao.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Voltar</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container">
        <?php if ($sucesso): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($sucesso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        <?php if ($aviso): ?>
        <div class="alert alert-warning alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($aviso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <div class="alert alert-light border">
            <i class="fas fa-circle-info text-primary"></i>
            Ajuste manual do cliente de cada part number já bipado. O valor definido aqui
            <strong>tem prioridade</strong> sobre a planilha <em>Parts Yorozu.xlsx</em>, o mapa de
            equivalência (Colômbia) e a heurística por sufixo &mdash; e passa a valer na coluna
            <em>Cliente</em> do Dashboard de Lotes. Deixe em <em>&laquo; automático &raquo;</em> para
            voltar a usar a identificação automática.
        </div>

        <div class="row g-3 mb-3">
            <div class="col-6 col-md-3">
                <div class="card"><div class="card-body py-2">
                    <div class="text-muted small text-uppercase">Part Numbers</div>
                    <div class="h4 mb-0"><?php echo $total_pns; ?></div>
                </div></div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card"><div class="card-body py-2">
                    <div class="text-muted small text-uppercase">Não identificados</div>
                    <div class="h4 mb-0 text-warning"><?php echo $total_sem; ?></div>
                </div></div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card"><div class="card-body py-2">
                    <div class="text-muted small text-uppercase">Ajustados manualmente</div>
                    <div class="h4 mb-0"><?php echo $total_manual; ?></div>
                </div></div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label small fw-bold mb-1">Buscar</label>
                        <input type="text" name="q" class="form-control form-control-sm"
                               placeholder="Código, descrição ou cliente" value="<?php echo htmlspecialchars($q); ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Origem da identificação</label>
                        <select name="origem" class="form-select form-select-sm">
                            <option value="">Todas</option>
                            <option value="nenhum" <?php echo $origem_filtro === 'nenhum' ? 'selected' : ''; ?>>Não identificado</option>
                            <option value="heuristica" <?php echo $origem_filtro === 'heuristica' ? 'selected' : ''; ?>>Heurística</option>
                            <option value="equivalencia" <?php echo $origem_filtro === 'equivalencia' ? 'selected' : ''; ?>>Equivalência</option>
                            <option value="planilha" <?php echo $origem_filtro === 'planilha' ? 'selected' : ''; ?>>Planilha</option>
                            <option value="manual" <?php echo $origem_filtro === 'manual' ? 'selected' : ''; ?>>Manual</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm flex-fill"><i class="fas fa-filter"></i> Filtrar</button>
                        <a href="clientes_partnumbers.php" class="btn btn-outline-secondary btn-sm flex-fill">Limpar</a>
                    </div>
                </form>
            </div>
        </div>

        <form method="POST" action="clientes_partnumbers.php<?php
            $qs = http_build_query(array_filter(['q' => $q, 'origem' => $origem_filtro], fn($v) => $v !== ''));
            echo $qs ? "?$qs" : '';
        ?>">
            <input type="hidden" name="action" value="salvar">

            <div class="text-muted small mb-2"><?php echo count($itens_visiveis); ?> de <?php echo $total_pns; ?> part number(s)</div>

            <div class="table-responsive">
                <table class="table table-hover align-middle pn-table">
                    <thead>
                        <tr>
                            <th>Part Number</th>
                            <th>Descrição</th>
                            <th class="text-center">Bipagens</th>
                            <th class="text-center">Lotes</th>
                            <th>Cliente atual</th>
                            <th>Origem</th>
                            <th class="col-cliente">Definir cliente</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$itens_visiveis): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">Nenhum part number para este filtro.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($itens_visiveis as $it): ?>
                        <?php $nk = htmlspecialchars($it['norm'], ENT_QUOTES); ?>
                        <tr>
                            <td>
                                <span class="pn-codigo"><?php echo htmlspecialchars($it['raw']); ?></span>
                                <?php if ($it['rejeitadas'] > 0): ?>
                                <div class="small text-danger"><?php echo $it['rejeitadas']; ?> rejeitada(s)</div>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted"><?php echo $it['descricao'] !== '' ? htmlspecialchars($it['descricao']) : '<span class="text-black-50">&mdash;</span>'; ?></td>
                            <td class="text-center"><span class="badge bg-light text-dark border"><?php echo $it['bipagens']; ?></span></td>
                            <td class="text-center"><?php echo $it['lotes'] > 0 ? $it['lotes'] : '<span class="text-muted">0</span>'; ?></td>
                            <td>
                                <?php if ($it['cliente'] !== null): ?>
                                <span class="badge <?php echo cor_cliente_pn($it['cliente']); ?>"><?php echo htmlspecialchars($it['cliente']); ?></span>
                                <?php else: ?>
                                <span class="text-muted">&mdash;</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo badge_origem($it['origem']); ?></td>
                            <td class="col-cliente">
                                <?php
                                $sel = $it['override'] ?? '';
                                $sel_conhecido = $sel === '' || in_array($sel, $clientes_lista, true);
                                ?>
                                <select name="cliente[<?php echo $nk; ?>]" class="form-select form-select-sm mb-1">
                                    <option value="" <?php echo $sel === '' ? 'selected' : ''; ?>>&laquo; automático &raquo;</option>
                                    <?php foreach ($clientes_lista as $c): ?>
                                    <option value="<?php echo htmlspecialchars($c, ENT_QUOTES); ?>" <?php echo $sel === $c ? 'selected' : ''; ?>><?php echo htmlspecialchars($c); ?></option>
                                    <?php endforeach; ?>
                                    <option value="__outro__" <?php echo (!$sel_conhecido) ? 'selected' : ''; ?>>Outro&hellip;</option>
                                </select>
                                <input type="text" name="cliente_livre[<?php echo $nk; ?>]" class="form-control form-control-sm"
                                       placeholder="Outro cliente" maxlength="40"
                                       value="<?php echo (!$sel_conhecido) ? htmlspecialchars($sel, ENT_QUOTES) : ''; ?>">
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="barra-salvar d-flex justify-content-end">
                <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Salvar alterações</button>
            </div>
        </form>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
