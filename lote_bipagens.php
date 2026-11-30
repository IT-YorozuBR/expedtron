<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
require_once __DIR__ . '/parts_yorozu.php';
require_once __DIR__ . '/codigos_equivalencia.php';
exigir_lider();

$conn = get_auth_conn();

$lote_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$lote = $lote_id > 0 ? buscar_lote($lote_id) : null;

if ($lote === null) {
    $_SESSION['aviso'] = "Lote não encontrado.";
    header('Location: dashboard.php');
    exit;
}

if ($lote['status'] === 'finalizado' && !usuario_e_admin()) {
    $_SESSION['aviso'] = "Este lote já foi finalizado e não pode mais ser alterado.";
    header('Location: dashboard.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'salvar') {
    $ids_adicionar = $_POST['adicionar_ids'] ?? [];
    $ids_remover = $_POST['remover_ids'] ?? [];

    $erros = [];
    $qtd_adicionadas = 0;
    $qtd_removidas = 0;

    if (!empty($ids_adicionar)) {
        $resultado = adicionar_bipagens_lote($lote_id, $ids_adicionar, usuario_logado());
        if ($resultado === true) {
            $qtd_adicionadas = count($ids_adicionar);
        } else {
            $erros[] = $resultado;
        }
    }

    foreach ($ids_remover as $validacao_id) {
        $resultado = remover_bipagem_lote($lote_id, $validacao_id, usuario_logado());
        if ($resultado === true) {
            $qtd_removidas++;
        } else {
            $erros[] = $resultado;
        }
    }

    if ($qtd_adicionadas > 0 || $qtd_removidas > 0) {
        $partes = [];
        if ($qtd_adicionadas > 0) $partes[] = "$qtd_adicionadas adicionada(s)";
        if ($qtd_removidas > 0) $partes[] = "$qtd_removidas removida(s)";
        $_SESSION['sucesso'] = "Alterações salvas: " . implode(', ', $partes) . ".";
    }
    if (!empty($erros)) {
        $_SESSION['aviso'] = implode(' ', array_unique($erros));
    } elseif ($qtd_adicionadas === 0 && $qtd_removidas === 0) {
        $_SESSION['aviso'] = "Nenhuma alteração selecionada.";
    }

    header('Location: dashboard.php');
    exit;
}

$aviso = $_SESSION['aviso'] ?? null;
$sucesso = $_SESSION['sucesso'] ?? null;
unset($_SESSION['aviso'], $_SESSION['sucesso']);

// Bipagens já pertencentes a este lote
$stmt_itens = $conn->prepare("SELECT * FROM validacoes WHERE lote_nome = ? ORDER BY id ASC");
$stmt_itens->execute([$lote['nome']]);
$itens_lote = $stmt_itens->fetchAll(PDO::FETCH_ASSOC);

// Bipagens livres disponíveis para adicionar (mesmo critério de lotes.php),
// agrupadas por part number - ver comentário equivalente em lotes.php sobre
// por que buscar todas de uma vez (sem LIMIT no SQL) é seguro aqui.
$bipagens_livres_todas = $conn->query("SELECT * FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1 ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

// Lote de XML/EDI: só mostra as bipagens livres dos part numbers pedidos
// (direto ou pela equivalência Renault<->Yorozu) - mesma regra que
// adicionar_bipagens_lote() já aplica na gravação. Lote manual (sem itens
// esperados) continua vendo todas.
$stmt_pns_pedidos = $conn->prepare("SELECT part_number FROM lote_itens_esperados WHERE lote_id = ?");
$stmt_pns_pedidos->execute([$lote_id]);
$pns_pedidos = $stmt_pns_pedidos->fetchAll(PDO::FETCH_COLUMN);
if (!empty($pns_pedidos)) {
    $mapa_eq_filtro = carregar_mapa_equivalencia();
    $pedidos_norm = [];
    foreach ($pns_pedidos as $pn_ped) {
        $n = normalizar_part_number_comparacao($pn_ped);
        $pedidos_norm[$n] = true;
        if (isset($mapa_eq_filtro[$n])) { $pedidos_norm[$mapa_eq_filtro[$n]] = true; }
    }
    $bipagens_livres_todas = array_values(array_filter($bipagens_livres_todas, function ($b) use ($pedidos_norm) {
        return isset($pedidos_norm[normalizar_part_number_comparacao($b['part_number1'])])
            || isset($pedidos_norm[normalizar_part_number_comparacao($b['part_number2'])]);
    }));
}
$total_livres = count($bipagens_livres_todas);

// Mapa de equivalência Renault<->Yorozu (Colômbia). Usado só para EXIBIR o PN
// Brasil equivalente nas linhas/grupos vindos do fluxo Colômbia - ver
// pn_exibicao_lote() e lote_bipagens_badge_pn_producao() abaixo.
$mapa_equivalencia = carregar_mapa_equivalencia();

// Monta os badges do "Part Number Produção": badge escuro com o código bipado
// na produção (normalmente o Renault); quando a bipagem veio do fluxo
// Colômbia, acrescenta um selo "🇨🇴 COLÔMBIA: <código equivalente Yorozu>".
// Só exibição. (Definida aqui no topo para valer em qualquer parte da página.)
function lote_bipagens_badge_pn_producao($part_number1, $part_number2, $mapa_equivalencia, $classe = 'bg-dark') {
    $info = pn_exibicao_lote($part_number1, $part_number2, $mapa_equivalencia);
    $html = '<span class="badge ' . $classe . '">' . htmlspecialchars($info['part_number_cliente']) . '</span>';
    if ($info['eh_colombia']) {
        $selo = '🇨🇴 COLÔMBIA';
        if (!empty($info['part_number']) && $info['part_number'] !== $info['part_number_cliente']) {
            $selo .= ': ' . htmlspecialchars($info['part_number']);
        }
        $html .= ' <span class="badge bg-warning text-dark">' . $selo . '</span>';
    }
    return $html;
}

// Tabela das bipagens JÁ DO LOTE (com checkbox para remover).
function lote_bipagens_tabela_do_lote(array $linhas, $mapa_equivalencia) {
    ?>
    <div class="table-responsive">
        <table class="table table-sm table-striped mb-0 grupo-subtabela tabela-vermais">
            <thead>
                <tr><th></th><th>ID</th><th>PN Produção</th><th>PN Expedição</th><th>Data</th><th>Hora</th><th>Usuário</th></tr>
            </thead>
            <tbody>
                <?php foreach ($linhas as $item): ?>
                <tr class="linha-item" data-id="<?php echo (int)$item['id']; ?>">
                    <td><input type="checkbox" class="form-check-input chk-remover" name="remover_ids[]" value="<?php echo (int)$item['id']; ?>" title="Marcar para remover"></td>
                    <td><?php echo (int)$item['id']; ?></td>
                    <td><?php echo lote_bipagens_badge_pn_producao($item['part_number1'], $item['part_number2'], $mapa_equivalencia); ?></td>
                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($item['part_number2']); ?></span></td>
                    <td><?php echo htmlspecialchars($item['data']); ?></td>
                    <td><?php echo htmlspecialchars($item['hora']); ?></td>
                    <td><?php echo htmlspecialchars($item['usuario']); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

function lote_bipagens_renderizar_linha($b, $mapa_equivalencia) {
    $identificacao_yorozu = identificar_part_number_yorozu($b['part_number1'], $b['part_number2']);
    ?>
    <tr class="linha-item">
        <td>
            <input type="checkbox" class="form-check-input chk-adicionar" name="adicionar_ids[]" value="<?php echo (int)$b['id']; ?>">
        </td>
        <td><?php echo (int)$b['id']; ?></td>
        <td><?php echo lote_bipagens_badge_pn_producao($b['part_number1'], $b['part_number2'], $mapa_equivalencia); ?></td>
        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($b['part_number2']); ?></span></td>
        <td><?php echo htmlspecialchars($identificacao_yorozu['descricao'] ?? '-'); ?></td>
        <td><?php echo htmlspecialchars($identificacao_yorozu['cliente'] ?? '-'); ?></td>
        <td><?php echo htmlspecialchars($b['data']); ?></td>
        <td><?php echo htmlspecialchars($b['hora']); ?></td>
        <td><?php echo htmlspecialchars($b['usuario']); ?></td>
    </tr>
    <?php
}

$grupos_livres = agrupar_por_part_number($bipagens_livres_todas);
$total_grupos_livres = count($grupos_livres);

$opcoes_tamanho_pagina = [25, 50, 100, 300];
$pg = paginacao_calcular($total_grupos_livres, $opcoes_tamanho_pagina, 50);
$grupos_livres_pagina = array_slice($grupos_livres, $pg['offset'], $pg['tamanho_pagina'], true);

list($rotulo_status, $classe_status) = rotulo_status_lote($lote['status']);

// Progresso do pedido, se este lote veio de um upload de EDI (ver
// upload_edi.php / progresso_itens_esperados_lote() em auth.php). Lote
// manual retorna [].
$progresso_itens = progresso_itens_esperados_lote($lote_id);

// "Escolher do pool": para cada part number esperado, junta as bipagens LIVRES
// que casam com ele (direto ou pela equivalência Renault<->Yorozu), com data/
// hora/usuário, para o líder expandir na própria tabela de progresso e escolher
// quais adicionar (ex.: puxar só as de uma data). Só um atalho de UI - a
// validação de verdade continua em adicionar_bipagens_lote().
$pool_por_pn = [];   // pn exibido => [ id => linha completa de validacoes ]
$falta_por_pn = [];  // pn exibido => quanto ainda falta bipar
if (!empty($progresso_itens)) {
    $mapa_eq = carregar_mapa_equivalencia();

    foreach ($progresso_itens as $it) {
        $pn = $it['part_number'];
        $falta_por_pn[$pn] = ($falta_por_pn[$pn] ?? 0) + max(0, (int)$it['esperado'] - (int)$it['bipado']);
    }

    // Bipagens livres indexadas por part number normalizado (pn1 e pn2).
    $livres_por_norm = [];
    foreach ($bipagens_livres_todas as $b) {
        foreach ([$b['part_number1'], $b['part_number2']] as $c) {
            $n = normalizar_part_number_comparacao($c);
            if ($n === '') { continue; }
            $livres_por_norm[$n][(int)$b['id']] = $b;
        }
    }

    // Para cada PN esperado, monta a lista de bipagens livres que casam, sem
    // repetir um mesmo id entre part numbers diferentes.
    $ids_ja = [];
    foreach (array_keys($falta_por_pn) as $pn) {
        $n = normalizar_part_number_comparacao($pn);
        $chaves = [$n];
        if (isset($mapa_eq[$n])) { $chaves[] = $mapa_eq[$n]; }

        $lista = [];
        foreach ($chaves as $ch) {
            foreach (($livres_por_norm[$ch] ?? []) as $id => $b) {
                if (isset($ids_ja[$id])) { continue; }
                $ids_ja[$id] = true;
                $lista[$id] = $b;
            }
        }
        if (!empty($lista)) {
            uasort($lista, function ($a, $b) {
                return strcmp($a['data'] . $a['hora'], $b['data'] . $b['hora']);
            });
            $pool_por_pn[$pn] = $lista;
        }
    }
}

// Bipagens JÁ DO LOTE distribuídas pelos part numbers do pedido (direto ou
// pela equivalência Renault<->Yorozu), para aparecerem ao clicar no part
// number. O que não casar com nenhum PN do pedido vai para $lote_sem_pn.
$lote_por_pn = [];
$lote_sem_pn = [];
if (!empty($progresso_itens)) {
    $idx_pn = [];
    $pns_pedido = array_values(array_unique(array_column($progresso_itens, 'part_number')));
    foreach ($pns_pedido as $pn) {
        $idx_pn[normalizar_part_number_comparacao($pn)] = $pn;
    }
    foreach ($pns_pedido as $pn) {
        $n = normalizar_part_number_comparacao($pn);
        if (isset($mapa_equivalencia[$n]) && !isset($idx_pn[$mapa_equivalencia[$n]])) {
            $idx_pn[$mapa_equivalencia[$n]] = $pn;
        }
    }
    foreach ($itens_lote as $b) {
        $destino = null;
        foreach ([$b['part_number1'], $b['part_number2']] as $c) {
            $n = normalizar_part_number_comparacao($c);
            if (isset($idx_pn[$n])) { $destino = $idx_pn[$n]; break; }
        }
        if ($destino === null) { $lote_sem_pn[] = $b; } else { $lote_por_pn[$destino][] = $b; }
    }
}

// Preenchimento automático: para cada part number que ainda falta, escolhe as
// "falta" bipagens MAIS RECENTES do pool (a lista já está em ordem crescente
// de data/hora, então são as do fim). O botão só marca os checkboxes - o
// líder ainda revisa e clica em Salvar.
$auto_fill_ids = [];
foreach ($pool_por_pn as $pn => $lista) {
    $falta = $falta_por_pn[$pn] ?? 0;
    if ($falta <= 0) { continue; }
    foreach (array_slice(array_keys($lista), -$falta) as $id) {
        $auto_fill_ids[] = $id;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gerenciar Bipagens do Lote - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body {
            background-color: #f8f9fa;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            padding-bottom: 90px;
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
        .btn-primary {
            background-color: #3498db;
            border: none;
            font-weight: bold;
        }
        .lote-nome {
            font-family: 'Courier New', monospace;
            font-weight: bold;
        }
        .barra-salvar {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: white;
            padding: 12px 20px;
            box-shadow: 0 -2px 10px rgba(0,0,0,0.15);
            z-index: 20;
        }
        .barra-salvar .container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        tr.marcado-remover {
            background-color: #fdecea !important;
            text-decoration: line-through;
            opacity: 0.75;
        }
        tr.marcado-adicionar {
            background-color: #eafaf1 !important;
        }
        .grupo-header {
            background-color: #f8f9fa;
        }
        .grupo-header td[role="button"] {
            cursor: pointer;
            user-select: none;
        }
        .grupo-toggle-icon {
            transition: transform 0.2s ease;
            color: #6c757d;
        }
        .grupo-header td[aria-expanded="true"] .grupo-toggle-icon {
            transform: rotate(90deg);
        }
        .grupo-subtabela {
            background-color: white;
        }
        .pn-row {
            cursor: pointer;
            user-select: none;
        }
        .pn-row[aria-expanded="true"] .grupo-toggle-icon {
            transform: rotate(90deg);
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-boxes-stacked"></i> Gerenciar Bipagens do Lote</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Dashboard</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container">
        <?php if ($aviso): ?>
        <div class="alert alert-warning alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($aviso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <?php if ($sucesso): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($sucesso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-body d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <i class="fas fa-box"></i> Lote <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                    <?php if (titulo_lote($lote) !== $lote['nome']): ?>
                    <span class="text-muted small">código <?php echo htmlspecialchars($lote['nome']); ?></span>
                    <?php endif; ?>
                    <span class="badge <?php echo $classe_status; ?> ms-2"><?php echo $rotulo_status; ?></span>
                </div>
                <div class="text-muted small">Criado em <?php echo htmlspecialchars($lote['criado_em']); ?> por <?php echo htmlspecialchars($lote['usuario']); ?></div>
            </div>
        </div>

        <form method="POST" action="" id="formBipagens">
            <input type="hidden" name="action" value="salvar">
            <input type="hidden" name="id" value="<?php echo $lote_id; ?>">

        <?php if (!empty($progresso_itens)): ?>
        <div class="card mb-4">
            <div class="card-header fw-bold">
                <i class="fas fa-file-invoice"></i> Progresso do Pedido (EDI/XML)
            </div>
            <div class="card-body">
                <p class="text-muted small mb-2">
                    Clique em um <strong>part number</strong> para ver as bipagens dele: as que já estão no lote (marque para remover)
                    e as disponíveis para adicionar (dá para filtrar por data). Nada é salvo até clicar em <strong>Salvar Alterações</strong>.
                </p>
                <?php if (!empty($auto_fill_ids)): ?>
                <button type="button" class="btn btn-success btn-sm mb-2" id="btnAutoPreencher"
                        data-ids="<?php echo implode(',', $auto_fill_ids); ?>">
                    <i class="fas fa-wand-magic-sparkles"></i>
                    Preencher lote automaticamente (<?php echo count($auto_fill_ids); ?> bipagem(ns) — prioriza as mais recentes)
                </button>
                <span class="text-muted small ms-1">Marca as bipagens; revise e clique em <strong>Salvar Alterações</strong>.</span>
                <?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Part Number</th>
                                <th class="text-end">Pedido</th>
                                <th class="text-end">Bipado</th>
                                <th class="text-end">Ação</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            // Agrupamento só visual: soma "Pedido" e "Bipado" quando o
                            // mesmo part number tem mais de uma linha esperada.
                            $progresso_agrupado = [];
                            foreach ($progresso_itens as $item) {
                                $pn = $item['part_number'];
                                if (!isset($progresso_agrupado[$pn])) {
                                    $progresso_agrupado[$pn] = ['part_number' => $pn, 'esperado' => 0, 'bipado' => 0];
                                }
                                $progresso_agrupado[$pn]['esperado'] += (int)$item['esperado'];
                                $progresso_agrupado[$pn]['bipado'] += (int)$item['bipado'];
                            }
                            ?>
                            <?php foreach ($progresso_agrupado as $item): ?>
                            <?php
                            $completo = $item['bipado'] >= $item['esperado'];
                            $pool_pn = $pool_por_pn[$item['part_number']] ?? [];
                            $lote_pn = $lote_por_pn[$item['part_number']] ?? [];
                            $slug_pool = 'pool-' . md5($item['part_number']);
                            $tem_painel = !empty($pool_pn) || !empty($lote_pn);
                            $datas_pool = [];
                            foreach ($pool_pn as $b) { $datas_pool[$b['data']] = true; }
                            $datas_pool = array_keys($datas_pool);
                            sort($datas_pool);
                            ?>
                            <tr class="pn-row <?php echo $completo ? 'table-success' : 'table-danger'; ?>"<?php if ($tem_painel): ?> role="button" data-bs-toggle="collapse" data-bs-target="#<?php echo $slug_pool; ?>" aria-expanded="false"<?php endif; ?>>
                                <td>
                                    <i class="fas fa-chevron-right grupo-toggle-icon<?php echo $tem_painel ? '' : ' invisible'; ?>"></i>
                                    <span class="badge bg-dark"><?php echo htmlspecialchars($item['part_number']); ?></span>
                                </td>
                                <td class="text-end"><?php echo (int)$item['esperado']; ?></td>
                                <td class="text-end"><?php echo (int)$item['bipado']; ?></td>
                                <td class="text-end">
                                    <?php if (!empty($pool_pn)): ?>
                                    <span class="badge bg-primary"><?php echo count($pool_pn); ?> disponível(is)</span>
                                    <?php elseif ($completo): ?>
                                    <i class="fas fa-check-circle text-success"></i>
                                    <?php else: ?>
                                    <span class="text-muted small" title="Não há bipagens livres desse part number no momento">sem disponíveis</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if ($tem_painel): ?>
                            <tr>
                                <td colspan="4" class="p-0 border-0">
                                    <div class="collapse" id="<?php echo $slug_pool; ?>">
                                    <div class="p-2 border-top" style="background:#f8f9fa;">
                                        <?php if (!empty($lote_pn)): ?>
                                        <div class="small fw-bold mb-1"><i class="fas fa-list-check"></i> Neste lote (<?php echo count($lote_pn); ?>) <span class="text-muted fw-normal">— marque para remover</span></div>
                                        <?php lote_bipagens_tabela_do_lote($lote_pn, $mapa_equivalencia); ?>
                                        <?php endif; ?>
                                        <?php if (!empty($pool_pn)): ?>
                                        <div class="small fw-bold mb-1<?php echo !empty($lote_pn) ? ' mt-3' : ''; ?>"><i class="fas fa-plus"></i> Disponíveis para adicionar (<?php echo count($pool_pn); ?>)</div>
                                        <div class="d-flex flex-wrap align-items-center gap-1 mb-2">
                                            <span class="small text-muted me-1">Filtrar por data:</span>
                                            <?php foreach ($datas_pool as $d): ?>
                                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 btn-pool-data"
                                                    data-alvo="<?php echo $slug_pool; ?>" data-data="<?php echo htmlspecialchars($d, ENT_QUOTES); ?>">
                                                <?php echo htmlspecialchars($d); ?>
                                            </button>
                                            <?php endforeach; ?>
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 ms-2 btn-pool-todos" data-alvo="<?php echo $slug_pool; ?>">Marcar todos</button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 btn-pool-limpar" data-alvo="<?php echo $slug_pool; ?>">Limpar</button>
                                            <?php $falta_pn = (int)($falta_por_pn[$item['part_number']] ?? 0); ?>
                                            <span class="badge bg-warning text-dark ms-2 badge-faltam" data-base="<?php echo $falta_pn; ?>" data-alvo="<?php echo $slug_pool; ?>">
                                                faltam <?php echo $falta_pn; ?>
                                            </span>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-striped mb-0 tabela-vermais">
                                                <thead>
                                                    <tr>
                                                        <th></th><th>ID</th><th>Data</th><th>Hora</th><th>Usuário</th><th>PN Produção</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($pool_pn as $b): ?>
                                                    <tr>
                                                        <td><input type="checkbox" class="form-check-input chk-pool-item"
                                                                   value="<?php echo (int)$b['id']; ?>"
                                                                   data-data="<?php echo htmlspecialchars($b['data'], ENT_QUOTES); ?>"></td>
                                                        <td><?php echo (int)$b['id']; ?></td>
                                                        <td><?php echo htmlspecialchars($b['data']); ?></td>
                                                        <td><?php echo htmlspecialchars($b['hora']); ?></td>
                                                        <td><?php echo htmlspecialchars($b['usuario']); ?></td>
                                                        <td><?php echo lote_bipagens_badge_pn_producao($b['part_number1'], $b['part_number2'], $mapa_equivalencia); ?></td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (!empty($lote_sem_pn)): ?>
                            <tr class="pn-row table-warning" role="button" data-bs-toggle="collapse" data-bs-target="#lote-outras" aria-expanded="false">
                                <td colspan="3"><i class="fas fa-chevron-right grupo-toggle-icon"></i> <span class="fw-bold">Outras bipagens do lote</span> <span class="text-muted small">(não correspondem a nenhum part number do pedido)</span></td>
                                <td class="text-end"><span class="badge bg-secondary"><?php echo count($lote_sem_pn); ?></span></td>
                            </tr>
                            <tr>
                                <td colspan="4" class="p-0 border-0">
                                    <div class="collapse" id="lote-outras">
                                        <div class="p-2 border-top" style="background:#f8f9fa;">
                                            <div class="small fw-bold mb-1">Marque para remover</div>
                                            <?php lote_bipagens_tabela_do_lote($lote_sem_pn, $mapa_equivalencia); ?>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

            <?php if (empty($progresso_itens)): // lote manual (sem pedido): mantém as listas completas ?>
        <div class="alert alert-light border">
            <i class="fas fa-circle-info"></i> Marque as bipagens que deseja adicionar ou remover. Nada é alterado até você clicar em <strong>Salvar Alterações</strong>.
        </div>

            <div class="card mb-4">
                <div class="card-header fw-bold">
                    <i class="fas fa-list-check"></i> Bipagens neste lote (<?php echo count($itens_lote); ?>)
                </div>
                <div class="card-body p-0">
                    <?php if (empty($itens_lote)): ?>
                    <div class="alert alert-info m-3 mb-0 text-center">
                        <i class="fas fa-info-circle"></i> Este lote ainda não tem nenhuma bipagem.
                    </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped mb-0">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>ID</th>
                                    <th>Part Number Produção</th>
                                    <th>Part Number Expedição</th>
                                    <th>Data</th>
                                    <th>Hora</th>
                                    <th>Usuário</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                // Bipagens do lote agrupadas por part number de produção
                                // (mesmo critério da lista "sem lote" abaixo): um cabeçalho
                                // por part number com a QUANTIDADE somada de bipagens, e as
                                // linhas individuais dentro de um bloco recolhível.
                                foreach (agrupar_por_part_number($itens_lote) as $pn_grupo_lote => $linhas_grupo_lote):
                                    $slug_grupo_lote = 'grupo-lote-atual-' . md5($pn_grupo_lote);
                                ?>
                                <tr class="grupo-header">
                                    <td>
                                        <input type="checkbox" class="form-check-input chk-grupo-remover" title="Marcar para remover todas as bipagens deste part number" data-grupo="<?php echo $slug_grupo_lote; ?>">
                                    </td>
                                    <td colspan="6" role="button" data-bs-toggle="collapse" data-bs-target="#<?php echo $slug_grupo_lote; ?>" aria-expanded="false" aria-controls="<?php echo $slug_grupo_lote; ?>">
                                        <i class="fas fa-chevron-right grupo-toggle-icon"></i>
                                        <span class="badge bg-dark fs-6"><?php echo htmlspecialchars($pn_grupo_lote); ?></span>
                                        <span class="badge bg-secondary"><?php echo count($linhas_grupo_lote); ?> bipagem(ns)</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="7" class="p-0 border-0">
                                        <div class="collapse" id="<?php echo $slug_grupo_lote; ?>">
                                            <table class="table table-striped table-sm mb-0 grupo-subtabela">
                                                <tbody>
                                                    <?php foreach ($linhas_grupo_lote as $item): ?>
                                                    <tr class="linha-item" data-id="<?php echo (int)$item['id']; ?>">
                                                        <td>
                                                            <div class="form-check" title="Marcar para remover">
                                                                <input type="checkbox" class="form-check-input chk-remover" name="remover_ids[]" value="<?php echo (int)$item['id']; ?>">
                                                            </div>
                                                        </td>
                                                        <td><?php echo (int)$item['id']; ?></td>
                                                        <td><?php echo lote_bipagens_badge_pn_producao($item['part_number1'], $item['part_number2'], $mapa_equivalencia); ?></td>
                                                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($item['part_number2']); ?></span></td>
                                                        <td><?php echo htmlspecialchars($item['data']); ?></td>
                                                        <td><?php echo htmlspecialchars($item['hora']); ?></td>
                                                        <td><?php echo htmlspecialchars($item['usuario']); ?></td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-bold"><i class="fas fa-list"></i> Bipagens sem Lote, agrupadas por Part Number — página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_grupos_livres; ?> part number(s), <?php echo $total_livres; ?> no total)</span>
                    <div class="form-check mb-0">
                        <input type="checkbox" class="form-check-input" id="selecionarTodos">
                        <label class="form-check-label small" for="selecionarTodos">Selecionar todas (exibidas)</label>
                    </div>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($grupos_livres_pagina)): ?>
                    <div class="alert alert-info m-3 mb-0 text-center">
                        <i class="fas fa-check-circle"></i> Não há bipagens livres no momento. Todas já estão em algum lote.
                    </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>ID</th>
                                    <th>Part Number Produção</th>
                                    <th>Part Number Expedição</th>
                                    <th>Descrição</th>
                                    <th>Cliente</th>
                                    <th>Data</th>
                                    <th>Hora</th>
                                    <th>Usuário</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($grupos_livres_pagina as $pn_grupo => $linhas_grupo): ?>
                                <?php $slug_grupo = 'grupo-lb-' . md5($pn_grupo); ?>
                                <?php $primeira_linha_grupo = reset($linhas_grupo); ?>
                                <tr class="grupo-header">
                                    <td>
                                        <input type="checkbox" class="form-check-input chk-grupo" title="Selecionar todas as bipagens deste part number" data-grupo="<?php echo $slug_grupo; ?>">
                                    </td>
                                    <td colspan="8" role="button" data-bs-toggle="collapse" data-bs-target="#<?php echo $slug_grupo; ?>" aria-expanded="false" aria-controls="<?php echo $slug_grupo; ?>">
                                        <i class="fas fa-chevron-right grupo-toggle-icon"></i>
                                        <?php echo lote_bipagens_badge_pn_producao($pn_grupo, $primeira_linha_grupo['part_number2'] ?? '', $mapa_equivalencia, 'bg-dark fs-6'); ?>
                                        <span class="badge bg-secondary"><?php echo count($linhas_grupo); ?> bipagem(ns)</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="9" class="p-0 border-0">
                                        <div class="collapse" id="<?php echo $slug_grupo; ?>">
                                            <table class="table table-striped table-sm mb-0 grupo-subtabela">
                                                <tbody>
                                                    <?php foreach ($linhas_grupo as $b): ?>
                                                    <?php lote_bipagens_renderizar_linha($b, $mapa_equivalencia); ?>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
            <?php endif; ?>

            <div class="barra-salvar">
                <div class="container">
                    <span class="text-muted small" id="resumoAlteracoes">Nenhuma alteração selecionada</span>
                    <div class="d-flex gap-2">
                        <a href="dashboard.php" class="btn btn-outline-secondary" id="btnCancelar">
                            <i class="fas fa-xmark"></i> Cancelar
                        </a>
                        <button type="submit" class="btn btn-primary" id="btnSalvar" disabled>
                            <i class="fas fa-check"></i> Salvar Alterações
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const checkboxTodos = document.getElementById('selecionarTodos');
        const checkboxesAdicionar = document.querySelectorAll('.chk-adicionar');
        const checkboxesRemover = document.querySelectorAll('.chk-remover');
        const checkboxesGrupo = document.querySelectorAll('.chk-grupo');
        const resumo = document.getElementById('resumoAlteracoes');

        // "Ver mais" nas bipagens dos painéis expandidos: mostra só as
        // primeiras linhas e libera mais a cada clique. Linhas escondidas
        // continuam no form (marcar todos / preencher automático funcionam) e
        // são reveladas se forem marcadas por esses atalhos.
        const VER_MAIS_INICIAL = 10;
        const VER_MAIS_PASSO = 20;
        function revelarLinha(tr) {
            if (!tr || !tr.classList.contains('vermais-oculta')) { return; }
            tr.classList.remove('vermais-oculta', 'd-none');
            const tabela = tr.closest('table.tabela-vermais');
            if (tabela && tabela._atualizarVerMais) { tabela._atualizarVerMais(); }
        }
        document.querySelectorAll('table.tabela-vermais').forEach(tabela => {
            const linhas = Array.from(tabela.querySelectorAll('tbody tr'));
            if (linhas.length <= VER_MAIS_INICIAL) { return; }
            linhas.slice(VER_MAIS_INICIAL).forEach(tr => tr.classList.add('vermais-oculta', 'd-none'));

            const botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'btn btn-outline-secondary btn-sm w-100 mt-1';
            tabela.closest('.table-responsive').after(botao);

            tabela._atualizarVerMais = function() {
                const restantes = tabela.querySelectorAll('tbody tr.vermais-oculta').length;
                if (restantes === 0) { botao.remove(); return; }
                botao.innerHTML = '<i class="fas fa-chevron-down"></i> Ver mais (' + restantes + ' restante' + (restantes > 1 ? 's' : '') + ')';
            };
            botao.addEventListener('click', function() {
                tabela.querySelectorAll('tbody tr.vermais-oculta').forEach((tr, i) => {
                    if (i < VER_MAIS_PASSO) { tr.classList.remove('vermais-oculta', 'd-none'); }
                });
                tabela._atualizarVerMais();
            });
            tabela._atualizarVerMais();
        });
        const btnSalvar = document.getElementById('btnSalvar');

        function contarAdicionar() {
            // checkboxes marcados na lista de baixo + itens escolhidos nos painéis
            // "Escolher do pool" (viram input hidden .pool-extra dentro do form).
            return document.querySelectorAll('.chk-adicionar:checked').length
                 + document.querySelectorAll('#formBipagens input.pool-extra').length;
        }

        function atualizarResumo() {
            const marcadosAdicionar = contarAdicionar();
            const marcadosRemover = document.querySelectorAll('.chk-remover:checked').length;
            const total = marcadosAdicionar + marcadosRemover;

            if (total === 0) {
                resumo.textContent = 'Nenhuma alteração selecionada';
            } else {
                const partes = [];
                if (marcadosAdicionar > 0) partes.push(marcadosAdicionar + ' para adicionar');
                if (marcadosRemover > 0) partes.push(marcadosRemover + ' para remover');
                resumo.textContent = partes.join(' · ');
            }

            btnSalvar.disabled = total === 0;
        }

        checkboxTodos?.addEventListener('change', function() {
            checkboxesAdicionar.forEach(chk => {
                chk.checked = checkboxTodos.checked;
                chk.closest('tr').classList.toggle('marcado-adicionar', chk.checked);
            });
            checkboxesGrupo.forEach(chk => chk.checked = checkboxTodos.checked);
            atualizarResumo();
        });

        checkboxesAdicionar.forEach(chk => chk.addEventListener('change', function() {
            chk.closest('tr').classList.toggle('marcado-adicionar', chk.checked);
            atualizarResumo();
        }));

        checkboxesRemover.forEach(chk => chk.addEventListener('change', function() {
            chk.closest('tr').classList.toggle('marcado-remover', chk.checked);
            atualizarResumo();
        }));

        // Checkbox do cabeçalho de cada grupo: marca/desmarca todas as
        // bipagens daquele part number de uma vez.
        checkboxesGrupo.forEach(chkGrupo => chkGrupo.addEventListener('change', function() {
            const container = document.getElementById(chkGrupo.dataset.grupo);
            container?.querySelectorAll('.chk-adicionar').forEach(chk => {
                chk.checked = chkGrupo.checked;
                chk.closest('tr').classList.toggle('marcado-adicionar', chk.checked);
            });
            atualizarResumo();
        }));

        // Idem para os grupos de "Bipagens neste lote": o checkbox do
        // cabeçalho marca/desmarca para remover todas as bipagens daquele
        // part number de uma vez.
        document.querySelectorAll('.chk-grupo-remover').forEach(chkGrupo => chkGrupo.addEventListener('change', function() {
            const container = document.getElementById(chkGrupo.dataset.grupo);
            container?.querySelectorAll('.chk-remover').forEach(chk => {
                chk.checked = chkGrupo.checked;
                chk.closest('tr').classList.toggle('marcado-remover', chk.checked);
            });
            atualizarResumo();
        }));

        // "Escolher do pool": as bipagens escolhidas nos painéis expandidos da
        // tabela de progresso não são campos do form (para não conflitar com a
        // lista de baixo); cada checkbox marcado vira/some um input hidden
        // adicionar_ids[] dentro do form (classe .pool-extra, contado em
        // contarAdicionar()).
        const formBip = document.getElementById('formBipagens');

        function sincronizarPoolItem(chk) {
            const existente = formBip.querySelector('input.pool-extra[value="' + chk.value + '"]');
            if (chk.checked && !existente) {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'adicionar_ids[]';
                inp.value = chk.value;
                inp.className = 'pool-extra';
                formBip.appendChild(inp);
            } else if (!chk.checked && existente) {
                existente.remove();
            }
            chk.closest('tr').classList.toggle('table-primary', chk.checked);
            const alvo = chk.closest('.collapse') ? chk.closest('.collapse').id : null;
            if (alvo) { atualizarFaltam(alvo); }
        }

        // "faltam N" de cada painel = (falta base do servidor) menos as
        // bipagens marcadas nesse painel. Chega a "completo" (verde) em 0.
        function atualizarFaltam(alvo) {
            const badge = document.querySelector('.badge-faltam[data-alvo="' + alvo + '"]');
            if (!badge) { return; }
            const base = parseInt(badge.dataset.base, 10) || 0;
            const marcadas = document.querySelectorAll('#' + alvo + ' .chk-pool-item:checked').length;
            const faltam = Math.max(0, base - marcadas);
            badge.textContent = faltam === 0 ? 'completo' : ('faltam ' + faltam);
            badge.classList.toggle('bg-warning', faltam > 0);
            badge.classList.toggle('text-dark', faltam > 0);
            badge.classList.toggle('bg-success', faltam === 0);
        }

        // Limite: em cada painel só dá para marcar o que ainda falta do part
        // number (o servidor também recusa quantidade acima do pedido).
        function limitePainel(chk) {
            const alvo = chk.closest('.collapse')?.id;
            const badge = alvo ? document.querySelector('.badge-faltam[data-alvo="' + alvo + '"]') : null;
            if (!badge) { return Infinity; }
            return parseInt(badge.dataset.base, 10) || 0;
        }
        function podeMarcar(chk) {
            const alvo = chk.closest('.collapse')?.id;
            const marcadas = document.querySelectorAll('#' + alvo + ' .chk-pool-item:checked').length;
            return marcadas < limitePainel(chk);
        }
        // Marca com respeito ao limite; devolve true se marcou.
        function marcarPoolItem(chk) {
            if (chk.checked) { return false; }
            if (!podeMarcar(chk)) { return false; }
            chk.checked = true;
            revelarLinha(chk.closest('tr'));
            sincronizarPoolItem(chk);
            return true;
        }

        document.querySelectorAll('.chk-pool-item').forEach(chk => chk.addEventListener('change', function() {
            if (chk.checked) {
                chk.checked = false;              // testa o limite antes de aceitar
                if (!marcarPoolItem(chk)) {
                    const alvo = chk.closest('.collapse')?.id;
                    const badge = document.querySelector('.badge-faltam[data-alvo="' + alvo + '"]');
                    if (badge) {
                        const antes = badge.textContent;
                        badge.textContent = 'limite do pedido atingido';
                        setTimeout(() => atualizarFaltam(alvo), 1500);
                    }
                    atualizarResumo();
                    return;
                }
            } else {
                sincronizarPoolItem(chk);
            }
            atualizarResumo();
        }));

        // Estado inicial de cada badge "faltam N".
        document.querySelectorAll('.badge-faltam').forEach(b => atualizarFaltam(b.dataset.alvo));

        // Botões de filtro por data / marcar todos / limpar dentro de cada painel.
        function poolItens(alvo) {
            return document.querySelectorAll('#' + alvo + ' .chk-pool-item');
        }
        document.querySelectorAll('.btn-pool-data').forEach(btn => btn.addEventListener('click', function() {
            poolItens(btn.dataset.alvo).forEach(chk => {
                if (chk.dataset.data === btn.dataset.data) { marcarPoolItem(chk); }
            });
            atualizarResumo();
        }));
        document.querySelectorAll('.btn-pool-todos').forEach(btn => btn.addEventListener('click', function() {
            poolItens(btn.dataset.alvo).forEach(chk => { marcarPoolItem(chk); });
            atualizarResumo();
        }));
        document.querySelectorAll('.btn-pool-limpar').forEach(btn => btn.addEventListener('click', function() {
            poolItens(btn.dataset.alvo).forEach(chk => { chk.checked = false; sincronizarPoolItem(chk); });
            atualizarResumo();
        }));

        // Preencher lote automaticamente: marca as bipagens mais recentes de
        // cada part number (ids calculados no servidor) e abre os painéis
        // correspondentes para o líder revisar antes de salvar.
        const btnAutoPreencher = document.getElementById('btnAutoPreencher');
        btnAutoPreencher?.addEventListener('click', function() {
            const ids = (btnAutoPreencher.dataset.ids || '').split(',').filter(Boolean);
            let marcadas = 0;
            ids.forEach(id => {
                const chk = formBip.querySelector('.chk-pool-item[value="' + id + '"]');
                if (chk && marcarPoolItem(chk)) {
                    chk.closest('.collapse')?.classList.add('show');
                    marcadas++;
                }
            });
            atualizarResumo();
            btnAutoPreencher.disabled = true;
            btnAutoPreencher.innerHTML = '<i class="fas fa-check"></i> ' + marcadas + ' bipagem(ns) marcada(s) — revise e salve';
        });

        document.getElementById('formBipagens').addEventListener('submit', function(e) {
            const marcadosAdicionar = contarAdicionar();
            const marcadosRemover = document.querySelectorAll('.chk-remover:checked').length;
            if (marcadosAdicionar === 0 && marcadosRemover === 0) {
                e.preventDefault();
                return;
            }
            const partes = [];
            if (marcadosAdicionar > 0) partes.push(marcadosAdicionar + ' bipagem(ns) adicionada(s)');
            if (marcadosRemover > 0) partes.push(marcadosRemover + ' bipagem(ns) removida(s)');
            if (!confirm('Confirmar: ' + partes.join(' e ') + '?')) {
                e.preventDefault();
            }
        });
    </script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
