<?php
require_once __DIR__ . '/auth.php';
exigir_lider();

$conn = get_auth_conn();

$lote_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$lote = $lote_id > 0 ? buscar_lote($lote_id) : null;

if ($lote === null) {
    $_SESSION['aviso'] = "Lote não encontrado.";
    header('Location: dashboard.php');
    exit;
}

// Lote criado a partir de upload de XML pertence a um caminhão (ver
// upload_xml.php / criar_caminhao()) - placa/motorista/data de expedição são
// do caminhão, digitados uma única vez para todas as notas dele, então esta
// tela por-lote não se aplica: desvia para a tela de confirmação do caminhão.
if ($lote['caminhao_id'] !== null) {
    header('Location: confirmar_caminhao.php?id=' . $lote['caminhao_id']);
    exit;
}

// Editável em 'criado' (1ª confirmação) e 'aguardando_assinatura' (correção
// antes da assinatura do motorista) - depois de 'assinado' os dados de
// expedição já foram conferidos pelo motorista na assinatura dele, então
// não dá mais para editar aqui (diferente da bipagem em si, que continua
// editável até 'finalizado' - ver auth.php). EXCEÇÃO: admin pode corrigir um
// erro de digitação mesmo com o lote já assinado/finalizado (ver
// editar_dados_lote_admin() em auth.php). Líder comum continua bloqueado.
$eh_admin_editando_assinado = in_array($lote['status'], ['assinado', 'finalizado'], true) && usuario_e_admin();
if (in_array($lote['status'], ['assinado', 'finalizado'], true) && !$eh_admin_editando_assinado) {
    $_SESSION['aviso'] = $lote['status'] === 'finalizado'
        ? "Este lote já foi finalizado e não pode mais ser alterado."
        : "Este lote já foi assinado pelo motorista e os dados de expedição não podem mais ser alterados.";
    header('Location: dashboard.php');
    exit;
}
$eh_edicao = $lote['status'] === 'aguardando_assinatura' || $eh_admin_editando_assinado;

// Lote de pedido EDI com bipagem ainda insuficiente: não mostra o formulário
// de confirmação, mostra o progresso esperado x bipado (ver
// progresso_itens_esperados_lote() em auth.php) e manda continuar bipando.
$progresso_itens = progresso_itens_esperados_lote($lote_id);
$esperado_incompleto = !lote_esperado_completo($lote_id);

$erro = null;

if (!$esperado_incompleto && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $resultado = ($eh_admin_editando_assinado ? 'editar_dados_lote_admin' : 'confirmar_dados_lote')(
        $lote_id,
        usuario_logado(),
        $_POST['placa'] ?? '',
        $_POST['motorista'] ?? '',
        $_POST['data_expedicao'] ?? '',
        $_POST['numero_nota'] ?? '',
        $_POST['volume'] ?? ''
    );

    if ($resultado === true) {
        $_SESSION['sucesso'] = $eh_admin_editando_assinado
            ? "Dados de expedição do lote <strong>" . htmlspecialchars($lote['nome']) . "</strong> (já assinado) atualizados como admin."
            : ($eh_edicao
                ? "Dados de expedição do lote <strong>" . htmlspecialchars($lote['nome']) . "</strong> atualizados."
                : "Dados de expedição do lote <strong>" . htmlspecialchars($lote['nome']) . "</strong> confirmados. Agora é só coletar a assinatura do motorista.");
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
    <title><?php echo $eh_edicao ? 'Editar' : 'Confirmar'; ?> Dados de Expedição - Sistema de Validação de Expedição YAB</title>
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
                <h1 class="h3 mb-0"><i class="fas fa-clipboard-check"></i> <?php echo $eh_edicao ? 'Editar' : 'Confirmar'; ?> Dados de Expedição</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Dashboard</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container" style="max-width: 640px;">
        <?php if ($erro): ?>
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?>
        </div>
        <?php endif; ?>

        <?php if ($eh_admin_editando_assinado): ?>
        <div class="alert alert-warning">
            <i class="fas fa-user-shield"></i> Este lote já foi assinado. Você está editando como <strong>administrador</strong> - a assinatura e o status do lote não são desfeitos, só os dados de placa/motorista/data/nota/volume são corrigidos.
        </div>
        <?php endif; ?>

        <?php if ($esperado_incompleto): ?>
        <div class="card mb-3">
            <div class="card-header fw-bold">
                <i class="fas fa-box"></i> Lote <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                <?php if (titulo_lote($lote) !== $lote['nome']): ?>
                <span class="text-muted small">código <?php echo htmlspecialchars($lote['nome']); ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <div class="alert alert-warning mb-3">
                    <i class="fas fa-exclamation-triangle"></i> Este lote veio de um pedido EDI e ainda tem itens sem bipagem suficiente. Complete a bipagem antes de confirmar os dados de expedição.
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-3">
                        <thead>
                            <tr>
                                <th>Part Number</th>
                                <th class="text-end">Pedido</th>
                                <th class="text-end">Bipado</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($progresso_itens as $item): ?>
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
                <div class="d-flex gap-2">
                    <a href="dashboard.php" class="btn btn-outline-secondary btn-lg flex-fill">
                        <i class="fas fa-arrow-left"></i> Voltar
                    </a>
                    <a href="lote_bipagens.php?id=<?php echo $lote_id; ?>" class="btn btn-primary btn-lg flex-fill">
                        <i class="fas fa-barcode"></i> Continuar Bipagem
                    </a>
                </div>
            </div>
        </div>
        <?php else: ?>
        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-box"></i> Lote <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                <?php if (titulo_lote($lote) !== $lote['nome']): ?>
                <span class="text-muted small">código <?php echo htmlspecialchars($lote['nome']); ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <form method="POST" action="">
                    <input type="hidden" name="id" value="<?php echo $lote_id; ?>">

                    <?php
                    // Reexibição após erro de validação usa o que foi digitado ($_POST);
                    // caso contrário, se for edição, pré-preenche com o que já está salvo
                    // no lote - senão o formulário apareceria em branco numa 2ª confirmação.
                    $val_placa = $_POST['placa'] ?? ($eh_edicao ? $lote['placa'] : '');
                    $val_motorista = $_POST['motorista'] ?? ($eh_edicao ? $lote['motorista'] : '');
                    $val_data_expedicao = $_POST['data_expedicao'] ?? ($eh_edicao ? $lote['data_expedicao'] : date('Y-m-d'));
                    // Lote de pedido EDI já nasce com numero_nota pré-preenchido
                    // (ver criar_lote_a_partir_de_itens_esperados()), mesmo antes da 1ª confirmação.
                    $val_numero_nota = $_POST['numero_nota'] ?? ($lote['numero_nota'] ?: '');
                    $val_volume = $_POST['volume'] ?? ($eh_edicao ? $lote['volume'] : '');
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

                    <div class="mb-3">
                        <label class="form-label fw-bold">Data de Expedição</label>
                        <input type="date" name="data_expedicao" class="form-control form-control-lg"
                               value="<?php echo htmlspecialchars($val_data_expedicao); ?>" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Número da Nota</label>
                        <input type="text" name="numero_nota" class="form-control form-control-lg"
                               value="<?php echo htmlspecialchars($val_numero_nota); ?>" required>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-bold">Volume Carregado</label>
                        <input type="text" name="volume" class="form-control form-control-lg"
                               placeholder="Ex.: 18 caixas"
                               value="<?php echo htmlspecialchars($val_volume); ?>" required>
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
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
