<?php
// Preenchimento automático das bipagens de TODOS os lotes de um caminhão.
// Para cada nota (lote) do caminhão, procura entre as bipagens livres
// (LIBERADO, elegivel_lote = 1, sem lote) as MAIS RECENTES que casam com os
// part numbers que ainda faltam (direto ou pela equivalência Renault<->Yorozu)
// e mostra o resultado para o líder conferir. Nada é gravado antes do
// "Confirmar" - a gravação de verdade passa por adicionar_bipagens_lote().
// Uma mesma bipagem nunca é sugerida para dois lotes.
//
// Tela com duas visões dos MESMOS dados ("Por part number" e "Por NF-e"). Só a
// visão por part number tem os <input name="ids[lote][]"> que vão no POST; os
// checkboxes da visão por NF-e são espelhos (sem name) mantidos em sincronia
// por JavaScript - assim o POST continua idêntico ao da tela anterior.
//
// A confirmação é tudo-ou-nada (uma transação): se qualquer NF der erro, nada
// é gravado. Bipagem tomada por outro usuário no meio do caminho NÃO é erro -
// é contada (rowCount real do UPDATE) e mostrada na tela de resultado.
require_once __DIR__ . '/auth.php';
exigir_lider();

$caminhao_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$caminhao = $caminhao_id > 0 ? buscar_caminhao($caminhao_id) : null;
if ($caminhao === null) {
    $_SESSION['aviso'] = "Caminhão não encontrado.";
    header('Location: dashboard.php');
    exit;
}
if ($caminhao['status'] !== 'aberto' || !empty($caminhao['placa'])) {
    $_SESSION['aviso'] = "Este caminhão já teve os dados confirmados (ou está pronto/finalizado) e não aceita preenchimento automático.";
    header('Location: dashboard.php');
    exit;
}

$lotes_do_caminhao = listar_lotes_do_caminhao($caminhao_id);

// Regra da fila da cancela: vale para o caminhão inteiro (null = liberado).
// Antes era um redirecionamento; agora a prévia abre e cada NF-e aparece
// bloqueada com o motivo.
$motivo_fila = motivo_fila_qr_bloqueada($caminhao_id);

// ---------------------------------------------------------------- helpers

// "Ver leituras": a página só carrega as primeiras leituras livres de cada
// part number/NF-e; o resto vem sob demanda (botão "Ver mais" -> ?acao=extras),
// para não montar centenas de linhas por grupo no HTML.
const PC_EXTRAS_INICIAL = 10;
const PC_EXTRAS_PASSO = 20;

function pc_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }

function pc_plural($n, $um, $varios) { return $n . ' ' . ($n === 1 ? $um : $varios); }

// Motivo pelo qual uma NF-e não pode receber bipagens agora (null = pode).
function pc_motivo_bloqueio($lote, $motivo_fila) {
    if ($motivo_fila !== null) { return $motivo_fila; }
    if (($lote['status'] ?? '') === 'finalizado' && !usuario_e_admin()) {
        return 'Lote já finalizado - não pode mais ser alterado.';
    }
    return null;
}

function pc_rotulo_nf($lote) {
    $nota = trim((string)($lote['numero_nota'] ?? ''));
    return $nota !== '' ? 'NF-e ' . $nota : titulo_lote($lote);
}

// Só o número, para os chips (cai para o id do lote se não houver nota).
function pc_numero_nf($lote) {
    $nota = trim((string)($lote['numero_nota'] ?? ''));
    return $nota !== '' ? $nota : '#' . (int)$lote['id'];
}

// Quantas peças ainda faltam num lote (a partir do que já está gravado).
function pc_falta_lote($lote_id) {
    $total = 0;
    foreach (progresso_itens_esperados_lote($lote_id) as $it) {
        $total += max(0, (int)$it['esperado'] - (int)$it['bipado']);
    }
    return $total;
}

// Monta a sugestão: [lote_id => ['lote' => ..., 'bloqueio' => motivo|null, 'pns' => [pn => ['falta' => n, 'bipagens' => [...], 'extras' => [...]]]]]
// 'pns' traz TODOS os part numbers pedidos na nota, inclusive os que já estão
// 100% bipados (falta = 0, bipagens = []) - só para a listagem dar contexto
// completo; a seleção de bipagens em si (o que entra em $usados/$escolhidas)
// continua olhando exclusivamente para quem tem falta > 0, sem mudança de regra.
// $bloqueios: [lote_id => motivo] - NF-e que não pode receber nada; ela não
// consome bipagens (as demais seguem a mesma ordem gulosa de sempre).
function plano_preenchimento_caminhao(array $lotes, array $bloqueios = []) {
    $conn = get_auth_conn();
    $livres = $conn->query("SELECT * FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1")->fetchAll(PDO::FETCH_ASSOC);
    $mapa_eq = carregar_mapa_equivalencia();

    $por_norm = [];
    foreach ($livres as $b) {
        foreach (array_unique([normalizar_part_number_comparacao($b['part_number1']), normalizar_part_number_comparacao($b['part_number2'])]) as $n) {
            if ($n !== '') { $por_norm[$n][] = $b; }
        }
    }

    $usados = [];
    $plano = [];
    foreach ($lotes as $lote) {
        $bloqueio = $bloqueios[$lote['id']] ?? null;
        $falta = [];
        foreach (progresso_itens_esperados_lote($lote['id']) as $it) {
            $falta[$it['part_number']] = ($falta[$it['part_number']] ?? 0) + max(0, $it['esperado'] - $it['bipado']);
        }
        $pns = [];
        foreach ($falta as $pn => $qtd) {
            if ($qtd <= 0 || $bloqueio !== null) {
                $pns[$pn] = ['falta' => max(0, $qtd), 'bipagens' => []];
                continue;
            }
            $n = normalizar_part_number_comparacao($pn);
            $chaves = [$n];
            if (isset($mapa_eq[$n])) { $chaves[] = $mapa_eq[$n]; }
            $candidatas = [];
            foreach ($chaves as $ch) {
                foreach ($por_norm[$ch] ?? [] as $b) {
                    if (!isset($usados[$b['id']])) { $candidatas[(int)$b['id']] = $b; }
                }
            }
            // mais recentes primeiro
            uasort($candidatas, function ($a, $b) {
                return strcmp($b['data'] . $b['hora'] . sprintf('%012d', $b['id']), $a['data'] . $a['hora'] . sprintf('%012d', $a['id']));
            });
            $escolhidas = array_slice($candidatas, 0, $qtd, true);
            foreach ($escolhidas as $id => $_) { $usados[$id] = true; }
            $pns[$pn] = ['falta' => $qtd, 'bipagens' => array_values($escolhidas)];
        }
        $plano[$lote['id']] = ['lote' => $lote, 'bloqueio' => $bloqueio, 'pns' => $pns];
    }

    // Segunda passada, só depois de $usados fechado: para cada PN com falta,
    // monta a lista de leituras livres que NÃO entraram no preenchimento
    // automático ('extras') - é o que o botão "Ver leituras" exibe,
    // para o líder trocar uma sugestão por outra. Não mexe em $usados nem em
    // 'bipagens' - a seleção automática já está decidida acima.
    foreach ($plano as $lote_id => &$p) {
        foreach ($p['pns'] as $pn => &$d) {
            $d['extras'] = [];
            if ($d['falta'] <= 0 || $p['bloqueio'] !== null) { continue; }

            $n = normalizar_part_number_comparacao($pn);
            $chaves = [$n];
            if (isset($mapa_eq[$n])) { $chaves[] = $mapa_eq[$n]; }
            $ids_escolhidas = array_flip(array_column($d['bipagens'], 'id'));

            $extras = [];
            foreach ($chaves as $ch) {
                foreach ($por_norm[$ch] ?? [] as $b) {
                    $id = (int)$b['id'];
                    if (isset($ids_escolhidas[$id]) || isset($extras[$id])) { continue; }
                    $extras[$id] = $b;
                }
            }
            uasort($extras, function ($a, $b) {
                return strcmp($b['data'] . $b['hora'] . sprintf('%012d', $b['id']), $a['data'] . $a['hora'] . sprintf('%012d', $a['id']));
            });
            foreach ($extras as $id => $b) {
                // Já reservada pelo preenchimento automático de OUTRO part
                // number (mesmo código casando em duas notas, por exemplo) -
                // mostrada mas travada, pra não vincular a mesma bipagem duas
                // vezes.
                $b['_reservada'] = isset($usados[$id]);
                $d['extras'][] = $b;
            }
        }
        unset($d);
    }
    unset($p);

    return $plano;
}

// "2026-09-21" -> "21/09/2026"; cai para o valor cru se vier fora do formato.
function pc_fmt_data($data) {
    $ts = strtotime(trim((string)$data));
    return $ts === false ? trim((string)$data) : date('d/m/Y', $ts);
}

// O título do lote é "{N} janela {DD/MM} · {part numbers}" (ou "NF-e {num} ·
// ...", quando o XML não trouxe a janela) - ver upload_xml.php. Aqui só nos
// interessa o pedaço da janela, para exibir junto do número da nota.
function preencher_janela_lote($lote) {
    $prefixo = strstr((string)($lote['titulo'] ?? ''), ' · ', true);
    if ($prefixo === false) { $prefixo = (string)($lote['titulo'] ?? ''); }
    if (preg_match('/\d+\s+janela\s+(\d{1,2}\/\d{1,2})/i', $prefixo, $m)) {
        return 'Janela ' . $m[1];
    }
    return '';
}

// Frase de estado do cabeçalho (mesma regra do JavaScript, em recalcularTudo).
function pc_frase_estado($vai, $falta_total, $w) {
    if ($vai === 0) {
        return 'Nenhuma peça será preenchida. ' . ($w === 1 ? '1 continuará faltando.' : $w . ' continuarão faltando.');
    }
    if ($w === 0) { return 'Todas as peças que faltam serão preenchidas.'; }
    return $vai . ' de ' . $falta_total . ' peças ' . ($vai === 1 ? 'será preenchida' : 'serão preenchidas') . '. '
        . ($w === 1 ? '1 continuará faltando.' : $w . ' continuarão faltando.');
}

// Classe + texto de um chip "NF vai/falta".
function pc_chip($numero, $vai, $falta, $bloqueado) {
    if ($bloqueado) { return ['bg-secondary', '<i class="fas fa-lock"></i> ' . pc_h($numero) . ' 0/' . $falta]; }
    $completo = $vai >= $falta;
    $classe = $completo ? 'bg-success' : ($vai === 0 ? 'bg-danger' : 'bg-warning text-dark');
    return [$classe, pc_h($numero) . ' ' . ($completo ? '✓' : '') . $vai . '/' . $falta];
}

// Uma linha de bipagem. $vista 'pn' = input real (name=ids[lote][]); 'nf' =
// espelho sem name. Todas as linhas têm data-* para o JavaScript sincronizar.
function pc_linha_bipagem($lote_id, $pn_slug, $b, $marcada, $reservada, $vista) {
    $id = (int)$b['id'];
    ?>
    <div class="bip-row bip-grid<?php echo $reservada ? ' bip-indisponivel' : ''; ?><?php echo (!$marcada && !$reservada) ? ' bip-desmarcada' : ''; ?>">
        <div>
            <input type="checkbox" class="form-check-input chk-usar-bipagem"
                   data-vista="<?php echo $vista; ?>" data-lote="<?php echo (int)$lote_id; ?>" data-pn="<?php echo $pn_slug; ?>" data-id="<?php echo $id; ?>"
                   data-reservada="<?php echo $reservada ? '1' : '0'; ?>"
                   value="<?php echo $id; ?>"
                   <?php echo $vista === 'pn' ? 'name="ids[' . (int)$lote_id . '][]"' : ''; ?>
                   aria-label="Usar bipagem <?php echo $id; ?><?php echo $reservada ? ' (já reservada para outro part number)' : ''; ?>"
                   <?php echo $reservada ? 'title="Já vinculada ao preenchimento automático de outro part number" disabled' : ''; ?>
                   <?php echo $marcada ? 'checked' : ''; ?>>
        </div>
        <div class="bip-riscavel"><?php echo $id; ?></div>
        <div class="bip-riscavel bip-pn-exp" title="<?php echo pc_h($b['part_number2']); ?>"><?php echo pc_h($b['part_number2']); ?></div>
        <div class="bip-riscavel bip-data-hora"><?php echo pc_h(pc_fmt_data($b['data'])); ?></div>
        <div class="bip-riscavel bip-data-hora"><?php echo pc_h(substr(trim((string)$b['hora']), 0, 8)); ?></div>
        <div class="bip-riscavel"><?php echo pc_h($b['usuario']); ?></div>
    </div>
    <?php
}

// Cabeçalho + linhas (sugeridas primeiro, depois as outras leituras livres).
function pc_lista_bipagens($lote_id, $pn_slug, array $d, $vista) {
    ?>
    <div class="bip-grid text-muted small text-uppercase mb-1">
        <div>Usar</div><div>#</div><div>PN expedição</div><div>Data</div><div>Hora</div><div>Usuário</div>
    </div>
    <?php
    foreach ($d['bipagens'] as $b) { pc_linha_bipagem($lote_id, $pn_slug, $b, true, false, $vista); }
    ?>
    <div class="bip-extras" data-lote="<?php echo (int)$lote_id; ?>" data-pn="<?php echo $pn_slug; ?>" data-vista="<?php echo $vista; ?>">
        <?php
        foreach ($d['extras'] as $b) {
            $reservada = !empty($b['_reservada']);
            pc_linha_bipagem($lote_id, $pn_slug, $b, false, $reservada, $vista);
        }
        ?>
    </div>
    <?php
    $restantes = (int)($d['extras_total'] ?? count($d['extras'])) - count($d['extras']);
    if ($restantes > 0):
    ?>
    <button type="button" class="btn btn-outline-secondary btn-sm w-100 mt-1 btn-ver-mais"
            data-lote="<?php echo (int)$lote_id; ?>" data-pn="<?php echo $pn_slug; ?>" data-vista="<?php echo $vista; ?>"
            data-total="<?php echo (int)($d['extras_total'] ?? count($d['extras'])); ?>">
        <i class="fas fa-chevron-down"></i> Ver mais (<?php echo $restantes; ?> restante<?php echo $restantes === 1 ? '' : 's'; ?>)
    </button>
    <?php
    endif;
}

// ------------------------------------- "Ver mais" (JSON, sob demanda)
// Devolve a próxima fatia das OUTRAS leituras livres de um part number numa
// NF-e (as que não foram sugeridas). Recalcula o plano para manter a mesma
// ordem e as mesmas reservas da página; só a fatia pedida volta no JSON.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['acao'] ?? '') === 'extras') {
    header('Content-Type: application/json; charset=utf-8');
    $lote_req = (int)($_GET['lote'] ?? 0);
    $slug_req = (string)($_GET['pn'] ?? '');
    $offset_req = max(0, (int)($_GET['offset'] ?? 0));

    $bloqueios_x = [];
    foreach ($lotes_do_caminhao as $lote_x) {
        $m = pc_motivo_bloqueio($lote_x, $motivo_fila);
        if ($m !== null) { $bloqueios_x[$lote_x['id']] = $m; }
    }
    $plano_x = plano_preenchimento_caminhao($lotes_do_caminhao, $bloqueios_x);
    $alvo = null;
    if (isset($plano_x[$lote_req])) {
        foreach ($plano_x[$lote_req]['pns'] as $pn_x => $d_x) {
            if (md5($pn_x) === $slug_req) { $alvo = $d_x; break; }
        }
    }
    if ($alvo === null || $alvo['falta'] <= 0) {
        http_response_code(404);
        echo json_encode(['erro' => 'Grupo não encontrado.']);
        exit;
    }
    $fatia = array_slice($alvo['extras'], $offset_req, PC_EXTRAS_PASSO);
    $linhas_json = [];
    foreach ($fatia as $b) {
        $linhas_json[] = [
            'id' => (int)$b['id'],
            'pn2' => (string)$b['part_number2'],
            'data' => pc_fmt_data($b['data']),
            'hora' => substr(trim((string)$b['hora']), 0, 8),
            'usuario' => (string)$b['usuario'],
            'reservada' => !empty($b['_reservada']),
        ];
    }
    echo json_encode(['rows' => $linhas_json, 'total' => count($alvo['extras']), 'proximo' => $offset_req + count($fatia)], JSON_UNESCAPED_UNICODE);
    exit;
}

// ----------------------------------------------------- confirmar (POST)

$aviso_pagina = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirmar') {
    $ids_por_lote = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
    $lotes_validos = array_column($lotes_do_caminhao, null, 'id');
    $conn = get_auth_conn();
    $linhas_resultado = [];
    $erro = null;

    $conn->beginTransaction();
    try {
        foreach ($ids_por_lote as $lote_id => $ids) {
            $lote_id = (int)$lote_id;
            if (!isset($lotes_validos[$lote_id]) || !is_array($ids)) { continue; }
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($i) { return $i > 0; })));
            if (empty($ids)) { continue; }

            $lote = $lotes_validos[$lote_id];
            $rotulo = pc_rotulo_nf($lote);
            $motivo = pc_motivo_bloqueio($lote, $motivo_fila);
            if ($motivo !== null) { $erro = "$rotulo: $motivo"; break; }

            $detalhe = null;
            $r = adicionar_bipagens_lote($lote_id, $ids, usuario_logado(), $detalhe);
            // "Nenhuma estava disponível" = todas tomadas por outro usuário:
            // não é erro, entra no resultado com 0 gravadas.
            if ($r !== true && empty($detalhe['indisponivel'])) { $erro = "$rotulo: $r"; break; }

            $linhas_resultado[$lote_id] = ['enviadas' => count($ids), 'gravadas' => (int)$detalhe['gravadas']];
        }
        if ($erro !== null) { $conn->rollBack(); } else { $conn->commit(); }
    } catch (Throwable $e) {
        if ($conn->inTransaction()) { $conn->rollBack(); }
        $erro = 'Erro ao gravar o preenchimento. Tente novamente.';
        error_log('preencher_caminhao: ' . $e->getMessage());
    }

    if ($erro !== null) {
        $aviso_pagina = "Nada foi gravado. $erro";
    } elseif (empty($linhas_resultado)) {
        $aviso_pagina = "Nada foi preenchido: nenhuma bipagem selecionada.";
    } else {
        $total_gravadas = array_sum(array_column($linhas_resultado, 'gravadas'));
        $total_enviadas = array_sum(array_column($linhas_resultado, 'enviadas'));
        log_message('info', "Usuário '" . usuario_logado() . "' aplicou o preenchimento automático no caminhão #$caminhao_id ($total_gravadas de $total_enviadas bipagem(ns) gravada(s))");

        $resultado = ['caminhao' => $caminhao_id, 'linhas' => []];
        foreach ($lotes_do_caminhao as $lote) {
            $lid = (int)$lote['id'];
            $resultado['linhas'][] = [
                'lote_id' => $lid,
                'rotulo' => pc_rotulo_nf($lote),
                'enviadas' => $linhas_resultado[$lid]['enviadas'] ?? 0,
                'gravadas' => $linhas_resultado[$lid]['gravadas'] ?? 0,
                'faltando' => pc_falta_lote($lid),
            ];
        }
        $_SESSION['preencher_resultado'] = $resultado;
        header('Location: preencher_caminhao.php?id=' . $caminhao_id);
        exit;
    }
}

// ------------------------------------------------ resultado (após o POST)

$resultado_tela = null;
if (isset($_SESSION['preencher_resultado']) && (int)($_SESSION['preencher_resultado']['caminhao'] ?? 0) === $caminhao_id) {
    $resultado_tela = $_SESSION['preencher_resultado'];
    unset($_SESSION['preencher_resultado']);
}

// ---------------------------------------------------- modelo da prévia

$plano = [];
$pendentes = [];      // lote_id => ['lote', 'bloqueio', 'pns_falta' => [pn => d], 'pns_ok' => [pn...], 'falta', 'vai']
$completas = [];      // rótulos das NF-e sem nada faltando
$pn_view = [];        // pn => ['falta' => n, 'ids' => [id => true], 'grupos' => [lote_id => d]]
$livres_ids = [];
$faltam_total = 0;
$total_sugerido = 0;
$grupos_js = [];
$janelas = [];

if ($resultado_tela === null) {
    $bloqueios = [];
    foreach ($lotes_do_caminhao as $lote) {
        $m = pc_motivo_bloqueio($lote, $motivo_fila);
        if ($m !== null) { $bloqueios[$lote['id']] = $m; }
    }
    $plano = plano_preenchimento_caminhao($lotes_do_caminhao, $bloqueios);

    foreach ($plano as $lote_id => $p) {
        $lote = $p['lote'];
        $janelas[] = preencher_janela_lote($lote);
        $pns_falta = [];
        $pns_ok = [];
        $falta_nf = 0;
        $vai_nf = 0;
        foreach ($p['pns'] as $pn => $d) {
            if ($d['falta'] > 0) {
                // Só as primeiras "outras leituras" vão no HTML; o resto é
                // pedido por "Ver mais". Os ids completos entram só na contagem.
                $d['extras_ids'] = array_map('intval', array_column($d['extras'], 'id'));
                $d['extras_total'] = count($d['extras']);
                $d['extras'] = array_slice($d['extras'], 0, PC_EXTRAS_INICIAL);
                $pns_falta[$pn] = $d;
                $falta_nf += $d['falta'];
                $vai_nf += count($d['bipagens']);
            } else {
                $pns_ok[] = $pn;
            }
        }
        if ($falta_nf === 0) {
            $completas[] = pc_numero_nf($lote);
            continue;
        }
        $faltam_total += $falta_nf;
        $total_sugerido += $vai_nf;
        $pendentes[$lote_id] = ['lote' => $lote, 'bloqueio' => $p['bloqueio'], 'pns_falta' => $pns_falta, 'pns_ok' => $pns_ok, 'falta' => $falta_nf, 'vai' => $vai_nf];

        foreach ($pns_falta as $pn => $d) {
            if (!isset($pn_view[$pn])) { $pn_view[$pn] = ['falta' => 0, 'ids' => [], 'grupos' => []]; }
            $pn_view[$pn]['falta'] += $d['falta'];
            $pn_view[$pn]['grupos'][$lote_id] = $d;
            foreach (array_merge(array_column($d['bipagens'], 'id'), $d['extras_ids']) as $id_livre) {
                $pn_view[$pn]['ids'][(int)$id_livre] = true;
                $livres_ids[(int)$id_livre] = true;
            }
            $grupos_js[] = ['l' => (int)$lote_id, 'p' => md5($pn), 'pn' => $pn, 'falta' => (int)$d['falta'], 'blocked' => $p['bloqueio'] !== null];
        }
    }
    ksort($pn_view, SORT_STRING);
}

$z_livres = count($livres_ids);
$w_inicial = max(0, $faltam_total - $total_sugerido);
$notas_faltando = count($pendentes);
$pendentes_liberadas = array_filter($pendentes, function ($x) { return $x['bloqueio'] === null; });
$bloqueadas = array_filter($pendentes, function ($x) { return $x['bloqueio'] !== null; });

// "Janela dd/mm" uma vez no cabeçalho, só se TODAS as NF-e têm a mesma.
$janela_unica = '';
if (!empty($janelas) && !in_array('', $janelas, true) && count(array_unique($janelas)) === 1) {
    $janela_unica = $janelas[0];
}

// Estado da tela: 'resultado' | 'completo' | 'bloqueado' | 'vazio' | 'normal'
if ($resultado_tela !== null) {
    $estado = 'resultado';
} elseif ($faltam_total === 0) {
    $estado = 'completo';
} elseif (empty($pendentes_liberadas)) {
    $estado = 'bloqueado';
} elseif ($z_livres === 0) {
    $estado = 'vazio';
} else {
    $estado = 'normal';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Preencher Bipagens do Caminhão - Sistema de Validação de Expedição YAB</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color: #f8f9fa; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .header { background-color: #2c3e50; color: white; padding: 20px 0; margin-bottom: 30px; }
        .header .container { flex-wrap: wrap; row-gap: 10px; }
        .header .container > div:last-child { display: flex; flex-wrap: wrap; gap: 8px; }
        .card { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }

        /* Cabeçalho de cada nota / part number - <button> real (acessível),
           estilizado para se parecer com o .card-header já usado no site. */
        .nota-toggle {
            display: flex;
            width: 100%;
            align-items: center;
            gap: .75rem;
            background: none;
            border: 0;
            text-align: left;
            font: inherit;
            color: inherit;
            cursor: pointer;
            min-height: 40px;
        }
        .nota-toggle-icon {
            transition: transform 0.2s ease;
            color: #6c757d; /* mesmo tom de .text-muted usado no resto do site */
            flex: none;
        }
        .nota-toggle[aria-expanded="true"] .nota-toggle-icon {
            transform: rotate(90deg);
        }
        .nota-pns {
            font-family: 'Courier New', monospace;
        }

        /* Grid de colunas fixas da visão por NF-e: "Part Number | Falta →
           Preenche | Status" - mesmas larguras em todos os cards. */
        .pn-grid {
            display: grid;
            grid-template-columns: minmax(160px, 1fr) 140px 170px;
            gap: .5rem;
            align-items: center;
        }
        .pn-row { min-height: 40px; }
        .pn-row + .pn-row { border-top: 1px solid #f1f1f1; }

        /* Subtabela de bipagens - fundo levemente destacado do card. */
        .bip-lista { background-color: #f8f9fa; border-radius: 6px; }
        .bip-grid {
            display: grid;
            grid-template-columns: 40px 56px minmax(110px, 1fr) 100px 80px 130px;
            gap: .5rem;
            align-items: center;
        }
        .bip-row { min-height: 40px; }
        .bip-row.bip-desmarcada { opacity: .5; }
        .bip-row.bip-desmarcada .bip-riscavel { text-decoration: line-through; }
        /* Já reservada pelo preenchimento automático de outro part number -
           mesma ideia visual de "desmarcada" (não vai entrar por aqui), sem
           mexer na opacidade/risco das linhas normais. */
        .bip-row.bip-indisponivel .bip-riscavel { text-decoration: line-through; }
        .btn-ver-leituras { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .bip-pn-exp {
            font-family: 'Courier New', monospace;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .bip-data-hora { white-space: nowrap; }
        .aviso-discreto {
            background-color: #f8f9fa;
            border: 1px dashed #ced4da;
            border-radius: 6px;
            padding: .5rem .75rem;
            color: #6c757d;
        }
        .chip-nf { font-weight: 600; margin-right: .25rem; }
        .barra-confirmar {
            position: sticky;
            bottom: 0;
            background: #fff;
            padding: 12px 16px;
            margin-top: 1rem;
            border-radius: 10px 10px 0 0;
            box-shadow: 0 -2px 10px rgba(0,0,0,0.12);
            z-index: 10;
        }
        @media (max-width: 640px) {
            .pn-grid { grid-template-columns: 1fr 100px; }
            .pn-grid > :nth-child(3) { grid-column: 1 / -1; }
            .bip-grid { grid-template-columns: 32px 44px 1fr 90px; }
            .bip-grid > :nth-child(5), .bip-grid > :nth-child(6) { display: none; }
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-wand-magic-sparkles"></i> Preencher Bipagens do Caminhão #<?php echo $caminhao_id; ?><?php echo ($janela_unica !== '' && $estado !== 'resultado') ? ' <span class="fs-6 fw-normal text-white-50">· ' . pc_h($janela_unica) . '</span>' : ''; ?></h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo pc_h(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Dashboard</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container" style="max-width: 900px;">
        <?php if ($aviso_pagina !== null): ?>
        <div class="alert alert-danger"><i class="fas fa-triangle-exclamation"></i> <?php echo pc_h($aviso_pagina); ?></div>
        <?php endif; ?>

<?php if ($estado === 'resultado'): ?>
        <?php
            $tomadas_total = 0;
            $incompletas_por_tomada = [];
            foreach ($resultado_tela['linhas'] as $ln) {
                $t = max(0, $ln['enviadas'] - $ln['gravadas']);
                if ($t > 0) { $tomadas_total += $t; $incompletas_por_tomada[] = $ln['rotulo'] . ' (' . $t . ')'; }
            }
            $gravadas_total = array_sum(array_column($resultado_tela['linhas'], 'gravadas'));
            $ainda_falta = array_sum(array_column($resultado_tela['linhas'], 'faltando'));
        ?>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="h5 mb-1"><i class="fas fa-circle-check text-success"></i> <?php echo pc_plural($gravadas_total, 'bipagem vinculada', 'bipagens vinculadas'); ?></h2>
                <div class="text-muted">
                    <?php echo $ainda_falta === 0 ? 'Todas as NF-e deste caminhão estão completas.' : ($ainda_falta === 1 ? 'Ainda falta 1 peça.' : "Ainda faltam $ainda_falta peças."); ?>
                </div>
            </div>
        </div>

        <?php if ($tomadas_total > 0): ?>
        <div class="alert alert-warning">
            <i class="fas fa-triangle-exclamation"></i>
            <strong><?php echo pc_plural($tomadas_total, 'bipagem foi tomada', 'bipagens foram tomadas'); ?> por outro usuário</strong>
            enquanto você confirmava, e por isso não entraram.
            NF-e que ficaram incompletas por causa disso: <?php echo pc_h(implode(', ', $incompletas_por_tomada)); ?>.
            Abra o gerenciador da NF-e ou volte e preencha de novo para escolher outras.
        </div>
        <?php endif; ?>

        <div class="card mb-3">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr><th>NF-e</th><th class="text-end">Selecionadas</th><th class="text-end">Gravadas</th><th class="text-end">Faltando</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($resultado_tela['linhas'] as $ln): ?>
                        <tr>
                            <td class="fw-bold"><?php echo pc_h($ln['rotulo']); ?></td>
                            <td class="text-end"><?php echo (int)$ln['enviadas']; ?></td>
                            <td class="text-end <?php echo ($ln['enviadas'] > $ln['gravadas']) ? 'text-danger fw-bold' : ''; ?>"><?php echo (int)$ln['gravadas']; ?></td>
                            <td class="text-end">
                                <?php if ($ln['faltando'] === 0): ?>
                                <span class="badge bg-success"><i class="fas fa-check-circle"></i> Completa</span>
                                <?php else: ?>
                                <span class="badge bg-warning text-dark"><i class="fas fa-triangle-exclamation"></i> Faltam <?php echo (int)$ln['faltando']; ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <a class="btn btn-sm btn-outline-primary" href="lote_bipagens.php?id=<?php echo (int)$ln['lote_id']; ?>"><i class="fas fa-boxes-stacked"></i> Gerenciar bipagens</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="d-flex gap-2 mb-4">
            <a href="dashboard.php" class="btn btn-primary btn-lg"><i class="fas fa-chart-bar"></i> Voltar ao dashboard</a>
            <?php if ($ainda_falta > 0): ?>
            <a href="preencher_caminhao.php?id=<?php echo $caminhao_id; ?>" class="btn btn-outline-secondary btn-lg"><i class="fas fa-rotate-right"></i> Preencher o que falta</a>
            <?php endif; ?>
        </div>

<?php elseif ($estado === 'completo'): ?>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="h5 mb-1"><i class="fas fa-circle-check text-success"></i> Nada a preencher</h2>
                <div class="text-muted">Todas as NF-e deste caminhão já estão completas<?php echo !empty($completas) ? ' (' . pc_h(implode(', ', $completas)) . ')' : ''; ?>.</div>
            </div>
        </div>
        <a href="dashboard.php" class="btn btn-outline-secondary btn-lg"><i class="fas fa-arrow-left"></i> Voltar</a>

<?php elseif ($estado === 'bloqueado'): ?>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="h5 mb-2"><i class="fas fa-lock text-secondary"></i> Nenhuma NF-e pendente pode receber bipagens agora</h2>
                <ul class="mb-0">
                    <?php foreach ($bloqueadas as $b): ?>
                    <li><strong><?php echo pc_h(pc_rotulo_nf($b['lote'])); ?></strong> — <?php echo pc_h($b['bloqueio']); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
        <a href="dashboard.php" class="btn btn-outline-secondary btn-lg"><i class="fas fa-arrow-left"></i> Voltar</a>

<?php else: ?>
        <?php /* ---------- resumo (estados 'vazio' e 'normal') ---------- */ ?>
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex flex-wrap gap-4 align-items-start">
                    <div>
                        <div class="fs-3 fw-bold"><?php echo $faltam_total; ?></div>
                        <div class="text-muted small"><?php echo $faltam_total === 1 ? 'peça faltando' : 'peças faltando'; ?> em <?php echo $notas_faltando; ?> NF-e</div>
                    </div>
                    <div>
                        <div class="fs-3 fw-bold text-primary"><?php echo $z_livres; ?></div>
                        <div class="text-muted small"><?php echo $z_livres === 1 ? 'bipagem livre encontrada' : 'bipagens livres encontradas'; ?></div>
                    </div>
                    <div>
                        <div class="fs-3 fw-bold <?php echo $w_inicial > 0 ? 'text-danger' : 'text-success'; ?>" id="numFaltando"><?php echo $w_inicial; ?></div>
                        <div class="text-muted small" id="legendaFaltando"><?php echo $w_inicial === 1 ? 'continuará faltando' : 'continuarão faltando'; ?></div>
                    </div>
                </div>
                <?php if ($estado === 'normal'): ?>
                <div class="mt-3 fw-semibold" id="estadoFrase"><?php echo pc_h(pc_frase_estado($total_sugerido, $faltam_total, $w_inicial)); ?></div>
                <?php endif; ?>
                <div class="text-muted small mt-2">
                    <i class="fas fa-circle-info"></i> Bipagem livre = leitura liberada na Expedição ainda não vinculada a nenhuma NF.
                    As mais recentes vão para as NF-e na ordem em que vieram no upload.
                </div>
            </div>
        </div>

        <?php if (!empty($bloqueadas)): ?>
        <div class="alert alert-warning">
            <i class="fas fa-lock"></i> Fora do preenchimento:
            <?php foreach ($bloqueadas as $b): ?>
            <div class="small"><strong><?php echo pc_h(pc_rotulo_nf($b['lote'])); ?></strong> — <?php echo pc_h($b['bloqueio']); ?></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

<?php if ($estado === 'vazio'): ?>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="h5 mb-2"><i class="fas fa-inbox text-secondary"></i> Nenhuma bipagem livre para os part numbers que faltam</h2>
                <p class="text-muted">Bipe as peças na Expedição e volte aqui.</p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Part number</th><th class="text-end">Falta</th></tr></thead>
                        <tbody>
                            <?php foreach ($pn_view as $pn => $v): ?>
                            <tr>
                                <td class="nota-pns fw-bold"><?php echo pc_h($pn); ?></td>
                                <td class="text-end"><?php echo pc_plural($v['falta'], 'peça', 'peças'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="d-flex gap-2 mb-4">
            <a href="Expedicao.php" class="btn btn-primary btn-lg"><i class="fas fa-barcode"></i> Ir para Expedição</a>
            <a href="dashboard.php" class="btn btn-outline-secondary btn-lg"><i class="fas fa-arrow-left"></i> Voltar</a>
        </div>

<?php else: /* ============ estado normal ============ */ ?>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            <div class="ms-auto d-flex gap-2" id="ferramentasNf">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnExpandirTudo"><i class="fas fa-angles-down"></i> Expandir tudo</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnRecolherTudo"><i class="fas fa-angles-up"></i> Recolher tudo</button>
            </div>
        </div>

        <div id="avisoLimite" class="alert alert-warning py-2 d-none"></div>

        <form method="POST" action="" id="formPreencher">
            <input type="hidden" name="action" value="confirmar">
            <input type="hidden" name="id" value="<?php echo $caminhao_id; ?>">

            <?php /* ================= VISÃO POR PART NUMBER ================= */ ?>
            <?php /* Oculta de propósito: só a visão por NF-e é exibida, mas os inputs
                     nomeados desta vista (ids[lote][]) são a fonte da verdade do POST. */ ?>
            <div id="vistaPn" class="d-none">
                <?php foreach ($pn_view as $pn => $v): ?>
                <?php
                    $slug = md5($pn);
                    $n_livres = count($v['ids']);
                    $vai_pn = 0;
                    foreach ($v['grupos'] as $lid => $d) {
                        if ($pendentes[$lid]['bloqueio'] === null) { $vai_pn += count($d['bipagens']); }
                    }
                    $restante_pn = max(0, $v['falta'] - $vai_pn);
                ?>
                <div class="card mb-2 pnv-card" id="pnv-<?php echo $slug; ?>">
                    <div class="card-header p-0">
                        <button type="button" class="nota-toggle p-3" data-bs-toggle="collapse" data-bs-target="#pnv-body-<?php echo $slug; ?>" aria-expanded="false" aria-controls="pnv-body-<?php echo $slug; ?>">
                            <i class="fas fa-chevron-right nota-toggle-icon"></i>
                            <div class="flex-grow-1">
                                <div class="nota-pns fw-bold fs-5"><?php echo pc_h($pn); ?></div>
                                <div class="small text-muted">
                                    <?php echo $v['falta'] === 1 ? 'Falta 1 peça' : 'Faltam ' . $v['falta'] . ' peças'; ?>
                                    · <?php echo $n_livres === 1 ? '1 bipagem livre' : $n_livres . ' bipagens livres'; ?>
                                </div>
                                <div class="mt-1">
                                    <?php foreach ($v['grupos'] as $lid => $d): ?>
                                    <?php
                                        $bloq = $pendentes[$lid]['bloqueio'] !== null;
                                        list($cls, $txt) = pc_chip(pc_numero_nf($pendentes[$lid]['lote']), $bloq ? 0 : count($d['bipagens']), (int)$d['falta'], $bloq);
                                    ?>
                                    <span class="badge chip-nf <?php echo $cls; ?>" id="chip-<?php echo (int)$lid; ?>-<?php echo $slug; ?>"
                                          data-numero="<?php echo pc_h(pc_numero_nf($pendentes[$lid]['lote'])); ?>"><?php echo $txt; ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="text-end">
                                <span class="badge pnv-res <?php echo $restante_pn === 0 ? 'bg-success' : 'bg-warning text-dark'; ?>">
                                    <?php if ($restante_pn === 0): ?><i class="fas fa-check-circle"></i> Completo
                                    <?php else: ?><i class="fas fa-triangle-exclamation"></i> Continua faltando <?php echo $restante_pn; ?><?php endif; ?>
                                </span>
                            </div>
                        </button>
                    </div>
                    <div class="collapse" id="pnv-body-<?php echo $slug; ?>">
                        <div class="card-body pt-2">
                            <?php if ($n_livres === 0): ?>
                            <div class="aviso-discreto small"><i class="fas fa-circle-info"></i> Nenhuma bipagem livre para este part number.</div>
                            <?php else: ?>
                            <?php foreach ($v['grupos'] as $lid => $d): ?>
                            <?php $bloq = $pendentes[$lid]['bloqueio']; ?>
                            <div class="bip-lista p-2 mb-2">
                                <div class="fw-bold mb-1">
                                    <?php echo pc_h(pc_rotulo_nf($pendentes[$lid]['lote'])); ?>
                                    <span class="text-muted small fw-normal">· falta <?php echo (int)$d['falta']; ?><?php if ($bloq === null): ?> · preenche <span class="grp-vai" data-lote="<?php echo (int)$lid; ?>" data-pn="<?php echo $slug; ?>"><?php echo count($d['bipagens']); ?></span><?php endif; ?></span>
                                </div>
                                <?php if ($bloq !== null): ?>
                                <div class="aviso-discreto small"><i class="fas fa-lock"></i> <?php echo pc_h($bloq); ?></div>
                                <?php elseif (empty($d['bipagens']) && empty($d['extras'])): ?>
                                <div class="aviso-discreto small"><i class="fas fa-circle-info"></i> Nenhuma bipagem livre para esta NF-e.</div>
                                <?php else: ?>
                                <?php pc_lista_bipagens($lid, $slug, $d, 'pn'); ?>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php /* ===================== VISÃO POR NF-E ===================== */ ?>
            <div id="vistaNf">
                <?php foreach ($pendentes as $lote_id => $pd): ?>
                <?php
                    $lote = $pd['lote'];
                    $bloq = $pd['bloqueio'];
                    $restante_nf = $pd['falta'] - ($bloq === null ? $pd['vai'] : 0);
                    $janela = preencher_janela_lote($lote);
                ?>
                <div class="card mb-2 nfc-card" id="nfc-<?php echo (int)$lote_id; ?>">
                    <div class="card-header p-0">
                        <button type="button" class="nota-toggle p-3" data-bs-toggle="collapse" data-bs-target="#nfc-body-<?php echo (int)$lote_id; ?>" aria-expanded="true" aria-controls="nfc-body-<?php echo (int)$lote_id; ?>">
                            <i class="fas fa-chevron-right nota-toggle-icon"></i>
                            <div class="flex-grow-1">
                                <span class="fw-bold fs-5"><?php echo pc_h(pc_rotulo_nf($lote)); ?></span>
                                <?php if ($janela !== '' && $janela_unica === ''): ?>
                                <span class="text-muted">· <?php echo pc_h($janela); ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="text-end">
                                <?php if ($bloq !== null): ?>
                                <span class="badge bg-secondary"><i class="fas fa-lock"></i> Bloqueada</span>
                                <?php else: ?>
                                <span class="badge nfc-badge <?php echo $restante_nf === 0 ? 'bg-success' : 'bg-warning text-dark'; ?>">
                                    <?php if ($restante_nf === 0): ?><i class="fas fa-check-circle"></i> Completa
                                    <?php else: ?><i class="fas fa-triangle-exclamation"></i> Faltam <?php echo $restante_nf; ?><?php endif; ?>
                                </span>
                                <?php endif; ?>
                            </div>
                        </button>
                    </div>
                    <div class="collapse show" id="nfc-body-<?php echo (int)$lote_id; ?>">
                        <div class="card-body pt-2">
                            <?php if ($bloq !== null): ?>
                            <div class="aviso-discreto small mb-2"><i class="fas fa-lock"></i> <?php echo pc_h($bloq); ?> Esta NF-e fica fora do preenchimento.</div>
                            <?php endif; ?>

                            <div class="pn-grid text-muted small text-uppercase border-bottom pb-1 mb-1">
                                <div>Part number</div>
                                <div class="text-end">Falta → Preenche</div>
                                <div>Status</div>
                            </div>

                            <?php foreach ($pd['pns_falta'] as $pn => $d): ?>
                            <?php
                                $slug = md5($pn);
                                $vai = $bloq === null ? count($d['bipagens']) : 0;
                                $falta_pn = (int)$d['falta'];
                                $n_disp = count($d['bipagens']) + (int)$d['extras_total'];
                                $lista_id = 'nfl-' . (int)$lote_id . '-' . $slug;
                            ?>
                            <div class="pn-row pn-grid" id="nfr-<?php echo (int)$lote_id; ?>-<?php echo $slug; ?>">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="fw-bold nota-pns"><?php echo pc_h($pn); ?></span>
                                    <?php if ($n_disp > 0): ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 btn-ver-leituras"
                                            data-bs-toggle="collapse" data-bs-target="#<?php echo $lista_id; ?>"
                                            title="Ver as bipagens livres deste part number e escolher quais usar">
                                        <i class="fas fa-list-ul"></i> Ver leituras (<?php echo $n_disp; ?>)
                                    </button>
                                    <?php endif; ?>
                                </div>
                                <div class="text-end"><?php echo $falta_pn; ?> → <strong class="nfr-vai"><?php echo $vai; ?></strong></div>
                                <div class="nfr-status <?php echo ($bloq !== null) ? 'text-secondary' : ($vai >= $falta_pn ? 'text-success' : 'text-warning-emphasis'); ?>">
                                    <?php if ($bloq !== null): ?>
                                    <i class="fas fa-lock"></i> Bloqueada
                                    <?php elseif ($vai >= $falta_pn): ?>
                                    <i class="fas fa-check-circle"></i> Completo
                                    <?php elseif ($n_disp === 0): ?>
                                    <i class="fas fa-triangle-exclamation"></i> Faltarão <?php echo $falta_pn - $vai; ?> · sem bipagem livre
                                    <?php else: ?>
                                    <i class="fas fa-triangle-exclamation"></i> <?php echo ($falta_pn - $vai) === 1 ? 'Faltará 1' : 'Faltarão ' . ($falta_pn - $vai); ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($n_disp > 0 && $bloq === null): ?>
                            <div class="collapse" id="<?php echo $lista_id; ?>">
                                <div class="bip-lista p-2 mb-2">
                                    <?php pc_lista_bipagens($lote_id, $slug, $d, 'nf'); ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php endforeach; ?>

                            <?php if (!empty($pd['pns_ok'])): ?>
                            <div class="mt-2">
                                <a class="small text-muted" data-bs-toggle="collapse" href="#nfc-ok-<?php echo (int)$lote_id; ?>" role="button">
                                    +<?php echo pc_plural(count($pd['pns_ok']), 'PN já completo', 'PNs já completos'); ?>
                                </a>
                                <div class="collapse small nota-pns text-muted" id="nfc-ok-<?php echo (int)$lote_id; ?>"><?php echo pc_h(implode(' · ', $pd['pns_ok'])); ?></div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if (!empty($completas)): ?>
                <div class="card mb-2">
                    <div class="card-body py-2">
                        <a class="text-muted" data-bs-toggle="collapse" href="#nfsCompletas" role="button">
                            <i class="fas fa-check-circle text-success"></i> <?php echo count($completas) === 1 ? '1 NF-e já completa' : count($completas) . ' NF-e já completas'; ?>
                        </a>
                        <div class="collapse mt-1 small nota-pns" id="nfsCompletas">(<?php echo pc_h(implode(', ', $completas)); ?>)</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <div class="barra-confirmar d-flex flex-wrap gap-2 align-items-center">
                <button type="button" class="btn btn-success btn-lg" id="btnConfirmar" data-bs-toggle="modal" data-bs-target="#modalConfirmar" <?php echo $total_sugerido === 0 ? 'disabled' : ''; ?>>
                    <i class="fas fa-check"></i> <span id="btnConfirmarTexto">Vincular</span>
                </button>
                <a href="dashboard.php" class="btn btn-outline-secondary btn-lg">Cancelar</a>
            </div>
        </form>

        <div class="modal fade" id="modalConfirmar" tabindex="-1" aria-labelledby="modalConfirmarTitulo" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalConfirmarTitulo">Confirmar vínculo das bipagens</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2" id="modalResumoTotal"></p>
                        <ul class="mb-2" id="modalResumoLista"></ul>
                        <div class="small text-muted">Tudo ou nada: se alguma NF-e não puder receber, nada é gravado.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Voltar</button>
                        <button type="button" class="btn btn-success" id="btnModalConfirmar"><i class="fas fa-check"></i> Confirmar e vincular</button>
                    </div>
                </div>
            </div>
        </div>
<?php endif; ?>
<?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($estado === 'normal'): ?>
    <script>
        const MODEL = <?php echo json_encode([
            'groups' => $grupos_js,
            'nf' => array_map(function ($pd) { return pc_rotulo_nf($pd['lote']); }, $pendentes),
            'faltamTotal' => $faltam_total,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;

        function plural(n, um, varios) { return n + ' ' + (n === 1 ? um : varios); }

        document.getElementById('btnExpandirTudo').addEventListener('click', () => {
            document.querySelectorAll('.nfc-card > .collapse').forEach(el => bootstrap.Collapse.getOrCreateInstance(el).show());
        });
        document.getElementById('btnRecolherTudo').addEventListener('click', () => {
            document.querySelectorAll('.nfc-card > .collapse').forEach(el => bootstrap.Collapse.getOrCreateInstance(el).hide());
        });

        // ---- seleção: os inputs da visão "pn" são a fonte da verdade (têm name) ----
        const faltaDe = {};
        MODEL.groups.forEach(g => { faltaDe[g.l + '|' + g.p] = g.falta; });

        function inputsDoGrupo(l, p, vista) {
            return document.querySelectorAll('input.chk-usar-bipagem[data-vista="' + vista + '"][data-lote="' + l + '"][data-pn="' + p + '"]');
        }
        function contarMarcadasGrupo(l, p, excetoId) {
            let n = 0;
            inputsDoGrupo(l, p, 'pn').forEach(c => { if (c.checked && c.dataset.id !== String(excetoId)) { n++; } });
            return n;
        }
        function definirMarcada(l, p, id, marcada) {
            document.querySelectorAll('input.chk-usar-bipagem[data-lote="' + l + '"][data-pn="' + p + '"][data-id="' + id + '"]').forEach(c => {
                c.checked = marcada;
                const linha = c.closest('.bip-row');
                if (linha) { linha.classList.toggle('bip-desmarcada', !marcada && c.dataset.reservada !== '1'); }
            });
        }
        // A mesma bipagem pode aparecer em mais de um grupo: marcada num, fica
        // travada nos outros (e volta ao normal ao desmarcar).
        function travarDuplicadas(l, p, id, marcada) {
            document.querySelectorAll('input.chk-usar-bipagem[data-id="' + id + '"]').forEach(c => {
                if (c.dataset.lote === String(l) && c.dataset.pn === p) { return; }
                if (c.dataset.reservada === '1') { return; }
                c.disabled = marcada;
                const linha = c.closest('.bip-row');
                if (linha) { linha.classList.toggle('bip-indisponivel', marcada); }
            });
        }
        let timerLimite = null;
        function avisarLimite(texto) {
            const el = document.getElementById('avisoLimite');
            el.textContent = texto;
            el.classList.remove('d-none');
            clearTimeout(timerLimite);
            timerLimite = setTimeout(() => el.classList.add('d-none'), 3000);
        }

        function ligarCheckbox(chk) {
            chk.addEventListener('change', () => {
                const l = chk.dataset.lote, p = chk.dataset.pn, id = chk.dataset.id;
                const quer = chk.checked;
                if (quer && contarMarcadasGrupo(l, p, id) + 1 > (faltaDe[l + '|' + p] || 0)) {
                    chk.checked = false;
                    avisarLimite('Limite do pedido atingido: só dá para usar o que falta deste part number nesta NF-e.');
                    return;
                }
                definirMarcada(l, p, id, quer);
                travarDuplicadas(l, p, id, quer);
                recalcularTudo();
            });
        }
        document.querySelectorAll('input.chk-usar-bipagem').forEach(ligarCheckbox);

        // ---- "Ver mais": busca a próxima fatia das outras leituras livres ----
        // O JSON vem de ?acao=extras; as linhas entram nas DUAS visões (a por
        // part number, com input nomeado, e a espelho da por NF-e).
        const ESTADO_MAIS = {};   // 'lote|pn' -> { proximo, total, carregando }
        function criarLinhaBip(r, l, p, vista) {
            const linha = document.createElement('div');
            linha.className = 'bip-row bip-grid' + (r.reservada ? ' bip-indisponivel' : ' bip-desmarcada');
            const c0 = document.createElement('div');
            const chk = document.createElement('input');
            chk.type = 'checkbox';
            chk.className = 'form-check-input chk-usar-bipagem';
            chk.value = r.id;
            chk.dataset.vista = vista; chk.dataset.lote = l; chk.dataset.pn = p; chk.dataset.id = r.id;
            chk.dataset.reservada = r.reservada ? '1' : '0';
            if (vista === 'pn') { chk.name = 'ids[' + l + '][]'; }
            chk.setAttribute('aria-label', 'Usar bipagem ' + r.id);
            // Já marcada em outro grupo (ou reservada pelo plano): travada.
            const emOutro = Array.from(document.querySelectorAll('input.chk-usar-bipagem[data-id="' + r.id + '"]'))
                .some(o => o.checked && !(o.dataset.lote === String(l) && o.dataset.pn === p));
            if (r.reservada || emOutro) {
                chk.disabled = true;
                linha.classList.add('bip-indisponivel');
                linha.classList.remove('bip-desmarcada');
            }
            ligarCheckbox(chk);
            c0.appendChild(chk);
            linha.appendChild(c0);
            [[r.id, 'bip-riscavel'], [r.pn2, 'bip-riscavel bip-pn-exp'], [r.data, 'bip-riscavel bip-data-hora'],
             [r.hora, 'bip-riscavel bip-data-hora'], [r.usuario, 'bip-riscavel']].forEach(([txt, cls]) => {
                const d = document.createElement('div');
                d.className = cls;
                d.textContent = txt;
                if (cls.indexOf('bip-pn-exp') >= 0) { d.title = txt; }
                linha.appendChild(d);
            });
            return linha;
        }
        function atualizarBotoesMais(l, p) {
            const st = ESTADO_MAIS[l + '|' + p];
            document.querySelectorAll('.btn-ver-mais[data-lote="' + l + '"][data-pn="' + p + '"]').forEach(b => {
                const resta = st.total - st.proximo;
                if (resta <= 0) { b.remove(); return; }
                b.disabled = st.carregando;
                b.innerHTML = st.carregando
                    ? '<span class="spinner-border spinner-border-sm"></span> Carregando…'
                    : '<i class="fas fa-chevron-down"></i> Ver mais (' + resta + ' restante' + (resta === 1 ? '' : 's') + ')';
            });
        }
        function verMais(l, p) {
            const chave = l + '|' + p;
            if (!ESTADO_MAIS[chave]) {
                // primeira vez: o que já veio no HTML é o deslocamento inicial
                const jaNoHtml = document.querySelectorAll('.bip-extras[data-vista="pn"][data-lote="' + l + '"][data-pn="' + p + '"] .bip-row').length;
                const botao = document.querySelector('.btn-ver-mais[data-lote="' + l + '"][data-pn="' + p + '"]');
                ESTADO_MAIS[chave] = { proximo: jaNoHtml, total: botao ? (parseInt(botao.dataset.total, 10) || 0) : jaNoHtml, carregando: false };
            }
            const st = ESTADO_MAIS[chave];
            if (st.carregando) { return; }
            st.carregando = true;
            atualizarBotoesMais(l, p);
            const url = 'preencher_caminhao.php?id=<?php echo (int)$caminhao_id; ?>&acao=extras&lote=' + encodeURIComponent(l)
                      + '&pn=' + encodeURIComponent(p) + '&offset=' + st.proximo;
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(res => { if (!res.ok) { throw new Error('http ' + res.status); } return res.json(); })
                .then(dados => {
                    ['pn', 'nf'].forEach(vista => {
                        const cont = document.querySelector('.bip-extras[data-vista="' + vista + '"][data-lote="' + l + '"][data-pn="' + p + '"]');
                        if (!cont) { return; }
                        dados.rows.forEach(r => {
                            // evita duplicar se a lista mudou entre um clique e outro
                            if (cont.querySelector('input[data-id="' + r.id + '"]')) { return; }
                            cont.appendChild(criarLinhaBip(r, l, p, vista));
                        });
                    });
                    st.proximo = dados.proximo;
                    st.total = dados.total;
                    st.carregando = false;
                    atualizarBotoesMais(l, p);
                })
                .catch(() => {
                    st.carregando = false;
                    atualizarBotoesMais(l, p);
                    avisarLimite('Não foi possível carregar mais leituras. Tente de novo.');
                });
        }
        document.addEventListener('click', e => {
            const b = e.target.closest('.btn-ver-mais');
            if (b) { verMais(b.dataset.lote, b.dataset.pn); }
        });

        // ---- números ao vivo ----
        function recalcularTudo() {
            const cont = {};
            document.querySelectorAll('input.chk-usar-bipagem[data-vista="pn"]:checked').forEach(c => {
                const k = c.dataset.lote + '|' + c.dataset.pn;
                cont[k] = (cont[k] || 0) + 1;
            });

            let totalVai = 0, totalW = 0;
            const porPn = {}, porNf = {};
            MODEL.groups.forEach(g => {
                const vai = g.blocked ? 0 : (cont[g.l + '|' + g.p] || 0);
                totalVai += vai;
                totalW += Math.max(0, g.falta - vai);
                (porPn[g.p] = porPn[g.p] || { falta: 0, vai: 0 }).falta += g.falta;
                porPn[g.p].vai += vai;
                (porNf[g.l] = porNf[g.l] || { falta: 0, vai: 0 }).falta += g.falta;
                porNf[g.l].vai += vai;

                const chip = document.getElementById('chip-' + g.l + '-' + g.p);
                if (chip && !g.blocked) {
                    const completo = vai >= g.falta;
                    chip.className = 'badge chip-nf ' + (completo ? 'bg-success' : (vai === 0 ? 'bg-danger' : 'bg-warning text-dark'));
                    chip.textContent = chip.dataset.numero + ' ' + (completo ? '✓' : '') + vai + '/' + g.falta;
                }
                const linha = document.getElementById('nfr-' + g.l + '-' + g.p);
                if (linha && !g.blocked) {
                    linha.querySelector('.nfr-vai').textContent = vai;
                    const st = linha.querySelector('.nfr-status');
                    const completo = vai >= g.falta;
                    const resta = g.falta - vai;
                    st.className = 'nfr-status ' + (completo ? 'text-success' : 'text-warning-emphasis');
                    st.innerHTML = completo
                        ? '<i class="fas fa-check-circle"></i> Completo'
                        : '<i class="fas fa-triangle-exclamation"></i> ' + (resta === 1 ? 'Faltará 1' : 'Faltarão ' + resta);
                }
                const grp = document.querySelector('.grp-vai[data-lote="' + g.l + '"][data-pn="' + g.p + '"]');
                if (grp) { grp.textContent = vai; }
            });

            Object.keys(porPn).forEach(p => {
                const card = document.getElementById('pnv-' + p);
                if (!card) { return; }
                const resta = Math.max(0, porPn[p].falta - porPn[p].vai);
                const b = card.querySelector('.pnv-res');
                b.className = 'badge pnv-res ' + (resta === 0 ? 'bg-success' : 'bg-warning text-dark');
                b.innerHTML = resta === 0
                    ? '<i class="fas fa-check-circle"></i> Completo'
                    : '<i class="fas fa-triangle-exclamation"></i> Continua faltando ' + resta;
            });
            Object.keys(porNf).forEach(l => {
                const card = document.getElementById('nfc-' + l);
                const b = card ? card.querySelector('.nfc-badge') : null;
                if (!b) { return; }
                const resta = Math.max(0, porNf[l].falta - porNf[l].vai);
                b.className = 'badge nfc-badge ' + (resta === 0 ? 'bg-success' : 'bg-warning text-dark');
                b.innerHTML = resta === 0
                    ? '<i class="fas fa-check-circle"></i> Completa'
                    : '<i class="fas fa-triangle-exclamation"></i> Faltam ' + resta;
            });

            // cabeçalho
            const numW = document.getElementById('numFaltando');
            numW.textContent = totalW;
            numW.className = 'fs-3 fw-bold ' + (totalW > 0 ? 'text-danger' : 'text-success');
            document.getElementById('legendaFaltando').textContent = totalW === 1 ? 'continuará faltando' : 'continuarão faltando';
            let frase;
            if (totalVai === 0) {
                frase = 'Nenhuma peça será preenchida. ' + (totalW === 1 ? '1 continuará faltando.' : totalW + ' continuarão faltando.');
            } else if (totalW === 0) {
                frase = 'Todas as peças que faltam serão preenchidas.';
            } else {
                frase = totalVai + ' de ' + MODEL.faltamTotal + ' peças ' + (totalVai === 1 ? 'será preenchida' : 'serão preenchidas') + '. '
                      + (totalW === 1 ? '1 continuará faltando.' : totalW + ' continuarão faltando.');
            }
            document.getElementById('estadoFrase').textContent = frase;

            // botão
            const notasComBip = new Set();
            document.querySelectorAll('input.chk-usar-bipagem[data-vista="pn"]:checked').forEach(c => notasComBip.add(c.dataset.lote));
            const btn = document.getElementById('btnConfirmar');
            btn.disabled = totalVai === 0;
            document.getElementById('btnConfirmarTexto').textContent =
                totalVai === 0 ? 'Nada selecionado' : 'Vincular ' + plural(totalVai, 'bipagem', 'bipagens') + ' a ' + notasComBip.size + ' NF-e';
        }

        // ---- modal de confirmação ----
        document.getElementById('modalConfirmar').addEventListener('show.bs.modal', function() {
            const porNf = {};
            MODEL.groups.forEach(g => {
                const n = contarMarcadasGrupo(g.l, g.p, -1);
                if (n > 0) {
                    (porNf[g.l] = porNf[g.l] || []).push({ pn: g.pn, n: n });
                }
            });
            const lista = document.getElementById('modalResumoLista');
            lista.innerHTML = '';
            let total = 0;
            Object.keys(porNf).forEach(l => {
                const soma = porNf[l].reduce((a, x) => a + x.n, 0);
                total += soma;
                const li = document.createElement('li');
                const forte = document.createElement('strong');
                forte.textContent = MODEL.nf[l];
                li.appendChild(forte);
                li.appendChild(document.createTextNode(' — ' + plural(soma, 'bipagem', 'bipagens') + ' ('
                    + porNf[l].map(x => x.pn + ' ×' + x.n).join(', ') + ')'));
                lista.appendChild(li);
            });
            document.getElementById('modalResumoTotal').textContent =
                'Vincular ' + plural(total, 'bipagem', 'bipagens') + ' a ' + plural(Object.keys(porNf).length, 'NF-e', 'NF-e') + ':';
        });
        document.getElementById('btnModalConfirmar').addEventListener('click', function() {
            this.disabled = true;
            document.getElementById('formPreencher').submit();
        });
        // Enter dentro do form não envia direto: abre o modal.
        document.getElementById('formPreencher').addEventListener('submit', function(e) {
            e.preventDefault();
            const btn = document.getElementById('btnConfirmar');
            if (!btn.disabled) { bootstrap.Modal.getOrCreateInstance(document.getElementById('modalConfirmar')).show(); }
        });

        recalcularTudo();
    </script>
<?php endif; ?>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
