<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
exigir_lider();

$conn = get_auth_conn();

$aviso = $_SESSION['aviso'] ?? null;
$sucesso = $_SESSION['sucesso'] ?? null;
unset($_SESSION['aviso'], $_SESSION['sucesso']);

$total_lotes = (int)$conn->query("SELECT COUNT(*) FROM lotes")->fetchColumn();

$opcoes_tamanho_pagina = [10, 20, 50, 100];
$pg = paginacao_calcular($total_lotes, $opcoes_tamanho_pagina, 20);

// Só bipagens LIBERADAS entram em lote (ver criar_lote() em auth.php), então
// basta contar o total - não há "liberados/rejeitados" para distinguir aqui.
$stmt_lotes = $conn->prepare("
    SELECT l.*,
           COUNT(v.id) AS total
    FROM lotes l
    LEFT JOIN validacoes v ON v.lote_nome = l.nome
    GROUP BY l.id
    ORDER BY l.id DESC
    LIMIT ? OFFSET ?
");
$stmt_lotes->bindValue(1, $pg['tamanho_pagina'], PDO::PARAM_INT);
$stmt_lotes->bindValue(2, $pg['offset'], PDO::PARAM_INT);
$stmt_lotes->execute();
$lotes = $stmt_lotes->fetchAll(PDO::FETCH_ASSOC);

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

$total_bipagens_livres = (int)$conn->query("SELECT COUNT(*) FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO'")->fetchColumn();

function rotulo_status_lote($status) {
    switch ($status) {
        case 'aguardando_assinatura': return ['Aguardando Assinatura', 'bg-primary'];
        case 'assinado': return ['Assinado', 'bg-success'];
        default: return ['Criado', 'bg-secondary'];
    }
}

function rotulo_acao_movimentacao($acao) {
    switch ($acao) {
        case 'confirmado': return ['Dados de expedição confirmados', 'bg-primary'];
        case 'assinado': return ['Assinado pelo motorista', 'bg-success'];
        default: return ['Lote criado', 'bg-secondary'];
    }
}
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

        <?php if ($total_lotes === 0): ?>
        <div class="alert alert-light text-center py-5">
            <i class="fas fa-boxes fa-4x text-muted mb-3"></i>
            <h4 class="text-muted">Nenhum lote criado ainda</h4>
            <p class="text-muted">Acesse "Criar Lote" para agrupar as bipagens livres.</p>
        </div>
        <?php else: ?>

        <div class="d-flex justify-content-between align-items-center">
            <div class="text-muted small">Página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_lotes; ?> lote(s) no total)</div>
        </div>
        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <?php foreach ($lotes as $lote): ?>
        <?php list($rotulo_status, $classe_status) = rotulo_status_lote($lote['status']); ?>
        <div class="card lote-card status-<?php echo htmlspecialchars($lote['status']); ?>">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-md-3">
                        <div class="lote-nome"><i class="fas fa-box"></i> <?php echo htmlspecialchars($lote['nome']); ?></div>
                        <span class="badge <?php echo $classe_status; ?> mt-1"><?php echo $rotulo_status; ?></span>
                        <div class="text-muted mt-1">
                            <small>
                                Criado em <?php echo htmlspecialchars($lote['criado_em']); ?><br>
                                Por: <?php echo htmlspecialchars($lote['usuario']); ?>
                            </small>
                        </div>
                    </div>
                    <div class="col-md-2 stat-mini">
                        <div class="valor text-success"><?php echo (int)$lote['total']; ?></div>
                        <small class="text-muted">Bipagens</small>
                    </div>
                    <div class="col-md-2 stat-mini">
                        <div class="valor" style="font-size: 1.1rem;"><?php echo $lote['data_expedicao'] !== null ? htmlspecialchars($lote['data_expedicao']) : '-'; ?></div>
                        <small class="text-muted">Expedição</small>
                    </div>
                    <div class="col-md-2 stat-mini">
                        <div class="valor" style="font-size: 1.1rem;"><?php echo $lote['volume'] !== null ? htmlspecialchars($lote['volume']) : '-'; ?></div>
                        <small class="text-muted">Volume</small>
                    </div>
                    <div class="col-md-3 text-end">
                        <?php if ($lote['status'] === 'criado'): ?>
                        <a href="confirmar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-primary mb-1">
                            <i class="fas fa-clipboard-check"></i> Confirmar Dados
                        </a><br>
                        <?php elseif ($lote['status'] === 'aguardando_assinatura'): ?>
                        <a href="assinar_lote.php?id=<?php echo $lote['id']; ?>" class="btn btn-sm btn-warning mb-1">
                            <i class="fas fa-signature"></i> Coletar Assinatura
                        </a><br>
                        <?php endif; ?>
                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalLote<?php echo $lote['id']; ?>">
                            <i class="fas fa-eye"></i> Ver Detalhes
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="modalLote<?php echo $lote['id']; ?>" tabindex="-1">
            <div class="modal-dialog modal-xl">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-box"></i> Lote <?php echo htmlspecialchars($lote['nome']); ?>
                            <span class="badge <?php echo $classe_status; ?>"><?php echo $rotulo_status; ?></span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">

                        <?php if ($lote['status'] !== 'criado'): ?>
                        <div class="dados-expedicao row">
                            <div class="col-md-3">
                                <dt>Placa</dt>
                                <dd><?php echo htmlspecialchars($lote['placa']); ?></dd>
                            </div>
                            <div class="col-md-3">
                                <dt>Motorista</dt>
                                <dd><?php echo htmlspecialchars($lote['motorista']); ?></dd>
                            </div>
                            <div class="col-md-3">
                                <dt>Data de Expedição</dt>
                                <dd><?php echo htmlspecialchars($lote['data_expedicao']); ?></dd>
                            </div>
                            <div class="col-md-3">
                                <dt>Volume</dt>
                                <dd><?php echo htmlspecialchars($lote['volume']); ?></dd>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="row mb-3">
                            <?php if ($lote['status'] === 'assinado'): ?>
                            <div class="col-md-4">
                                <dt class="text-uppercase text-muted" style="font-size:0.75rem;">Assinatura de <?php echo htmlspecialchars($lote['assinatura_nome']); ?></dt>
                                <img src="<?php echo htmlspecialchars($lote['assinatura_imagem']); ?>" class="assinatura-preview" alt="Assinatura do motorista">
                            </div>
                            <?php endif; ?>
                            <div class="col-md-<?php echo $lote['status'] === 'assinado' ? '8' : '12'; ?>">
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

                        <div class="table-responsive">
                            <table class="table table-striped table-sm">
                                <thead>
                                    <tr>
                                        <th>ID</th>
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
                                    <tr>
                                        <td><?php echo (int)$item['id']; ?></td>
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
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
