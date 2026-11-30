<?php
require_once __DIR__ . '/auth.php';
exigir_lider();

$conn = get_auth_conn();
$erro = null;
$sucesso = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'adicionar') {
        $part_number = $_POST['part_number'] ?? '';
        $resultado = adicionar_partnumber_etiqueta_dupla($part_number, usuario_logado());
        if ($resultado === true) {
            $sucesso = "Part number cadastrado com sucesso.";
        } else {
            $erro = $resultado;
        }
    } elseif ($action === 'remover') {
        $id = (int)($_POST['id'] ?? 0);
        $resultado = remover_partnumber_etiqueta_dupla($id, usuario_logado());
        if ($resultado === true) {
            $sucesso = "Part number removido com sucesso.";
        } else {
            $erro = $resultado;
        }
    }
}

$partnumbers = listar_partnumbers_etiqueta_dupla();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Part Numbers com Etiqueta Dupla - Sistema de Validação de Expedição YAB</title>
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
        .part-number-codigo {
            font-family: 'Courier New', monospace;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-copy"></i> Part Numbers com Etiqueta Dupla</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="Expedicao.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Voltar</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container">
        <?php if ($erro): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <?php if ($sucesso): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($sucesso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <div class="alert alert-light border">
            <i class="fas fa-circle-info"></i> Peças cadastradas aqui têm <strong>duas etiquetas de produção físicas</strong> por item.
            Quando o mesmo part number é bipado duas vezes pelo mesmo usuário em pouco tempo, a 2ª leitura é
            automaticamente mesclada com a 1ª e conta como uma única bipagem — assim não infla a lista de
            bipagens livres na hora de montar o lote.
        </div>

        <div class="row">
            <div class="col-md-5">
                <div class="card mb-4">
                    <div class="card-header fw-bold"><i class="fas fa-plus"></i> Novo Part Number</div>
                    <div class="card-body">
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="adicionar">
                            <div class="mb-3">
                                <label class="form-label fw-bold">Part Number</label>
                                <input type="text" name="part_number" class="form-control text-uppercase"
                                       oninput="this.value = this.value.toUpperCase()" required>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="fas fa-check"></i> Cadastrar
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-7">
                <div class="card">
                    <div class="card-header fw-bold"><i class="fas fa-list"></i> Cadastrados (<?php echo count($partnumbers); ?>)</div>
                    <div class="card-body p-0">
                        <?php if (empty($partnumbers)): ?>
                        <div class="alert alert-info m-3 mb-0 text-center">
                            <i class="fas fa-info-circle"></i> Nenhum part number cadastrado ainda.
                        </div>
                        <?php else: ?>
                        <table class="table table-striped mb-0">
                            <thead>
                                <tr>
                                    <th>Part Number</th>
                                    <th>Cadastrado em</th>
                                    <th>Por</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($partnumbers as $p): ?>
                                <tr>
                                    <td><span class="part-number-codigo"><?php echo htmlspecialchars($p['part_number']); ?></span></td>
                                    <td><small><?php echo htmlspecialchars($p['criado_em']); ?></small></td>
                                    <td><small><?php echo htmlspecialchars($p['usuario']); ?></small></td>
                                    <td class="text-end">
                                        <form method="POST" action="" class="d-inline" onsubmit="return confirm('Remover o part number \'<?php echo htmlspecialchars($p['part_number'], ENT_QUOTES); ?>\' da lista de etiqueta dupla?');">
                                            <input type="hidden" name="action" value="remover">
                                            <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
