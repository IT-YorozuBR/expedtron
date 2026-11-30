<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
exigir_lider();

$conn = get_auth_conn();

$busca = trim($_GET['busca'] ?? '');

$where = '';
$params = [];
if ($busca !== '') {
    $where = 'WHERE mensagem LIKE ? OR nivel LIKE ?';
    $like = '%' . $busca . '%';
    $params = [$like, $like];
}

$stmt_total = $conn->prepare("SELECT COUNT(*) FROM logs $where");
$stmt_total->execute($params);
$total_logs = (int)$stmt_total->fetchColumn();

$opcoes_tamanho_pagina = [50, 100, 300, 1000];
$pg = paginacao_calcular($total_logs, $opcoes_tamanho_pagina, 100);

$stmt_logs = $conn->prepare("SELECT * FROM logs $where ORDER BY id DESC LIMIT ? OFFSET ?");
$i = 1;
foreach ($params as $p) {
    $stmt_logs->bindValue($i++, $p);
}
$stmt_logs->bindValue($i++, $pg['tamanho_pagina'], PDO::PARAM_INT);
$stmt_logs->bindValue($i++, $pg['offset'], PDO::PARAM_INT);
$stmt_logs->execute();
$logs = $stmt_logs->fetchAll(PDO::FETCH_ASSOC);

function classe_nivel_log($nivel) {
    switch (strtoupper($nivel)) {
        case 'ERROR': return 'bg-danger';
        case 'WARNING': return 'bg-warning text-dark';
        default: return 'bg-secondary';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visualizar Logs - Sistema de Validação de Expedição YAB</title>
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
        .log-mensagem {
            font-family: 'Consolas', 'Monaco', monospace;
            font-size: 0.85rem;
            white-space: pre-wrap;
            word-break: break-word;
        }
        .log-data {
            font-family: 'Consolas', 'Monaco', monospace;
            font-size: 0.8rem;
            white-space: nowrap;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-file-alt"></i> Visualizar Logs</h1>
                <?php if (usuario_logado()): ?>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
                <?php endif; ?>
            </div>
            <div>
                <a href="Expedicao.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Voltar</a>
                <?php if (usuario_logado()): ?>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="container">
        <div class="card mb-3">
            <div class="card-body">
                <form method="GET" action="" class="d-flex gap-2">
                    <input type="text" name="busca" class="form-control" placeholder="Buscar por nível ou mensagem..." value="<?php echo htmlspecialchars($busca); ?>">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Buscar</button>
                    <?php if ($busca !== ''): ?>
                    <a href="logs.php" class="btn btn-outline-secondary"><i class="fas fa-times"></i> Limpar</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-list"></i> Página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_logs; ?> no total)
            </div>
            <div class="card-body p-0">
                <?php if (empty($logs)): ?>
                <div class="alert alert-info m-3 mb-0 text-center">
                    <i class="fas fa-info-circle"></i> Nenhum log encontrado.
                </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped mb-0">
                        <thead>
                            <tr>
                                <th>Data/Hora</th>
                                <th>Nível</th>
                                <th>Mensagem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="log-data"><?php echo htmlspecialchars($log['data_hora']); ?></td>
                                <td><span class="badge <?php echo classe_nivel_log($log['nivel']); ?>"><?php echo htmlspecialchars($log['nivel']); ?></span></td>
                                <td class="log-mensagem"><?php echo htmlspecialchars($log['mensagem']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
    </div>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
