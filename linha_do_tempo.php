<?php
// Linha do tempo dos carregamentos (caminhões). Sem ?id: lista os
// carregamentos do mais recente para o mais antigo, com data/hora de criação,
// notas e part numbers. Com ?id=: detalhe de um carregamento - dados, part
// numbers por nota e a linha do tempo completa (caminhão, notas, bipagens e QR
// da cancela), cada evento com data e hora. Só admin.
require_once __DIR__ . '/auth.php';
exigir_admin();

$conn = get_auth_conn();

function lt_h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 'Y-m-d H:i:s' -> 'd/m/Y H:i:s' (o que não tiver esse formato volta como está).
function lt_data($s) {
    $s = (string)$s;
    if ($s === '') {
        return '-';
    }
    $t = DateTime::createFromFormat('Y-m-d H:i:s', $s);
    return $t ? $t->format('d/m/Y H:i:s') : $s;
}

// '2026-08-26T10:51:02-03:00' -> '26/08/2026 10:51:02'.
function lt_data_nfe($s) {
    $t = $s !== '' ? date_create($s) : false;
    return $t ? $t->format('d/m/Y H:i:s') : ($s !== '' ? $s : '-');
}

function lt_status_lote($status) {
    switch ($status) {
        case 'criado': return ['Criado', 'bg-secondary'];
        case 'aguardando_assinatura': return ['Aguardando assinatura', 'bg-warning text-dark'];
        case 'assinado': return ['Assinado (motorista)', 'bg-info text-dark'];
        case 'finalizado': return ['Finalizado', 'bg-success'];
        default: return [(string)$status, 'bg-secondary'];
    }
}

// Part numbers de um lote: com pedido (EDI) usa os itens esperados, somando as
// linhas do mesmo PN; sem pedido, os PNs efetivamente bipados.
// Retorna [pn => ['esperado' => int|null, 'bipado' => int]].
function lt_pns_do_lote($lote) {
    $pns = [];
    $progresso = progresso_itens_esperados_lote($lote['id']);
    if (!empty($progresso)) {
        foreach ($progresso as $item) {
            $pn = $item['part_number'];
            $pns[$pn] = [
                'esperado' => ($pns[$pn]['esperado'] ?? 0) + (int)$item['esperado'],
                'bipado' => ($pns[$pn]['bipado'] ?? 0) + (int)$item['bipado'],
            ];
        }
        return $pns;
    }
    $stmt = get_auth_conn()->prepare("SELECT part_number1, COUNT(*) FROM validacoes WHERE lote_nome = ? AND resultado = 'LIBERADO' GROUP BY part_number1 ORDER BY part_number1");
    $stmt->execute([$lote['nome']]);
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $linha) {
        $pns[$linha[0]] = ['esperado' => null, 'bipado' => (int)$linha[1]];
    }
    return $pns;
}

function lt_badges_pns($pns) {
    if (empty($pns)) {
        return '<span class="text-muted">-</span>';
    }
    $html = '';
    foreach ($pns as $pn => $q) {
        $contagem = $q['esperado'] !== null ? $q['bipado'] . '/' . $q['esperado'] : (string)$q['bipado'];
        $html .= '<span class="badge bg-dark me-1 mb-1">' . lt_h($pn) . ' <span class="fw-normal">(' . lt_h($contagem) . ')</span></span>';
    }
    return $html;
}

$caminhao_id = (int)($_GET['id'] ?? 0);
$caminhao = $caminhao_id > 0 ? buscar_caminhao($caminhao_id) : null;

if ($caminhao_id > 0 && $caminhao === null) {
    $_SESSION['aviso'] = "Caminhão não encontrado.";
    header('Location: linha_do_tempo.php');
    exit;
}

// ===== LISTA DE CARREGAMENTOS =====
$carregamentos = [];
if ($caminhao === null) {
    foreach ($conn->query("SELECT * FROM caminhoes ORDER BY criado_em DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $lotes = listar_lotes_do_caminhao((int)$c['id']);
        $pns = [];
        $total_bip = 0;
        foreach ($lotes as $lote) {
            foreach (lt_pns_do_lote($lote) as $pn => $q) {
                $esperado = ($q['esperado'] === null && !isset($pns[$pn])) ? null : (($pns[$pn]['esperado'] ?? 0) + (int)$q['esperado']);
                $pns[$pn] = ['esperado' => $esperado, 'bipado' => ($pns[$pn]['bipado'] ?? 0) + $q['bipado']];
                $total_bip += $q['bipado'];
            }
        }
        $carregamentos[] = ['c' => $c, 'lotes' => $lotes, 'pns' => $pns, 'bipagens' => $total_bip];
    }
}

// ===== DETALHE DE UM CARREGAMENTO =====
$eventos = [];
$notas = [];
if ($caminhao !== null) {
    $rotulos_mov = [
        'criado' => ['Nota criada', 'bg-secondary', 'fa-file-circle-plus'],
        'confirmado' => ['Dados da nota confirmados', 'bg-primary', 'fa-clipboard-check'],
        'assinado' => ['Assinatura do motorista', 'bg-warning text-dark', 'fa-signature'],
        'finalizado' => ['Assinatura do líder (nota finalizada)', 'bg-dark', 'fa-user-check'],
        'bipagem_adicionada' => ['Bipagem vinculada à nota', 'bg-info text-dark', 'fa-link'],
        'bipagem_removida' => ['Bipagem removida da nota', 'bg-info text-dark', 'fa-link-slash'],
        'bipagem_adicionada_admin' => ['Bipagem vinculada à nota (admin)', 'bg-info text-dark', 'fa-link'],
        'bipagem_removida_admin' => ['Bipagem removida da nota (admin)', 'bg-info text-dark', 'fa-link-slash'],
        'editado_admin' => ['Dados editados (admin)', 'bg-danger', 'fa-user-shield'],
    ];

    $eventos[] = ['quando' => $caminhao['criado_em'], 'usuario' => $caminhao['usuario'], 'titulo' => 'Carregamento criado', 'detalhe' => '', 'classe' => 'bg-success', 'icone' => 'fa-truck'];
    if (!empty($caminhao['confirmado_em'])) {
        $eventos[] = ['quando' => $caminhao['confirmado_em'], 'usuario' => $caminhao['confirmado_por'], 'titulo' => 'Dados do caminhão confirmados', 'detalhe' => trim(($caminhao['placa'] ?? '') . ' - ' . ($caminhao['motorista'] ?? ''), ' -'), 'classe' => 'bg-primary', 'icone' => 'fa-clipboard-check'];
    }
    if (!empty($caminhao['completo_em'])) {
        $eventos[] = ['quando' => $caminhao['completo_em'], 'usuario' => $caminhao['finalizado_por'], 'titulo' => 'Caminhão finalizado', 'detalhe' => '', 'classe' => 'bg-success', 'icone' => 'fa-flag-checkered'];
    }

    $stmt_mov = $conn->prepare("SELECT * FROM lote_movimentacoes WHERE lote_id = ?");
    $stmt_bip = $conn->prepare("SELECT * FROM validacoes WHERE lote_nome = ? ORDER BY id ASC");
    $stmt_nfe = $conn->prepare("SELECT * FROM lote_dados_nfe WHERE lote_id = ?");
    foreach (listar_lotes_do_caminhao($caminhao_id) as $lote) {
        $rotulo_nota = 'Nota ' . titulo_lote($lote);
        $stmt_nfe->execute([$lote['id']]);
        $notas[] = ['lote' => $lote, 'pns' => lt_pns_do_lote($lote), 'bipagens' => [], 'nfe' => $stmt_nfe->fetch(PDO::FETCH_ASSOC) ?: null];
        $idx_nota = count($notas) - 1;

        $stmt_mov->execute([$lote['id']]);
        foreach ($stmt_mov->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $r = $rotulos_mov[$m['acao']] ?? [$m['acao'], 'bg-secondary', 'fa-circle'];
            $eventos[] = ['quando' => $m['data_hora'], 'usuario' => $m['usuario'], 'titulo' => $r[0], 'detalhe' => $rotulo_nota, 'classe' => $r[1], 'icone' => $r[2]];
        }

        // Momento real da leitura de cada peça (validacoes.data + hora).
        $stmt_bip->execute([$lote['nome']]);
        foreach ($stmt_bip->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $notas[$idx_nota]['bipagens'][] = $b;
            $pn2 = (string)$b['part_number2'];
            $detalhe = $b['part_number1'] . ($pn2 !== '' && $pn2 !== '-' && $pn2 !== $b['part_number1'] ? ' / ' . $pn2 : '') . ' - ' . $rotulo_nota;
            $eventos[] = ['quando' => $b['data'] . ' ' . $b['hora'], 'usuario' => $b['usuario'], 'titulo' => 'Peça bipada (' . $b['resultado'] . ')', 'detalhe' => $detalhe, 'classe' => 'bg-light text-dark border', 'icone' => 'fa-barcode', 'miudo' => true];
        }
    }

    foreach (listar_qr_logs_caminhao($caminhao_id) as $q) {
        $ev = $q['evento'] ?? '';
        if ($ev === 'ENCERRADO') {
            $titulo = 'Ciclo da cancela encerrado'; $classe = 'bg-dark'; $icone = 'fa-ban';
        } else {
            $acao_txt = $q['acao'] === 'FECHAR' ? 'fechar' : 'abrir';
            $titulo = 'QR de ' . $acao_txt . ($ev === 'REEXIBIDO' ? ' aberto novamente' : ($ev === 'GERADO' ? ' gerado' : ' emitido'));
            $classe = $q['acao'] === 'FECHAR' ? 'bg-danger' : 'bg-success';
            $icone = 'fa-qrcode';
        }
        $detalhe = $q['conteudo'] . (!empty($q['observacao']) ? ' - ' . $q['observacao'] : '');
        $eventos[] = ['quando' => $q['gerado_em'], 'usuario' => $q['usuario'], 'titulo' => $titulo, 'detalhe' => $detalhe, 'classe' => $classe, 'icone' => $icone];
    }

    usort($eventos, function ($a, $b) {
        return strcmp((string)$a['quando'], (string)$b['quando']);
    });
    list($rotulo_status_cam, $classe_status_cam) = rotulo_status_caminhao($caminhao['status']);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Linha do Tempo - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color: #f8f9fa; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .header { background-color: #2c3e50; color: white; padding: 20px 0; margin-bottom: 30px; }
        .card { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .linha-carregamento { cursor: pointer; }
        .linha-carregamento:hover { background-color: #eef3f8; }
        details.nota > summary { cursor: pointer; list-style: none; }
        details.nota > summary::-webkit-details-marker { display: none; }
        details.nota[open] .seta { transform: rotate(180deg); }
        .timeline { position: relative; list-style: none; margin: 0; padding: 0 0 0 28px; }
        .timeline::before { content: ''; position: absolute; left: 11px; top: 4px; bottom: 4px; width: 2px; background: #ced4da; }
        .timeline li { position: relative; padding: 0 0 16px 12px; }
        .timeline .ponto { position: absolute; left: -28px; top: 0; width: 24px; height: 24px; border-radius: 50%; color: #fff; font-size: .7rem; display: flex; align-items: center; justify-content: center; }
        .timeline .ponto.bg-light { color: #495057; }
        .timeline li.miudo { padding-bottom: 8px; }
        .timeline li.miudo .ponto { width: 16px; height: 16px; left: -24px; font-size: .55rem; }
        .timeline li.miudo strong { font-weight: 500; font-size: .9rem; }
        .timeline .quando { font-family: 'Courier New', monospace; font-size: .85rem; color: #6c757d; }
        .timeline .detalhe { font-size: .85rem; color: #6c757d; word-break: break-all; }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <h1 class="h3 mb-0"><i class="fas fa-timeline"></i> Linha do Tempo<?php echo $caminhao !== null ? ' - Carregamento #' . (int)$caminhao_id : ''; ?></h1>
            <div>
                <?php if ($caminhao !== null): ?>
                <a href="linha_do_tempo.php" class="btn btn-outline-light me-2"><i class="fas fa-list"></i> Todos os carregamentos</a>
                <?php endif; ?>
                <a href="dashboard.php" class="btn btn-outline-light"><i class="fas fa-arrow-left"></i> Voltar</a>
            </div>
        </div>
    </div>

    <div class="container">
<?php if ($caminhao === null): ?>
        <div class="card">
            <div class="card-header fw-bold"><i class="fas fa-truck"></i> Carregamentos (do mais recente para o mais antigo) - clique para ver a linha do tempo</div>
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle">
                    <thead>
                        <tr><th>#</th><th>Criado em</th><th>Notas</th><th>Part numbers (bipado/esperado)</th><th>Placa / Motorista</th><th>Status</th><th class="text-center">Bipagens</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($carregamentos as $item): $c = $item['c']; list($rot, $cls) = rotulo_status_caminhao($c['status']); ?>
                        <tr class="linha-carregamento" onclick="location.href='linha_do_tempo.php?id=<?php echo (int)$c['id']; ?>'">
                            <td><a href="linha_do_tempo.php?id=<?php echo (int)$c['id']; ?>" class="fw-bold text-decoration-none">#<?php echo (int)$c['id']; ?></a></td>
                            <td class="text-nowrap"><?php echo lt_h(lt_data($c['criado_em'])); ?><br><small class="text-muted">por <?php echo lt_h($c['usuario']); ?></small></td>
                            <td><?php
                                $nums = array_map(function ($l) { return trim((string)($l['numero_nota'] ?? '')) !== '' ? $l['numero_nota'] : $l['nome']; }, $item['lotes']);
                                echo !empty($nums) ? lt_h(implode(', ', $nums)) : '<span class="text-muted">sem notas</span>';
                            ?></td>
                            <td><?php echo lt_badges_pns($item['pns']); ?></td>
                            <td><?php $pm = trim(($c['placa'] ?? '') . ' ' . ($c['motorista'] ?? '')); echo $pm !== '' ? lt_h($pm) : '<span class="text-muted">-</span>'; ?></td>
                            <td><span class="badge <?php echo $cls; ?>"><?php echo lt_h($rot); ?></span></td>
                            <td class="text-center"><span class="badge bg-light text-dark border"><?php echo (int)$item['bipagens']; ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($carregamentos)): ?>
                        <tr><td colspan="7" class="text-muted">Nenhum carregamento.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
<?php else: ?>
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="fas fa-truck"></i> Dados do carregamento
                        <span class="badge <?php echo $classe_status_cam; ?> ms-1"><?php echo lt_h($rotulo_status_cam); ?></span>
                    </div>
                    <div class="card-body">
                        <dl class="row mb-0 small">
                            <dt class="col-5">Criado em</dt><dd class="col-7"><?php echo lt_h(lt_data($caminhao['criado_em'])); ?> (<?php echo lt_h($caminhao['usuario']); ?>)</dd>
                            <dt class="col-5">Placa</dt><dd class="col-7"><?php echo lt_h($caminhao['placa'] ?: '-'); ?></dd>
                            <dt class="col-5">Motorista</dt><dd class="col-7"><?php echo lt_h($caminhao['motorista'] ?: '-'); ?></dd>
                            <dt class="col-5">Data de expedição</dt><dd class="col-7"><?php echo lt_h($caminhao['data_expedicao'] ?: '-'); ?></dd>
                            <dt class="col-5">Confirmado em</dt><dd class="col-7"><?php echo lt_h(lt_data($caminhao['confirmado_em'] ?? '')); ?><?php echo !empty($caminhao['confirmado_por']) ? ' (' . lt_h($caminhao['confirmado_por']) . ')' : ''; ?></dd>
                            <dt class="col-5">Finalizado em</dt><dd class="col-7"><?php echo lt_h(lt_data($caminhao['completo_em'] ?? '')); ?><?php echo !empty($caminhao['finalizado_por']) ? ' (' . lt_h($caminhao['finalizado_por']) . ')' : ''; ?></dd>
                            <dt class="col-5">Código do ciclo (QR)</dt><dd class="col-7"><?php echo lt_h($caminhao['qr_ciclo_id'] ?: '-'); ?></dd>
                            <dt class="col-5">Ciclo encerrado em</dt><dd class="col-7"><?php echo lt_h(lt_data($caminhao['qr_finalizado_em'] ?? '')); ?></dd>
                        </dl>
                    </div>
                </div>

                <?php foreach ($notas as $n): $l = $n['lote']; list($rot_l, $cls_l) = lt_status_lote($l['status']); ?>
                <details class="card mb-3 nota">
                    <summary class="card-header fw-bold small">
                        <i class="fas fa-box"></i> Nota <?php echo lt_h(titulo_lote($l)); ?>
                        <span class="badge <?php echo $cls_l; ?> ms-1"><?php echo lt_h($rot_l); ?></span>
                        <span class="badge bg-light text-dark border ms-1"><?php echo count($n['bipagens']); ?> bipagem(ns)</span>
                        <i class="fas fa-chevron-down float-end mt-1 seta"></i>
                    </summary>
                    <div class="card-body small">
                        <dl class="row mb-2">
                            <dt class="col-5">Código do lote</dt><dd class="col-7"><?php echo lt_h($l['nome']); ?></dd>
                            <dt class="col-5">Nº da nota</dt><dd class="col-7"><?php echo lt_h($l['numero_nota'] ?: '-'); ?></dd>
                            <dt class="col-5">Origem</dt><dd class="col-7"><?php echo lt_h($l['origem'] === 'edi' ? 'Pedido XML' : ($l['origem'] ?: 'Manual')); ?></dd>
                            <dt class="col-5">Criada em</dt><dd class="col-7"><?php echo lt_h(lt_data($l['criado_em'])); ?> (<?php echo lt_h($l['usuario']); ?>)</dd>
                            <dt class="col-5">Placa</dt><dd class="col-7"><?php echo lt_h($l['placa'] ?: '-'); ?></dd>
                            <dt class="col-5">Motorista</dt><dd class="col-7"><?php echo lt_h($l['motorista'] ?: '-'); ?></dd>
                            <dt class="col-5">Data de expedição</dt><dd class="col-7"><?php echo lt_h($l['data_expedicao'] ?: '-'); ?></dd>
                            <dt class="col-5">Volume</dt><dd class="col-7"><?php echo lt_h($l['volume'] ?: '-'); ?></dd>
                            <dt class="col-5">Confirmada em</dt><dd class="col-7"><?php echo lt_h(lt_data($l['confirmado_em'] ?? '')); ?><?php echo !empty($l['confirmado_por']) ? ' (' . lt_h($l['confirmado_por']) . ')' : ''; ?></dd>
                            <dt class="col-5">Motorista assinou</dt><dd class="col-7"><?php echo lt_h(lt_data($l['assinado_em'] ?? '')); ?><?php echo !empty($l['assinatura_nome']) ? ' (' . lt_h($l['assinatura_nome']) . ')' : ''; ?></dd>
                            <dt class="col-5">Líder finalizou</dt><dd class="col-7"><?php echo lt_h(lt_data($l['finalizado_em'] ?? '')); ?><?php echo !empty($l['finalizado_por']) ? ' (' . lt_h($l['finalizado_por']) . ')' : ''; ?></dd>
                        </dl>
                        <?php if ($n['nfe']): $nf = $n['nfe']; ?>
                        <div class="fw-bold mb-1">Dados da NF-e (XML)</div>
                        <dl class="row mb-2">
                            <dt class="col-5">Janela / dia</dt><dd class="col-7"><?php echo lt_h(trim($nf['janela_numero'] . ' janela ' . $nf['janela_data'], ' ') ?: '-'); ?></dd>
                            <dt class="col-5">Natureza da operação</dt><dd class="col-7"><?php echo lt_h($nf['natureza_operacao'] ?: '-'); ?></dd>
                            <dt class="col-5">Série</dt><dd class="col-7"><?php echo lt_h($nf['serie'] ?: '-'); ?></dd>
                            <dt class="col-5">Emitida em</dt><dd class="col-7"><?php echo lt_h(lt_data_nfe((string)$nf['emitida_em'])); ?></dd>
                            <dt class="col-5">Saída em</dt><dd class="col-7"><?php echo lt_h(lt_data_nfe((string)$nf['saida_em'])); ?></dd>
                            <dt class="col-5">Emitente</dt><dd class="col-7"><?php echo lt_h($nf['emitente'] ?: '-'); ?><br><span class="text-muted"><?php echo lt_h($nf['cnpj_emitente']); ?></span></dd>
                            <dt class="col-5">Destinatário</dt><dd class="col-7"><?php echo lt_h($nf['destinatario'] ?: '-'); ?><br><span class="text-muted"><?php echo lt_h($nf['cnpj_destinatario']); ?> · <?php echo lt_h($nf['cidade_destinatario']); ?></span></dd>
                            <dt class="col-5">Transportadora</dt><dd class="col-7"><?php echo lt_h($nf['transportadora'] ?: '-'); ?></dd>
                            <dt class="col-5">Peso bruto / líquido</dt><dd class="col-7"><?php echo lt_h(($nf['peso_bruto'] ?: '-') . ' / ' . ($nf['peso_liquido'] ?: '-')); ?> kg</dd>
                            <dt class="col-5">Valor da NF</dt><dd class="col-7"><?php echo $nf['valor_nf'] !== '' && $nf['valor_nf'] !== null ? 'R$ ' . lt_h(number_format((float)$nf['valor_nf'], 2, ',', '.')) : '-'; ?></dd>
                            <dt class="col-5">Fatura</dt><dd class="col-7"><?php echo lt_h($nf['fatura'] ?: '-'); ?></dd>
                            <dt class="col-5">Chave de acesso</dt><dd class="col-7 text-break"><?php echo lt_h($nf['chave_acesso'] ?: '-'); ?></dd>
                        </dl>
                        <details class="mb-2"><summary class="text-primary" style="cursor:pointer;">Informações complementares</summary>
                            <div class="text-muted mt-1"><?php echo lt_h($nf['informacoes_complementares']); ?></div>
                        </details>
                        <?php else: ?>
                        <div class="text-muted mb-2">Sem dados de NF-e (nota criada sem XML).</div>
                        <?php endif; ?>
                        <div class="fw-bold mb-1">Part numbers (bipado/esperado)</div>
                        <div class="mb-2"><?php echo lt_badges_pns($n['pns']); ?></div>
                        <div class="fw-bold mb-1">Bipagens</div>
                        <?php if (empty($n['bipagens'])): ?>
                        <div class="text-muted">Nenhuma bipagem vinculada.</div>
                        <?php else: ?>
                        <div class="table-responsive" style="max-height: 260px;">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>Data</th><th>Hora</th><th>PN produção</th><th>PN expedição</th><th>Resultado</th><th>Usuário</th></tr></thead>
                                <tbody>
                                <?php foreach ($n['bipagens'] as $b): ?>
                                    <tr>
                                        <td class="text-nowrap"><?php echo lt_h(implode('/', array_reverse(explode('-', (string)$b['data'])))); ?></td>
                                        <td><?php echo lt_h($b['hora']); ?></td>
                                        <td><?php echo lt_h($b['part_number1']); ?></td>
                                        <td class="text-break"><?php echo lt_h($b['part_number2']); ?></td>
                                        <td><?php echo lt_h($b['resultado']); ?></td>
                                        <td><?php echo lt_h($b['usuario']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </details>
                <?php endforeach; ?>
            </div>

            <div class="col-lg-7">
                <div class="card">
                    <div class="card-header fw-bold"><i class="fas fa-timeline"></i> Linha do tempo (<?php echo count($eventos); ?> eventos, do mais antigo ao mais recente)</div>
                    <div class="card-body">
                        <ul class="timeline">
                            <?php foreach ($eventos as $e): ?>
                            <li<?php echo !empty($e['miudo']) ? ' class="miudo"' : ''; ?>>
                                <span class="ponto <?php echo $e['classe']; ?>"><i class="fas <?php echo $e['icone']; ?>"></i></span>
                                <div class="quando"><?php echo lt_h(lt_data($e['quando'])); ?></div>
                                <div><strong><?php echo lt_h($e['titulo']); ?></strong>
                                    <?php if (!empty($e['usuario'])): ?><span class="text-muted">- <?php echo lt_h($e['usuario']); ?></span><?php endif; ?>
                                </div>
                                <?php if ($e['detalhe'] !== ''): ?><div class="detalhe"><?php echo lt_h($e['detalhe']); ?></div><?php endif; ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
<?php endif; ?>
    </div>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
