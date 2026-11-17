<?php
require_once __DIR__ . '/auth.php';

// Já logado? vai direto para o sistema
if (usuario_logado()) {
    header('Location: Expedicao.php');
    exit;
}

$erro = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario = $_POST['usuario'] ?? '';
    $senha = $_POST['senha'] ?? '';

    $dados = autenticar($usuario, $senha);
    if ($dados) {
        session_regenerate_id(true);
        $_SESSION['usuario'] = $dados['usuario'];
        $_SESSION['is_admin'] = (bool)$dados['is_admin'];
        header('Location: Expedicao.php');
        exit;
    }

    $erro = "Usuário ou senha inválidos.";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #2c3e50 0%, #3498db 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .login-card {
            width: 100%;
            max-width: 400px;
            border: none;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.25);
        }
        .login-header {
            text-align: center;
            padding: 30px 20px 10px;
        }
        .login-header i {
            font-size: 3rem;
            color: #3498db;
        }
        .btn-primary {
            background-color: #3498db;
            border: none;
            font-weight: bold;
        }
        .btn-primary:hover {
            background-color: #2980b9;
        }
    </style>
</head>
<body>
    <div class="card login-card">
        <div class="login-header">
            <i class="fas fa-truck-loading"></i>
            <h4 class="mt-2 mb-0">VALIDAÇÃO DE EXPEDIÇÃO YAB</h4>
            <div class="text-muted">Acesso restrito a pessoas credenciadas</div>
        </div>
        <div class="card-body px-4 pb-4">
            <?php if ($erro): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?>
            </div>
            <?php endif; ?>

            <form method="POST" action="">
                <div class="mb-3">
                    <label class="form-label fw-bold">Usuário</label>
                    <input type="text" name="usuario" class="form-control form-control-lg" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Senha</label>
                    <input type="password" name="senha" class="form-control form-control-lg" required>
                </div>
                <button type="submit" class="btn btn-primary btn-lg w-100">
                    <i class="fas fa-sign-in-alt"></i> Entrar
                </button>
            </form>

            <a href="Expedicao.php" class="btn btn-outline-secondary btn-lg w-100 mt-2">
                <i class="fas fa-arrow-left"></i> Voltar para Bipagem
            </a>
        </div>
    </div>
</body>
</html>
