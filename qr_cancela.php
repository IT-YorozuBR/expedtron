<?php
// QR code da cancela física: "ABRIR <id>" (todas as notas completas) ou
// "FECHAR <id>" (caminhão finalizado). Cada visita gera e registra a emissão
// em caminhao_qr_logs (ver gerar_qr_cancela() em auth.php).
require_once __DIR__ . '/auth.php';
exigir_lider();

$caminhao_id = (int)($_GET['id'] ?? 0);
$acao = strtoupper($_GET['acao'] ?? 'ABRIR');
$caminhao = $caminhao_id > 0 ? buscar_caminhao($caminhao_id) : null;

if ($caminhao === null) {
    $_SESSION['aviso'] = "Caminhão não encontrado.";
    header('Location: dashboard.php');
    exit;
}

$eh_admin = usuario_e_admin();

// Admin: vê ABRIR/FECHAR em qualquer estado e pode trocar o código do ciclo
// (POST com acao=novo) - o código antigo continua no histórico.
$novo_ciclo = $eh_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['novo_codigo'] ?? '') === '1';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = strtoupper($_POST['acao'] ?? $acao);
}
$resultado = gerar_qr_cancela($caminhao_id, $acao, usuario_logado(), $eh_admin, $novo_ciclo);
$erro = is_string($resultado) ? $resultado : null;
$logs = $eh_admin ? listar_qr_logs_caminhao($caminhao_id) : [];
$voltar = $acao === 'FECHAR' ? 'confirmar_caminhao.php?id=' . $caminhao_id : 'dashboard.php';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Cancela - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color: #f8f9fa; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .header { background-color: #2c3e50; color: white; padding: 20px 0; margin-bottom: 30px; }
        .card { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        #qrcode { display: inline-block; padding: 16px; background: #fff; }
        .codigo { font-family: 'Courier New', monospace; font-weight: bold; font-size: 1.4rem; }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-qrcode"></i> QR da Cancela - <?php echo $acao === 'FECHAR' ? 'Fechar' : 'Abrir'; ?></h1>
                <div style="color:#bdc3c7;"><?php echo htmlspecialchars(titulo_caminhao($caminhao_id)); ?></div>
            </div>
            <a href="<?php echo htmlspecialchars($voltar); ?>" class="btn btn-outline-light"><i class="fas fa-arrow-left"></i> Voltar</a>
        </div>
    </div>

    <div class="container" style="max-width: 640px;">
        <?php if ($erro): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?></div>
        <?php else: ?>
        <div class="card mb-3 text-center">
            <div class="card-body">
                <div id="qrcode"></div>
                <div class="codigo mt-3"><?php echo htmlspecialchars($resultado['conteudo']); ?></div>
                <div class="text-muted small mt-1">Emitido por <?php echo htmlspecialchars(usuario_logado()); ?> em <?php echo date('d/m/Y H:i:s'); ?></div>
            </div>
        </div>
        <?php endif; ?>

        <a href="dashboard.php" class="btn btn-success btn-lg w-100 mb-3"><i class="fas fa-check"></i> OK</a>


        <?php if ($eh_admin): ?>
        <div class="card mb-3">
            <div class="card-header fw-bold"><i class="fas fa-user-shield"></i> Admin</div>
            <div class="card-body d-flex flex-wrap gap-2">
                <a href="qr_cancela.php?id=<?php echo $caminhao_id; ?>&acao=ABRIR" class="btn btn-<?php echo $acao === 'ABRIR' ? '' : 'outline-'; ?>dark"><i class="fas fa-qrcode"></i> Ver ABRIR</a>
                <a href="qr_cancela.php?id=<?php echo $caminhao_id; ?>&acao=FECHAR" class="btn btn-<?php echo $acao === 'FECHAR' ? '' : 'outline-'; ?>danger"><i class="fas fa-qrcode"></i> Ver FECHAR</a>
                <a href="linha_do_tempo.php?id=<?php echo $caminhao_id; ?>" class="btn btn-outline-secondary"><i class="fas fa-timeline"></i> Linha do tempo</a>
                <form method="POST" class="ms-auto" onsubmit="return confirm('Gerar um NOVO código para este caminhão? O código atual deixa de valer (continua no histórico).');">
                    <input type="hidden" name="acao" value="<?php echo htmlspecialchars($acao); ?>">
                    <input type="hidden" name="novo_codigo" value="1">
                    <button type="submit" class="btn btn-warning"><i class="fas fa-rotate"></i> Gerar novo código</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($eh_admin): ?>
        <div class="card">
            <div class="card-header fw-bold"><i class="fas fa-clock-rotate-left"></i> Histórico de QR codes deste caminhão</div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Quando</th><th>Evento</th><th>Ação</th><th>Código</th><th>Usuário</th><th>Obs.</th></tr></thead>
                    <tbody>
                    <?php foreach ($logs as $l): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($l['gerado_em']); ?></td>
                            <td>
                                <?php $ev = $l['evento'] ?? ''; ?>
                                <span class="badge <?php echo $ev === 'GERADO' ? 'bg-primary' : ($ev === 'REEXIBIDO' ? 'bg-secondary' : ($ev === 'ENCERRADO' ? 'bg-dark' : 'bg-light text-dark border')); ?>">
                                    <?php echo $ev === 'GERADO' ? 'Gerado' : ($ev === 'REEXIBIDO' ? 'Aberto novamente' : ($ev === 'ENCERRADO' ? 'Encerrado' : '-')); ?>
                                </span>
                            </td>
                            <td><span class="badge <?php echo $l['acao'] === 'ABRIR' ? 'bg-success' : ($l['acao'] === 'FECHAR' ? 'bg-danger' : 'bg-dark'); ?>"><?php echo htmlspecialchars($l['acao']); ?></span></td>
                            <td class="text-break"><?php echo htmlspecialchars($l['conteudo']); ?></td>
                            <td><?php echo htmlspecialchars($l['usuario']); ?></td>
                            <td><?php echo htmlspecialchars((string)($l['observacao'] ?? '')); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($logs)): ?>
                        <tr><td colspan="6" class="text-muted">Nenhum QR emitido ainda.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$erro): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
        new QRCode(document.getElementById('qrcode'), {
            text: <?php echo json_encode($resultado['conteudo']); ?>,
            width: 280, height: 280,
            correctLevel: QRCode.CorrectLevel.M
        });
    </script>
    <?php endif; ?>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
