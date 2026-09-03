<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
require_once __DIR__ . '/parts_yorozu.php';
require_once __DIR__ . '/codigos_equivalencia.php';
exigir_lider();

$conn = get_auth_conn();

$eh_admin = usuario_e_admin();

// Admin liga/desliga leituras selecionadas para a criação de lote (elegivel_lote).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'elegibilidade_leituras') {
    $habilitar = ($_POST['op'] ?? '') === 'habilitar';
    $resultado = definir_elegibilidade_leituras($_POST['ids'] ?? [], $habilitar, usuario_logado());
    if (is_int($resultado)) {
        if ($resultado > 0) {
            $_SESSION['leituras_msg'] = $habilitar
                ? "$resultado leitura(s) reabilitada(s): voltam a aparecer na criação de lote."
                : "$resultado leitura(s) desabilitada(s): não aparecem mais na criação de lote.";
            $_SESSION['leituras_msg_tipo'] = 'success';
        } else {
            $_SESSION['leituras_msg'] = "Nenhuma leitura alterada (já estavam nesse estado, já pertencem a um lote, ou não foram encontradas).";
            $_SESSION['leituras_msg_tipo'] = 'warning';
        }
    } else {
        $_SESSION['leituras_msg'] = $resultado;
        $_SESSION['leituras_msg_tipo'] = 'warning';
    }
    $qs = trim((string)($_POST['retorno_qs'] ?? ''), '?');
    header('Location: leituras.php' . ($qs !== '' ? '?' . $qs : ''));
    exit;
}

$leituras_msg = $_SESSION['leituras_msg'] ?? null;
$leituras_msg_tipo = $_SESSION['leituras_msg_tipo'] ?? 'info';
unset($_SESSION['leituras_msg'], $_SESSION['leituras_msg_tipo']);

$filtro_resultado = $_GET['resultado'] ?? '';
if (!in_array($filtro_resultado, ['LIBERADO', 'REJEITADO', 'DUPLICADO'], true)) {
    $filtro_resultado = '';
}

$busca_pn = trim($_GET['busca_pn'] ?? '');
$dt_inicio = trim($_GET['dt_inicio'] ?? '');
$dt_fim = trim($_GET['dt_fim'] ?? '');

$condicoes = [];
$params = [];

// Leituras desabilitadas para lote (elegivel_lote = 0) só aparecem para o admin.
if (!$eh_admin) {
    $condicoes[] = 'elegivel_lote = 1';
}

if ($filtro_resultado !== '') {
    $condicoes[] = 'resultado = ?';
    $params[] = $filtro_resultado;
}

if ($busca_pn !== '') {
    $condicoes[] = '(part_number1 LIKE ? OR part_number2 LIKE ?)';
    $params[] = '%' . $busca_pn . '%';
    $params[] = '%' . $busca_pn . '%';
}

// Datas são gravadas como 'Y-m-d' e horas como 'H:i:s' (ver Expedicao.php);
// concatenadas ficam ordenáveis como string ('Y-m-d H:i:s'), então dá para
// comparar o intervalo direto sem converter para DATETIME do SQLite.
if ($dt_inicio !== '') {
    $condicoes[] = "(data || ' ' || hora) >= ?";
    $params[] = str_replace('T', ' ', $dt_inicio) . ':00';
}
if ($dt_fim !== '') {
    $condicoes[] = "(data || ' ' || hora) <= ?";
    $params[] = str_replace('T', ' ', $dt_fim) . ':59';
}

$where = $condicoes ? ('WHERE ' . implode(' AND ', $condicoes)) : '';

// "Cliente" e "Descrição" não existem na tabela validacoes - vêm do mapa
// carregado de Parts Yorozu.xlsx (parts_yorozu.php). Por isso, depois do
// filtro SQL acima, cada linha é enriquecida em PHP e as opções dos filtros
// de checkbox (estilo Excel) são montadas a partir dos valores realmente
// presentes no resultado. A paginação também passa a ser feita em PHP.
$stmt_base = $conn->prepare("SELECT * FROM validacoes $where ORDER BY id DESC");
$stmt_base->execute($params);
$linhas_base = $stmt_base->fetchAll(PDO::FETCH_ASSOC);

$mapa_equivalencia = carregar_mapa_equivalencia();

$mapa_clientes = [];
$mapa_descricoes = [];
foreach ($linhas_base as &$l) {
    $ident = identificar_part_number_yorozu($l['part_number1'], $l['part_number2']);
    $l['_cliente'] = $ident['cliente'] ?? '';
    $l['_descricao'] = $ident['descricao'] ?? '';
    $l['_colombia'] = leitura_eh_colombia($l['part_number1'], $l['part_number2'], $mapa_equivalencia);
    if ($l['_cliente'] !== '') {
        $mapa_clientes[$l['_cliente']] = true;
    }
    if ($l['_descricao'] !== '') {
        $mapa_descricoes[$l['_descricao']] = true;
    }
}
unset($l);

$opcoes_cliente = array_keys($mapa_clientes);
sort($opcoes_cliente, SORT_STRING | SORT_FLAG_CASE);
$opcoes_descricao = array_keys($mapa_descricoes);
sort($opcoes_descricao, SORT_STRING | SORT_FLAG_CASE);

// Estilo Excel: enquanto o usuário não aplica o filtro, todos os valores
// contam como marcados (nada é filtrado). Uma vez aplicado (hidden
// "*_aplicado"), só os valores presentes em $_GET['cliente']/['descricao']
// (checkboxes marcadas no momento do envio) permanecem.
$cliente_aplicado = isset($_GET['cliente_aplicado']);
$clientes_selecionados = $_GET['cliente'] ?? [];
$descricao_aplicado = isset($_GET['descricao_aplicado']);
$descricoes_selecionadas = $_GET['descricao'] ?? [];

$leituras_filtradas = array_values(array_filter($linhas_base, function ($l) use ($cliente_aplicado, $clientes_selecionados, $descricao_aplicado, $descricoes_selecionadas) {
    if ($cliente_aplicado && !in_array($l['_cliente'], $clientes_selecionados, true)) {
        return false;
    }
    if ($descricao_aplicado && !in_array($l['_descricao'], $descricoes_selecionadas, true)) {
        return false;
    }
    return true;
}));

$total_leituras = count($leituras_filtradas);
$opcoes_tamanho_pagina = [50, 100, 300, 1000];
$pg = paginacao_calcular($total_leituras, $opcoes_tamanho_pagina, 100);
$leituras = array_slice($leituras_filtradas, $pg['offset'], $pg['tamanho_pagina']);

$cliente_filtro_ativo = $cliente_aplicado && count($clientes_selecionados) < count($opcoes_cliente);
$descricao_filtro_ativo = $descricao_aplicado && count($descricoes_selecionadas) < count($opcoes_descricao);

$tem_filtro_ativo = $filtro_resultado !== '' || $busca_pn !== '' || $dt_inicio !== '' || $dt_fim !== '' || $cliente_filtro_ativo || $descricao_filtro_ativo;

function leituras_marcado($valor, $aplicado, $selecionados) {
    if (!$aplicado) {
        return true;
    }
    return in_array($valor, $selecionados, true);
}

function leituras_url_sem($chaves) {
    return '?' . htmlspecialchars(http_build_query(array_diff_key($_GET, array_flip($chaves))));
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leituras - Sistema de Validação de Expedição YAB</title>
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
        .header .container {
            flex-wrap: wrap;
            row-gap: 10px;
        }
        .header .container > div:last-child {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .card {
            border: none;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .barra-acoes {
            position: sticky;
            top: 0;
            background: white;
            padding: 12px 15px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 15px;
            z-index: 10;
        }
        .filtro-check-menu {
            width: 280px;
        }
        .filtro-check-lista {
            max-height: 260px;
            overflow-y: auto;
        }
        .filtro-check-item label {
            cursor: pointer;
        }
        .filtro-toggle {
            display: flex;
            justify-content: space-between;
            align-items: center;
            cursor: pointer;
            user-select: none;
        }
        .filtro-toggle-icon {
            transition: transform 0.2s ease;
        }
        .filtro-toggle[aria-expanded="true"] .filtro-toggle-icon {
            transform: rotate(180deg);
        }
        .leitura-desabilitada > td { background-color: #f1f3f5; }
        .leitura-desabilitada > td:not(:first-child) { opacity: .5; }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-list-check"></i> Leituras</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="lotes.php" class="btn btn-outline-light me-2"><i class="fas fa-boxes"></i> Criar Lote</a>
                <a href="Expedicao.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Voltar</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container">
        <?php if ($leituras_msg): ?>
        <div class="alert alert-<?php echo htmlspecialchars($leituras_msg_tipo); ?> alert-dismissible fade show">
            <i class="fas fa-circle-info"></i> <?php echo htmlspecialchars($leituras_msg); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <div class="card mb-3">
            <div class="card-header filtro-toggle" role="button" data-bs-toggle="collapse" data-bs-target="#filtrosLeituras" aria-expanded="<?php echo $tem_filtro_ativo ? 'true' : 'false'; ?>" aria-controls="filtrosLeituras">
                <span><i class="fas fa-filter"></i> Filtros
                    <?php if ($tem_filtro_ativo): ?>
                    <span class="badge bg-primary ms-1">ativos</span>
                    <?php endif; ?>
                </span>
                <i class="fas fa-chevron-down filtro-toggle-icon"></i>
            </div>
            <div class="collapse<?php echo $tem_filtro_ativo ? ' show' : ''; ?>" id="filtrosLeituras">
            <div class="card-body">
                <form method="GET" action="" class="row g-3 align-items-end">
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-bold" for="busca_pn">Part Number</label>
                        <input type="text" class="form-control" id="busca_pn" name="busca_pn" placeholder="Produção ou Expedição" value="<?php echo htmlspecialchars($busca_pn); ?>">
                    </div>

                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-bold d-block">Cliente</label>
                        <div class="dropdown">
                            <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start <?php echo $cliente_filtro_ativo ? 'border-primary text-primary' : ''; ?>" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside">
                                <i class="fas fa-filter"></i>
                                Cliente
                                <?php if ($cliente_filtro_ativo): ?>
                                <span class="badge bg-primary"><?php echo count($clientes_selecionados); ?>/<?php echo count($opcoes_cliente); ?></span>
                                <?php endif; ?>
                            </button>
                            <div class="dropdown-menu p-2 filtro-check-menu" data-filtro="cliente">
                                <?php if (empty($opcoes_cliente)): ?>
                                <div class="text-muted small px-2">Nenhum valor disponível</div>
                                <?php else: ?>
                                <input type="text" class="form-control form-control-sm mb-2 filtro-check-busca" placeholder="Buscar...">
                                <div class="d-flex justify-content-between mb-2">
                                    <button type="button" class="btn btn-link btn-sm p-0 filtro-check-marcar-todos">Marcar todos</button>
                                    <button type="button" class="btn btn-link btn-sm p-0 filtro-check-desmarcar-todos">Desmarcar todos</button>
                                </div>
                                <div class="filtro-check-lista">
                                    <?php foreach ($opcoes_cliente as $c): ?>
                                    <div class="form-check filtro-check-item">
                                        <input class="form-check-input" type="checkbox" name="cliente[]" value="<?php echo htmlspecialchars($c); ?>" id="cli_<?php echo md5($c); ?>" <?php echo leituras_marcado($c, $cliente_aplicado, $clientes_selecionados) ? 'checked' : ''; ?>>
                                        <label class="form-check-label" for="cli_<?php echo md5($c); ?>"><?php echo htmlspecialchars($c); ?></label>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <input type="hidden" name="cliente_aplicado" value="1">
                                <div class="d-flex justify-content-between mt-2 pt-2 border-top">
                                    <a href="<?php echo leituras_url_sem(['cliente', 'cliente_aplicado', 'pagina']); ?>" class="btn btn-outline-secondary btn-sm">Limpar</a>
                                    <button type="submit" class="btn btn-primary btn-sm">Aplicar</button>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-bold d-block">Descrição</label>
                        <div class="dropdown">
                            <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start <?php echo $descricao_filtro_ativo ? 'border-primary text-primary' : ''; ?>" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside">
                                <i class="fas fa-filter"></i>
                                Descrição
                                <?php if ($descricao_filtro_ativo): ?>
                                <span class="badge bg-primary"><?php echo count($descricoes_selecionadas); ?>/<?php echo count($opcoes_descricao); ?></span>
                                <?php endif; ?>
                            </button>
                            <div class="dropdown-menu p-2 filtro-check-menu" data-filtro="descricao">
                                <?php if (empty($opcoes_descricao)): ?>
                                <div class="text-muted small px-2">Nenhum valor disponível</div>
                                <?php else: ?>
                                <input type="text" class="form-control form-control-sm mb-2 filtro-check-busca" placeholder="Buscar...">
                                <div class="d-flex justify-content-between mb-2">
                                    <button type="button" class="btn btn-link btn-sm p-0 filtro-check-marcar-todos">Marcar todos</button>
                                    <button type="button" class="btn btn-link btn-sm p-0 filtro-check-desmarcar-todos">Desmarcar todos</button>
                                </div>
                                <div class="filtro-check-lista">
                                    <?php foreach ($opcoes_descricao as $d): ?>
                                    <div class="form-check filtro-check-item">
                                        <input class="form-check-input" type="checkbox" name="descricao[]" value="<?php echo htmlspecialchars($d); ?>" id="desc_<?php echo md5($d); ?>" <?php echo leituras_marcado($d, $descricao_aplicado, $descricoes_selecionadas) ? 'checked' : ''; ?>>
                                        <label class="form-check-label" for="desc_<?php echo md5($d); ?>"><?php echo htmlspecialchars($d); ?></label>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <input type="hidden" name="descricao_aplicado" value="1">
                                <div class="d-flex justify-content-between mt-2 pt-2 border-top">
                                    <a href="<?php echo leituras_url_sem(['descricao', 'descricao_aplicado', 'pagina']); ?>" class="btn btn-outline-secondary btn-sm">Limpar</a>
                                    <button type="submit" class="btn btn-primary btn-sm">Aplicar</button>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-bold" for="dt_inicio">Data/Hora início</label>
                        <input type="datetime-local" class="form-control" id="dt_inicio" name="dt_inicio" value="<?php echo htmlspecialchars($dt_inicio); ?>">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-bold" for="dt_fim">Data/Hora fim</label>
                        <input type="datetime-local" class="form-control" id="dt_fim" name="dt_fim" value="<?php echo htmlspecialchars($dt_fim); ?>">
                    </div>

                    <div class="col-12 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="btn-group" role="group">
                            <a href="?<?php echo htmlspecialchars(http_build_query(array_merge($_GET, ['resultado' => '']))); ?>" class="btn btn-sm <?php echo $filtro_resultado === '' ? 'btn-secondary' : 'btn-outline-secondary'; ?>">Todas</a>
                            <a href="?<?php echo htmlspecialchars(http_build_query(array_merge($_GET, ['resultado' => 'LIBERADO']))); ?>" class="btn btn-sm <?php echo $filtro_resultado === 'LIBERADO' ? 'btn-success' : 'btn-outline-success'; ?>">Liberadas</a>
                            <a href="?<?php echo htmlspecialchars(http_build_query(array_merge($_GET, ['resultado' => 'REJEITADO']))); ?>" class="btn btn-sm <?php echo $filtro_resultado === 'REJEITADO' ? 'btn-danger' : 'btn-outline-danger'; ?>">Rejeitadas</a>
                            <a href="?<?php echo htmlspecialchars(http_build_query(array_merge($_GET, ['resultado' => 'DUPLICADO']))); ?>" class="btn btn-sm <?php echo $filtro_resultado === 'DUPLICADO' ? 'btn-warning' : 'btn-outline-warning'; ?>">Duplicidades</a>
                        </div>
                        <input type="hidden" name="resultado" value="<?php echo htmlspecialchars($filtro_resultado); ?>">
                        <div class="d-flex gap-2">
                            <?php if ($tem_filtro_ativo): ?>
                            <a href="leituras.php" class="btn btn-outline-secondary"><i class="fas fa-eraser"></i> Limpar filtros</a>
                            <?php endif; ?>
                            <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Filtrar</button>
                        </div>
                    </div>
                </form>
            </div>
            </div>
        </div>

        <?php if ($eh_admin): ?>
        <form method="POST" action="leituras.php" id="formDesabilitar">
            <input type="hidden" name="action" value="elegibilidade_leituras">
            <input type="hidden" name="retorno_qs" value="<?php echo htmlspecialchars(http_build_query($_GET)); ?>">
        <?php endif; ?>

        <div class="barra-acoes d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="badge bg-secondary"><?php echo $total_leituras; ?> leitura(s) <?php echo $tem_filtro_ativo ? 'encontrada(s)' : 'no total'; ?></span>
            <?php if ($eh_admin): ?>
            <div class="d-flex gap-2">
                <button type="submit" name="op" value="habilitar" class="btn btn-sm btn-success btn-elegibilidade" disabled>
                    <i class="fas fa-rotate-left"></i> Reabilitar selecionadas (<span class="contadorSel">0</span>)
                </button>
                <button type="submit" name="op" value="desabilitar" class="btn btn-sm btn-danger btn-elegibilidade" disabled>
                    <i class="fas fa-ban"></i> Desabilitar selecionadas (<span class="contadorSel">0</span>)
                </button>
            </div>
            <?php endif; ?>
        </div>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-list"></i> Leituras — página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_leituras; ?> no total)
                <?php if ($eh_admin): ?>
                <span class="text-muted small fw-normal ms-2">Marque leituras e use "Desabilitar" (some da criação de lote, continua no histórico) ou "Reabilitar". Leituras desabilitadas só aparecem para admin.</span>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($leituras)): ?>
                <div class="alert alert-info m-3 mb-0 text-center">
                    <i class="fas fa-info-circle"></i> Nenhuma leitura encontrada.
                </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped mb-0">
                        <thead>
                            <tr>
                                <?php if ($eh_admin): ?>
                                <th style="width:2.5rem;"><input type="checkbox" class="form-check-input" id="selTodas" title="Selecionar todas as leituras (sem lote) desta página"></th>
                                <?php endif; ?>
                                <th>ID</th>
                                <th>Part Number Produção</th>
                                <th>Part Number Expedição</th>
                                <th>Resultado</th>
                                <th>Descrição</th>
                                <th>Cliente</th>
                                <th>Origem</th>
                                <th>Data</th>
                                <th>Hora</th>
                                <th>Usuário</th>
                                <th>Lote</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($leituras as $l): ?>
                            <?php $leitura_desabilitada = (int)($l['elegivel_lote'] ?? 1) === 0; ?>
                            <tr class="<?php echo $leitura_desabilitada ? 'leitura-desabilitada' : ($l['_colombia'] ? 'table-warning' : ''); ?>">
                                <?php if ($eh_admin): ?>
                                <td>
                                    <?php if ($l['lote_nome'] === null): ?>
                                    <input type="checkbox" class="form-check-input chk-leitura" name="ids[]" value="<?php echo (int)$l['id']; ?>"
                                           data-estado="<?php echo $leitura_desabilitada ? 'desabilitada' : 'ativa'; ?>">
                                    <?php else: ?>
                                    <span class="text-muted" title="Já está em um lote">—</span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <td>
                                    <?php echo (int)$l['id']; ?>
                                    <?php if ($leitura_desabilitada): ?>
                                    <br><span class="badge bg-dark" title="Não aparece na criação de lote"><i class="fas fa-ban"></i> fora de lote</span>
                                    <?php if ($eh_admin && $l['lote_nome'] === null): ?>
                                    <br><button type="button" class="btn btn-outline-success btn-sm py-0 mt-1 btn-reabilitar-linha">
                                        <i class="fas fa-rotate-left"></i> Reabilitar
                                    </button>
                                    <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <?php
                                // Tooltip de depuração: código(s) real(is) da etiqueta de produção
                                // lida, pra comparar visualmente com o texto cadastrado em "Part
                                // Numbers Etiqueta Dupla" quando uma leitura não é reconhecida como
                                // etiqueta dupla mesmo o part number parecendo cadastrado certo.
                                $titulo_codigos = 'Etiqueta produção: ' . ($l['etiqueta_producao'] !== null && $l['etiqueta_producao'] !== '' ? $l['etiqueta_producao'] : '(sem código - Colômbia ou etiqueta dupla)');
                                if (!empty($l['etiqueta_producao_2'])) {
                                    $titulo_codigos .= ' | Etiqueta produção 2: ' . $l['etiqueta_producao_2'];
                                }
                                ?>
                                <td>
                                    <span class="badge bg-dark" title="<?php echo htmlspecialchars($titulo_codigos); ?>"><?php echo htmlspecialchars($l['part_number1']); ?></span>
                                    <?php if ((int)$l['eh_etiqueta_dupla'] === 1): ?>
                                    <span class="badge bg-primary" title="Este part number está cadastrado como etiqueta dupla">
                                        <i class="fas fa-clone"></i> Dupla
                                    </span>
                                    <?php endif; ?>
                                    <?php if ((int)$l['etiquetas_lidas'] > 1): ?>
                                    <span class="badge bg-info text-dark" title="<?php echo (int)$l['etiquetas_lidas']; ?> etiquetas lidas para esta peça, contadas como 1 bipagem">
                                        <i class="fas fa-copy"></i> x<?php echo (int)$l['etiquetas_lidas']; ?>
                                    </span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-secondary"><?php echo htmlspecialchars($l['part_number2']); ?></span></td>
                                <td>
                                    <?php if ($l['resultado'] === 'LIBERADO'): ?>
                                    <span class="badge bg-success">LIBERADO</span>
                                    <?php elseif ($l['resultado'] === 'DUPLICADO'): ?>
                                    <span class="badge bg-warning text-dark" title="Leitura bloqueada: etiqueta já tinha sido bipada e liberada antes">DUPLICADO</span>
                                    <?php else: ?>
                                    <span class="badge bg-danger">REJEITADO</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($l['_descricao'] !== '' ? $l['_descricao'] : '-'); ?></td>
                                <td><?php echo htmlspecialchars($l['_cliente'] !== '' ? $l['_cliente'] : '-'); ?></td>
                                <td>
                                    <?php if ($l['_colombia']): ?>
                                    <span class="badge bg-warning text-dark"><i class="fas fa-globe-americas"></i> COLÔMBIA</span>
                                    <?php else: ?>
                                    <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($l['data']); ?></td>
                                <td><?php echo htmlspecialchars($l['hora']); ?></td>
                                <td><?php echo htmlspecialchars($l['usuario']); ?></td>
                                <td>
                                    <?php if ($l['lote_nome']): ?>
                                    <span class="badge bg-primary"><?php echo htmlspecialchars($l['lote_nome']); ?></span>
                                    <?php else: ?>
                                    <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($eh_admin): ?>
        </form>
        <?php endif; ?>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.querySelectorAll('.filtro-check-menu').forEach(function (menu) {
            var busca = menu.querySelector('.filtro-check-busca');
            var itens = function () { return menu.querySelectorAll('.filtro-check-item'); };

            busca?.addEventListener('input', function () {
                var termo = busca.value.toLowerCase();
                itens().forEach(function (item) {
                    var texto = item.textContent.toLowerCase();
                    item.style.display = texto.indexOf(termo) !== -1 ? '' : 'none';
                });
            });

            menu.querySelector('.filtro-check-marcar-todos')?.addEventListener('click', function () {
                itens().forEach(function (item) {
                    if (item.style.display !== 'none') {
                        item.querySelector('input').checked = true;
                    }
                });
            });

            menu.querySelector('.filtro-check-desmarcar-todos')?.addEventListener('click', function () {
                itens().forEach(function (item) {
                    if (item.style.display !== 'none') {
                        item.querySelector('input').checked = false;
                    }
                });
            });

            menu.addEventListener('click', function (e) {
                e.stopPropagation();
            });
        });

        // Habilitar / desabilitar leituras selecionadas (admin): contador,
        // "selecionar todas da página" e confirmação antes de enviar.
        (function () {
            var form = document.getElementById('formDesabilitar');
            if (!form) { return; }
            var chks = function () { return form.querySelectorAll('.chk-leitura'); };
            var contadores = document.querySelectorAll('.contadorSel');
            var btnHabilitar = form.querySelector('button[value="habilitar"]');
            var btnDesabilitar = form.querySelector('button[value="desabilitar"]');
            var selTodas = document.getElementById('selTodas');

            function marcadas() { return form.querySelectorAll('.chk-leitura:checked'); }

            // Ambos os botões ficam ativos com qualquer seleção; o servidor só
            // muda as que estão no estado oposto (reabilitar afeta só as
            // desabilitadas, e vice-versa) e informa quantas mudaram.
            function atualizar() {
                var n = marcadas().length;
                contadores.forEach(function (c) { c.textContent = n; });
                btnHabilitar.disabled = n === 0;
                btnDesabilitar.disabled = n === 0;
            }

            chks().forEach(function (c) { c.addEventListener('change', atualizar); });

            selTodas?.addEventListener('change', function () {
                chks().forEach(function (c) { c.checked = selTodas.checked; });
                atualizar();
            });

            // Botão "Reabilitar" em cada linha desabilitada: marca só aquela
            // linha e envia como reabilitação.
            function limparOpOculto() {
                form.querySelectorAll('input[type="hidden"][name="op"]').forEach(function (i) { i.remove(); });
            }

            form.querySelectorAll('.btn-reabilitar-linha').forEach(function (btn) {
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    limparOpOculto();
                    chks().forEach(function (c) { c.checked = false; });
                    var chk = btn.closest('tr').querySelector('.chk-leitura');
                    if (chk) { chk.checked = true; }
                    var hid = document.createElement('input');
                    hid.type = 'hidden';
                    hid.name = 'op';
                    hid.value = 'habilitar';
                    form.appendChild(hid);
                    if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
                });
            });

            form.addEventListener('submit', function (e) {
                var n = marcadas().length;
                if (n === 0) { e.preventDefault(); limparOpOculto(); return; }
                var reabilitar = (document.activeElement && document.activeElement.value === 'habilitar')
                    || !!form.querySelector('input[type="hidden"][name="op"][value="habilitar"]');
                var msg = reabilitar
                    ? 'Reabilitar ' + n + ' leitura(s)? As que estão desabilitadas voltam a aparecer na criação de lote.'
                    : 'Desabilitar ' + n + ' leitura(s)? As que estão ativas somem da criação de lote (continuam no histórico).';
                if (!confirm(msg)) { e.preventDefault(); limparOpOculto(); }
            });

            atualizar();
        })();
    </script>
</body>
</html>
