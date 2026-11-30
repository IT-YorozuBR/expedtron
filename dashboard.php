<?php
// DASHBOARD DE CARREGAMENTOS: uma linha por caminhão (carregamento), com status, QR de
// abrir/fechar e as ações do caminhão. As notas (lotes) ficam na página notas.php.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
exigir_lider();

$conn = get_auth_conn();

$aviso = $_SESSION['aviso'] ?? null;
$sucesso = $_SESSION['sucesso'] ?? null;
unset($_SESSION['aviso'], $_SESSION['sucesso']);

// ===== FILTROS =====
$busca = trim($_GET['busca'] ?? '');
$status_filtro = $_GET['status'] ?? '';
if (!in_array($status_filtro, ['aberto', 'pronto', 'completo'], true)) {
    $status_filtro = '';
}

$cliente_filtro = trim($_GET['cliente'] ?? '');
$qr_filtro = $_GET['qr'] ?? '';
if (!in_array($qr_filtro, ['fechar_pendente', 'finalizado'], true)) {
    $qr_filtro = '';
}
$ordem_filtro = $_GET['ordem'] ?? '';
if (!in_array($ordem_filtro, ['recentes', 'antigos'], true)) {
    $ordem_filtro = '';
}
$data_de = $_GET['de'] ?? '';
$data_ate = $_GET['ate'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_de)) { $data_de = ''; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_ate)) { $data_ate = ''; }
if ($data_de !== '' && $data_ate !== '' && $data_de > $data_ate) {
    list($data_de, $data_ate) = [$data_ate, $data_de];
}
$filtros_ativos = ($busca !== '' || $status_filtro !== '' || $cliente_filtro !== '' || $qr_filtro !== ''
    || $data_de !== '' || $data_ate !== '' || $ordem_filtro !== '');

$where = ["EXISTS (SELECT 1 FROM lotes lx WHERE lx.caminhao_id = c.id)"];
$params = [];
if ($busca !== '') {
    // Carregamento, placa/motorista, nota, lote e também part number / RAN / delivery note
    // dos itens esperados das notas do carregamento.
    $termo = '%' . $busca . '%';
    $where[] = "(c.id = ? OR c.placa LIKE ? OR c.motorista LIKE ? OR EXISTS (
        SELECT 1 FROM lotes lb WHERE lb.caminhao_id = c.id
          AND (lb.nome LIKE ? OR lb.numero_nota LIKE ? OR lb.placa LIKE ?
               OR EXISTS (SELECT 1 FROM lote_itens_esperados li WHERE li.lote_id = lb.id
                          AND (li.part_number LIKE ? OR li.ran_no LIKE ? OR li.delivery_note_no LIKE ?)))))";
    array_push($params, ctype_digit($busca) ? (int)$busca : 0, $termo, $termo, $termo, $termo, $termo, $termo, $termo, $termo);
}
if ($status_filtro !== '') {
    $where[] = "c.status = ?";
    $params[] = $status_filtro;
}
if ($cliente_filtro !== '') {
    $where[] = "c.cliente = ?";
    $params[] = $cliente_filtro;
}
if ($qr_filtro === 'fechar_pendente') {
    $where[] = "c.status = 'completo' AND c.qr_finalizado_em IS NULL";
} elseif ($qr_filtro === 'finalizado') {
    $where[] = "c.qr_finalizado_em IS NOT NULL";
}
if ($data_de !== '') {
    $where[] = "substr(c.criado_em, 1, 10) >= ?";
    $params[] = $data_de;
}
if ($data_ate !== '') {
    $where[] = "substr(c.criado_em, 1, 10) <= ?";
    $params[] = $data_ate;
}
// Clientes existentes, para o <select> de cliente.
$clientes_opcoes = $conn->query("SELECT DISTINCT cliente FROM caminhoes WHERE cliente IS NOT NULL AND cliente <> '' ORDER BY cliente")->fetchAll(PDO::FETCH_COLUMN);
$where_sql = 'WHERE ' . implode(' AND ', $where);

$stmt_total = $conn->prepare("SELECT COUNT(*) FROM caminhoes c $where_sql");
$stmt_total->execute($params);
$total_cams = (int)$stmt_total->fetchColumn();
$total_cams_geral = (int)$conn->query("SELECT COUNT(*) FROM caminhoes c WHERE EXISTS (SELECT 1 FROM lotes lx WHERE lx.caminhao_id = c.id)")->fetchColumn();

$opcoes_tamanho_pagina = [10, 20, 50, 100];
$pg = paginacao_calcular($total_cams, $opcoes_tamanho_pagina, 20);

// Ordenação: carregamentos ainda não concluídos primeiro (os mais novos no topo), depois os
// completos com o QR de fechar ainda pendente, por fim os já encerrados.
$ordem_sql = "ORDER BY
        CASE WHEN c.status != 'completo' AND EXISTS (
                  SELECT 1 FROM lotes lb JOIN validacoes vb ON vb.lote_nome = lb.nome
                  WHERE lb.caminhao_id = c.id) THEN 0
             WHEN c.status != 'completo' THEN 1
             WHEN c.qr_finalizado_em IS NULL THEN 2
             ELSE 3 END,
        c.id DESC";
if ($ordem_filtro === 'recentes') { $ordem_sql = "ORDER BY c.id DESC"; }
elseif ($ordem_filtro === 'antigos') { $ordem_sql = "ORDER BY c.id ASC"; }
$stmt_cams = $conn->prepare("SELECT c.id FROM caminhoes c $where_sql $ordem_sql LIMIT ? OFFSET ?");
$i = 1;
foreach ($params as $p) {
    $stmt_cams->bindValue($i++, $p);
}
$stmt_cams->bindValue($i++, $pg['tamanho_pagina'], PDO::PARAM_INT);
$stmt_cams->bindValue($i++, $pg['offset'], PDO::PARAM_INT);
$stmt_cams->execute();
$caminhoes_da_pagina = array_map('intval', $stmt_cams->fetchAll(PDO::FETCH_COLUMN));

$total_bipagens_livres = (int)$conn->query("SELECT COUNT(*) FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1")->fetchColumn();

// Regra da fila da cancela: calculada aqui para avisar ANTES do clique. null = liberado.
$motivos_fila = [];
$caminhoes_info = [];
$bipagens_por_caminhao = [];
$stmt_bip = $conn->prepare("SELECT COUNT(v.id) FROM lotes l JOIN validacoes v ON v.lote_nome = l.nome WHERE l.caminhao_id = ?");
// Carregamento "em andamento" (o que segura a fila da cancela): ganha um card de destaque
// no topo, separado da lista. Com filtro/busca ativo a lista se comporta como sempre.
$destaque_id = null;
$destaque_pend = null;
if (!$filtros_ativos) {
    $destaque_pend = caminhao_com_qr_pendente(0);
    if ($destaque_pend !== null) {
        $destaque_id = (int)$destaque_pend['id'];
    }
}
$ids_para_carregar = $caminhoes_da_pagina;
if ($destaque_id !== null && !in_array($destaque_id, $ids_para_carregar, true)) {
    $ids_para_carregar[] = $destaque_id;
}
foreach ($ids_para_carregar as $caminhao_id) {
    $motivos_fila[$caminhao_id] = motivo_fila_qr_bloqueada($caminhao_id);
    $lotes_do_caminhao = listar_lotes_do_caminhao($caminhao_id);
    $caminhoes_info[$caminhao_id] = [
        'caminhao' => buscar_caminhao($caminhao_id),
        'lotes' => $lotes_do_caminhao,
        'total_notas' => count($lotes_do_caminhao),
        'notas_finalizadas' => count(array_filter($lotes_do_caminhao, function ($l) { return $l['status'] === 'finalizado'; })),
        // Todas as notas com bipagem completa? Só então dá para confirmar os dados do caminhão.
        'todas_completas' => !empty($lotes_do_caminhao) && !in_array(false, array_map(function ($l) { return lote_esperado_completo($l['id']); }, $lotes_do_caminhao), true),
    ];
    $stmt_bip->execute([$caminhao_id]);
    $bipagens_por_caminhao[$caminhao_id] = (int)$stmt_bip->fetchColumn();
}

// Botão de preencher/editar bipagens: link normal, ou "#" + motivo quando o caminhão está
// bloqueado pela fila (o JS no fim da página mostra o aviso no clique).
function dash_href_fila(array $motivos_fila, $caminhao_id, $url) {
    $motivo = $caminhao_id !== null ? ($motivos_fila[$caminhao_id] ?? null) : null;
    if ($motivo === null) {
        return 'href="' . $url . '"';
    }
    return 'href="#" data-motivo-fila="' . htmlspecialchars($motivo, ENT_QUOTES) . '"';
}

// Botões de ação de um carregamento (mesmos na linha da tabela e no card de destaque).
function dash_botoes_caminhao($cid, array $info_caminhao, array $motivos_fila) {
    $eh_completo_cam = $info_caminhao['caminhao']['status'] === 'completo';
    $primeiro_lote_id = $info_caminhao['lotes'][0]['id'] ?? 0;
    $stmt = get_auth_conn()->prepare("SELECT acao, MIN(gerado_em) FROM caminhao_qr_logs WHERE caminhao_id = ? AND acao IN ('ABRIR', 'FECHAR') GROUP BY acao");
    $stmt->execute([$cid]);
    $qr_gerado_cam = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
?>
        <?php if ($eh_completo_cam && empty($info_caminhao['caminhao']['qr_finalizado_em']) && fechar_qr_suspenso((int)$cid)): ?>
        <?php /* QR de fechar suspenso (outro caminhão já liberado para abrir): sem botão. */ ?>
        <?php elseif ($eh_completo_cam && empty($info_caminhao['caminhao']['qr_finalizado_em'])): ?>
        <a href="qr_cancela.php?id=<?php echo (int)$cid; ?>&acao=FECHAR" class="btn btn-sm btn-danger" title="Gerar QR para fechar a cancela<?php echo isset($qr_gerado_cam['FECHAR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['FECHAR']) . ')' : ''; ?>">
            <i class="fas fa-qrcode"></i> Fechar<?php echo isset($qr_gerado_cam['FECHAR']) ? ' <i class="fas fa-check"></i>' : ''; ?>
        </a>
        <?php elseif ($info_caminhao['todas_completas'] && empty($info_caminhao['caminhao']['qr_finalizado_em'])): ?>
        <a href="qr_cancela.php?id=<?php echo (int)$cid; ?>&acao=ABRIR" class="btn btn-success btn-abrir-destaque" title="Gerar QR para abrir a cancela (todas as notas completas)<?php echo isset($qr_gerado_cam['ABRIR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['ABRIR']) . ')' : ''; ?>">
            <i class="fas fa-qrcode"></i> Abrir<?php echo isset($qr_gerado_cam['ABRIR']) ? ' <i class="fas fa-check"></i>' : ''; ?>
        </a>
        <?php endif; ?>
        <a href="notas.php?caminhao_id=<?php echo (int)$cid; ?>" class="btn btn-sm btn-outline-secondary" title="Abrir a página de Notas só com as notas deste carregamento"><i class="fas fa-file-invoice"></i> Ver notas</a>
        <?php if ($info_caminhao['caminhao']['status'] === 'aberto' && empty($info_caminhao['caminhao']['placa'])): ?>
        <a href="upload_xml.php?caminhao_id=<?php echo (int)$cid; ?>" class="btn btn-sm btn-outline-primary" title="Esqueceu uma nota? Adicione outro XML a este caminhão">
            <i class="fas fa-plus"></i> Adicionar Nota
        </a>
        <?php if ($info_caminhao['todas_completas']): ?>
        <span class="badge selo-preenchido" title="Todas as notas estão com a bipagem completa">
            <i class="fas fa-circle-check"></i> Tudo preenchido
        </span>
        <?php else: ?>
        <a <?php echo dash_href_fila($motivos_fila, (int)$cid, 'preencher_caminhao.php?id=' . (int)$cid); ?> class="btn btn-sm btn-outline-success" title="Vincula automaticamente as bipagens mais recentes a todas as notas">
            <i class="fas fa-wand-magic-sparkles"></i> Preencher Todos
        </a>
        <?php endif; ?>
        <?php if ($info_caminhao['todas_completas']): ?>
        <a href="confirmar_caminhao.php?id=<?php echo (int)$cid; ?>" class="btn btn-sm btn-primary">
            <i class="fas fa-clipboard-check"></i> Confirmar Dados do Caminhão
        </a>
        <?php else: ?>
        <span class="d-inline-block" title="Complete a bipagem de todas as notas para confirmar o caminhão">
            <button type="button" class="btn btn-sm btn-primary" disabled>
                <i class="fas fa-clipboard-check"></i> Confirmar Dados do Caminhão
            </button>
        </span>
        <?php endif; ?>
        <?php elseif ($info_caminhao['caminhao']['status'] === 'pronto'): ?>
        <a href="confirmar_caminhao.php?id=<?php echo (int)$cid; ?>" class="btn btn-sm btn-success">
            <i class="fas fa-flag-checkered"></i> Finalizar Caminhão
        </a>
        <?php elseif ($info_caminhao['caminhao']['status'] === 'completo' && usuario_e_admin()): ?>
        <a href="confirmar_caminhao.php?id=<?php echo (int)$cid; ?>" class="btn btn-sm btn-outline-dark" title="Editar Dados (lote já finalizado - admin)">
            <i class="fas fa-user-shield"></i> Editar Dados (Admin)
        </a>
        <?php endif; ?>
        <?php
        // Assinatura única por caminhão: uma assinatura do motorista (e uma do
        // líder) vale para todas as notas - ver assinar_caminhao() em auth.php.
        $status_notas_cam = array_unique(array_column($info_caminhao['lotes'], 'status'));
        ?>
        <?php if ($status_notas_cam === ['aguardando_assinatura']): ?>
        <a href="assinar_lote.php?id=<?php echo (int)$primeiro_lote_id; ?>" class="btn btn-sm btn-warning" title="Uma única assinatura vale para todas as notas do caminhão">
            <i class="fas fa-signature"></i> Coletar Assinatura (caminhão)
        </a>
        <?php elseif ($status_notas_cam === ['assinado']): ?>
        <a href="assinar_lote_lider.php?id=<?php echo (int)$primeiro_lote_id; ?>" class="btn btn-sm btn-dark" title="Uma única assinatura finaliza todas as notas do caminhão">
            <i class="fas fa-user-check"></i> Assinatura do Líder (caminhão)
        </a>
        <?php endif; ?>
<?php
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Carregamentos - Sistema de Validação de Expedição YAB</title>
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
        /* Linha divisória entre carregamentos finalizados: cada cabeçalho fechado ganha
           uma linha grossa no topo, separando um carregamento do anterior. Não aparece no
           primeiro (logo abaixo do título) nem logo depois da faixa "Finalizados". */
        .lote-table tbody tr.caminhao-header.barra-finalizado:not(:first-child) > td {
            border-top: 4px solid #198754;
        }
        .lote-table tbody tr.separador-grupo + tr.caminhao-header.barra-finalizado > td {
            border-top: none;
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
        tr.cam-filho { display: none; }
        tr.cam-filho.cam-aberto { display: table-row; }
        .titulo-cam-toggle { cursor: pointer; }
        /* Card do carregamento em andamento (o que segura a fila da cancela). */
        .card.destaque-andamento { border: 2px solid #0d6efd; box-shadow: 0 4px 18px rgba(13, 110, 253, .25); overflow: hidden; }
        .destaque-topo { background: linear-gradient(90deg, #0d6efd, #3d8bfd); color: #fff; padding: .6rem 1rem; gap: .5rem; }
        .destaque-pulso { display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: #fff; margin-right: .5rem; animation: destaque-pulso 1.4s infinite; }
        @keyframes destaque-pulso { 0% { box-shadow: 0 0 0 0 rgba(255,255,255,.8); } 70% { box-shadow: 0 0 0 9px rgba(255,255,255,0); } 100% { box-shadow: 0 0 0 0 rgba(255,255,255,0); } }
        .destaque-notas { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: .75rem; }
        .destaque-nota { border: 1px solid #dee2e6; border-left: 4px solid #0d6efd; border-radius: 8px; padding: .6rem .75rem; background: #fff; }
        .destaque-nota { display: block; color: inherit; text-decoration: none; transition: box-shadow .15s, transform .15s; }
        .destaque-nota:hover { color: inherit; box-shadow: 0 3px 10px rgba(13,110,253,.25); transform: translateY(-1px); }
        .destaque-nota.ok { border-left-color: #198754; background: #f4fbf6; }
        .pn-chip { font-weight: 500; font-size: .78rem; }
        /* Cabeçalho do carregamento em 2 linhas fixas: título/situação em cima, botões embaixo. */
        .cam-linha-titulo { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; }
        .cam-linha-botoes { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-top: .5rem; padding-left: 2.2rem; }
        .cam-linha-botoes .btn-abrir-destaque { font-size: .875rem; padding: .25rem .6rem; }
        /* Notas (2º nível) e part numbers (3º nível) do carregamento expandido. */
        .lote-table tbody tr.nota-row td { background-color: #fff; font-weight: 500; padding-left: 2.5rem; border-left: 4px solid #adb5bd; }
        .lote-table tbody tr.pn-row td { background-color: #fafbfc; font-size: .85rem; padding-left: 5.5rem; border-left: 4px solid #dee2e6; }
        .btn-toggle-cam { padding: 0 .4rem; margin-right: .5rem; line-height: 1.6; }
        .btn-toggle-cam i { transition: transform .15s; }
        .btn-toggle-cam[aria-expanded="true"] i { transform: rotate(90deg); }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-truck"></i> Dashboard de Carregamentos</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="upload_xml.php" class="btn btn-outline-light me-2"><i class="fas fa-boxes"></i> Criar Lote</a>
                <a href="montar_carga.php" class="btn btn-outline-light me-2"><i class="fas fa-truck-ramp-box"></i> Montar Carga</a>
                <a href="notas.php" class="btn btn-outline-light me-2"><i class="fas fa-file-invoice"></i> Notas</a>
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

        <div class="card mb-3 filtro-card">
            <div class="card-body">
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-12 col-lg-5">
                        <label class="form-label small fw-bold mb-1">Buscar</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text"><i class="fas fa-search"></i></span>
                            <input type="search" name="busca" class="form-control"
                                   placeholder="Carregamento, nota, lote, placa, motorista, part number ou RAN"
                                   value="<?php echo htmlspecialchars($busca); ?>">
                        </div>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Situação</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="" <?php echo $status_filtro === '' ? 'selected' : ''; ?>>Todas</option>
                            <option value="aberto" <?php echo $status_filtro === 'aberto' ? 'selected' : ''; ?>>Em andamento</option>
                            <option value="pronto" <?php echo $status_filtro === 'pronto' ? 'selected' : ''; ?>>Pronto para Finalizar</option>
                            <option value="completo" <?php echo $status_filtro === 'completo' ? 'selected' : ''; ?>>Completo — Liberado</option>
                        </select>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Cliente</label>
                        <select name="cliente" class="form-select form-select-sm">
                            <option value="">Todos</option>
                            <?php foreach ($clientes_opcoes as $cli): ?>
                            <option value="<?php echo htmlspecialchars($cli); ?>" <?php echo $cliente_filtro === $cli ? 'selected' : ''; ?>><?php echo htmlspecialchars($cli); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-lg-3">
                        <label class="form-label small fw-bold mb-1">QR da cancela</label>
                        <select name="qr" class="form-select form-select-sm">
                            <option value="" <?php echo $qr_filtro === '' ? 'selected' : ''; ?>>Qualquer</option>
                            <option value="fechar_pendente" <?php echo $qr_filtro === 'fechar_pendente' ? 'selected' : ''; ?>>QR de fechar pendente</option>
                            <option value="finalizado" <?php echo $qr_filtro === 'finalizado' ? 'selected' : ''; ?>>Já encerrados</option>
                        </select>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Criado de</label>
                        <input type="date" name="de" class="form-control form-control-sm" value="<?php echo htmlspecialchars($data_de); ?>">
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label small fw-bold mb-1">Até</label>
                        <input type="date" name="ate" class="form-control form-control-sm" value="<?php echo htmlspecialchars($data_ate); ?>">
                    </div>
                    <div class="col-12 col-lg-3">
                        <label class="form-label small fw-bold mb-1">Ordenar</label>
                        <select name="ordem" class="form-select form-select-sm">
                            <option value="" <?php echo $ordem_filtro === '' ? 'selected' : ''; ?>>Padrão (em andamento primeiro)</option>
                            <option value="recentes" <?php echo $ordem_filtro === 'recentes' ? 'selected' : ''; ?>>Mais recentes</option>
                            <option value="antigos" <?php echo $ordem_filtro === 'antigos' ? 'selected' : ''; ?>>Mais antigos</option>
                        </select>
                    </div>
                    <div class="col-12 col-lg-3 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm flex-fill"><i class="fas fa-search"></i> Filtrar</button>
                        <a href="dashboard.php" class="btn btn-outline-secondary btn-sm flex-fill"><i class="fas fa-eraser"></i> Limpar</a>
                    </div>
                </form>
                <?php if ($filtros_ativos):
                    $chips = [];
                    $mk = function ($chave, $rotulo) {
                        $q = $_GET; unset($q[$chave], $q['pagina']);
                        return '<a class="badge rounded-pill text-bg-primary text-decoration-none" href="?' . htmlspecialchars(http_build_query($q)) . '" title="Remover este filtro">'
                            . htmlspecialchars($rotulo) . ' <i class="fas fa-xmark"></i></a>';
                    };
                    $nomes_status = ['aberto' => 'Em andamento', 'pronto' => 'Pronto para Finalizar', 'completo' => 'Completo'];
                    if ($busca !== '') { $chips[] = $mk('busca', 'Busca: ' . $busca); }
                    if ($status_filtro !== '') { $chips[] = $mk('status', 'Situação: ' . $nomes_status[$status_filtro]); }
                    if ($cliente_filtro !== '') { $chips[] = $mk('cliente', 'Cliente: ' . $cliente_filtro); }
                    if ($qr_filtro !== '') { $chips[] = $mk('qr', $qr_filtro === 'finalizado' ? 'QR: encerrados' : 'QR de fechar pendente'); }
                    if ($data_de !== '') { $chips[] = $mk('de', 'De ' . date('d/m/Y', strtotime($data_de))); }
                    if ($data_ate !== '') { $chips[] = $mk('ate', 'Até ' . date('d/m/Y', strtotime($data_ate))); }
                    if ($ordem_filtro !== '') { $chips[] = $mk('ordem', 'Ordem: ' . ($ordem_filtro === 'recentes' ? 'mais recentes' : 'mais antigos')); }
                ?>
                <div class="d-flex flex-wrap gap-2 align-items-center mt-3 small">
                    <span class="text-muted">Filtros ativos:</span>
                    <?php echo implode(' ', $chips); ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($total_cams_geral === 0): ?>
        <div class="alert alert-light text-center py-5">
            <i class="fas fa-truck fa-4x text-muted mb-3"></i>
            <h4 class="text-muted">Nenhum carregamento ainda</h4>
            <p class="text-muted">Use "Montar Carga" ou importe um XML em "Criar Lote".</p>
        </div>
        <?php elseif ($total_cams === 0): ?>
        <div class="alert alert-light text-center py-5">
            <i class="fas fa-filter-circle-xmark fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">Nenhum carregamento encontrado para esse filtro</h5>
            <a href="dashboard.php" class="btn btn-sm btn-outline-secondary mt-2">Limpar filtros</a>
        </div>
        <?php else: ?>

        <div class="text-muted small">Página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_cams; ?> carregamento(s) encontrado(s))</div>
        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <?php if ($destaque_id !== null && !empty($caminhoes_info[$destaque_id]['caminhao'])):
            $dinfo = $caminhoes_info[$destaque_id];
            $dcam = $dinfo['caminhao'];
            list($drotulo, $dclasse) = rotulo_status_caminhao($dcam['status']);
            $etapas = ['EM_ANDAMENTO' => 'Terminar a bipagem de todas as notas', 'ABRIR' => 'Gerar o QR de ABRIR a cancela', 'FECHAR' => 'Gerar o QR de FECHAR a cancela'];
            $dnotas = [];
            $d_esp = 0; $d_bip = 0;
            foreach ($dinfo['lotes'] as $dl) {
                $prog = progresso_itens_esperados_lote($dl['id']);
                $e = array_sum(array_column($prog, 'esperado'));
                $b = array_sum(array_column($prog, 'bipado'));
                $d_esp += $e; $d_bip += $b;
                $dnotas[] = ['lote' => $dl, 'prog' => $prog, 'esp' => $e, 'bip' => $b];
            }
            $d_pct = $d_esp > 0 ? (int)round(100 * $d_bip / $d_esp) : 0;
            $d_notas_ok = count(array_filter($dnotas, function ($n) { return $n['esp'] > 0 && $n['bip'] >= $n['esp']; }));
        ?>
        <div class="card destaque-andamento mb-4">
            <div class="destaque-topo d-flex flex-wrap justify-content-between align-items-center">
                <div>
                    <span class="destaque-pulso"></span>
                    <strong class="text-uppercase">Em andamento</strong>
                </div>
                <div class="small"><i class="fas fa-forward-step"></i> Próximo passo: <strong><?php echo htmlspecialchars($etapas[$destaque_pend['qr']] ?? ''); ?></strong></div>
            </div>
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                    <span class="h5 mb-0"><i class="fas fa-truck"></i> Carregamento #<?php echo (int)$destaque_id; ?></span>
                    <?php if (!empty($dcam['cliente'])): ?><span class="badge bg-dark"><?php echo htmlspecialchars($dcam['cliente']); ?></span><?php endif; ?>
                    <span class="badge <?php echo $dclasse; ?>"><?php echo htmlspecialchars($drotulo); ?></span>
                    <?php if (!empty($dcam['placa'])): ?>
                    <span class="text-muted"><?php echo htmlspecialchars($dcam['placa']); ?> · <?php echo htmlspecialchars($dcam['motorista']); ?> · <?php echo htmlspecialchars($dcam['data_expedicao']); ?></span>
                    <?php endif; ?>
                </div>
                <div class="text-muted small mb-3">
                    Criado em <?php echo htmlspecialchars($dcam['criado_em']); ?> por <?php echo htmlspecialchars($dcam['usuario']); ?>
                    · <?php echo $d_notas_ok; ?>/<?php echo count($dnotas); ?> nota(s) com bipagem completa
                    · <?php echo $dinfo['notas_finalizadas']; ?>/<?php echo $dinfo['total_notas']; ?> finalizada(s)
                </div>

                <div class="d-flex justify-content-between small fw-bold mb-1">
                    <span>Bipagens do carregamento</span><span><?php echo $d_bip; ?>/<?php echo $d_esp; ?> (<?php echo $d_pct; ?>%)</span>
                </div>
                <div class="progress mb-3" style="height: 14px;">
                    <div class="progress-bar <?php echo $d_pct >= 100 ? 'bg-success' : 'bg-primary progress-bar-striped progress-bar-animated'; ?>" style="width: <?php echo $d_pct; ?>%"></div>
                </div>

                <div class="destaque-notas">
                    <?php foreach ($dnotas as $dn):
                        $n_ok = $dn['esp'] > 0 && $dn['bip'] >= $dn['esp'];
                        $n_pct = $dn['esp'] > 0 ? (int)round(100 * $dn['bip'] / $dn['esp']) : 0;
                    ?>
                    <a href="notas_busca.php?id=<?php echo (int)$dn['lote']['id']; ?>" class="destaque-nota <?php echo $n_ok ? 'ok' : ''; ?>" title="Abrir os detalhes desta nota">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span>
                                <i class="fas <?php echo $n_ok ? 'fa-circle-check text-success' : 'fa-file-invoice text-muted'; ?>"></i>
                                <strong>Nota <?php echo htmlspecialchars($dn['lote']['numero_nota'] ?: '(sem número)'); ?></strong>
                            </span>
                            <span class="small text-muted"><?php echo (int)$dn['bip']; ?>/<?php echo (int)$dn['esp']; ?> bipagens</span>
                        </div>
                        <div class="progress my-1" style="height: 6px;">
                            <div class="progress-bar <?php echo $n_ok ? 'bg-success' : 'bg-primary'; ?>" style="width: <?php echo $n_pct; ?>%"></div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mt-1">
                            <?php foreach ($dn['prog'] as $pi): ?>
                            <span class="badge <?php echo $pi['completo'] ? 'bg-success' : 'bg-light text-dark border'; ?> pn-chip">
                                <?php echo htmlspecialchars($pi['part_number']); ?>
                                <span class="opacity-75"><?php echo (int)$pi['bipado']; ?>/<?php echo (int)$pi['esperado']; ?></span>
                            </span>
                            <?php endforeach; ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>

                <div class="cam-linha-botoes ps-0 mt-3">
                    <?php dash_botoes_caminhao((int)$destaque_id, $dinfo, $motivos_fila); ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="table-responsive">
            <table class="table align-middle bg-white lote-table">
                <tbody>
                    <?php foreach ($caminhoes_da_pagina as $cid):
                        $info_caminhao = $caminhoes_info[$cid];
                        if (!$info_caminhao['caminhao'] || $cid === $destaque_id) { continue; } // o destaque aparece no card acima
                        $primeiro_lote_id = $info_caminhao['lotes'][0]['id'] ?? 0;
                        list($rotulo_status_cam, $classe_status_cam) = rotulo_status_caminhao($info_caminhao['caminhao']['status']);
                        $eh_completo_cam = $info_caminhao['caminhao']['status'] === 'completo';
                        if ($eh_completo_cam) {
                            $classe_barra = ' barra-finalizado';
                        } elseif ($bipagens_por_caminhao[$cid] > 0) {
                            $classe_barra = ' cam-andamento';
                        } else {
                            $classe_barra = ' barra-esperando';
                        }
                        $grupo_linha = $classe_barra === ' barra-finalizado' ? 'finalizados' : 'andamento';
                        if (!isset($grupo_linha_anterior) || $grupo_linha_anterior !== $grupo_linha):
                    ?>
                    <tr class="separador-grupo">
                        <td>
                            <?php if ($grupo_linha === 'finalizados'): ?>
                            <i class="fas fa-flag-checkered"></i> Finalizados
                            <?php else: ?>
                            <i class="fas fa-truck-ramp-box"></i> Em andamento / aguardando
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; $grupo_linha_anterior = $grupo_linha;
                        // Quando cada QR foi gerado pela 1ª vez (vazio = ainda não gerado).
                        $stmt_qr_gerado = $conn->prepare("SELECT acao, MIN(gerado_em) FROM caminhao_qr_logs WHERE caminhao_id = ? AND acao IN ('ABRIR', 'FECHAR') GROUP BY acao");
                        $stmt_qr_gerado->execute([$cid]);
                        $qr_gerado_cam = $stmt_qr_gerado->fetchAll(PDO::FETCH_KEY_PAIR);
                    ?>
                    <tr class="caminhao-header<?php echo $eh_completo_cam ? ' caminhao-completo' : ''; ?><?php echo $classe_barra; ?><?php echo (!$eh_completo_cam && $info_caminhao['caminhao']['status'] === 'aberto' && empty($info_caminhao['caminhao']['placa']) && $info_caminhao['todas_completas']) ? ' caminhao-preenchido' : ''; ?>">
                        <td colspan="1">
                            
                            <?php if (usuario_e_admin()): ?>
                            <?php /* Botões de admin ficam à parte (à direita), sempre liberados em qualquer estado;
                                     os botões normais, ao lado do nome, seguem as mesmas regras do líder. */ ?>
                            <span class="float-end border rounded px-2 py-1 bg-white" title="Atalhos de admin: liberados em qualquer estado do caminhão">
                                <small class="text-muted fw-bold me-1"><i class="fas fa-user-shield"></i> Admin</small>
                                <a href="qr_cancela.php?id=<?php echo (int)$cid; ?>&acao=ABRIR" class="btn btn-sm btn-outline-dark" title="Admin: ver/gerar QR de abrir<?php echo isset($qr_gerado_cam['ABRIR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['ABRIR']) . ')' : ' (ainda não gerado)'; ?>">
                                    <i class="fas fa-qrcode"></i> Abrir<?php echo isset($qr_gerado_cam['ABRIR']) ? ' <i class="fas fa-check text-success"></i>' : ''; ?>
                                </a>
                                <a href="qr_cancela.php?id=<?php echo (int)$cid; ?>&acao=FECHAR" class="btn btn-sm btn-outline-danger" title="Admin: ver/gerar QR de fechar<?php echo isset($qr_gerado_cam['FECHAR']) ? ' (já gerado em ' . htmlspecialchars($qr_gerado_cam['FECHAR']) . ')' : ' (ainda não gerado)'; ?>">
                                    <i class="fas fa-qrcode"></i> Fechar<?php echo isset($qr_gerado_cam['FECHAR']) ? ' <i class="fas fa-check text-success"></i>' : ''; ?>
                                </a>
                            </span>
                            <?php endif; ?>
                            <div class="cam-linha-titulo">
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-toggle-cam" data-alvo="cam-<?php echo (int)$cid; ?>" aria-expanded="false" title="Mostrar/ocultar as notas deste carregamento"><i class="fas fa-chevron-right"></i></button>
                            <span class="titulo-cam-toggle" data-alvo="cam-<?php echo (int)$cid; ?>"><i class="fas fa-truck"></i> <?php echo htmlspecialchars(titulo_caminhao((int)$cid)); ?></span>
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
                            </div>
                            <div class="cam-linha-botoes">
                            <?php dash_botoes_caminhao((int)$cid, $info_caminhao, $motivos_fila); ?>
                            </div>
                        </td>
                    </tr>
                    <?php foreach ($info_caminhao['lotes'] as $lote_cam):
                        $progresso_nota = progresso_itens_esperados_lote($lote_cam['id']);
                        $pecas_esp = array_sum(array_column($progresso_nota, 'esperado'));
                        $pecas_bip = array_sum(array_column($progresso_nota, 'bipado'));
                        $nota_completa = !empty($progresso_nota) && $pecas_bip >= $pecas_esp;
                        $rotulos_lote = ['criado' => ['Criada', 'bg-secondary'], 'aguardando_assinatura' => ['Aguardando assinatura', 'bg-warning text-dark'],
                                         'assinado' => ['Assinada (motorista)', 'bg-info text-dark'], 'finalizado' => ['Finalizada', 'bg-success']];
                        list($rot_lote, $cls_lote) = $rotulos_lote[$lote_cam['status']] ?? [$lote_cam['status'], 'bg-secondary'];
                        $id_nota = 'nota-' . (int)$lote_cam['id'];
                    ?>
                    <tr class="cam-filho cam-<?php echo (int)$cid; ?> nota-row">
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-toggle-cam" data-alvo="<?php echo $id_nota; ?>" aria-expanded="false" title="Mostrar/ocultar os part numbers desta nota"><i class="fas fa-chevron-right"></i></button>
                            <span class="titulo-cam-toggle" data-alvo="<?php echo $id_nota; ?>">
                                <i class="fas fa-file-invoice text-muted"></i>
                                <strong>Nota <?php echo htmlspecialchars($lote_cam['numero_nota'] ?: '(sem número)'); ?></strong>
                            </span>
                            <span class="badge <?php echo $cls_lote; ?> ms-1"><?php echo htmlspecialchars($rot_lote); ?></span>
                            <span class="badge <?php echo $nota_completa ? 'bg-success' : 'bg-light text-dark border'; ?> ms-1" title="Bipagens feitas / esperadas">
                                <?php echo (int)$pecas_bip; ?>/<?php echo (int)$pecas_esp; ?> bipagens
                            </span>
                            <span class="text-muted small ms-2"><?php echo htmlspecialchars(implode(', ', array_column($progresso_nota, 'part_number'))); ?></span>
                        </td>
                    </tr>
                    <?php foreach ($progresso_nota as $pn_item): ?>
                    <tr class="cam-filho cam-<?php echo (int)$cid; ?> <?php echo $id_nota; ?> pn-row">
                        <td>
                            <span class="badge bg-dark"><?php echo htmlspecialchars($pn_item['part_number']); ?></span>
                            <span class="ms-2 <?php echo $pn_item['completo'] ? 'text-success' : 'text-danger'; ?>">
                                <i class="fas <?php echo $pn_item['completo'] ? 'fa-circle-check' : 'fa-circle-xmark'; ?>"></i>
                                <?php echo (int)$pn_item['bipado']; ?>/<?php echo (int)$pn_item['esperado']; ?> bipada(s)
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
        <?php endif; ?>
    </div>

    <div class="modal fade" id="modalFilaBloqueada" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title"><i class="fas fa-triangle-exclamation"></i> Não é possível preencher agora</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body" id="modalFilaBloqueadaTexto"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Entendi</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Expandir/recolher: carregamento -> notas -> part numbers. Recolher um nível também
        // fecha os de baixo (para reabrir limpo).
        function alternarFilhos(alvo, abrir) {
            document.querySelectorAll('.btn-toggle-cam[data-alvo="' + alvo + '"]').forEach(function (b) {
                b.setAttribute('aria-expanded', abrir ? 'true' : 'false');
            });
            // carregamento (cam-N) abre as linhas de nota; nota (nota-N) abre as de part number
            var sel = alvo.indexOf('cam-') === 0 ? 'tr.nota-row.' + alvo : 'tr.pn-row.' + alvo;
            document.querySelectorAll(sel).forEach(function (tr) {
                tr.classList.toggle('cam-aberto', abrir);
                var b = tr.querySelector('.btn-toggle-cam');
                if (!abrir && b) { alternarFilhos(b.dataset.alvo, false); }
            });
        }
        document.addEventListener('click', function (e) {
            var gatilho = e.target.closest('.btn-toggle-cam, .titulo-cam-toggle');
            if (!gatilho) { return; }
            var alvo = gatilho.dataset.alvo;
            var botao = document.querySelector('.btn-toggle-cam[data-alvo="' + alvo + '"]');
            alternarFilhos(alvo, botao.getAttribute('aria-expanded') !== 'true');
        });

        // Botões de preencher/editar bipagens de um caminhão bloqueado pela fila da cancela:
        // avisa na hora, sem abrir a página.
        document.addEventListener('click', function (e) {
            var alvo = e.target.closest('[data-motivo-fila]');
            if (!alvo) { return; }
            e.preventDefault();
            document.getElementById('modalFilaBloqueadaTexto').textContent = alvo.dataset.motivoFila;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalFilaBloqueada')).show();
        });
    </script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
