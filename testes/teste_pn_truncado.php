<?php
// Teste: PN truncado na bipagem (10 chars) x código completo da nota (com espaço).
// Roda numa CÓPIA do banco (DB_PATH) - não suja ValidacaoPN.db.
//   DB_PATH=/caminho/copia.db php testes/teste_pn_truncado.php
if (!getenv('DB_PATH')) { fwrite(STDERR, "Defina DB_PATH para uma COPIA do banco.\n"); exit(2); }
chdir(__DIR__ . '/..');
require 'auth.php';
$falhas = 0;
function ok($desc, $cond, $extra = '') { global $falhas; echo ($cond ? "  OK   " : "  FALHA ") . $desc . ($cond ? '' : "  $extra") . "\n"; if (!$cond) $falhas++; }
function n($c) { return normalizar_part_number_comparacao($c); }

echo "== Normalização ==\n";
$casos = [
  // [entrada, esperado]
  ['50200T14M0',        '50200T14M010M1'],  // truncado Honda
  ['50200T14 M010M1',   '50200T14M010M1'],  // nota com espaço
  ['50200T14M010M1',    '50200T14M010M1'],  // completo
  ['50200t14m0',        '50200T14M010M1'],  // minúsculo
  ['51350T14M0',        '51350T14M020'],
  ['51360T14M0',        '51360T14M020'],
  ['51360T14 M020',     '51360T14M020'],
  ['502003M6M0',        '502003M6M020M1'],
  ['513503M6M0',        '513503M6M020'],
  ['513603M6M0',        '513603M6M020'],
  ['544015RA0A',        '544015RA0A'],      // Renault 10 chars: intacto
  ['555015RA0D',        '555015RA0D'],
  ['562303068R',        '562303068R'],
  ['550457LF0A',        '550457LF0A'],
  ['55511Y163AY',       '55511Y163AY'],     // Yorozu 11 chars
  ['00T14M010M',        '00T14M010M'],      // lixo (etiqueta sem prefixo) NÃO deve casar
  ['50200T14M',         '50200T14M'],       // < 10 chars: intacto
  ['',                  ''],
  ['50200T14M9',        '50200T14M9'],      // 10 chars que NÃO é prefixo de nada
  ['51350T14M0XXXX',    '51350T14M0XXXX'],  // mais longo que o conhecido e diferente
];
foreach ($casos as [$in, $esp]) { ok("'$in' -> '$esp'", n($in) === $esp, 'obteve ' . n($in)); }

echo "\n== Fluxo completo (nota simulada) ==\n";
$conn = get_auth_conn();
$sufixo = date('His');
$nota = [];
$mk = function ($pn, $qtd) use (&$nota) { $nota[] = ['part_number'=>$pn,'quantidade'=>$qtd,'parts_name'=>'SIM','numero_caixas'=>'','ran_no'=>'','delivery_note_no'=>'SIM'.date('His'),'janela'=>'','dados_nfe'=>[],'cliente'=>'HONDA']; };
$mk('50200T14 M010M1', 3);
$mk('51360T14 M020',   2);
$mk('502003M6 M020M1', 1);
$mk('544015RA0A',      2);  // Renault no mesmo pedido
$r = criar_lote_a_partir_de_itens_esperados($nota, 'teste-pn-truncado', "SIM-$sufixo");
ok('lote criado', is_array($r), is_string($r) ? $r : '');
$lote_id = $r['id']; $lote_nome = $r['nome'];

$ins = $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, usuario, etiqueta_producao, elegivel_lote, data, hora) VALUES (?,?,'LIBERADO','teste-pn-truncado',?,1,date('now'),time('now'))");
$tag = strtoupper(substr(md5(uniqid("", true)), 0, 3));
$criar = function ($pn1, $pn2, $etq) use ($ins, $conn, $tag) { $ins->execute([$pn1,$pn2,$tag.$etq]); return (int)$conn->lastInsertId(); };
// bipagens como o sistema grava hoje (PN truncado em 10 chars)
$h1 = [$criar('50200T14M0','50200T14M0','AAA50200T14M010M1'), $criar('50200T14M0','50200T14M0','BBB50200T14M010M1'), $criar('50200T14M0','50200T14M0','CCC50200T14M010M1')];
$h2 = [$criar('51360T14M0','51360T14M0','B7B51360T14M02060M002343833'), $criar('51360T14M0','51360T14M0','B7B51360T14M02060M002343834')];
$h3 = [$criar('502003M6M0','502003M6M0','B7B502003M6M02060M00000001')];
$r1 = [$criar('544015RA0A','544015RA0A','B81544015RA0A8M10000001'), $criar('544015RA0A','544015RA0A','B81544015RA0A8M10000002')];
$fora = $criar('51350T14M0','51350T14M0','B7B51350T14M02060M002341704'); // PN que NÃO está na nota
$extra_h1 = $criar('50200T14M0','50200T14M0','DDD50200T14M010M1');       // 4ª peça de um item que pede 3

$d = null;
$res = adicionar_bipagens_lote($lote_id, $h1, 'teste-pn-truncado', $d);
ok('vincula 3x 50200T14M0 ao item "50200T14 M010M1"', $res === true, is_string($res) ? $res : '');
$res = adicionar_bipagens_lote($lote_id, [$extra_h1], 'teste-pn-truncado', $d);
ok('4ª peça de 50200T14 M010M1 (pede 3) é BLOQUEADA', is_string($res) && stripos($res, 'maior') !== false, var_export($res, true));
$res = adicionar_bipagens_lote($lote_id, [$fora], 'teste-pn-truncado', $d);
ok('51350T14M0 (fora da nota) é BLOQUEADO', is_string($res) && stripos($res, 'não fazem parte') !== false, var_export($res, true));
$res = adicionar_bipagens_lote($lote_id, $h2, 'teste-pn-truncado', $d);
ok('vincula 2x 51360T14M0 ao item "51360T14 M020"', $res === true, is_string($res) ? $res : '');
ok('lote ainda incompleto (faltam 502003M6 e Renault)', lote_esperado_completo($lote_id) === false);
$res = adicionar_bipagens_lote($lote_id, $h3, 'teste-pn-truncado', $d);
ok('vincula 502003M6M0', $res === true, is_string($res) ? $res : '');
$res = adicionar_bipagens_lote($lote_id, $r1, 'teste-pn-truncado', $d);
ok('vincula Renault 544015RA0A (sem regressão)', $res === true, is_string($res) ? $res : '');
ok('lote COMPLETO', lote_esperado_completo($lote_id) === true);
foreach (progresso_itens_esperados_lote($lote_id) as $p) {
    ok("progresso {$p['part_number']}: {$p['bipado']}/{$p['esperado']}", $p['completo']);
}
ok('saldo 50200T14M0 no lote = 0', saldo_disponivel_pn_no_lote($lote_id, '50200T14M0') === 0, (string)saldo_disponivel_pn_no_lote($lote_id, '50200T14M0'));

echo "\n== Ambiguidade (variante do mesmo PN na mesma base) ==\n";
$conn->prepare("INSERT INTO lote_itens_esperados (lote_id, part_number, quantidade_esperada, criado_em) VALUES (?,?,1,datetime('now'))")->execute([$lote_id, '50200T14 M020M1']);
$tmp = tempnam(sys_get_temp_dir(), 'pn') . '.php';
file_put_contents($tmp, '<?php chdir(' . var_export(getcwd(), true) . '); require "auth.php"; echo normalizar_part_number_comparacao("50200T14M0"), "|", normalizar_part_number_comparacao("50200T14 M010M1"), "|", normalizar_part_number_comparacao("51360T14M0");');
$saida = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp)));
@unlink($tmp);
$p = explode('|', $saida);
ok("com 50200T14M020M1 tambem na base, '50200T14M0' NAO e resolvido (fail-safe)", ($p[0] ?? '') === '50200T14M0', $saida);
ok("os completos continuam corretos", ($p[1] ?? '') === '50200T14M010M1', $saida);
ok("outros PNs nao sao afetados", ($p[2] ?? '') === '51360T14M020', $saida);

echo "\n" . ($falhas ? "FALHAS: $falhas" : "TUDO OK") . "\n";
exit($falhas ? 1 : 0);
