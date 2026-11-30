<?php
// Teste de regressão da FILA DA CANCELA (ver FLUXO_FILA_CANCELA.md).
// Roda em uma CÓPIA temporária do banco - nunca toca o ValidacaoPN.db real.
//
//   php testes/teste_fila_cancela.php
//
// Sai com código 1 se alguma regra quebrar.
$raiz = dirname(__DIR__);
$tmp = tempnam(sys_get_temp_dir(), 'fila_') . '.db';
copy($raiz . '/ValidacaoPN.db', $tmp);
putenv('DB_PATH=' . $tmp);
chdir($raiz);
require $raiz . '/auth.php';

$falhas = 0;
function confere($descricao, $condicao) {
    global $falhas;
    echo ($condicao ? '  OK   ' : '  FALHA ') . $descricao . "\n";
    if (!$condicao) { $falhas++; }
}
function como($tipo) { $_SESSION['usuario'] = 'teste'; $_SESSION['tipo'] = $tipo; $_SESSION['is_admin'] = $tipo === 'admin' ? 1 : 0; }

$conn = get_auth_conn();
// Banco limpo de lotes/caminhões (bipagens ficam livres). Chamado a cada perfil.
function zerar() {
    global $conn;
    $conn->exec("UPDATE validacoes SET lote_nome = NULL WHERE lote_nome IS NOT NULL");
    foreach (['lote_itens_esperados', 'lote_dados_nfe', 'lote_movimentacoes', 'lotes', 'caminhao_qr_logs', 'caminhoes'] as $t) {
        $conn->exec("DELETE FROM $t");
    }
}
zerar();
// Garante ids de caminhão acima do corte da regra (insere e apaga: só eleva o contador).
$conn->exec("INSERT INTO caminhoes (id, criado_em, usuario, status) VALUES (" . FILA_QR_PRIMEIRO_CAMINHAO . ", 'x', 'x', 'completo')");
$conn->exec("DELETE FROM caminhoes WHERE id = " . FILA_QR_PRIMEIRO_CAMINHAO);

function nova_carga($nota) {
    global $conn;
    $cam = criar_caminhao('teste', 'NISSAN');
    $lote = criar_lote_a_partir_de_itens_esperados([['part_number' => 'PNFILA', 'quantidade' => 3, 'delivery_note_no' => $nota]], 'teste', "t$nota", $cam);
    return [$cam, $lote['id']];
}
function bipagem_livre() {
    global $conn;
    static $n = 0;
    $conn->exec("INSERT INTO validacoes (part_number1, part_number2, resultado, usuario, data, hora, etiqueta_producao, elegivel_lote) VALUES ('PNFILA','PNFILA','LIBERADO','teste','2026-01-01','00:00:00','ETQ-FILA-" . (++$n) . "-" . uniqid() . "',1)");
    return (int)$conn->lastInsertId();
}

foreach (['lider', 'admin'] as $tipo) {
    echo "\n== Perfil: $tipo\n";
    como($tipo);
    zerar();
    [$camA, $loteA] = nova_carga("A$tipo");
    [$camB, $loteB] = nova_carga("B$tipo");

    confere("carga sem nenhuma bipagem NÃO segura a fila (B livre)", motivo_fila_qr_bloqueada($camB) === null);
    confere("1ª bipagem vincula na carga A", adicionar_bipagens_lote($loteA, [bipagem_livre()], 'teste') === true);
    confere("A em andamento: B é BLOQUEADA", is_string(adicionar_bipagens_lote($loteB, [bipagem_livre()], 'teste')));
    confere("A (dono da fila) continua podendo receber bipagem", adicionar_bipagens_lote($loteA, [bipagem_livre()], 'teste') === true);

    // Impasse: B também em andamento (dado legado) não pode bloquear A.
    $conn->exec("UPDATE validacoes SET lote_nome = (SELECT nome FROM lotes WHERE id = $loteB) WHERE id = " . bipagem_livre());
    confere("mesmo com B legada em andamento, A (menor id) segue liberada", motivo_fila_qr_bloqueada($camA) === null);
    confere("e B continua bloqueada", motivo_fila_qr_bloqueada($camB) !== null);

    // O QR de FECHAR libera a fila.
    $conn->prepare("INSERT INTO caminhao_qr_logs (caminhao_id, acao, ciclo_id, conteudo, usuario, gerado_em, evento) VALUES (?, 'FECHAR', 'c', 'FECHAR c', 'teste', '2026-01-01 00:00:00', 'GERADO')")->execute([$camA]);
    confere("QR de FECHAR gerado em A: B é liberada", motivo_fila_qr_bloqueada($camB) === null);
}

@unlink($tmp);
echo "\n" . ($falhas === 0 ? "TUDO OK\n" : "$falhas FALHA(S)\n");
exit($falhas === 0 ? 0 : 1);
