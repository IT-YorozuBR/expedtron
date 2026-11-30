<?php
require_once __DIR__ . '/auth.php';
exigir_admin();

$conn = get_auth_conn();
$erro = null;
$sucesso = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'criar_usuario') {
        $novo_usuario = $_POST['usuario'] ?? '';
        $nova_senha = $_POST['senha'] ?? '';
        $tipo = $_POST['tipo'] ?? 'comum';

        $resultado = criar_usuario($novo_usuario, $nova_senha, $tipo);
        if ($resultado === true) {
            $sucesso = "Usuário \"" . htmlspecialchars($novo_usuario) . "\" criado com sucesso.";
        } else {
            $erro = $resultado;
        }
    } elseif ($action === 'alterar_tipo') {
        $id = (int)($_POST['id'] ?? 0);
        $tipo = $_POST['tipo'] ?? '';

        $stmt = $conn->prepare("SELECT usuario FROM usuarios WHERE id = ?");
        $stmt->execute([$id]);
        $alvo = $stmt->fetchColumn();

        if ($alvo !== false && $alvo === $_SESSION['usuario']) {
            $erro = "Você não pode alterar o próprio perfil.";
        } else {
            $resultado = alterar_tipo_usuario($id, $tipo);
            if ($resultado === true) {
                $sucesso = "Perfil de \"" . htmlspecialchars($alvo) . "\" atualizado com sucesso.";
            } else {
                $erro = $resultado;
            }
        }
    } elseif ($action === 'alterar_senha') {
        $id = (int)($_POST['id'] ?? 0);
        $nova_senha = $_POST['nova_senha'] ?? '';

        $resultado = alterar_senha($id, $nova_senha);
        if ($resultado === true) {
            $sucesso = "Senha alterada com sucesso.";
        } else {
            $erro = $resultado;
        }
    } elseif ($action === 'excluir_usuario') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id === (int)($_SESSION['usuario_id'] ?? -1)) {
            $erro = "Você não pode excluir o próprio usuário.";
        } else {
            $stmt = $conn->prepare("SELECT usuario FROM usuarios WHERE id = ?");
            $stmt->execute([$id]);
            $alvo = $stmt->fetchColumn();
            if ($alvo === $_SESSION['usuario']) {
                $erro = "Você não pode excluir o próprio usuário.";
            } else {
                $stmt = $conn->prepare("DELETE FROM usuarios WHERE id = ?");
                $stmt->execute([$id]);
                $sucesso = "Usuário removido com sucesso.";
            }
        }
    }
}

$usuarios = $conn->query("SELECT id, usuario, tipo, criado_em FROM usuarios ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

function rotulo_tipo_usuario($tipo) {
    switch ($tipo) {
        case 'admin': return ['Admin', 'bg-dark'];
        case 'lider': return ['Líder', 'bg-primary'];
        default: return ['Comum', 'bg-secondary'];
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gerenciar Usuários - Sistema de Validação de Expedição YAB</title>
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
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-users-cog"></i> Gerenciar Usuários</h1>
                <div class="text-muted" style="color:#bdc3c7 !important;">Logado como: <?php echo htmlspecialchars($_SESSION['usuario']); ?> (admin)</div>
            </div>
            <div>
                <a href="clientes_partnumbers.php" class="btn btn-outline-light me-2"><i class="fas fa-tags"></i> Cliente / Part Number</a>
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

        <div class="row">
            <div class="col-md-5">
                <div class="card mb-4">
                    <div class="card-header fw-bold"><i class="fas fa-user-plus"></i> Novo Usuário</div>
                    <div class="card-body">
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="criar_usuario">
                            <div class="mb-3">
                                <label class="form-label fw-bold">Usuário</label>
                                <input type="text" name="usuario" class="form-control" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Senha</label>
                                <input type="password" name="senha" class="form-control" required minlength="6">
                                <div class="form-text">Mínimo 6 caracteres.</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Perfil</label>
                                <select name="tipo" class="form-select">
                                    <option value="comum" selected>Comum - só bipa</option>
                                    <option value="lider">Líder - bipa e vê lotes/dashboard/leituras/logs</option>
                                    <option value="admin">Admin - tudo, incluindo gerenciar usuários</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="fas fa-check"></i> Criar Usuário
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-7">
                <div class="card">
                    <div class="card-header fw-bold"><i class="fas fa-list"></i> Usuários Cadastrados</div>
                    <div class="card-body p-0">
                        <table class="table table-striped mb-0">
                            <thead>
                                <tr>
                                    <th>Usuário</th>
                                    <th>Perfil</th>
                                    <th>Criado em</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($usuarios as $u): ?>
                                <?php [$rotulo_tipo, $classe_tipo] = rotulo_tipo_usuario($u['tipo']); ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($u['usuario']); ?></td>
                                    <td>
                                        <?php if ($u['usuario'] === $_SESSION['usuario']): ?>
                                        <span class="badge <?php echo $classe_tipo; ?>"><?php echo $rotulo_tipo; ?></span>
                                        <?php else: ?>
                                        <form method="POST" action="" class="d-inline-flex gap-1" onsubmit="return confirm('Alterar o perfil de \'<?php echo htmlspecialchars($u['usuario'], ENT_QUOTES); ?>\'?');">
                                            <input type="hidden" name="action" value="alterar_tipo">
                                            <input type="hidden" name="id" value="<?php echo $u['id']; ?>">
                                            <select name="tipo" class="form-select form-select-sm" onchange="this.form.requestSubmit()">
                                                <option value="comum" <?php echo $u['tipo'] === 'comum' ? 'selected' : ''; ?>>Comum</option>
                                                <option value="lider" <?php echo $u['tipo'] === 'lider' ? 'selected' : ''; ?>>Líder</option>
                                                <option value="admin" <?php echo $u['tipo'] === 'admin' ? 'selected' : ''; ?>>Admin</option>
                                            </select>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                    <td><small><?php echo htmlspecialchars($u['criado_em']); ?></small></td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#modalSenha<?php echo $u['id']; ?>" title="Alterar senha">
                                            <i class="fas fa-key"></i>
                                        </button>
                                        <?php if ($u['usuario'] !== $_SESSION['usuario']): ?>
                                        <form method="POST" action="" class="d-inline" onsubmit="return confirm('Excluir o usuário \'<?php echo htmlspecialchars($u['usuario'], ENT_QUOTES); ?>\'?');">
                                            <input type="hidden" name="action" value="excluir_usuario">
                                            <input type="hidden" name="id" value="<?php echo $u['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modais de Alterar Senha -->
    <?php foreach ($usuarios as $u): ?>
    <div class="modal fade" id="modalSenha<?php echo $u['id']; ?>" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="">
                    <input type="hidden" name="action" value="alterar_senha">
                    <input type="hidden" name="id" value="<?php echo $u['id']; ?>">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-key"></i> Alterar Senha - <?php echo htmlspecialchars($u['usuario']); ?></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label fw-bold">Nova Senha</label>
                        <input type="password" name="nova_senha" class="form-control" required minlength="6">
                        <div class="form-text">Mínimo 6 caracteres.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Salvar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
