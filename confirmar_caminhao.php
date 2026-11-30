<?php
// Confirma placa/motorista/data de expedição de UM CAMINHÃO inteiro de uma
// vez - diferente de confirmar_lote.php (por nota), aqui os três dados são
// digitados uma única vez e aplicados a todos os lotes vinculados ao
// caminhão (ver criar_caminhao() em auth.php, chamada em upload_xml.php).
// Volume continua por nota, editado numa linha por lote neste mesmo formulário.
//
// Esta mesma página cobre os 3 estados do caminhão:
// - 'aberto': formulário normal de confirmação (ou bloqueio por bipagem
//   incompleta) - fluxo original, só roda enquanto os lotes ainda não foram
//   todos assinados pelo líder.
// - 'pronto': todos os lotes já foram finalizados (assinatura do líder) mas
//   o caminhão ainda não foi finalizado manualmente - mostra um resumo e o
//   botão "Finalizar Caminhão" (qualquer líder/admin).
// - 'completo': já finalizado - mostra o resumo. Em ambos 'pronto' e
//   'completo', admin pode corrigir placa/motorista/data (ver
//   editar_dados_caminhao_admin() em auth.php) mesmo sem poder mais editar
//   pelo formulário normal (os lotes já estão 'finalizado', fora da faixa
//   de status que confirmar_dados_lote() aceita).
require_once __DIR__ . '/auth.php';
exigir_lider();

$caminhao_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$caminhao = $caminhao_id > 0 ? buscar_caminhao($caminhao_id) : null;

if ($caminhao === null) {
    $_SESSION['aviso'] = "Caminhão não encontrado.";
    header('Location: dashboard.php');
    exit;
}

$eh_admin = usuario_e_admin();
$status_cam = $caminhao['status'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'finalizar') {
    $resultado = finalizar_caminhao($caminhao_id, usuario_logado());
    if ($resultado === true) {
        $_SESSION['sucesso'] = "Caminhão finalizado com sucesso. Liberado - gere o QR de fechamento da cancela abaixo.";
        header('Location: confirmar_caminhao.php?id=' . $caminhao_id);
        exit;
    } else {
        $_SESSION['aviso'] = $resultado;
    }
    header('Location: dashboard.php');
    exit;
}

$erro = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'editar_admin') {
    $resultado = editar_dados_caminhao_admin(
        $caminhao_id,
        usuario_logado(),
        $_POST['placa'] ?? '',
        $_POST['motorista'] ?? '',
        $_POST['data_expedicao'] ?? ''
    );

    if ($resultado === true) {
        $_SESSION['sucesso'] = "Dados do caminhão (já " . ($status_cam === 'completo' ? 'finalizado' : 'pronto') . ") atualizados como admin.";
        header('Location: dashboard.php');
        exit;
    }

    $erro = $resultado;
}

$lotes_do_caminhao = listar_lotes_do_caminhao($caminhao_id);

// ===== ESTADOS 'pronto' / 'completo' =====
if ($status_cam !== 'aberto') {
    ?>
    <!DOCTYPE html>
    <html lang="pt-BR">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Caminhão <?php echo htmlspecialchars(titulo_caminhao($caminhao_id)); ?> - Sistema de Validação de Expedição YAB</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
        <style>
            body { background-color: #f8f9fa; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
            .header { background-color: #2c3e50; color: white; padding: 20px 0; margin-bottom: 30px; }
            .header .container { flex-wrap: wrap; row-gap: 10px; }
            .header .container > div:last-child { display: flex; flex-wrap: wrap; gap: 8px; }
            .card { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
            .btn-primary { background-color: #3498db; border: none; font-weight: bold; }
            .lote-nome { font-family: 'Courier New', monospace; font-weight: bold; }
            .resumo-caminhao dt { font-size: 0.8rem; text-transform: uppercase; color: #6c757d; font-weight: bold; }
            .resumo-caminhao dd { margin-bottom: 10px; }
        </style>
    </head>
    <body>
        <div class="header">
            <div class="container d-flex justify-content-between align-items-center">
                <div>
                    <h1 class="h3 mb-0"><i class="fas fa-truck"></i> Caminhão <?php echo htmlspecialchars(titulo_caminhao($caminhao_id)); ?></h1>
                    <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
                </div>
                <div>
                    <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Dashboard</a>
                    <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
                </div>
            </div>
        </div>

        <div class="container" style="max-width: 720px;">
            <?php if ($erro): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?>
            </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                    <span>Resumo</span>
                    <?php list($rotulo_cam, $classe_cam) = rotulo_status_caminhao($status_cam); ?>
                    <span class="badge <?php echo $classe_cam; ?>"><?php echo htmlspecialchars($rotulo_cam); ?></span>
                </div>
                <div class="card-body">
                    <div class="resumo-caminhao row">
                        <div class="col-6 col-md-4">
                            <dt>Placa</dt>
                            <dd><?php echo htmlspecialchars($caminhao['placa']); ?></dd>
                        </div>
                        <div class="col-6 col-md-4">
                            <dt>Motorista</dt>
                            <dd><?php echo htmlspecialchars($caminhao['motorista']); ?></dd>
                        </div>
                        <div class="col-6 col-md-4">
                            <dt>Data de Expedição</dt>
                            <dd><?php echo htmlspecialchars($caminhao['data_expedicao']); ?></dd>
                        </div>
                    </div>

                    <dt class="mt-2">Notas</dt>
                    <ul class="list-group mb-3">
                        <?php foreach ($lotes_do_caminhao as $lote): ?>
                        <?php list($rotulo_lote, $classe_lote) = rotulo_status_lote($lote['status']); ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                            <span class="badge <?php echo $classe_lote; ?>"><?php echo htmlspecialchars($rotulo_lote); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>

                    <?php if ($status_cam === 'pronto'): ?>
                    <div class="alert alert-warning">
                        <i class="fas fa-check-circle"></i> Todas as notas já foram assinadas pelo líder. Confirme abaixo para liberar o caminhão de vez.
                    </div>
                    <button type="button" class="btn btn-success btn-lg w-100" onclick="document.getElementById('dlg-finalizar').showModal()">
                        <i class="fas fa-flag-checkered"></i> Finalizar Caminhão
                    </button>

                    <?php /* Aviso próprio (em vez de confirm() do navegador) antes de finalizar. */ ?>
                    <dialog id="dlg-finalizar" style="border:none;border-radius:12px;padding:0;max-width:460px;width:92%;box-shadow:0 10px 40px rgba(0,0,0,.35);">
                        <form method="POST" action="" style="margin:0;">
                            <input type="hidden" name="id" value="<?php echo $caminhao_id; ?>">
                            <input type="hidden" name="action" value="finalizar">
                            <div class="bg-warning px-4 py-3 fw-bold">
                                <i class="fas fa-triangle-exclamation"></i> Atenção antes de finalizar
                            </div>
                            <div class="px-4 py-3">
                                <p class="mb-2">Ao finalizar este caminhão, o <strong>QR code para ABRIR a cancela ficará indisponível</strong>.</p>
                                <p class="mb-0">Só o QR para <strong>fechar</strong> a cancela será liberado. Se ainda precisar do QR de abrir, gere-o antes de continuar.</p>
                            </div>
                            <div class="px-4 pb-3 d-flex justify-content-end gap-2">
                                <button type="button" class="btn btn-outline-secondary" onclick="this.closest('dialog').close()">Cancelar</button>
                                <button type="submit" class="btn btn-success"><i class="fas fa-flag-checkered"></i> Finalizar mesmo assim</button>
                            </div>
                        </form>
                    </dialog>
                    <?php else: ?>
                    <div class="alert alert-success mb-0">
                        <i class="fas fa-flag-checkered"></i> Caminhão finalizado por <strong><?php echo htmlspecialchars($caminhao['finalizado_por']); ?></strong> em <?php echo htmlspecialchars($caminhao['completo_em']); ?>.
                    </div>
                    <?php if (empty($caminhao['qr_finalizado_em']) || $eh_admin): ?>
                    <a href="qr_cancela.php?id=<?php echo $caminhao_id; ?>&acao=FECHAR" class="btn btn-dark btn-lg w-100 mt-3">
                        <i class="fas fa-qrcode"></i> QR para Fechar a Cancela
                    </a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($eh_admin): ?>
            <div class="card">
                <div class="card-header fw-bold">
                    <i class="fas fa-user-shield"></i> Editar Dados (Admin)
                </div>
                <div class="card-body">
                    <div class="alert alert-warning">
                        <i class="fas fa-user-shield"></i> Este caminhão já está <?php echo $status_cam === 'completo' ? 'finalizado' : 'pronto para finalizar'; ?>. Você está editando como <strong>administrador</strong> - isso não desfaz nenhuma assinatura nem muda o status, só corrige placa/motorista/data (propagado para todas as notas do caminhão).
                    </div>
                    <form method="POST" action="">
                        <input type="hidden" name="id" value="<?php echo $caminhao_id; ?>">
                        <input type="hidden" name="action" value="editar_admin">

                        <?php
                        $val_placa = $_POST['placa'] ?? $caminhao['placa'];
                        $val_motorista = $_POST['motorista'] ?? $caminhao['motorista'];
                        $val_data_expedicao = $_POST['data_expedicao'] ?? $caminhao['data_expedicao'];
                        ?>

                        <div class="mb-3">
                            <label class="form-label fw-bold">Placa do Caminhão</label>
                            <input type="text" name="placa" class="form-control form-control-lg text-uppercase"
                                   value="<?php echo htmlspecialchars($val_placa); ?>"
                                   oninput="this.value = this.value.toUpperCase()" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold">Nome do Motorista</label>
                            <input type="text" name="motorista" class="form-control form-control-lg"
                                   value="<?php echo htmlspecialchars($val_motorista); ?>" required>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-bold">Data de Expedição</label>
                            <input type="date" name="data_expedicao" class="form-control form-control-lg"
                                   value="<?php echo htmlspecialchars($val_data_expedicao); ?>" required>
                        </div>

                        <button type="submit" class="btn btn-dark btn-lg w-100">
                            <i class="fas fa-check"></i> Salvar Alterações
                        </button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    <?php include __DIR__ . '/voltar.php'; ?>
    </body>
    </html>
    <?php
    exit;
}

// ===== ESTADO 'aberto' (fluxo original) =====
$eh_edicao = $caminhao['confirmado_em'] !== null;

// Mesma lógica de confirmar_lote.php: lote de XML com bipagem ainda
// insuficiente não pode ser confirmado - aqui, se QUALQUER nota do caminhão
// estiver incompleta, a tela inteira fica bloqueada (não dá para confirmar
// o caminhão parcialmente, deixaria placa/motorista presos a só algumas notas).
$progresso_por_lote = [];
$algum_incompleto = false;
foreach ($lotes_do_caminhao as $lote) {
    $progresso_por_lote[$lote['id']] = progresso_itens_esperados_lote($lote['id']);
    if (!lote_esperado_completo($lote['id'])) {
        $algum_incompleto = true;
    }
}

// Bipagens já vinculadas a cada nota (para o contador e o detalhe ao clicar).
$bipagens_por_lote = [];
$stmt_bip = get_auth_conn()->prepare("SELECT * FROM validacoes WHERE lote_nome = ? ORDER BY id ASC");
foreach ($lotes_do_caminhao as $lote) {
    $stmt_bip->execute([$lote['nome']]);
    $bipagens_por_lote[$lote['id']] = $stmt_bip->fetchAll(PDO::FETCH_ASSOC);
}

// Contador clicável (abre o modal com o detalhe daquela nota).
function badge_qtd_bipagens($lote_id, $qtd) {
    return '<button type="button" class="btn btn-sm btn-outline-secondary py-0 ms-2" data-bs-toggle="modal" data-bs-target="#modalBip'
        . (int)$lote_id . '" title="Ver as bipagens desta nota"><i class="fas fa-barcode"></i> ' . (int)$qtd . ' bipagem(ns)</button>';
}

if (!$algum_incompleto && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === '') {
    $resultado = confirmar_dados_caminhao(
        $caminhao_id,
        usuario_logado(),
        $_POST['placa'] ?? '',
        $_POST['motorista'] ?? '',
        $_POST['data_expedicao'] ?? '',
        $_POST['volumes'] ?? []
    );

    if ($resultado === true) {
        $_SESSION['sucesso'] = $eh_edicao
            ? "Dados do caminhão atualizados."
            : "Dados do caminhão confirmados. Agora é só coletar a assinatura do motorista em cada nota.";
        header('Location: dashboard.php');
        exit;
    }

    $erro = $resultado;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $eh_edicao ? 'Editar' : 'Confirmar'; ?> Dados do Caminhão - Sistema de Validação de Expedição YAB</title>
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
        .btn-primary {
            background-color: #3498db;
            border: none;
            font-weight: bold;
        }
        .lote-nome {
            font-family: 'Courier New', monospace;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-truck"></i> <?php echo $eh_edicao ? 'Editar' : 'Confirmar'; ?> Dados do Caminhão</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Dashboard</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container" style="max-width: 720px;">
        <?php if ($erro): ?>
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?>
        </div>
        <?php endif; ?>

        <?php if ($algum_incompleto): ?>
        <div class="card mb-3">
            <div class="card-header fw-bold">
                <i class="fas fa-truck"></i> Caminhão <?php echo htmlspecialchars(titulo_caminhao($caminhao_id)); ?>
            </div>
            <div class="card-body">
                <div class="alert alert-warning mb-3">
                    <i class="fas fa-exclamation-triangle"></i> Uma ou mais notas deste caminhão ainda têm itens sem bipagem suficiente. Complete a bipagem de TODAS as notas antes de confirmar o caminhão.
                </div>
                <?php foreach ($lotes_do_caminhao as $lote): ?>
                <?php $progresso = $progresso_por_lote[$lote['id']]; ?>
                <?php $completo = !in_array(false, array_column($progresso, 'completo'), true); ?>
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="fw-bold">
                            Nota <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                            <?php echo badge_qtd_bipagens($lote['id'], count($bipagens_por_lote[$lote['id']])); ?>
                        </span>
                        <?php if ($completo): ?>
                        <span class="badge bg-success"><i class="fas fa-check-circle"></i> Completa</span>
                        <?php else: ?>
                        <a href="lote_bipagens.php?id=<?php echo (int)$lote['id']; ?>" class="btn btn-sm btn-primary">
                            <i class="fas fa-barcode"></i> Continuar Bipagem
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php if (!$completo): ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th>Part Number</th>
                                    <th class="text-end">Pedido</th>
                                    <th class="text-end">Bipado</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($progresso as $item): ?>
                                <tr class="<?php echo $item['completo'] ? 'table-success' : 'table-danger'; ?>">
                                    <td><span class="badge bg-dark"><?php echo htmlspecialchars($item['part_number']); ?></span></td>
                                    <td class="text-end"><?php echo (int)$item['esperado']; ?></td>
                                    <td class="text-end"><?php echo (int)$item['bipado']; ?></td>
                                    <td>
                                        <?php if ($item['completo']): ?>
                                        <i class="fas fa-check-circle text-success"></i>
                                        <?php else: ?>
                                        <i class="fas fa-xmark text-danger"></i>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <a href="dashboard.php" class="btn btn-outline-secondary btn-lg w-100">
                    <i class="fas fa-arrow-left"></i> Voltar
                </a>
            </div>
        </div>
        <?php else: ?>
        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-truck"></i> Caminhão <?php echo htmlspecialchars(titulo_caminhao($caminhao_id)); ?>
            </div>
            <div class="card-body">
                <form method="POST" action="">
                    <input type="hidden" name="id" value="<?php echo $caminhao_id; ?>">

                    <?php
                    // Reexibição após erro de validação usa o que foi digitado ($_POST);
                    // caso contrário, se for edição, pré-preenche com o que já está salvo
                    // no caminhão - senão o formulário apareceria em branco numa 2ª confirmação.
                    $val_placa = $_POST['placa'] ?? ($eh_edicao ? $caminhao['placa'] : '');
                    $val_motorista = $_POST['motorista'] ?? ($eh_edicao ? $caminhao['motorista'] : '');
                    $val_data_expedicao = $_POST['data_expedicao'] ?? ($eh_edicao ? $caminhao['data_expedicao'] : date('Y-m-d'));
                    $volumes_post = $_POST['volumes'] ?? [];
                    ?>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Placa do Caminhão</label>
                        <input type="text" name="placa" class="form-control form-control-lg text-uppercase"
                               value="<?php echo htmlspecialchars($val_placa); ?>"
                               oninput="this.value = this.value.toUpperCase()" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Nome do Motorista</label>
                        <input type="text" name="motorista" class="form-control form-control-lg"
                               value="<?php echo htmlspecialchars($val_motorista); ?>" required>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-bold">Data de Expedição</label>
                        <input type="date" name="data_expedicao" class="form-control form-control-lg"
                               value="<?php echo htmlspecialchars($val_data_expedicao); ?>" required>
                    </div>

                    <label class="form-label fw-bold">Volume por nota</label>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr>
                                    <th>Nota</th>
                                    <th style="width:45%;">Volume Carregado</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lotes_do_caminhao as $lote): ?>
                                <?php $val_volume = $volumes_post[$lote['id']] ?? ($eh_edicao ? $lote['volume'] : ''); ?>
                                <tr>
                                    <td>
                                        <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                                        <?php echo badge_qtd_bipagens($lote['id'], count($bipagens_por_lote[$lote['id']])); ?>
                                    </td>
                                    <td>
                                        <input type="text" name="volumes[<?php echo (int)$lote['id']; ?>]" class="form-control"
                                               placeholder="Ex.: 18 caixas"
                                               value="<?php echo htmlspecialchars($val_volume); ?>" required>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex gap-2">
                        <a href="dashboard.php" class="btn btn-outline-secondary btn-lg flex-fill">
                            <i class="fas fa-xmark"></i> Cancelar
                        </a>
                        <button type="submit" class="btn btn-primary btn-lg flex-fill">
                            <i class="fas fa-check"></i> <?php echo $eh_edicao ? 'Salvar Alterações' : 'Confirmar Dados'; ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <?php foreach ($lotes_do_caminhao as $lote): ?>
    <?php $bips = $bipagens_por_lote[$lote['id']]; ?>
    <div class="modal fade" id="modalBip<?php echo (int)$lote['id']; ?>" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-file-invoice"></i> <?php echo htmlspecialchars(titulo_lote($lote)); ?>
                        <span class="text-muted fs-6">· <?php echo count($bips); ?> bipagem(ns)</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <?php $prog = $progresso_por_lote[$lote['id']] ?? []; ?>
                    <?php if (!empty($prog)): ?>
                    <h6 class="fw-bold">Pedido x bipado por part number</h6>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Part Number</th><th class="text-end">Pedido</th><th class="text-end">Bipado</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($prog as $item): ?>
                                <tr class="<?php echo $item['completo'] ? 'table-success' : 'table-danger'; ?>">
                                    <td><span class="badge bg-dark"><?php echo htmlspecialchars($item['part_number']); ?></span></td>
                                    <td class="text-end"><?php echo (int)$item['esperado']; ?></td>
                                    <td class="text-end"><?php echo (int)$item['bipado']; ?></td>
                                    <td><?php echo $item['completo'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-xmark text-danger"></i>'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                    <h6 class="fw-bold">Bipagens</h6>
                    <?php if (empty($bips)): ?>
                    <p class="text-muted mb-0">Nenhuma bipagem vinculada a esta nota ainda.</p>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped mb-0">
                            <thead>
                                <tr>
                                    <th>#</th><th>PN Produção</th><th>PN Expedição</th><th>Etiqueta Produção</th>
                                    <th>Resultado</th><th>Data</th><th>Hora</th><th>Usuário</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($bips as $b): ?>
                                <tr>
                                    <td><?php echo (int)$b['id']; ?></td>
                                    <td><span class="badge bg-dark"><?php echo htmlspecialchars($b['part_number1']); ?></span></td>
                                    <td><?php echo htmlspecialchars($b['part_number2']); ?></td>
                                    <td class="text-break"><?php echo htmlspecialchars((string)($b['etiqueta_producao'] ?? '')); ?><?php if (!empty($b['etiqueta_producao_2'])): ?><br><small class="text-muted"><?php echo htmlspecialchars($b['etiqueta_producao_2']); ?></small><?php endif; ?></td>
                                    <td><?php echo htmlspecialchars($b['resultado']); ?></td>
                                    <td><?php echo htmlspecialchars($b['data']); ?></td>
                                    <td><?php echo htmlspecialchars($b['hora']); ?></td>
                                    <td><?php echo htmlspecialchars($b['usuario']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
