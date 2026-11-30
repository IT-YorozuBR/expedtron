<?php
// Popula o banco com carregamentos de TESTE em todas as situações, respeitando a
// FILA DA CANCELA (FLUXO_FILA_CANCELA.md): só UM carregamento em andamento.
// Usa as funções reais do sistema, repetindo o fluxo na ordem em que aconteceria
// (cada caminhão é concluído e tem o QR de FECHAR gerado antes de o próximo começar).
//
//   php testes/popular_carregamentos.php            # cria
//   php testes/popular_carregamentos.php --limpar   # remove tudo que foi criado
//
// Tudo é marcado com usuario = 'SEED-TESTE' (lotes, caminhões e bipagens) e as notas
// usam números 99xxxx, então a limpeza não encosta em dado real. Respeita DB_PATH.
$raiz = dirname(__DIR__);
chdir($raiz);
require $raiz . '/auth.php';

const SEED = 'SEED-TESTE';
$conn = get_auth_conn();

if (in_array('--limpar', $argv, true)) {
    $ids = $conn->query("SELECT id FROM caminhoes WHERE usuario = '" . SEED . "'")->fetchAll(PDO::FETCH_COLUMN);
    $lotes = $conn->query("SELECT id, nome FROM lotes WHERE usuario = '" . SEED . "'")->fetchAll(PDO::FETCH_ASSOC);
    $conn->beginTransaction();
    foreach ($lotes as $l) {
        foreach (['lote_itens_esperados', 'lote_dados_nfe', 'lote_movimentacoes'] as $t) {
            $conn->prepare("DELETE FROM $t WHERE lote_id = ?")->execute([$l['id']]);
        }
    }
    $conn->exec("DELETE FROM validacoes WHERE usuario = '" . SEED . "'");
    $conn->exec("DELETE FROM lotes WHERE usuario = '" . SEED . "'");
    foreach ($ids as $id) {
        $conn->prepare("DELETE FROM caminhao_qr_logs WHERE caminhao_id = ?")->execute([$id]);
    }
    $conn->exec("DELETE FROM caminhoes WHERE usuario = '" . SEED . "'");
    $conn->commit();
    echo "Removidos: " . count($ids) . " carregamento(s), " . count($lotes) . " nota(s).\n";
    exit(0);
}

if ($conn->query("SELECT COUNT(*) FROM caminhoes WHERE usuario = '" . SEED . "'")->fetchColumn() > 0) {
    fwrite(STDERR, "Já existem carregamentos de teste. Rode com --limpar antes.\n");
    exit(1);
}

// Quem executa as ações (as funções checam o perfil na sessão).
$_SESSION['usuario'] = SEED;
$_SESSION['tipo'] = 'admin';
$_SESSION['is_admin'] = 1;

// A regra da fila só vale de FILA_QR_PRIMEIRO_CAMINHAO em diante: eleva o contador de ids.
$conn->exec("INSERT INTO caminhoes (id, criado_em, usuario, status) VALUES (" . (FILA_QR_PRIMEIRO_CAMINHAO - 1) . ", 'x', 'x', 'completo')");
$conn->exec("DELETE FROM caminhoes WHERE id = " . (FILA_QR_PRIMEIRO_CAMINHAO - 1));

$PNS = [
    'RENAULT' => ['552452903R', '552450959R', '554B41657R', '544015251R', '548626112R'],
    'NISSAN'  => ['544017LR0A', '545007LR0A', '555017LR0A', '552867LR0B', '545247LR0A'],
    'HONDA'   => ['50200T14M010M1', '51350T14M020', '51360T14M020', '502003M6M020M1'],
];
$MOTORISTAS = ['Carlos Almeida', 'João Pereira', 'Marcos Souza', 'Rafael Lima', 'Paulo Ribeiro'];

$nota_seq = 990000;
$etq_seq = 0;

// Cria o caminhão com suas notas. $notas = lista de quantidades de PNs por nota.
function criar_carga($cliente, $qtd_notas, $janela) {
    global $PNS, $nota_seq;
    $cam = criar_caminhao(SEED, $cliente);
    $lotes = [];
    for ($n = 0; $n < $qtd_notas; $n++) {
        $nota = (string)(++$nota_seq);
        $pool = $PNS[$cliente];
        $itens = [];
        $qtd_pns = 1 + (($nota_seq + $n) % 3);            // 1 a 3 part numbers por nota
        for ($k = 0; $k < $qtd_pns; $k++) {
            $itens[] = [
                'part_number' => $pool[($nota_seq + $k) % count($pool)],
                'quantidade' => 1 + (($nota_seq + $k) % 4), // 1 a 4 peças
                'delivery_note_no' => $nota,
            ];
        }
        // part numbers repetidos na mesma nota: soma, para não duplicar linha
        $uni = [];
        foreach ($itens as $it) {
            if (isset($uni[$it['part_number']])) { $uni[$it['part_number']]['quantidade'] += $it['quantidade']; }
            else { $uni[$it['part_number']] = $it; }
        }
        $itens = array_values($uni);
        $pn_txt = implode(', ', array_column($itens, 'part_number'));
        $r = criar_lote_a_partir_de_itens_esperados($itens, SEED, "NF-e $nota · $pn_txt", $cam, [
            'janela_numero' => (string)(1 + $n), 'janela_data' => $janela, 'cliente' => $cliente,
            'destinatario' => $cliente === 'HONDA' ? 'HONDA AUTOMOVEIS' : ($cliente === 'NISSAN' ? 'NISSAN DO BRASIL' : 'RENAULT DO BRASIL'),
        ]);
        if (!is_array($r)) { fwrite(STDERR, "Falha ao criar nota $nota: $r\n"); exit(1); }
        $lotes[] = ['id' => $r['id'], 'itens' => $itens, 'nota' => $nota];
    }
    return [$cam, $lotes];
}

// Insere bipagens LIBERADAS livres e vincula ao lote pelo caminho oficial (que aplica a fila).
function bipar($lote, $fracao = 1.0) {
    global $conn, $etq_seq;
    $ids = [];
    foreach ($lote['itens'] as $it) {
        $qtd = (int)ceil($it['quantidade'] * $fracao);
        if ($fracao < 1.0) { $qtd = min($qtd, max(0, $it['quantidade'] - 1)); } // parcial: sempre falta alguma
        for ($i = 0; $i < $qtd; $i++) {
            $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, usuario, data, hora, etiqueta_producao, elegivel_lote)
                            VALUES (?, ?, 'LIBERADO', ?, ?, ?, ?, 1)")
                 ->execute([$it['part_number'], $it['part_number'], SEED, date('Y-m-d'), date('H:i:s'), 'SEED-ETQ-' . (++$etq_seq) . '-' . uniqid()]);
            $ids[] = (int)$conn->lastInsertId();
        }
    }
    if (empty($ids)) { return; }
    $r = adicionar_bipagens_lote($lote['id'], $ids, SEED);
    if ($r !== true) { fwrite(STDERR, "Falha ao vincular bipagens (nota {$lote['nota']}): $r\n"); exit(1); }
}

function ok($r, $o) { if ($r !== true && !is_array($r)) { fwrite(STDERR, "Falha em $o: " . json_encode($r) . "\n"); exit(1); } }

// Leva um caminhão do início ao fim: bipa tudo, confirma, assina (motorista e líder),
// finaliza, e gera os QRs de ABRIR e FECHAR (o FECHAR solta a fila).
function concluir_carga($cam, $lotes, $placa, $motorista, $data) {
    foreach ($lotes as $l) { bipar($l); }
    $volumes = [];
    foreach ($lotes as $l) { $volumes[$l['id']] = (string)array_sum(array_column($l['itens'], 'quantidade')); }
    ok(confirmar_dados_caminhao($cam, SEED, $placa, $motorista, $data, $volumes), 'confirmar');
    $img = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    ok(assinar_caminhao($cam, SEED, $img), 'assinar motorista');
    ok(assinar_caminhao_lider($cam, SEED, $img), 'assinar líder');
    ok(finalizar_caminhao($cam, SEED), 'finalizar');
    ok(gerar_qr_cancela($cam, 'ABRIR', SEED), 'QR abrir');
    ok(gerar_qr_cancela($cam, 'FECHAR', SEED), 'QR fechar');
}

$hoje = date('d/m');
$resumo = [];

// 1-5: carregamentos concluídos (o último fica com o QR de FECHAR ainda "vivo";
// os anteriores têm o ciclo encerrado automaticamente quando o seguinte inicia).
$concluidos = [
    ['RENAULT', 2, 'ABC1D23'], ['NISSAN', 3, 'DEF4G56'], ['HONDA', 2, 'GHI7J89'],
    ['RENAULT', 3, 'JKL0M12'], ['NISSAN', 2, 'MNO3P45'],
];
foreach ($concluidos as $i => [$cliente, $qtd, $placa]) {
    [$cam, $lotes] = criar_carga($cliente, $qtd, $hoje);
    concluir_carga($cam, $lotes, $placa, $MOTORISTAS[$i % count($MOTORISTAS)], date('Y-m-d'));
    $resumo[] = "#$cam $cliente $qtd nota(s) - completo";
}

// 6: o ÚNICO em andamento: nota 1 completa, nota 2 parcial, nota 3 ainda sem bipagem.
[$cam, $lotes] = criar_carga('RENAULT', 3, $hoje);
bipar($lotes[0]);
bipar($lotes[1], 0.5);
$resumo[] = "#$cam RENAULT 3 nota(s) - EM ANDAMENTO (segura a fila)";

// 7-9: aguardando (criados, sem nenhuma bipagem - não seguram a fila).
foreach ([['NISSAN', 2], ['HONDA', 1], ['RENAULT', 2]] as [$cliente, $qtd]) {
    [$cam, $lotes] = criar_carga($cliente, $qtd, $hoje);
    $resumo[] = "#$cam $cliente $qtd nota(s) - aguardando";
}

echo implode("\n", $resumo) . "\n";
$pend = caminhao_com_qr_pendente(0);
echo "Segurando a fila agora: " . ($pend ? "#{$pend['id']} ({$pend['qr']})" : 'ninguém') . "\n";
