<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/parts_yorozu.php';
require_once __DIR__ . '/codigos_equivalencia.php';
exigir_lider();

$conn = get_auth_conn();

// ===== CLIENTE POR LOTE =====
// Descobre o(s) cliente(s) de cada lote a partir dos part numbers das suas
// bipagens (ver cliente_da_bipagem() em parts_yorozu.php). Feito em PHP
// porque a identificação cruza planilha + mapa de equivalência + heurística,
// o que não dá para fazer em SQL. Um lote pode ter mais de um cliente
// ("misto") ou nenhum identificado.
$clientes_por_lote = [];
foreach ($conn->query("SELECT nome FROM lotes")->fetchAll(PDO::FETCH_COLUMN) as $nome_lote) {
    $clientes_por_lote[$nome_lote] = [];
}
$stmt_cli = $conn->query("
    SELECT lote_nome, part_number1, part_number2
    FROM validacoes
    WHERE lote_nome IS NOT NULL AND lote_nome <> ''
    GROUP BY lote_nome, part_number1, part_number2
");
foreach ($stmt_cli->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $cli = cliente_da_bipagem($r['part_number1'], $r['part_number2']);
    if ($cli === null) {
        continue;
    }
    $clientes_por_lote[$r['lote_nome']][$cli] = true;
}
foreach ($clientes_por_lote as $nome_lote => $set) {
    $lista = array_keys($set);
    // ordena pelos clientes conhecidos primeiro, resto em ordem alfabética
    usort($lista, function ($a, $b) {
        $ia = array_search($a, CLIENTES_YOROZU_CONHECIDOS, true);
        $ib = array_search($b, CLIENTES_YOROZU_CONHECIDOS, true);
        $ia = $ia === false ? 99 : $ia;
        $ib = $ib === false ? 99 : $ib;
        return $ia === $ib ? strcmp($a, $b) : $ia - $ib;
    });
    $clientes_por_lote[$nome_lote] = $lista;
}

// Opções do filtro de cliente: união de todos os clientes achados.
$clientes_disponiveis = [];
foreach ($clientes_por_lote as $lista) {
    foreach ($lista as $c) {
        $clientes_disponiveis[$c] = true;
    }
}
$clientes_disponiveis = array_keys($clientes_disponiveis);
usort($clientes_disponiveis, function ($a, $b) {
    $ia = array_search($a, CLIENTES_YOROZU_CONHECIDOS, true);
    $ib = array_search($b, CLIENTES_YOROZU_CONHECIDOS, true);
    $ia = $ia === false ? 99 : $ia;
    $ib = $ib === false ? 99 : $ib;
    return $ia === $ib ? strcmp($a, $b) : $ia - $ib;
});

// Valores especiais do filtro além dos nomes de cliente.
const DASH_CLIENTE_MISTO = '__misto__';
const DASH_CLIENTE_SEM = '__sem__';

// Um lote é "misto" quando tem part numbers de montadoras diferentes.
// RENAULT e RENAULT COLÔMBIA são a mesma montadora (só muda o programa/fluxo),
// então um lote só com esses dois NÃO conta como misto - mesmo assim os dois
// badges continuam aparecendo.
function dashboard_lote_e_misto(array $clientes) {
    $familias = [];
    foreach ($clientes as $c) {
        $familias[$c === CLIENTE_RENAULT_COLOMBIA ? 'RENAULT' : $c] = true;
    }
    return count($familias) > 1;
}

// Cor Bootstrap por cliente para os badges da tela.
function dashboard_cor_cliente($cliente) {
    switch (strtoupper($cliente)) {
        case 'RENAULT': return 'bg-warning text-dark';
        case CLIENTE_RENAULT_COLOMBIA: return 'cli-colombia';
        case 'NISSAN': return 'bg-danger';
        case 'HONDA': return 'bg-primary';
        default: return 'bg-secondary';
    }
}

// Badges de cliente de um lote (recebe a lista já ordenada).
function dashboard_badges_cliente(array $clientes) {
    if (!$clientes) {
        return '<span class="text-muted" title="Nenhum part number identificado">—</span>';
    }
    $html = '';
    if (dashboard_lote_e_misto($clientes)) {
        $html .= '<span class="badge bg-dark me-1" title="Lote com part numbers de montadoras diferentes"><i class="fas fa-triangle-exclamation"></i> MISTO</span>';
    }
    foreach ($clientes as $c) {
        $html .= '<span class="badge ' . dashboard_cor_cliente($c) . ' me-1">' . htmlspecialchars($c) . '</span>';
    }
    return $html;
}

// ===== EXPORTAÇÃO PARA EXCEL (lotes finalizados) =====
// Reaproveita os filtros de busca/data já aplicados na tela (exceto o de
// status, que é forçado para "finalizado" - o verdadeiro estado final agora
// que existe a assinatura do líder depois da do motorista), mas ignora a
// paginação - traz todos os lotes finalizados que batem com o filtro. A
// Nota fica em primeiro porque é o dado usado para localizar o lote depois.
if (isset($_GET['exportar'])) {
    $where_exp = ["l.status = 'finalizado'"];
    $params_exp = [];

    $busca_exp = trim($_GET['busca'] ?? '');
    if ($busca_exp !== '') {
        $where_exp[] = "(l.nome LIKE ? OR l.placa LIKE ? OR l.motorista LIKE ? OR l.numero_nota LIKE ?)";
        $termo_exp = '%' . $busca_exp . '%';
        array_push($params_exp, $termo_exp, $termo_exp, $termo_exp, $termo_exp);
    }
    $data_de_exp = trim($_GET['data_de'] ?? '');
    if ($data_de_exp !== '') {
        $where_exp[] = "l.data_expedicao >= ?";
        $params_exp[] = $data_de_exp;
    }
    $data_ate_exp = trim($_GET['data_ate'] ?? '');
    if ($data_ate_exp !== '') {
        $where_exp[] = "l.data_expedicao <= ?";
        $params_exp[] = $data_ate_exp;
    }

    $cliente_exp = trim($_GET['cliente'] ?? '');
    if ($cliente_exp !== '') {
        $nomes_cli_exp = [];
        foreach ($clientes_por_lote as $nome_lote => $lista_cli) {
            if ($cliente_exp === DASH_CLIENTE_MISTO) {
                $ok = dashboard_lote_e_misto($lista_cli);
            } elseif ($cliente_exp === DASH_CLIENTE_SEM) {
                $ok = count($lista_cli) === 0;
            } else {
                $ok = in_array($cliente_exp, $lista_cli, true);
            }
            if ($ok) {
                $nomes_cli_exp[] = $nome_lote;
            }
        }
        if ($nomes_cli_exp) {
            $where_exp[] = "l.nome IN (" . implode(',', array_fill(0, count($nomes_cli_exp), '?')) . ")";
            array_push($params_exp, ...$nomes_cli_exp);
        } else {
            $where_exp[] = "1=0";
        }
    }

    $stmt_exp = $conn->prepare("SELECT l.* FROM lotes l WHERE " . implode(' AND ', $where_exp) . " ORDER BY l.criado_em DESC");
    $stmt_exp->execute($params_exp);
    $lotes_exp = $stmt_exp->fetchAll(PDO::FETCH_ASSOC);

    $linhas_exp = [
        ['Nota', 'Criado em', 'Placa', 'Motorista', 'Volume', 'Expedição', 'Caminhão']
    ];
    foreach ($lotes_exp as $l) {
        $linhas_exp[] = [
            $l['numero_nota'] !== null ? (string)$l['numero_nota'] : '-',
            (string)$l['criado_em'],
            $l['placa'] !== null ? (string)$l['placa'] : '-',
            $l['motorista'] !== null ? (string)$l['motorista'] : '-',
            $l['volume'] !== null ? (string)$l['volume'] : '-',
            $l['data_expedicao'] !== null ? (string)$l['data_expedicao'] : '-',
            $l['caminhao_id'] !== null ? titulo_caminhao((int)$l['caminhao_id']) : '-',
        ];
    }

    $filename_exp = "lotes_finalizados_" . date('Y-m-d_H-i-s') . ".xlsx";
    exportar_xlsx_multiplas_planilhas(['Lotes Finalizados' => $linhas_exp], $filename_exp);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'excluir_lote') {
    $resultado = excluir_lote((int)($_POST['id'] ?? 0), usuario_logado(), usuario_e_admin());
    if ($resultado === true) {
        $_SESSION['sucesso'] = "Lote excluído com sucesso. As bipagens voltaram a ficar disponíveis para um novo lote.";
    } else {
        $_SESSION['aviso'] = $resultado;
    }
    header('Location: dashboard.php');
    exit;
}

$aviso = $_SESSION['aviso'] ?? null;
$sucesso = $_SESSION['sucesso'] ?? null;
unset($_SESSION['aviso'], $_SESSION['sucesso']);

// ===== FILTROS =====
$busca = trim($_GET['busca'] ?? '');
$status_filtro = $_GET['status'] ?? '';
if (!in_array($status_filtro, ['criado', 'aguardando_assinatura', 'assinado', 'finalizado'], true)) {
    $status_filtro = '';
}
$data_de = trim($_GET['data_de'] ?? '');
$data_ate = trim($_GET['data_ate'] ?? '');

$cliente_filtro = trim($_GET['cliente'] ?? '');
$opcoes_cliente_validas = array_merge($clientes_disponiveis, [DASH_CLIENTE_MISTO, DASH_CLIENTE_SEM]);
if (!in_array($cliente_filtro, $opcoes_cliente_validas, true)) {
    $cliente_filtro = '';
}

$tem_filtro_ativo = $busca !== '' || $status_filtro !== '' || $data_de !== '' || $data_ate !== '' || $cliente_filtro !== '';

$where = [];
$params = [];

if ($busca !== '') {
    $where[] = "(l.nome LIKE ? OR l.placa LIKE ? OR l.motorista LIKE ? OR l.numero_nota LIKE ?)";
    $termo = '%' . $busca . '%';
    array_push($params, $termo, $termo, $termo, $termo);
}
if ($status_filtro !== '') {
    $where[] = "l.status = ?";
    $params[] = $status_filtro;
}
if ($data_de !== '') {
    $where[] = "l.data_expedicao >= ?";
    $params[] = $data_de;
}
if ($data_ate !== '') {
    $where[] = "l.data_expedicao <= ?";
    $params[] = $data_ate;
}
if ($cliente_filtro !== '') {
    $nomes_cli = [];
    foreach ($clientes_por_lote as $nome_lote => $lista_cli) {
        if ($cliente_filtro === DASH_CLIENTE_MISTO) {
            $ok = dashboard_lote_e_misto($lista_cli);
        } elseif ($cliente_filtro === DASH_CLIENTE_SEM) {
            $ok = count($lista_cli) === 0;
        } else {
            $ok = in_array($cliente_filtro, $lista_cli, true);
        }
        if ($ok) {
            $nomes_cli[] = $nome_lote;
        }
    }
    if ($nomes_cli) {
        $where[] = "l.nome IN (" . implode(',', array_fill(0, count($nomes_cli), '?')) . ")";
        array_push($params, ...$nomes_cli);
    } else {
        $where[] = "1=0";
    }
}

$where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$stmt_total = $conn->prepare("SELECT COUNT(*) FROM lotes l $where_sql");
$stmt_total->execute($params);
$total_lotes = (int)$stmt_total->fetchColumn();

$opcoes_tamanho_pagina = [10, 20, 50, 100];
$pg = paginacao_calcular($total_lotes, $opcoes_tamanho_pagina, 20);

// Só bipagens LIBERADAS entram em lote (ver criar_lote() em auth.php), então
// basta contar o total - não há "liberados/rejeitados" para distinguir aqui.
//
// Ordenação: agrupado por status e, dentro de cada grupo, por data mais
// recente primeiro. Quem está na etapa de coletar a assinatura do motorista
// (aguardando_assinatura) fica no topo, seguido de quem espera a assinatura
// do líder (assinado) e os caminhões prontos para finalizar (lotes finalizados
// de caminhão 'pronto' ou 'completo' com o QR de fechar ainda disponível), pois
// é o que precisa ser achado rápido; depois vêm os
// criados e, por fim, os finalizados já concluídos.
// Exceção: assim que outro caminhão é liberado para abrir, o QR de fechar dos
// anteriores fica suspenso (fechar_qr_suspenso()) e eles vão para o fim da lista.
$rank_fechar_disponivel = empty(caminhoes_liberados_para_abrir()) ? 3 : 99;
$stmt_lotes = $conn->prepare("
    SELECT l.*,
           COUNT(v.id) AS total
    FROM lotes l
    LEFT JOIN validacoes v ON v.lote_nome = l.nome
    $where_sql
    GROUP BY l.id
    ORDER BY
        CASE l.status
            WHEN 'aguardando_assinatura' THEN 1
            WHEN 'assinado' THEN 2
            WHEN 'finalizado' THEN
                CASE WHEN EXISTS (SELECT 1 FROM caminhoes c WHERE c.id = l.caminhao_id AND c.status = 'pronto')
                     THEN 3
                     WHEN EXISTS (SELECT 1 FROM caminhoes c WHERE c.id = l.caminhao_id
                         AND c.status = 'completo' AND c.id >= " . FILA_QR_PRIMEIRO_CAMINHAO . " AND c.qr_finalizado_em IS NULL)
                     THEN $rank_fechar_disponivel
                     ELSE 5 END
            WHEN 'criado' THEN 4
            ELSE 6
        END,
        l.criado_em DESC
    LIMIT ? OFFSET ?
");
$i = 1;
foreach ($params as $p) {
    $stmt_lotes->bindValue($i++, $p);
}
$stmt_lotes->bindValue($i++, $pg['tamanho_pagina'], PDO::PARAM_INT);
$stmt_lotes->bindValue($i++, $pg['offset'], PDO::PARAM_INT);
$stmt_lotes->execute();
$lotes = $stmt_lotes->fetchAll(PDO::FETCH_ASSOC);

$total_lotes_geral = (int)$conn->query("SELECT COUNT(*) FROM lotes")->fetchColumn();

$stmt_itens = $conn->prepare("SELECT * FROM validacoes WHERE lote_nome = ? ORDER BY id ASC");
$stmt_movs = $conn->prepare("SELECT * FROM lote_movimentacoes WHERE lote_id = ? ORDER BY id ASC");
$itens_por_lote = [];
$movs_por_lote = [];
foreach ($lotes as $lote) {
    $stmt_itens->execute([$lote['nome']]);
    $itens_por_lote[$lote['id']] = $stmt_itens->fetchAll(PDO::FETCH_ASSOC);

    $stmt_movs->execute([$lote['id']]);
    $movs_por_lote[$lote['id']] = $stmt_movs->fetchAll(PDO::FETCH_ASSOC);
}

$total_bipagens_livres = (int)$conn->query("SELECT COUNT(*) FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1")->fetchColumn();

// ===== AGRUPAMENTO POR CAMINHÃO =====
// Para cada caminhão representado na página atual (lotes vindos do upload de
// XML - ver criar_caminhao() em upload_xml.php), busca o caminhão e TODOS os
// seus lotes (não só os desta página) para montar o cabeçalho de grupo e a
// contagem "X/Y notas finalizadas" corretamente, mesmo se algum lote do
// mesmo caminhão estiver fora do filtro/página atual.
$caminhoes_da_pagina = array_values(array_unique(array_filter(array_column($lotes, 'caminhao_id'))));
$caminhoes_info = [];
foreach ($caminhoes_da_pagina as $caminhao_id) {
    $lotes_do_caminhao = listar_lotes_do_caminhao((int)$caminhao_id);
    $caminhoes_info[$caminhao_id] = [
        'caminhao' => buscar_caminhao((int)$caminhao_id),
        'lotes' => $lotes_do_caminhao,
        'total_notas' => count($lotes_do_caminhao),
        'notas_finalizadas' => count(array_filter($lotes_do_caminhao, function ($l) { return $l['status'] === 'finalizado'; })),
        // Todas as notas com bipagem completa? Só então dá para confirmar os dados do caminhão.
        'todas_completas' => !empty($lotes_do_caminhao) && !in_array(false, array_map(function ($l) { return lote_esperado_completo($l['id']); }, $lotes_do_caminhao), true),
    ];
}
// Controla, durante o loop de renderização da tabela, se o cabeçalho de um
// caminhão já foi exibido - evita repetir o cabeçalho a cada lote dele.
$caminhoes_ja_exibidos = [];

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard de Lotes - Sistema de Validação de Expedição YAB</title>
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
        .lote-card {
            border-left: 5px solid #3498db;
            margin-bottom: 15px;
        }
        .lote-card.status-assinado { border-left-color: #27ae60; }
        .lote-card.status-criado { border-left-color: #6c757d; }
        .lote-nome {
            font-family: 'Courier New', monospace;
            font-size: 1.2rem;
            font-weight: bold;
        }
        .stat-mini {
            text-align: center;
        }
        .stat-mini .valor {
            font-size: 1.5rem;
            font-weight: bold;
        }
        .stat-livres {
            border-left: 5px solid #f39c12;
        }
        .dados-expedicao {
            background-color: #f8f9fa;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
        }
        .dados-expedicao dt {
            font-size: 0.75rem;
            text-transform: uppercase;
            color: #6c757d;
            font-weight: bold;
        }
        .assinatura-preview {
            max-width: 220px;
            border: 1px solid #dee2e6;
            border-radius: 6px;
            background: white;
        }
        .linha-tempo {
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .linha-tempo li {
            padding: 8px 0;
            border-bottom: 1px solid #f0f0f0;
            font-size: 0.9rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .linha-tempo li:last-child { border-bottom: none; }
        .badge.cli-colombia { background-color: #16a085; color: #fff; }
        .filtro-card {
            border-left: 5px solid #3498db;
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
        .lote-table {
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            font-size: 0.9rem;
        }
        .lote-table thead th {
            background-color: #2c3e50;
            color: white;
            white-space: nowrap;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            border: none;
        }
        .lote-table tbody tr td:first-child {
            border-left: 4px solid #6c757d;
        }
        /* (O degradê das notas é relativo à 1ª célula, que é estreita; o do cabeçalho
           cobre a linha toda, por isso a porcentagem menor.)
        Cor da linha à esquerda = situação do carregamento: cinza esperando,
           azul em andamento (gradiente, mais abaixo), verde finalizado. Linhas de
           lote sem caminhão: verde só se o lote está finalizado. */
        .lote-table tbody tr.barra-esperando td:first-child {
            border-left: 7px solid #adb5bd;
        }
        .lote-table tbody tr.barra-finalizado td:first-child {
            border-left: 7px solid #198754;
            background-image: linear-gradient(90deg, rgba(25, 135, 84, .09), rgba(25, 135, 84, 0) 65%);
        }
        .lote-table tbody tr.caminhao-header td:first-child {
            border-left-width: 10px;
        }
        /* Cabeçalho do carregamento finalizado: verde claro liso, sem degradê. */
        .lote-table tbody tr.caminhao-header.barra-finalizado td {
            background-color: #d4edda;
        }
        .lote-table tbody tr.caminhao-header.barra-finalizado td:first-child {
            border-left: 10px solid #198754;
            background-image: none;
        }
        .lote-table tbody tr.separador-grupo td {
            background-color: #2c3e50;
            color: #fff;
            font-size: .75rem;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            padding: .35rem .75rem;
            border: none;
            border-left: none;
        }
        .caminhao-header td {
            background-color: #eef2f5;
            font-weight: bold;
        }
        .caminhao-header.caminhao-completo td {
            background-color: #d4edda;
        }
        .caminhao-header.caminhao-preenchido td {
            background-color: #d9effa;
        }
        /* Carregamento em andamento (o que está sendo bipado, ainda não finalizado): barra
           azul em gradiente à esquerda e um brilho que esmaece pela linha. */
        .lote-table tbody tr.cam-andamento td:first-child {
            border-left: 7px solid #0d6efd;
            border-image: linear-gradient(to bottom, #a5d0ff, #5b9dff 55%, #2a63c7) 1;
            background-image: linear-gradient(90deg, rgba(13, 110, 253, .09), rgba(13, 110, 253, 0) 65%);
        }
        /* Cabeçalho do carregamento em andamento: azul claro liso, sem degradê. */
        .lote-table tbody tr.caminhao-header.cam-andamento td {
            background-color: #d6ebfa;
        }
        .lote-table tbody tr.caminhao-header.cam-andamento td:first-child {
            border-left: 10px solid #0d6efd;
            border-image: none;
            background-image: none;
        }
        /* Botão de abrir a cancela em destaque. */
        .btn-abrir-destaque {
            font-weight: 700;
            font-size: 1rem;
            padding: .35rem 1.1rem;
            box-shadow: 0 0 0 0 rgba(25, 135, 84, .7);
            animation: pulso-abrir 1.6s infinite;
        }
        @keyframes pulso-abrir {
            70% { box-shadow: 0 0 0 10px rgba(25, 135, 84, 0); }
            100% { box-shadow: 0 0 0 0 rgba(25, 135, 84, 0); }
        }
        .selo-preenchido {
            background-color: #8fd0f0;
            color: #0b4a6b;
            font-size: .8rem;
        }
        .lote-subrow td:first-child {
            padding-left: 2rem;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-chart-bar"></i> Dashboard de Lotes</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="lotes.php" class="btn btn-outline-light me-2"><i class="fas fa-boxes"></i> Criar Lote</a>
                <a href="leituras.php" class="btn btn-outline-light me-2"><i class="fas fa-list-check"></i> Leituras</a>
                <a href="partnumbers_duplos.php" class="btn btn-outline-light me-2"><i class="fas fa-copy"></i> Etiqueta Dupla</a>
                <?php if (usuario_e_admin()): ?>
                <a href="clientes_partnumbers.php" class="btn btn-outline-light me-2"><i class="fas fa-tags"></i> Cliente / Part Number</a>
                <a href="linha_do_tempo.php" class="btn btn-outline-light me-2"><i class="fas fa-timeline"></i> Linha do Tempo</a>
                <?php endif; ?>
                <a href="Expedicao.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Voltar</a>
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
            <i class="fas fa-check-circle"></i> <?php echo $sucesso; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <div class="card mb-4 stat-livres">
            <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                    <i class="fas fa-inbox"></i> <strong>Bipagens sem lote:</strong> <?php echo $total_bipagens_livres; ?>
                </div>
                <a href="lotes.php" class="btn btn-sm btn-warning"><i class="fas fa-box-open"></i> Criar Lote Agora</a>
            </div>
        </div>


        <div class="d-flex justify-content-end mb-3">
            <a href="dashboard.php?exportar=1<?php
                echo $busca !== '' ? '&busca=' . urlencode($busca) : '';
                echo $data_de !== '' ? '&data_de=' . urlencode($data_de) : '';
                echo $data_ate !== '' ? '&data_ate=' . urlencode($data_ate) : '';
                echo $cliente_filtro !== '' ? '&cliente=' . urlencode($cliente_filtro) : '';
            ?>" class="btn btn-success btn-sm">
                <i class="fas fa-file-excel"></i> Exportar Finalizados (Excel)
            </a>
        </div>

        <div class="card mb-3 filtro-card">
            <div class="card-header filtro-toggle" role="button" data-bs-toggle="collapse" data-bs-target="#filtrosDashboard" aria-expanded="<?php echo $tem_filtro_ativo ? 'true' : 'false'; ?>" aria-controls="filtrosDashboard">
                <span><i class="fas fa-filter"></i> Filtros
                    <?php if ($tem_filtro_ativo): ?>
                    <span class="badge bg-primary ms-1">ativos</span>
                    <?php endif; ?>
                </span>
                <i class="fas fa-chevron-down filtro-toggle-icon"></i>
            </div>
            <div class="collapse<?php echo $tem_filtro_ativo ? ' show' : ''; ?>" id="filtrosDashboard">
            <div class="card-body">
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-md-4 col-lg-3">
                        <label class="form-label small fw-bold mb-1">Buscar</label>
                        <input type="text" name="busca" class="form-control form-control-sm"
                               placeholder="Lote, placa, motorista ou nota"
                               value="<?php echo htmlspecialchars($busca); ?>">
                    </div>
                    <div class="col-md-2 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="" <?php echo $status_filtro === '' ? 'selected' : ''; ?>>Todos</option>
                            <option value="criado" <?php echo $status_filtro === 'criado' ? 'selected' : ''; ?>>Criado</option>
                            <option value="aguardando_assinatura" <?php echo $status_filtro === 'aguardando_assinatura' ? 'selected' : ''; ?>>Aguardando Assinatura</option>
                            <option value="assinado" <?php echo $status_filtro === 'assinado' ? 'selected' : ''; ?>>Assinado</option>
                            <option value="finalizado" <?php echo $status_filtro === 'finalizado' ? 'selected' : ''; ?>>Finalizado</option>
                        </select>
                    </div>
                    <div class="col-md-2 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Cliente</label>
                        <select name="cliente" class="form-select form-select-sm">
                            <option value="" <?php echo $cliente_filtro === '' ? 'selected' : ''; ?>>Todos</option>
                            <?php foreach ($clientes_disponiveis as $c): ?>
                            <option value="<?php echo htmlspecialchars($c); ?>" <?php echo $cliente_filtro === $c ? 'selected' : ''; ?>><?php echo htmlspecialchars($c); ?></option>
                            <?php endforeach; ?>
                            <option value="<?php echo DASH_CLIENTE_MISTO; ?>" <?php echo $cliente_filtro === DASH_CLIENTE_MISTO ? 'selected' : ''; ?>>⚠ Misto (mais de um)</option>
                            <option value="<?php echo DASH_CLIENTE_SEM; ?>" <?php echo $cliente_filtro === DASH_CLIENTE_SEM ? 'selected' : ''; ?>>Sem identificação</option>
                        </select>
                    </div>
                    <div class="col-md-2 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Expedição de</label>
                        <input type="date" name="data_de" class="form-control form-control-sm" value="<?php echo htmlspecialchars($data_de); ?>">
                    </div>
                    <div class="col-md-2 col-lg-2">
                        <label class="form-label small fw-bold mb-1">até</label>
                        <input type="date" name="data_ate" class="form-control form-control-sm" value="<?php echo htmlspecialchars($data_ate); ?>">
                    </div>
                    <div class="col-md-2 col-lg-2 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm flex-fill"><i class="fas fa-search"></i> Filtrar</button>
                        <a href="dashboard.php" class="btn btn-outline-secondary btn-sm flex-fill">Limpar</a>
                    </div>
                </form>
            </div>
            </div>
        </div>

        <?php if ($total_lotes_geral === 0): ?>
        <div class="alert alert-light text-center py-5">
            <i class="fas fa-boxes fa-4x text-muted mb-3"></i>
            <h4 class="text-muted">Nenhum lote criado ainda</h4>
            <p class="text-muted">Acesse "Criar Lote" para agrupar as bipagens livres.</p>
        </div>
        <?php elseif ($total_lotes === 0): ?>
        <div class="alert alert-light text-center py-5">
            <i class="fas fa-filter-circle-xmark fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">Nenhum lote encontrado para esse filtro</h5>
            <a href="dashboard.php" class="btn btn-sm btn-outline-secondary mt-2">Limpar filtros</a>
        </div>
        <?php else: ?>

        <div class="d-flex justify-content-between align-items-center">
            <div class="text-muted small">Página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_lotes; ?> lote(s) encontrado(s))</div>
        </div>
        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <div class="table-responsive">
            <table class="table table-hover align-middle bg-white lote-table">
                <thead>
                    <tr>
                        <th>Lote</th>
                        <th>Status</th>
                        <th>Cliente</th>
                        <th>Criado em</th>
                        <th>Placa</th>
                        <th>Motorista</th>
                        <th>Nota</th>
                        <th>Volume</th>
                        <th>Expedição</th>
                        <th class="text-center">Bipagens</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lotes as $lote): ?>
                    <?php list($rotulo_status, $classe_status) = rotulo_status_lote($lote['status']); ?>
                    <?php
                        // Lote vindo de pedido EDI (ver upload_edi.php) só libera a
                        // confirmação dos dados de expedição depois que a bipagem
                        // cobrir a quantidade pedida de cada part number.
                        $progresso_lote = $lote['origem'] === 'edi' ? progresso_itens_esperados_lote($lote['id']) : [];
                        $lote_esperado_incompleto = !empty($progresso_lote) && !lote_esperado_completo($lote['id']);
                    ?>
                    <?php
                        // Carregamento "em andamento" = o que está sendo bipado agora: ainda não
                        // finalizado e já com bipagens vinculadas às notas (um carregamento por vez).
                        $classe_barra = $lote['status'] === 'finalizado' ? ' barra-finalizado' : '';
                        if ($lote['caminhao_id'] !== null) {
                            if (!isset($bipagens_por_caminhao)) {
                                $bipagens_por_caminhao = $conn->query("SELECT l.caminhao_id, COUNT(v.id) FROM lotes l JOIN validacoes v ON v.lote_nome = l.nome WHERE l.caminhao_id IS NOT NULL GROUP BY l.caminhao_id")->fetchAll(PDO::FETCH_KEY_PAIR);
                            }
                            if ($caminhoes_info[$lote['caminhao_id']]['caminhao']['status'] === 'completo') {
                                $classe_barra = ' barra-finalizado';
                            } elseif ((int)($bipagens_por_caminhao[$lote['caminhao_id']] ?? 0) > 0) {
                                $classe_barra = ' cam-andamento';
                            } else {
                                $classe_barra = ' barra-esperando';
                            }
                        }
                        // Separador entre o grupo dos finalizados e o dos que ainda não terminaram.
                        $grupo_linha = $classe_barra === ' barra-finalizado' ? 'finalizados' : 'andamento';
                        $mostrar_separador = isset($grupo_linha_anterior) && $grupo_linha_anterior !== $grupo_linha;
                        $grupo_linha_anterior = $grupo_linha;
                    ?>
                    <?php if ($mostrar_separador): ?>
                    <tr class="separador-grupo">
                        <td colspan="11">
                            <?php if ($grupo_linha === 'finalizados'): ?>
                            <i class="fas fa-flag-checkered"></i> Finalizados
                            <?php else: ?>
                            <i class="fas fa-truck-ramp-box"></i> Em andamento / aguardando
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php if ($lote['caminhao_id'] !== null && !isset($caminhoes_ja_exibidos[$lote['caminhao_id']])): ?>
                    <?php
                        $caminhoes_ja_exibidos[$lote['caminhao_id']] = true;
                        $info_caminhao = $caminhoes_info[$lote['caminhao_id']];
                        list($rotulo_status_cam, $classe_status_cam) = rotulo_status_caminhao($info_caminhao['caminhao']['status']);
                        $eh_completo_cam = $info_caminhao['caminhao']['status'] === 'completo';
                        // Quando cada QR foi gerado pela 1ª vez (vazio = ainda não gerado).
                        $stmt_qr_gerado = $conn->prepare("SELECT acao, MIN(gerado_em) FROM caminhao_qr_logs WHERE caminhao_id = ? AND acao IN ('ABRIR', 'FECHAR') GROUP BY acao");
                        $stmt_qr_gerado->execute([(int)$lote['caminhao_id']]);
                        $qr_gerado_cam = $stmt_qr_gerado->fetchAll(PDO::FETCH_KEY_PAIR);
                    ?>
                    <tr class="caminhao-header<?php echo $eh_completo_cam ? ' caminhao-completo' : ''; ?><?php echo $classe_barra; ?><?php echo (!$eh_completo_cam && $info_caminhao['caminhao']['status'] === 'aberto' && empty($info_caminhao['caminhao']['placa']) && $info_caminhao['todas_completas']) ? ' caminhao-preenchido' : ''; ?>">
                        <td colspan="11">
                            <?php if (usuario_e_admin()): ?>
                            <?php /* Botões de admin ficam à parte (à direita), sempre liberados em qualquer estado;
                                     os botões normais, ao lado do nome, seguem as mesmas regras do líder. */ ?>
                            <span class="float-end border rounded px-2 py-1 bg-white" title="Atalhos de admin: liberados em qualquer estado do caminhão">
                                <small class="text-muted fw-bold me-1"><i class="fas fa-user-shield"></i> Admin</small>
                                <a href="qr_cancela.php?id=<?php echo (int)$lote['caminhao_id']; ?>&acao=ABRIR" class="btn btn-sm btn-outline-dark" title="Admin: ver/gerar QR de abrir<?php echo isset($qr_gerado_cam['ABRIR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['ABRIR']) . ')' : ' (ainda não gerado)'; ?>">
                                    <i class="fas fa-qrcode"></i> Abrir<?php echo isset($qr_gerado_cam['ABRIR']) ? ' <i class="fas fa-check text-success"></i>' : ''; ?>
                                </a>
                                <a href="qr_cancela.php?id=<?php echo (int)$lote['caminhao_id']; ?>&acao=FECHAR" class="btn btn-sm btn-outline-danger" title="Admin: ver/gerar QR de fechar<?php echo isset($qr_gerado_cam['FECHAR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['FECHAR']) . ')' : ' (ainda não gerado)'; ?>">
                                    <i class="fas fa-qrcode"></i> Fechar<?php echo isset($qr_gerado_cam['FECHAR']) ? ' <i class="fas fa-check text-success"></i>' : ''; ?>
                                </a>
                            </span>
                            <?php endif; ?>
                            <?php if ($eh_completo_cam && empty($info_caminhao['caminhao']['qr_finalizado_em']) && fechar_qr_suspenso((int)$lote['caminhao_id'])): ?>
                            <span class="d-inline-block me-2" title="Outro caminhão já foi liberado para abrir - o QR de fechar deste não está mais disponível">
                                <button type="button" class="btn btn-sm btn-danger" disabled>
                                    <i class="fas fa-qrcode"></i> Fechar
                                </button>
                            </span>
                            <?php elseif ($eh_completo_cam && empty($info_caminhao['caminhao']['qr_finalizado_em'])): ?>
                            <a href="qr_cancela.php?id=<?php echo (int)$lote['caminhao_id']; ?>&acao=FECHAR" class="btn btn-sm btn-danger me-2" title="Gerar QR para fechar a cancela<?php echo isset($qr_gerado_cam['FECHAR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['FECHAR']) . ')' : ''; ?>">
                                <i class="fas fa-qrcode"></i> Fechar<?php echo isset($qr_gerado_cam['FECHAR']) ? ' <i class="fas fa-check"></i>' : ''; ?>
                            </a>
                            <?php elseif ($info_caminhao['todas_completas'] && empty($info_caminhao['caminhao']['qr_finalizado_em'])): ?>
                            <a href="qr_cancela.php?id=<?php echo (int)$lote['caminhao_id']; ?>&acao=ABRIR" class="btn btn-success me-2 btn-abrir-destaque" title="Gerar QR para abrir a cancela (todas as notas completas)<?php echo isset($qr_gerado_cam['ABRIR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['ABRIR']) . ')' : ''; ?>">
                                <i class="fas fa-qrcode"></i> Abrir<?php echo isset($qr_gerado_cam['ABRIR']) ? ' <i class="fas fa-check"></i>' : ''; ?>
                            </a>
                            <?php endif; ?>
                            <i class="fas fa-truck"></i> <?php echo htmlspecialchars(titulo_caminhao((int)$lote['caminhao_id'])); ?>
                            <span class="badge <?php echo $classe_status_cam; ?> ms-1"><?php echo htmlspecialchars($rotulo_status_cam); ?></span>
                            <span class="badge bg-light text-dark border ms-1">
                                <?php echo $info_caminhao['notas_finalizadas']; ?>/<?php echo $info_caminhao['total_notas']; ?> nota(s) finalizadas
                            </span>
                            <?php if (!empty($info_caminhao['caminhao']['placa'])): ?>
                            <span class="text-muted ms-2">
                                <?php echo htmlspecialchars($info_caminhao['caminhao']['placa']); ?> ·
                                <?php echo htmlspecialchars($info_caminhao['caminhao']['motorista']); ?> ·
                                <?php echo htmlspecialchars($info_caminhao['caminhao']['data_expedicao']); ?>
                            </span>
                            <?php endif; ?>
                            <?php if ($info_caminhao['caminhao']['status'] === 'aberto' && empty($info_caminhao['caminhao']['placa'])): ?>
                            <a href="upload_xml.php?caminhao_id=<?php echo (int)$lote['caminhao_id']; ?>" class="btn btn-sm btn-outline-primary ms-2" title="Esqueceu uma nota? Adicione outro XML a este caminhão">
                                <i class="fas fa-plus"></i> Adicionar Nota
                            </a>
                            <?php if ($info_caminhao['todas_completas']): ?>
                            <span class="badge selo-preenchido ms-2" title="Todas as notas estão com a bipagem completa">
                                <i class="fas fa-circle-check"></i> Tudo preenchido
                            </span>
                            <?php else: ?>
                            <a href="preencher_caminhao.php?id=<?php echo (int)$lote['caminhao_id']; ?>" class="btn btn-sm btn-outline-success ms-2" title="Vincula automaticamente as bipagens mais recentes a todas as notas">
                                <i class="fas fa-wand-magic-sparkles"></i> Preencher Todos
                            </a>
                            <?php endif; ?>
                            <?php if ($info_caminhao['todas_completas']): ?>
                            <a href="confirmar_caminhao.php?id=<?php echo (int)$lote['caminhao_id']; ?>" class="btn btn-sm btn-primary ms-2">
                                <i class="fas fa-clipboard-check"></i> Confirmar Dados do Caminhão
                            </a>
                            <?php else: ?>
                            <span class="d-inline-block ms-2" title="Complete a bipagem de todas as notas para confirmar o caminhão">
                                <button type="button" class="btn btn-sm btn-primary" disabled>
                                    <i class="fas fa-clipboard-check"></i> Confirmar Dados do Caminhão
                                </button>
                            </span>
                            <?php endif; ?>
                            <?php elseif ($info_caminhao['caminhao']['status'] === 'pronto'): ?>
                            <a href="confirmar_caminhao.php?id=<?php echo (int)$lote['caminhao_id']; ?>" class="btn btn-sm btn-success ms-2">
                                <i class="fas fa-flag-checkered"></i> Finalizar Caminhão
                            </a>
                            <?php elseif ($info_caminhao['caminhao']['status'] === 'completo' && usuario_e_admin()): ?>
                            <a href="confirmar_caminhao.php?id=<?php echo (int)$lote['caminhao_id']; ?>" class="btn btn-sm btn-outline-dark ms-2" title="Editar Dados (lote já finalizado - admin)">
                                <i class="fas fa-user-shield"></i> Editar Dados (Admin)
                            </a>
                            <?php endif; ?>
                            <?php
                            // Assinatura única por caminhão: uma assinatura do motorista (e uma do
                            // líder) vale para todas as notas - ver assinar_caminhao() em auth.php.
                            $status_notas_cam = array_unique(array_column($info_caminhao['lotes'], 'status'));
                            ?>
                            <?php if ($status_notas_cam === ['aguardando_assinatura']): ?>
                            <a href="assinar_lote.php?id=<?php echo (int)$lote['id']; ?>" class="btn btn-sm btn-warning ms-2" title="Uma única assinatura vale para todas as notas do caminhão">
                                <i class="fas fa-signature"></i> Coletar Assinatura (caminhão)
                            </a>
                            <?php elseif ($status_notas_cam === ['assinado']): ?>
                            <a href="assinar_lote_lider.php?id=<?php echo (int)$lote['id']; ?>" class="btn btn-sm btn-dark ms-2" title="Uma única assinatura finaliza todas as notas do caminhão">
                                <i class="fas fa-user-check"></i> Assinatura do Líder (caminhão)
                            </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <tr class="linha-lote status-<?php echo htmlspecialchars($lote['status']); ?><?php echo $lote['caminhao_id'] !== null ? ' lote-subrow' : ''; ?><?php echo $classe_barra; ?>">
                        <td>
                            <span class="lote-nome"><i class="fas fa-box"></i> <?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                            <?php if (titulo_lote($lote) !== $lote['nome']): ?>
                            <br><small class="text-muted">código <?php echo htmlspecialchars($lote['nome']); ?></small>
                            <?php endif; ?>
                            <?php if ($lote['origem'] === 'edi'): ?>
                            <span class="badge bg-info text-dark" title="Criado a partir de um pedido XML"><i class="fas fa-file-import"></i> XML</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?php echo $classe_status; ?>"><?php echo $rotulo_status; ?></span></td>
                        <td><?php echo dashboard_badges_cliente($clientes_por_lote[$lote['nome']] ?? []); ?></td>
                        <td>
                            <small><?php echo htmlspecialchars($lote['criado_em']); ?><br>
                            <span class="text-muted">por <?php echo htmlspecialchars($lote['usuario']); ?></span></small>
                        </td>
                        <td><?php echo $lote['placa'] !== null ? htmlspecialchars($lote['placa']) : '<span class="text-muted">-</span>'; ?></td>
                        <td><?php echo $lote['motorista'] !== null ? htmlspecialchars($lote['motorista']) : '<span class="text-muted">-</span>'; ?></td>
                        <td><?php echo $lote['numero_nota'] !== null ? htmlspecialchars($lote['numero_nota']) : '<span class="text-muted">-</span>'; ?></td>
                        <td><?php echo $lote['volume'] !== null ? htmlspecialchars($lote['volume']) : '<span class="text-muted">-</span>'; ?></td>
                        <td><?php echo $lote['data_expedicao'] !== null ? htmlspecialchars($lote['data_expedicao']) : '<span class="text-muted">-</span>'; ?></td>
                        <td class="text-center"><span class="badge bg-light text-dark border"><?php echo (int)$lote['total']; ?></span></td>
                        <td class="text-end text-nowrap">
                            <?php if ($lote['status'] === 'criado' && $lote_esperado_incompleto): ?>
                            <a href="lote_bipagens.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-outline-danger" title="Continuar Bipagem - pedido ainda incompleto">
                                <i class="fas fa-barcode"></i>
                                <?php
                                    $qtd_completos = count(array_filter($progresso_lote, function ($i) { return $i['completo']; }));
                                    echo $qtd_completos . '/' . count($progresso_lote);
                                ?>
                            </a>
                            <?php elseif ($lote['status'] === 'criado' && $lote['caminhao_id'] === null): ?>
                            <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-primary" title="Confirmar Dados">
                                <i class="fas fa-clipboard-check"></i>
                            </a>
                            <?php elseif ($lote['status'] === 'aguardando_assinatura'): ?>
                            <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-outline-primary" title="Editar Dados">
                                <i class="fas fa-pen"></i>
                            </a>
                            <?php if ($lote['caminhao_id'] === null): ?>
                            <a href="assinar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-warning" title="Coletar Assinatura">
                                <i class="fas fa-signature"></i>
                            </a>
                            <?php endif; ?>
                            <?php elseif ($lote['status'] === 'assinado' && $lote['caminhao_id'] === null): ?>
                            <a href="assinar_lote_lider.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-dark" title="Assinatura do Líder">
                                <i class="fas fa-user-check"></i>
                            </a>
                            <?php endif; ?>
                            <?php if (in_array($lote['status'], ['assinado', 'finalizado'], true) && $lote['caminhao_id'] === null && usuario_e_admin()): ?>
                            <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-outline-dark" title="Editar Dados (lote já assinado/finalizado - admin)">
                                <i class="fas fa-user-shield"></i>
                            </a>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalLote<?php echo $lote['id']; ?>" title="Ver Detalhes">
                                <i class="fas fa-eye"></i>
                            </button>
                            <?php
                            // Exclusão só para lotes não concluídos (não finalizados) - o admin
                            // pode excluir qualquer um, os demais só os que eles mesmos criaram.
                            $pode_excluir = $lote['status'] !== 'finalizado' && (usuario_e_admin() || $lote['usuario'] === usuario_logado());
                            if ($pode_excluir):
                            ?>
                            <button type="button" class="btn btn-sm btn-outline-danger" title="Excluir Lote"
                                    data-bs-toggle="modal" data-bs-target="#modalExcluirLote"
                                    data-lote-id="<?php echo $lote['id']; ?>" data-lote-nome="<?php echo htmlspecialchars($lote['nome'], ENT_QUOTES); ?>">
                                <i class="fas fa-trash"></i>
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php foreach ($lotes as $lote): ?>
        <?php list($rotulo_status, $classe_status) = rotulo_status_lote($lote['status']); ?>
        <div class="modal fade" id="modalLote<?php echo $lote['id']; ?>" tabindex="-1">
            <div class="modal-dialog modal-xl">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-box"></i> Lote <?php echo htmlspecialchars(titulo_lote($lote)); ?>
                            <?php if (titulo_lote($lote) !== $lote['nome']): ?>
                            <small class="text-muted">(<?php echo htmlspecialchars($lote['nome']); ?>)</small>
                            <?php endif; ?>
                            <span class="badge <?php echo $classe_status; ?>"><?php echo $rotulo_status; ?></span>
                            <?php echo dashboard_badges_cliente($clientes_por_lote[$lote['nome']] ?? []); ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">

                        <?php if ($lote['status'] !== 'criado'): ?>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <dt class="text-uppercase text-muted mb-0" style="font-size:0.75rem;">Dados de Expedição</dt>
                            <?php if ($lote['status'] === 'aguardando_assinatura'): ?>
                            <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-outline-primary">
                                <i class="fas fa-pen"></i> Editar Dados
                            </a>
                            <?php endif; ?>
                        </div>
                        <div class="dados-expedicao row">
                            <div class="col-md-2">
                                <dt>Placa</dt>
                                <dd><?php echo htmlspecialchars($lote['placa']); ?></dd>
                            </div>
                            <div class="col-md-3">
                                <dt>Motorista</dt>
                                <dd><?php echo htmlspecialchars($lote['motorista']); ?></dd>
                            </div>
                            <div class="col-md-2">
                                <dt>Data de Expedição</dt>
                                <dd><?php echo htmlspecialchars($lote['data_expedicao']); ?></dd>
                            </div>
                            <div class="col-md-2">
                                <dt>Número da Nota</dt>
                                <dd><?php echo $lote['numero_nota'] !== null ? htmlspecialchars($lote['numero_nota']) : '-'; ?></dd>
                            </div>
                            <div class="col-md-3">
                                <dt>Volume</dt>
                                <dd><?php echo htmlspecialchars($lote['volume']); ?></dd>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="row mb-3">
                            <?php if (in_array($lote['status'], ['assinado', 'finalizado'], true)): ?>
                            <div class="col-md-4">
                                <dt class="text-uppercase text-muted" style="font-size:0.75rem;">Assinatura de <?php echo htmlspecialchars($lote['assinatura_nome']); ?> (motorista)</dt>
                                <img src="<?php echo htmlspecialchars($lote['assinatura_imagem']); ?>" class="assinatura-preview" alt="Assinatura do motorista">
                            </div>
                            <?php endif; ?>
                            <?php if ($lote['status'] === 'finalizado'): ?>
                            <div class="col-md-4">
                                <dt class="text-uppercase text-muted" style="font-size:0.75rem;">Assinatura de <?php echo htmlspecialchars($lote['finalizado_por']); ?> (líder)</dt>
                                <img src="<?php echo htmlspecialchars($lote['lider_assinatura_imagem']); ?>" class="assinatura-preview" alt="Assinatura do líder">
                            </div>
                            <?php endif; ?>
                            <?php
                                $col_timeline = '12';
                                if ($lote['status'] === 'assinado') { $col_timeline = '8'; }
                                elseif ($lote['status'] === 'finalizado') { $col_timeline = '4'; }
                            ?>
                            <div class="col-md-<?php echo $col_timeline; ?>">
                                <dt class="text-uppercase text-muted mb-2" style="font-size:0.75rem;">Linha do Tempo</dt>
                                <ul class="linha-tempo">
                                    <?php foreach ($movs_por_lote[$lote['id']] as $mov): ?>
                                    <?php list($rotulo_acao, $classe_acao) = rotulo_acao_movimentacao($mov['acao']); ?>
                                    <li>
                                        <span><span class="badge <?php echo $classe_acao; ?>"><?php echo $rotulo_acao; ?></span> por <?php echo htmlspecialchars($mov['usuario']); ?></span>
                                        <small class="text-muted"><?php echo htmlspecialchars($mov['data_hora']); ?></small>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <dt class="text-uppercase text-muted mb-0" style="font-size:0.75rem;">Bipagens do Lote</dt>
                            <?php if ($lote['status'] !== 'finalizado' || usuario_e_admin()): ?>
                            <a href="lote_bipagens.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-outline-primary">
                                <i class="fas fa-pen-to-square"></i> Adicionar / Remover Bipagens
                            </a>
                            <?php endif; ?>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-striped table-sm">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Cliente</th>
                                        <th>Part Number Produção</th>
                                        <th>Part Number Expedição</th>
                                        <th>Resultado</th>
                                        <th>Data</th>
                                        <th>Hora</th>
                                        <th>Usuário</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($itens_por_lote[$lote['id']] as $item): ?>
                                    <?php
                                    $cli_item = cliente_da_bipagem($item['part_number1'], $item['part_number2']);
                                    $clientes_lote_atual = $clientes_por_lote[$lote['nome']] ?? [];
                                    $item_destoa = $cli_item !== null && dashboard_lote_e_misto($clientes_lote_atual);
                                    ?>
                                    <tr<?php echo $item_destoa ? ' class="table-warning"' : ''; ?>>
                                        <td><?php echo (int)$item['id']; ?></td>
                                        <td>
                                            <?php if ($cli_item !== null): ?>
                                            <span class="badge <?php echo dashboard_cor_cliente($cli_item); ?>"><?php echo htmlspecialchars($cli_item); ?></span>
                                            <?php else: ?>
                                            <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="badge bg-dark"><?php echo htmlspecialchars($item['part_number1']); ?></span></td>
                                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($item['part_number2']); ?></span></td>
                                        <td>
                                            <?php if ($item['resultado'] === 'LIBERADO'): ?>
                                            <span class="badge bg-success">LIBERADO</span>
                                            <?php else: ?>
                                            <span class="badge bg-danger">REJEITADO</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($item['data']); ?></td>
                                        <td><?php echo htmlspecialchars($item['hora']); ?></td>
                                        <td><?php echo htmlspecialchars($item['usuario']); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php
                    // Botão de ação duplicado aqui no rodapé do modal para melhorar o
                    // fluxo do operador: assim ele segue direto para confirmar os dados
                    // sem precisar fechar o modal e procurar o botão na linha da tabela.
                    ?>
                    <div class="modal-footer">
                        <?php if ($lote['status'] === 'criado' && $lote['caminhao_id'] === null): ?>
                        <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-primary">
                            <i class="fas fa-clipboard-check"></i> Confirmar Dados
                        </a>
                        <?php elseif ($lote['status'] === 'aguardando_assinatura'): ?>
                        <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-outline-primary">
                            <i class="fas fa-pen"></i> Editar Dados
                        </a>
                        <?php if ($lote['caminhao_id'] === null): ?>
                        <a href="assinar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-warning">
                            <i class="fas fa-signature"></i> Coletar Assinatura
                        </a>
                        <?php endif; ?>
                        <?php elseif ($lote['status'] === 'assinado' && $lote['caminhao_id'] === null): ?>
                        <a href="assinar_lote_lider.php?id=<?php echo $lote['id']; ?>" class="btn btn-dark">
                            <i class="fas fa-user-check"></i> Assinatura do Líder
                        </a>
                        <?php endif; ?>
                        <?php if (in_array($lote['status'], ['assinado', 'finalizado'], true) && $lote['caminhao_id'] === null && usuario_e_admin()): ?>
                        <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-outline-dark">
                            <i class="fas fa-user-shield"></i> Editar Dados (Admin)
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <?php endif; ?>
    </div>

    <!-- Modal de confirmação de exclusão de lote - único, reaproveitado por
         todos os botões de excluir (preenchido via JS com o lote clicado) -
         substitui o confirm() nativo do navegador. -->
    <div class="modal fade" id="modalExcluirLote" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header border-0">
                    <h5 class="modal-title"><i class="fas fa-triangle-exclamation text-danger"></i> Excluir Lote</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-1">Tem certeza que deseja excluir o lote <strong class="lote-nome" id="modalExcluirLoteNome"></strong>?</p>
                    <p class="text-muted small mb-0">As bipagens deste lote voltarão a ficar sem lote, disponíveis para entrar em um novo agrupamento. Esta ação não pode ser desfeita.</p>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <form method="POST" action="" id="formExcluirLote">
                        <input type="hidden" name="action" value="excluir_lote">
                        <input type="hidden" name="id" id="modalExcluirLoteId" value="">
                        <button type="submit" class="btn btn-danger"><i class="fas fa-trash"></i> Excluir Lote</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.getElementById('modalExcluirLote').addEventListener('show.bs.modal', function (evento) {
            var botao = evento.relatedTarget;
            document.getElementById('modalExcluirLoteNome').textContent = botao.dataset.loteNome;
            document.getElementById('modalExcluirLoteId').value = botao.dataset.loteId;
        });
    </script>
</body>
</html>
