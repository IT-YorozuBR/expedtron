<?php
// ZONA DE CARGA (Renault): notas de NF-e da Renault importadas em upload_xml.php
// não ganham caminhão automático. Aqui o líder escolhe quais notas formam cada
// carga e cria o caminhão manualmente (montar_carga_com_lotes() em auth.php).
require_once __DIR__ . '/auth.php';
exigir_lider();

function mc_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }

$erro = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'montar') {
    $ids = is_array($_POST['lotes'] ?? null) ? $_POST['lotes'] : [];
    $resultado = montar_carga_com_lotes($ids, usuario_logado());
    if (is_int($resultado)) {
        $_SESSION['sucesso'] = "Carga montada: caminhão #$resultado com " . count($ids) . " nota(s).";
        header('Location: dashboard.php');
        exit;
    }
    $erro = $resultado;
}

$lotes = listar_lotes_aguardando_carga();
$stmt_itens = get_auth_conn()->prepare("SELECT part_number, quantidade_esperada, ran_no FROM lote_itens_esperados WHERE lote_id = ? ORDER BY id ASC");
$itens_por_lote = [];
foreach ($lotes as $l) {
    $stmt_itens->execute([$l['id']]);
    $itens_por_lote[$l['id']] = $stmt_itens->fetchAll(PDO::FETCH_ASSOC);
}
// Data/hora ISO da NF-e (2026-11-03T10:15:00-03:00) -> dd/mm/aaaa hh:mm
function mc_data($s) {
    $t = strtotime((string)$s);
    return $t ? date('d/m/Y H:i', $t) : ((string)$s !== '' ? (string)$s : '-');
}
$sucesso = $_SESSION['sucesso'] ?? null;
unset($_SESSION['sucesso']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Montar Carga (Renault) - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color: #f8f9fa; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .header { background-color: #2c3e50; color: white; padding: 20px 0; margin-bottom: 30px; }
        .card { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
    </style>
</head>
<body>
<div class="header">
    <div class="container d-flex justify-content-between align-items-center flex-wrap">
        <div>
            <h1 class="h3 mb-0"><i class="fas fa-truck-ramp-box"></i> Montar Carga (Renault)</h1>
            <div style="color:#bdc3c7;">Logado como: <?php echo mc_h(usuario_logado()); ?></div>
        </div>
        <div>
            <a href="upload_xml.php" class="btn btn-outline-light me-2"><i class="fas fa-file-code"></i> Importar NF-e</a>
            <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
            <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
        </div>
    </div>
</div>
<div class="container" style="max-width: 1000px;">
    <?php if ($erro): ?><div class="alert alert-danger"><?php echo mc_h($erro); ?></div><?php endif; ?>
    <?php if ($sucesso): ?><div class="alert alert-success"><?php echo $sucesso; ?></div><?php endif; ?>

    <form method="POST" action="">
        <input type="hidden" name="action" value="montar">
        <div class="card">
            <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                <span><i class="fas fa-list"></i> Notas aguardando carga (<?php echo count($lotes); ?>)</span>
                <button type="submit" class="btn btn-primary" id="btnMontar" disabled><i class="fas fa-truck"></i> Montar carga com selecionadas</button>
            </div>
            <div class="card-body">
                <?php if (empty($lotes)): ?>
                    <p class="text-muted mb-0">Nenhuma nota da Renault aguardando carga. Importe XMLs da Renault em <a href="upload_xml.php">Importar NF-e</a>.</p>
                <?php else: ?>
                <p class="text-muted">Marque as notas que seguem no mesmo caminhão. Cada montagem cria um caminhão com as notas escolhidas.</p>
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="chkTodos"> <label for="chkTodos" class="form-check-label fw-bold">Marcar todas</label>
                </div>
                <div class="table-responsive">
                <table class="table table-sm table-striped align-middle">
                    <thead><tr><th></th><th></th><th>NF-e</th><th>Lote</th><th>Janela</th><th>Destino</th><th>Transportadora</th><th class="text-end">Peças</th><th class="text-end">Valor</th></tr></thead>
                    <tbody>
                    <?php foreach ($lotes as $l): ?>
                        <tr>
                            <td><input type="checkbox" class="form-check-input chk-lote" name="lotes[]" value="<?php echo (int)$l['id']; ?>"></td>
                            <td>
                                <button type="button" class="btn btn-sm btn-outline-secondary btn-detalhes py-0 px-2" data-bs-toggle="collapse"
                                        data-bs-target="#det-<?php echo (int)$l['id']; ?>" aria-expanded="false" title="Ver mais detalhes da nota">
                                    <i class="fas fa-plus"></i>
                                </button>
                            </td>
                            <td><strong><?php echo mc_h($l['numero_nota']); ?></strong></td>
                            <td><?php echo mc_h(titulo_lote($l)); ?></td>
                            <td><?php echo mc_h(trim(($l['janela_numero'] ?? '') . ' ' . ($l['janela_data'] ?? '')) ?: '-'); ?></td>
                            <td><?php echo mc_h($l['cidade_destinatario'] ?? '-'); ?></td>
                            <td><?php echo mc_h($l['transportadora'] ?? '-'); ?></td>
                            <td class="text-end"><?php echo (int)$l['pecas']; ?></td>
                            <td class="text-end"><?php echo mc_h($l['valor_nf'] ?? ''); ?></td>
                        </tr>
                        <tr class="collapse bg-light" id="det-<?php echo (int)$l['id']; ?>">
                            <td></td>
                            <td colspan="8" class="py-3">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <div class="fw-bold mb-1"><i class="fas fa-file-invoice"></i> Dados da nota</div>
                                        <table class="table table-sm table-borderless mb-0">
                                            <tr><td class="text-muted">Chave de acesso</td><td class="text-break"><?php echo mc_h($l['chave_acesso'] ?: '-'); ?></td></tr>
                                            <tr><td class="text-muted">Série / Natureza</td><td><?php echo mc_h(($l['serie'] ?: '-') . ' / ' . ($l['natureza_operacao'] ?: '-')); ?></td></tr>
                                            <tr><td class="text-muted">Emitida em</td><td><?php echo mc_h(mc_data($l['emitida_em'])); ?></td></tr>
                                            <tr><td class="text-muted">Saída</td><td><?php echo mc_h(mc_data($l['saida_em'])); ?></td></tr>
                                            <tr><td class="text-muted">Emitente</td><td><?php echo mc_h($l['emitente'] ?: '-'); ?></td></tr>
                                            <tr><td class="text-muted">Destinatário</td><td><?php echo mc_h(($l['destinatario'] ?: '-') . ' · ' . ($l['cidade_destinatario'] ?: '-')); ?></td></tr>
                                            <tr><td class="text-muted">Transportadora</td><td><?php echo mc_h($l['transportadora'] ?: '-'); ?></td></tr>
                                            <tr><td class="text-muted">Peso bruto / líquido</td><td><?php echo mc_h(($l['peso_bruto'] ?: '-') . ' / ' . ($l['peso_liquido'] ?: '-')); ?></td></tr>
                                            <tr><td class="text-muted">Valor / Fatura</td><td><?php echo mc_h(($l['valor_nf'] ?: '-') . ' / ' . ($l['fatura'] ?: '-')); ?></td></tr>
                                        </table>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="fw-bold mb-1"><i class="fas fa-boxes-stacked"></i> Itens (<?php echo count($itens_por_lote[$l['id']]); ?>)</div>
                                        <table class="table table-sm mb-2">
                                            <thead><tr><th>Part Number</th><th class="text-end">Qtd</th><th>Item NF-e</th></tr></thead>
                                            <tbody>
                                            <?php foreach ($itens_por_lote[$l['id']] as $it): ?>
                                                <tr>
                                                    <td><span class="badge bg-dark"><?php echo mc_h($it['part_number']); ?></span></td>
                                                    <td class="text-end"><?php echo (int)$it['quantidade_esperada']; ?></td>
                                                    <td class="text-muted"><?php echo mc_h($it['ran_no']); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                        <?php if (!empty($l['informacoes_complementares'])): ?>
                                        <div class="small text-muted"><strong>Informações complementares:</strong> <?php echo mc_h($l['informacoes_complementares']); ?></div>
                                        <?php endif; ?>
                                    </div>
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
    </form>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Alterna o ícone +/- do botão de detalhes.
    document.querySelectorAll('.collapse[id^="det-"]').forEach(el => {
        const ic = document.querySelector('[data-bs-target="#' + el.id + '"] i');
        el.addEventListener('show.bs.collapse', () => ic.className = 'fas fa-minus');
        el.addEventListener('hide.bs.collapse', () => ic.className = 'fas fa-plus');
    });
    const chks = document.querySelectorAll('.chk-lote'), btn = document.getElementById('btnMontar'), todos = document.getElementById('chkTodos');
    function atualizar() {
        const n = document.querySelectorAll('.chk-lote:checked').length;
        btn.disabled = n === 0;
        if (todos) { todos.checked = n > 0 && n === chks.length; todos.indeterminate = n > 0 && n < chks.length; }
    }
    chks.forEach(c => c.addEventListener('change', atualizar));
    if (todos) todos.addEventListener('change', () => { chks.forEach(c => c.checked = todos.checked); atualizar(); });
</script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
