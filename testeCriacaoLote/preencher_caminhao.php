<?php
// Preenchimento automático das bipagens de TODOS os lotes de um caminhão.
// Para cada nota (lote) do caminhão, procura entre as bipagens livres
// (LIBERADO, elegivel_lote = 1, sem lote) as MAIS RECENTES que casam com os
// part numbers que ainda faltam (direto ou pela equivalência Renault<->Yorozu)
// e mostra o resultado para o líder conferir. Nada é gravado antes do
// "Confirmar" - a gravação de verdade passa por adicionar_bipagens_lote().
// Uma mesma bipagem nunca é sugerida para dois lotes.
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

if (($motivo_fila = motivo_fila_qr_bloqueada($caminhao_id)) !== null) {
    $_SESSION['aviso'] = $motivo_fila;
    header('Location: dashboard.php');
    exit;
}

$lotes_do_caminhao = listar_lotes_do_caminhao($caminhao_id);

// Monta a sugestão: [lote_id => ['lote' => ..., 'pns' => [pn => ['falta' => n, 'bipagens' => [...]]]]]
// 'pns' traz TODOS os part numbers pedidos na nota, inclusive os que já estão
// 100% bipados (falta = 0, bipagens = []) - só para a listagem dar contexto
// completo; a seleção de bipagens em si (o que entra em $usados/$escolhidas)
// continua olhando exclusivamente para quem tem falta > 0, sem mudança de regra.
function plano_preenchimento_caminhao(array $lotes) {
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
        $falta = [];
        foreach (progresso_itens_esperados_lote($lote['id']) as $it) {
            $falta[$it['part_number']] = ($falta[$it['part_number']] ?? 0) + max(0, $it['esperado'] - $it['bipado']);
        }
        $pns = [];
        foreach ($falta as $pn => $qtd) {
            if ($qtd <= 0) {
                $pns[$pn] = ['falta' => 0, 'bipagens' => []];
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
        $plano[$lote['id']] = ['lote' => $lote, 'pns' => $pns];
    }

    // Segunda passada, só depois de $usados fechado: para cada PN com falta,
    // monta a lista de leituras livres que NÃO entraram no preenchimento
    // automático ('extras') - é o que o botão "Ver todas as leituras" exibe,
    // para o líder trocar uma sugestão por outra. Não mexe em $usados nem em
    // 'bipagens' - a seleção automática já está decidida acima.
    foreach ($plano as $lote_id => &$p) {
        foreach ($p['pns'] as $pn => &$d) {
            $d['extras'] = [];
            if ($d['falta'] <= 0) { continue; }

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

// "2026-09-21" + "14:59:03" -> "21/09/2026 14:59". Cai para o valor cru se as
// colunas vierem fora do formato esperado.
function preencher_fmt_data_hora($data, $hora) {
    $ts = strtotime(trim($data) . ' ' . trim($hora));
    if ($ts === false) {
        return trim($data . ' ' . $hora);
    }
    return date('d/m/Y H:i', $ts);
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirmar') {
    $ids_por_lote = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
    $lotes_validos = array_column($lotes_do_caminhao, null, 'id');
    $total = 0;
    $erros = [];
    foreach ($ids_por_lote as $lote_id => $ids) {
        if (!isset($lotes_validos[(int)$lote_id]) || !is_array($ids) || empty($ids)) { continue; }
        $r = adicionar_bipagens_lote((int)$lote_id, $ids, usuario_logado());
        if ($r === true) {
            $total += count($ids);
        } else {
            $erros[] = titulo_lote($lotes_validos[(int)$lote_id]) . ': ' . $r;
        }
    }
    if ($total > 0) {
        $_SESSION['sucesso'] = "Preenchimento automático aplicado: $total bipagem(ns) vinculada(s) ao caminhão #$caminhao_id.";
        log_message('info', "Usuário '" . usuario_logado() . "' aplicou o preenchimento automático no caminhão #$caminhao_id ($total bipagem(ns))");
    }
    if (!empty($erros)) {
        $_SESSION['aviso'] = implode(' | ', $erros);
    } elseif ($total === 0) {
        $_SESSION['aviso'] = "Nada foi preenchido.";
    }
    header('Location: dashboard.php');
    exit;
}

$plano = plano_preenchimento_caminhao($lotes_do_caminhao);
$total_sugerido = 0;
$total_faltando = 0;
foreach ($plano as $p) {
    foreach ($p['pns'] as $d) {
        $total_sugerido += count($d['bipagens']);
        $total_faltando += max(0, $d['falta'] - count($d['bipagens']));
    }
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

        /* Cabeçalho de cada nota - <button> real (acessível), estilizado para
           se parecer com o .card-header já usado no resto do site. */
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

        /* Grid de colunas fixas para a linha "Part Number | Falta | Vai
           preencher | Status" - as mesmas larguras em toda nota, garantindo
           alinhamento entre cards diferentes. */
        .pn-grid {
            display: grid;
            grid-template-columns: minmax(160px, 1fr) 70px 120px 160px;
            gap: .5rem;
            align-items: center;
        }
        .pn-row { min-height: 40px; }
        .pn-row + .pn-row { border-top: 1px solid #f1f1f1; }

        /* Subtabela de bipagens de um PN - fundo levemente destacado do card. */
        .bip-lista { background-color: #f8f9fa; border-radius: 6px; }
        .bip-grid {
            display: grid;
            grid-template-columns: 40px 56px minmax(110px, 1fr) 150px 130px;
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
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-wand-magic-sparkles"></i> Preencher Bipagens do Caminhão #<?php echo $caminhao_id; ?></h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Dashboard</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container" style="max-width: 900px;">
        <div class="card mb-3">
            <div class="card-body d-flex flex-wrap gap-4 align-items-center">
                <div>
                    <div class="text-muted small text-uppercase">Vai preencher</div>
                    <div class="fs-3 fw-bold text-success"><span id="totalVaiPreencher"><?php echo $total_sugerido; ?></span> <small class="fs-6 fw-normal">bipagem(ns)</small></div>
                </div>
                <div id="blocoTotalFaltando" class="<?php echo $total_faltando > 0 ? '' : 'd-none'; ?>">
                    <div class="text-muted small text-uppercase">Continuará faltando</div>
                    <div class="fs-3 fw-bold text-danger"><span id="totalFaltando"><?php echo $total_faltando; ?></span> <small class="fs-6 fw-normal">peça(s)</small></div>
                </div>
                <div class="text-muted small ms-auto" style="max-width: 260px;">
                    Pega as bipagens livres <strong>mais recentes</strong> de cada part number que falta. Nada é
                    gravado até você clicar em Confirmar.
                </div>
            </div>
        </div>

        <div class="d-flex gap-2 mb-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnExpandirTudo">
                <i class="fas fa-angles-down"></i> Expandir tudo
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnRecolherTudo">
                <i class="fas fa-angles-up"></i> Recolher tudo
            </button>
        </div>

        <form method="POST" action="" id="formPreencher">
            <input type="hidden" name="action" value="confirmar">
            <input type="hidden" name="id" value="<?php echo $caminhao_id; ?>">

            <?php foreach ($plano as $lote_id => $p): ?>
            <?php
                $lote = $p['lote'];
                $numero_nota = trim((string)($lote['numero_nota'] ?? ''));
                $janela = preencher_janela_lote($lote);
                $pns_da_nota = array_keys($p['pns']);
                $falta_total_nota = 0;
                $vai_total_nota = 0;
                foreach ($p['pns'] as $d) {
                    $falta_total_nota += $d['falta'];
                    $vai_total_nota += count($d['bipagens']);
                }
                $nota_completa = $falta_total_nota === 0 || $vai_total_nota >= $falta_total_nota;
                $colapso_id = 'nota-' . (int)$lote_id;
            ?>
            <div class="card mb-2 nota-card" data-lote-id="<?php echo (int)$lote_id; ?>" data-falta-total="<?php echo $falta_total_nota; ?>">
                <div class="card-header p-0">
                    <button type="button" class="nota-toggle p-3 nota-toggle"
                            data-bs-toggle="collapse" data-bs-target="#<?php echo $colapso_id; ?>"
                            aria-expanded="<?php echo $nota_completa ? 'false' : 'true'; ?>" aria-controls="<?php echo $colapso_id; ?>">
                        <i class="fas fa-chevron-right nota-toggle-icon"></i>
                        <div class="flex-grow-1">
                            <div>
                                <span class="fw-bold fs-5"><?php echo $numero_nota !== '' ? 'NF-e ' . htmlspecialchars($numero_nota) : htmlspecialchars(titulo_lote($lote)); ?></span>
                                <?php if ($janela !== ''): ?>
                                <span class="text-muted">· <?php echo htmlspecialchars($janela); ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="nota-pns text-muted small"><?php echo htmlspecialchars(implode(' · ', $pns_da_nota)); ?></div>
                        </div>
                        <div class="text-end">
                            <?php if ($falta_total_nota > 0): ?>
                            <div class="small text-muted">
                                <span class="nota-contador"><?php echo $vai_total_nota; ?>/<?php echo $falta_total_nota; ?></span> peças
                            </div>
                            <?php endif; ?>
                            <span class="badge nota-badge <?php echo $nota_completa ? 'bg-success' : 'bg-warning text-dark'; ?>">
                                <?php if ($nota_completa): ?>
                                <i class="fas fa-check-circle"></i> Completa
                                <?php else: ?>
                                <i class="fas fa-triangle-exclamation"></i> Faltam <span class="nota-faltam-num"><?php echo $falta_total_nota - $vai_total_nota; ?></span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </button>
                </div>

                <div class="collapse<?php echo $nota_completa ? '' : ' show'; ?>" id="<?php echo $colapso_id; ?>">
                    <div class="card-body pt-2">
                        <?php if (empty($p['pns'])): ?>
                        <p class="text-success mb-0"><i class="fas fa-check-circle"></i> Nada a preencher (já completo).</p>
                        <?php else: ?>

                        <div class="pn-grid text-muted small text-uppercase border-bottom pb-1 mb-1">
                            <div>Part number</div>
                            <div class="text-end">Falta</div>
                            <div class="text-end">Vai preencher</div>
                            <div>Status</div>
                        </div>

                        <?php foreach ($p['pns'] as $pn => $d): ?>
                        <?php
                            $qtd_achada = count($d['bipagens']);
                            $falta_pn = (int)$d['falta'];
                            $completo_pn = $falta_pn === 0 || $qtd_achada >= $falta_pn;
                            $pn_slug = 'bip-' . (int)$lote_id . '-' . md5($pn);
                            $slug_extras = 'extras-' . $pn_slug;
                            $tem_extras = !empty($d['extras']);
                            // Lista some só quando não há NADA a mostrar (nem escolhida, nem extra).
                            $mostrar_lista = $falta_pn > 0 && ($qtd_achada > 0 || $tem_extras);
                        ?>
                        <div class="pn-row pn-grid" data-falta="<?php echo $falta_pn; ?>">
                            <div class="d-flex align-items-center gap-2">
                                <span class="fw-bold" style="font-family:'Courier New',monospace;"><?php echo htmlspecialchars($pn); ?></span>
                                <?php if ($tem_extras): ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 btn-ver-leituras"
                                        data-bs-toggle="collapse" data-bs-target="#<?php echo $slug_extras; ?>"
                                        title="Ver todas as leituras livres deste part number, caso queira escolher outra">
                                    <i class="fas fa-list-ul"></i> Ver leituras (<?php echo count($d['extras']); ?>)
                                </button>
                                <?php endif; ?>
                            </div>
                            <div class="text-end"><?php echo $falta_pn; ?></div>
                            <div class="text-end fw-bold pn-vai-preencher"><?php echo $qtd_achada; ?></div>
                            <div class="pn-status <?php echo $completo_pn ? 'text-success' : 'text-warning-emphasis'; ?>">
                                <?php if ($completo_pn): ?>
                                <i class="fas fa-check-circle"></i> Completo
                                <?php else: ?>
                                <i class="fas fa-triangle-exclamation"></i>
                                <span class="pn-status-texto"><?php echo ($falta_pn - $qtd_achada) === 1 ? 'Faltará 1' : 'Faltarão ' . ($falta_pn - $qtd_achada); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($falta_pn > 0 && !$mostrar_lista): ?>
                        <div class="aviso-discreto small mb-2">
                            <i class="fas fa-circle-info"></i> Nenhuma bipagem livre encontrada para este PN.
                        </div>
                        <?php elseif ($mostrar_lista): ?>
                        <div class="bip-lista p-2 mb-2" id="<?php echo $pn_slug; ?>">
                            <div class="bip-grid text-muted small text-uppercase mb-1">
                                <div>Usar</div>
                                <div>#</div>
                                <div>PN expedição</div>
                                <div>Bipado em</div>
                                <div>Usuário</div>
                            </div>
                            <?php if ($qtd_achada === 0): ?>
                            <div class="aviso-discreto small mb-2">
                                <i class="fas fa-circle-info"></i> Nenhuma bipagem livre sobrando para este PN - as existentes já
                                estão reservadas para outro part number (veja em "Ver leituras").
                            </div>
                            <?php endif; ?>
                            <?php foreach ($d['bipagens'] as $b): ?>
                            <div class="bip-row bip-grid" data-lote-id="<?php echo (int)$lote_id; ?>" data-pn="<?php echo htmlspecialchars($pn, ENT_QUOTES); ?>">
                                <div>
                                    <input type="checkbox" class="form-check-input chk-usar-bipagem"
                                           name="ids[<?php echo (int)$lote_id; ?>][]" value="<?php echo (int)$b['id']; ?>"
                                           aria-label="Usar bipagem <?php echo (int)$b['id']; ?>" checked>
                                </div>
                                <div class="bip-riscavel"><?php echo (int)$b['id']; ?></div>
                                <div class="bip-riscavel bip-pn-exp" title="<?php echo htmlspecialchars($b['part_number2']); ?>"><?php echo htmlspecialchars($b['part_number2']); ?></div>
                                <div class="bip-riscavel bip-data-hora"><?php echo htmlspecialchars(preencher_fmt_data_hora($b['data'], $b['hora'])); ?></div>
                                <div class="bip-riscavel"><?php echo htmlspecialchars($b['usuario']); ?></div>
                            </div>
                            <?php endforeach; ?>

                            <?php if ($tem_extras): ?>
                            <div class="collapse" id="<?php echo $slug_extras; ?>">
                                <?php foreach ($d['extras'] as $b): ?>
                                <?php $reservada = !empty($b['_reservada']); ?>
                                <div class="bip-row bip-grid<?php echo $reservada ? ' bip-indisponivel' : ''; ?>" data-lote-id="<?php echo (int)$lote_id; ?>" data-pn="<?php echo htmlspecialchars($pn, ENT_QUOTES); ?>">
                                    <div>
                                        <input type="checkbox" class="form-check-input chk-usar-bipagem"
                                               name="ids[<?php echo (int)$lote_id; ?>][]" value="<?php echo (int)$b['id']; ?>"
                                               aria-label="Usar bipagem <?php echo (int)$b['id']; ?><?php echo $reservada ? ' (já reservada para outro part number)' : ''; ?>"
                                               title="<?php echo $reservada ? 'Já vinculada ao preenchimento automático de outro part number' : ''; ?>"
                                               <?php echo $reservada ? 'disabled' : ''; ?>>
                                    </div>
                                    <div class="bip-riscavel"><?php echo (int)$b['id']; ?></div>
                                    <div class="bip-riscavel bip-pn-exp" title="<?php echo htmlspecialchars($b['part_number2']); ?>"><?php echo htmlspecialchars($b['part_number2']); ?></div>
                                    <div class="bip-riscavel bip-data-hora"><?php echo htmlspecialchars(preencher_fmt_data_hora($b['data'], $b['hora'])); ?></div>
                                    <div class="bip-riscavel"><?php echo htmlspecialchars($b['usuario']); ?></div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>

            <div class="d-flex gap-2 mb-4 mt-3">
                <button type="submit" class="btn btn-success btn-lg" id="btnConfirmar" <?php echo $total_sugerido === 0 ? 'disabled' : ''; ?>>
                    <i class="fas fa-check"></i> Confirmar preenchimento (<span id="btnConfirmarQtd"><?php echo $total_sugerido; ?></span> bipagem(ns))
                </button>
                <a href="dashboard.php" class="btn btn-outline-secondary btn-lg">Cancelar</a>
            </div>
        </form>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Expandir/recolher todas as notas de uma vez, usando a própria API de
        // Collapse do Bootstrap (mantém os <button> com aria-expanded corretos).
        document.getElementById('btnExpandirTudo').addEventListener('click', function() {
            document.querySelectorAll('.nota-card .collapse').forEach(el => bootstrap.Collapse.getOrCreateInstance(el).show());
        });
        document.getElementById('btnRecolherTudo').addEventListener('click', function() {
            document.querySelectorAll('.nota-card .collapse').forEach(el => bootstrap.Collapse.getOrCreateInstance(el).hide());
        });

        // Recalcula, a partir do que está de fato marcado no DOM, os totais de
        // cada PN, de cada nota e da página - única fonte de verdade para os
        // números exibidos, para nunca ficarem fora de sincronia com o que vai
        // ser enviado no submit.
        function recalcularTudo() {
            let totalVai = 0;
            let totalFaltando = 0;

            document.querySelectorAll('.nota-card').forEach(function(card) {
                let faltaTotalNota = 0;
                let vaiTotalNota = 0;

                card.querySelectorAll('.pn-row').forEach(function(row) {
                    const falta = parseInt(row.dataset.falta, 10) || 0;
                    // A lista de bipagens daquele PN (quando existe) é sempre o
                    // elemento .bip-lista logo em seguida à sua linha .pn-row.
                    const proximo = row.nextElementSibling;
                    const lista = proximo && proximo.classList.contains('bip-lista') ? proximo : null;
                    const vai = lista ? lista.querySelectorAll('.chk-usar-bipagem:checked').length : 0;

                    faltaTotalNota += falta;
                    vaiTotalNota += vai;
                    totalVai += vai;
                    totalFaltando += Math.max(0, falta - vai);

                    const restante = Math.max(0, falta - vai);
                    const statusEl = row.querySelector('.pn-status');
                    const completo = falta === 0 || vai >= falta;
                    row.querySelector('.pn-vai-preencher').textContent = vai;
                    if (statusEl) {
                        statusEl.classList.toggle('text-success', completo);
                        statusEl.classList.toggle('text-warning-emphasis', !completo);
                        statusEl.innerHTML = completo
                            ? '<i class="fas fa-check-circle"></i> Completo'
                            : '<i class="fas fa-triangle-exclamation"></i> <span class="pn-status-texto">' + (restante === 1 ? 'Faltará 1' : ('Faltarão ' + restante)) + '</span>';
                    }
                });

                const notaCompleta = faltaTotalNota === 0 || vaiTotalNota >= faltaTotalNota;
                const contador = card.querySelector('.nota-contador');
                if (contador) { contador.textContent = vaiTotalNota + '/' + faltaTotalNota; }
                const badge = card.querySelector('.nota-badge');
                if (badge) {
                    badge.classList.toggle('bg-success', notaCompleta);
                    badge.classList.toggle('bg-warning', !notaCompleta);
                    badge.classList.toggle('text-dark', !notaCompleta);
                    badge.innerHTML = notaCompleta
                        ? '<i class="fas fa-check-circle"></i> Completa'
                        : '<i class="fas fa-triangle-exclamation"></i> Faltam <span class="nota-faltam-num">' + (faltaTotalNota - vaiTotalNota) + '</span>';
                }
            });

            document.getElementById('totalVaiPreencher').textContent = totalVai;
            document.getElementById('totalFaltando').textContent = totalFaltando;
            document.getElementById('blocoTotalFaltando').classList.toggle('d-none', totalFaltando === 0);
            document.getElementById('btnConfirmarQtd').textContent = totalVai;
            document.getElementById('btnConfirmar').disabled = totalVai === 0;
        }

        // Trava em cada PN o limite de peças pedidas na nota (o "Falta" da
        // linha) - não deixa marcar mais bipagens do que isso, mesmo puxando
        // da lista de "Ver leituras". O servidor também recusa isso ao
        // confirmar (adicionar_bipagens_lote), aqui é só pra nem deixar marcar.
        function bloquearSeExcedeuLimite(chk) {
            const container = chk.closest('.bip-lista');
            const pnRow = container ? container.previousElementSibling : null;
            if (!container || !pnRow || !pnRow.classList.contains('pn-row')) { return false; }

            const falta = parseInt(pnRow.dataset.falta, 10) || 0;
            if (falta <= 0) { return false; }

            const marcadas = container.querySelectorAll('.chk-usar-bipagem:checked').length;
            if (marcadas > falta) {
                chk.checked = false;
                const statusEl = pnRow.querySelector('.pn-status');
                if (statusEl) {
                    statusEl.innerHTML = '<i class="fas fa-ban"></i> Limite da nota atingido';
                    setTimeout(recalcularTudo, 1500);
                }
                return true;
            }
            return false;
        }

        document.querySelectorAll('.chk-usar-bipagem').forEach(function(chk) {
            chk.addEventListener('change', function() {
                if (chk.checked && bloquearSeExcedeuLimite(chk)) {
                    return;
                }
                chk.closest('.bip-row').classList.toggle('bip-desmarcada', !chk.checked);
                recalcularTudo();
            });
        });

        document.getElementById('formPreencher').addEventListener('submit', function(e) {
            if (document.querySelectorAll('.chk-usar-bipagem:checked').length === 0) {
                e.preventDefault();
            }
        });
    </script>
</body>
</html>
