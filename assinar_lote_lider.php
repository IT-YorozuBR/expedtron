<?php
// Assinatura do LÍDER - etapa que roda depois da assinatura do motorista
// (assinar_lote.php) e finaliza de vez o lote (status 'finalizado').
// Diferente do motorista, o líder já está logado no sistema, então não
// precisa digitar o próprio nome aqui - usuario_logado() já identifica quem
// assinou (ver finalizado_por em auth.php).
require_once __DIR__ . '/auth.php';
exigir_lider();

$lote_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$lote = $lote_id > 0 ? buscar_lote($lote_id) : null;

if ($lote === null) {
    $_SESSION['aviso'] = "Lote não encontrado.";
    header('Location: dashboard.php');
    exit;
}

if ($lote['status'] !== 'assinado') {
    $_SESSION['aviso'] = $lote['status'] === 'finalizado'
        ? "Este lote já foi finalizado."
        : "Este lote ainda não foi assinado pelo motorista.";
    header('Location: dashboard.php');
    exit;
}

// Lote de caminhão (upload de XML): o líder assina UMA vez e a assinatura
// finaliza todas as notas do caminhão (ver assinar_caminhao_lider() em auth.php).
$caminhao_id = $lote['caminhao_id'] !== null ? (int)$lote['caminhao_id'] : null;
$lotes_assinatura = $caminhao_id !== null ? listar_lotes_do_caminhao($caminhao_id) : [$lote];

$erro = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $resultado = $caminhao_id !== null
        ? assinar_caminhao_lider($caminhao_id, usuario_logado(), $_POST['assinatura_imagem'] ?? '')
        : assinar_lote_lider(
            $lote_id,
            usuario_logado(),
            $_POST['assinatura_imagem'] ?? ''
        );

    if ($resultado === true) {
        if ($caminhao_id !== null) {
            // Todas as notas do caminhão foram finalizadas juntas: o caminhão fica
            // 'pronto' aguardando a confirmação manual de finalizar_caminhao()
            // (ver confirmar_caminhao.php).
            $mensagem = "Caminhão <strong>" . htmlspecialchars(titulo_caminhao($caminhao_id)) . "</strong>: " . count($lotes_assinatura) . " nota(s) finalizadas com uma única assinatura.";
            $caminhao = buscar_caminhao($caminhao_id);
            if ($caminhao !== null && $caminhao['status'] === 'pronto') {
                $mensagem .= " Pronto para finalizar o caminhão.";
            }
        } else {
            $mensagem = "Lote <strong>" . htmlspecialchars($lote['nome']) . "</strong> finalizado com sucesso.";
        }
        $_SESSION['sucesso'] = $mensagem;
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
    <title>Assinatura do Líder - Sistema de Validação de Expedição YAB</title>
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
        .resumo-expedicao {
            background-color: #f8f9fa;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }
        .resumo-expedicao dt {
            font-size: 0.8rem;
            text-transform: uppercase;
            color: #6c757d;
            font-weight: bold;
        }
        .resumo-expedicao dd {
            margin-bottom: 10px;
        }
        .assinatura-motorista-img {
            max-width: 100%;
            max-height: 150px;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            background-color: white;
        }
        #canvasAssinatura {
            border: 2px dashed #adb5bd;
            border-radius: 8px;
            width: 100%;
            height: 220px;
            touch-action: none;
            background-color: white;
            cursor: crosshair;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-user-check"></i> Assinatura do Líder</h1>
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

        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-box"></i> Lote <span class="lote-nome"><?php echo htmlspecialchars(titulo_lote($lote)); ?></span>
                <?php if (titulo_lote($lote) !== $lote['nome']): ?>
                <span class="text-muted small">código <?php echo htmlspecialchars($lote['nome']); ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($caminhao_id !== null): ?>
                <div class="alert alert-info py-2 small">
                    <i class="fas fa-truck"></i> Esta assinatura finaliza as <strong><?php echo count($lotes_assinatura); ?> nota(s)</strong> do caminhão:
                    <?php echo htmlspecialchars(implode(', ', array_map('titulo_lote', $lotes_assinatura))); ?>.
                </div>
                <?php endif; ?>
                <div class="resumo-expedicao row">
                    <div class="col-6">
                        <dt>Placa</dt>
                        <dd><?php echo htmlspecialchars($lote['placa']); ?></dd>
                    </div>
                    <div class="col-6">
                        <dt>Motorista</dt>
                        <dd><?php echo htmlspecialchars($lote['motorista']); ?></dd>
                    </div>
                    <div class="col-6">
                        <dt>Data de Expedição</dt>
                        <dd><?php echo htmlspecialchars($lote['data_expedicao']); ?></dd>
                    </div>
                    <div class="col-6">
                        <dt>Volume</dt>
                        <dd><?php echo htmlspecialchars($lote['volume']); ?></dd>
                    </div>
                </div>

                <?php if (!empty($lote['assinatura_imagem'])): ?>
                <div class="mb-4">
                    <label class="form-label fw-bold mb-1">Assinatura do Motorista (já coletada)</label>
                    <div>
                        <img src="<?php echo htmlspecialchars($lote['assinatura_imagem']); ?>" alt="Assinatura do motorista" class="assinatura-motorista-img">
                    </div>
                </div>
                <?php endif; ?>

                <form method="POST" action="" id="formAssinatura">
                    <input type="hidden" name="id" value="<?php echo $lote_id; ?>">
                    <input type="hidden" name="assinatura_imagem" id="assinaturaImagem">

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <label class="form-label fw-bold mb-0">Assinatura do Líder</label>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnLimpar">
                            <i class="fas fa-eraser"></i> Limpar
                        </button>
                    </div>
                    <canvas id="canvasAssinatura"></canvas>
                    <div class="form-text mb-4">Desenhe a assinatura acima com o dedo ou o mouse, confirmando a conferência da carga.</div>

                    <button type="submit" class="btn btn-primary btn-lg w-100" id="btnConfirmarAssinatura">
                        <i class="fas fa-check"></i> Finalizar Lote
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        const canvas = document.getElementById('canvasAssinatura');
        const ctx = canvas.getContext('2d');
        let desenhando = false;
        let temTraco = false;

        function ajustarTamanhoCanvas() {
            const proporcao = window.devicePixelRatio || 1;
            const larguraCss = canvas.clientWidth;
            const alturaCss = canvas.clientHeight;
            canvas.width = larguraCss * proporcao;
            canvas.height = alturaCss * proporcao;
            ctx.scale(proporcao, proporcao);
            ctx.lineWidth = 2.2;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.strokeStyle = '#1b2028';
        }
        ajustarTamanhoCanvas();

        function posicaoRelativa(evento) {
            const retangulo = canvas.getBoundingClientRect();
            const ponto = evento.touches ? evento.touches[0] : evento;
            return {
                x: ponto.clientX - retangulo.left,
                y: ponto.clientY - retangulo.top
            };
        }

        function iniciarTraco(evento) {
            evento.preventDefault();
            desenhando = true;
            const p = posicaoRelativa(evento);
            ctx.beginPath();
            ctx.moveTo(p.x, p.y);
        }

        function desenharTraco(evento) {
            if (!desenhando) return;
            evento.preventDefault();
            const p = posicaoRelativa(evento);
            ctx.lineTo(p.x, p.y);
            ctx.stroke();
            temTraco = true;
        }

        function finalizarTraco() {
            desenhando = false;
        }

        canvas.addEventListener('mousedown', iniciarTraco);
        canvas.addEventListener('mousemove', desenharTraco);
        window.addEventListener('mouseup', finalizarTraco);

        canvas.addEventListener('touchstart', iniciarTraco);
        canvas.addEventListener('touchmove', desenharTraco);
        canvas.addEventListener('touchend', finalizarTraco);

        document.getElementById('btnLimpar').addEventListener('click', function () {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            temTraco = false;
        });

        document.getElementById('formAssinatura').addEventListener('submit', function (e) {
            if (!temTraco) {
                e.preventDefault();
                alert('Desenhe a assinatura antes de confirmar.');
                return;
            }
            document.getElementById('assinaturaImagem').value = canvas.toDataURL('image/png');
        });
    </script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
