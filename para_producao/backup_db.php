<?php
// Gera uma cópia consistente do ValidacaoPN.db via VACUUM INTO, mesmo com o
// banco aberto pelo Apache (evita copiar o arquivo bruto no meio de uma
// escrita). Usado pelo backup_db.ps1, não é chamado pelo app.
//
// Uso: php backup_db.php <caminho-destino.db>

if ($argc < 2) {
    fwrite(STDERR, "Uso: php backup_db.php <destino.db>\n");
    exit(1);
}

$destino = $argv[1];
$origem = getenv('DB_PATH') ?: (__DIR__ . '/ValidacaoPN.db');

if (!file_exists($origem)) {
    fwrite(STDERR, "Banco de origem não encontrado: $origem\n");
    exit(1);
}

if (file_exists($destino)) {
    unlink($destino);
}

try {
    $pdo = new PDO('sqlite:' . $origem);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $destinoEscapado = str_replace("'", "''", $destino);
    $pdo->exec("VACUUM INTO '$destinoEscapado'");
    echo "OK\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Erro no backup: " . $e->getMessage() . "\n");
    exit(1);
}
