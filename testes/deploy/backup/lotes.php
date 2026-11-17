<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
require_once __DIR__ . '/parts_yorozu.php';
exigir_lider();

$conn = get_auth_conn();
$erro = null;
$sucesso = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'criar_lote') {
    $ids = $_POST['ids'] ?? [];

    $resultado = criar_lote($ids, usuario_logado());
    if (is_array($resultado)) {
        $sucesso = "Lote <strong>" . htmlspecialchars($resultado['nome']) . "</strong> criado com sucesso (" . count($ids) . " bipagem(ns)), em " . htmlspecialchars($resultado['criado_em']) . ".";
    } else {
        $erro = $resultado;
    }
}

// Só bipagens LIBERADAS entram em lote - as REJEITADAS não representam
// carga expedida e não devem aparecer aqui nem poder ser agrupadas.
$total_livres = (int)$conn->query("SELECT COUNT(*) FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO'")->fetchColumn();

// Com histórico grande, renderizar todas as bipagens livres de uma vez trava
// o navegador (uma checkbox + listener por linha) - paginação real evita isso.
$opcoes_tamanho_pagina = [50, 100, 300, 1000];
$pg = paginacao_calcular($total_livres, $opcoes_tamanho_pagina, 100);

$stmt_livres = $conn->prepare("SELECT * FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO' ORDER BY id DESC LIMIT ? OFFSET ?");
$stmt_livres->bindValue(1, $pg['tamanho_pagina'], PDO::PARAM_INT);
$stmt_livres->bindValue(2, $pg['offset'], PDO::PARAM_INT);
$stmt_livres->execute();
$bipagens_livres = $stmt_livres->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Criação de Lotes - Sistema de Validação de Expedição YAB</title>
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
        .barra-acoes {
            position: sticky;
            top: 0;
            background: white;
            padding: 12px 15px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 15px;
            z-index: 10;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-boxes"></i> Criação de Lotes</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="leituras.php" class="btn btn-outline-light me-2"><i class="fas fa-list-check"></i> Leituras</a>
                <a href="partnumbers_duplos.php" class="btn btn-outline-light me-2"><i class="fas fa-copy"></i> Etiqueta Dupla</a>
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
            <i class="fas fa-check-circle"></i> <?php echo $sucesso; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <form method="POST" action="" id="formCriarLote">
            <input type="hidden" name="action" value="criar_lote">

            <div class="barra-acoes d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="selecionarTodos">
                    <label class="form-check-label fw-bold" for="selecionarTodos">Selecionar Todos (exibidas)</label>
                </div>
                <div>
                    <span class="badge bg-secondary" id="contadorSelecionados">0 selecionada(s)</span>
                    <button type="submit" class="btn btn-primary" id="btnCriarLote" disabled>
                        <i class="fas fa-box-open"></i> Criar Lote
                    </button>
                </div>
            </div>

            <div class="card">
                <div class="card-header fw-bold">
                    <i class="fas fa-list"></i> Bipagens sem Lote — página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_livres; ?> no total)
                </div>
                <div class="card-body p-0">
                    <?php if (empty($bipagens_livres)): ?>
                    <div class="alert alert-info m-3 mb-0 text-center">
                        <i class="fas fa-check-circle"></i> Não há bipagens livres no momento. Todas já estão em algum lote.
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
                                    <th>Resultado</th>
                                    <th>Descrição</th>
                                    <th>Cliente</th>
                                    <th>Data</th>
                                    <th>Hora</th>
                                    <th>Usuário</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bipagens_livres as $b): ?>
                                <?php $identificacao_yorozu = identificar_part_number_yorozu($b['part_number1'], $b['part_number2']); ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" class="form-check-input chk-bipagem" name="ids[]" value="<?php echo (int)$b['id']; ?>">
                                    </td>
                                    <td><?php echo (int)$b['id']; ?></td>
                                    <td>
                                        <span class="badge bg-dark"><?php echo htmlspecialchars($b['part_number1']); ?></span>
                                        <?php if ((int)$b['etiquetas_lidas'] > 1): ?>
                                        <span class="badge bg-info text-dark" title="<?php echo (int)$b['etiquetas_lidas']; ?> etiquetas lidas para esta peça, contadas como 1 bipagem">
                                            <i class="fas fa-copy"></i> x<?php echo (int)$b['etiquetas_lidas']; ?>
                                        </span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($b['part_number2']); ?></span></td>
                                    <td>
                                        <?php if ($b['resultado'] === 'LIBERADO'): ?>
                                        <span class="badge bg-success">LIBERADO</span>
                                        <?php else: ?>
                                        <span class="badge bg-danger">REJEITADO</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($identificacao_yorozu['descricao'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($identificacao_yorozu['cliente'] ?? '-'); ?></td>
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
        </form>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const checkboxTodos = document.getElementById('selecionarTodos');
        const checkboxesBipagens = document.querySelectorAll('.chk-bipagem');
        const contador = document.getElementById('contadorSelecionados');
        const btnCriarLote = document.getElementById('btnCriarLote');

        function atualizarContador() {
            const marcados = document.querySelectorAll('.chk-bipagem:checked').length;
            contador.textContent = marcados + ' selecionada(s)';
            btnCriarLote.disabled = marcados === 0;
        }

        checkboxTodos?.addEventListener('change', function() {
            checkboxesBipagens.forEach(chk => chk.checked = checkboxTodos.checked);
            atualizarContador();
        });

        checkboxesBipagens.forEach(chk => chk.addEventListener('change', atualizarContador));

        document.getElementById('formCriarLote').addEventListener('submit', function(e) {
            const marcados = document.querySelectorAll('.chk-bipagem:checked').length;
            if (marcados === 0) {
                e.preventDefault();
                return;
            }
            if (!confirm('Criar lote com ' + marcados + ' bipagem(ns) selecionada(s)?')) {
                e.preventDefault();
            }
        });
    </script>
</body>
</html>
