<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/paginacao.php';
require_once __DIR__ . '/parts_yorozu.php';
require_once __DIR__ . '/codigos_equivalencia.php';
exigir_lider();

$conn = get_auth_conn();
$erro = null;
$sucesso = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'criar_lote') {
    $ids = $_POST['ids'] ?? [];

    $resultado = criar_lote($ids, usuario_logado());
    if (is_array($resultado)) {
        $sucesso = "Lote <strong>" . htmlspecialchars($resultado['nome']) . "</strong> criado com sucesso (" . count($ids) . " bipagem(ns)), em " . htmlspecialchars($resultado['criado_em']) . ".";
    } else {
        $erro = $resultado;
    }
}

// Só bipagens LIBERADAS entram em lote - as REJEITADAS não representam
// carga expedida e não devem aparecer aqui nem poder ser agrupadas. Também
// exclui bipagens não elegíveis (ver coluna 'elegivel_lote' em Expedicao.php)
// - dados históricos importados de outro sistema, que não devem ser
// misturados com bipagens novas na hora de montar um lote.
//
// Exibição agrupada por part number (ver agrupar_por_part_number() em
// paginacao.php) - por isso busca TODAS as livres de uma vez (sem LIMIT no
// SQL) e pagina por GRUPO em PHP, não por linha. Isso é seguro porque
// 'elegivel_lote = 1' já limita o conjunto às bipagens realmente novas (o
// histórico importado, que pode ter dezenas de milhares de linhas, nunca
// entra aqui).
$stmt_livres_todas = $conn->query("SELECT * FROM validacoes WHERE lote_nome IS NULL AND resultado = 'LIBERADO' AND elegivel_lote = 1 ORDER BY id DESC");
$bipagens_livres_todas = $stmt_livres_todas->fetchAll(PDO::FETCH_ASSOC);
$total_livres = count($bipagens_livres_todas);

// Mapa de equivalência Renault<->Yorozu (Colômbia). Usado só para EXIBIR o PN
// Brasil equivalente nas linhas/grupos que vieram do fluxo Colômbia - ver
// pn_exibicao_lote() e lotes_badge_pn_producao() abaixo.
$mapa_equivalencia = carregar_mapa_equivalencia();

$grupos_livres = agrupar_por_part_number($bipagens_livres_todas);
$total_grupos_livres = count($grupos_livres);

$opcoes_tamanho_pagina = [25, 50, 100, 300];
$pg = paginacao_calcular($total_grupos_livres, $opcoes_tamanho_pagina, 50);
$grupos_livres_pagina = array_slice($grupos_livres, $pg['offset'], $pg['tamanho_pagina'], true);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Criação de Lotes - Sistema de Validação de Expedição YAB</title>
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
        .barra-acoes {
            position: sticky;
            top: 0;
            background: white;
            padding: 12px 15px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 15px;
            z-index: 10;
        }
        .grupo-header {
            background-color: #f8f9fa;
        }
        .grupo-header td[role="button"] {
            cursor: pointer;
            user-select: none;
        }
        .grupo-toggle-icon {
            transition: transform 0.2s ease;
            color: #6c757d;
        }
        .grupo-header td[aria-expanded="true"] .grupo-toggle-icon {
            transform: rotate(90deg);
        }
        .grupo-subtabela {
            background-color: white;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-boxes"></i> Criação de Lotes</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="leituras.php" class="btn btn-outline-light me-2"><i class="fas fa-list-check"></i> Leituras</a>
                <a href="partnumbers_duplos.php" class="btn btn-outline-light me-2"><i class="fas fa-copy"></i> Etiqueta Dupla</a>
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

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>

        <form method="POST" action="" id="formCriarLote">
            <input type="hidden" name="action" value="criar_lote">

            <div class="barra-acoes d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="selecionarTodos">
                    <label class="form-check-label fw-bold" for="selecionarTodos">Selecionar Todos (exibidas)</label>
                </div>
                <div>
                    <span class="badge bg-secondary" id="contadorSelecionados">0 selecionada(s)</span>
                    <button type="submit" class="btn btn-primary" id="btnCriarLote" disabled>
                        <i class="fas fa-box-open"></i> Criar Lote
                    </button>
                </div>
            </div>

            <?php
            // Monta os badges do "Part Number Produção": badge escuro com o
            // código bipado na produção (normalmente o Renault); quando a
            // bipagem veio do fluxo Colômbia, acrescenta um selo
            // "🇨🇴 COLÔMBIA: <código equivalente Yorozu>". Só exibição.
            function lotes_badge_pn_producao($part_number1, $part_number2, $mapa_equivalencia, $classe = 'bg-dark') {
                $info = pn_exibicao_lote($part_number1, $part_number2, $mapa_equivalencia);
                $html = '<span class="badge ' . $classe . '">' . htmlspecialchars($info['part_number_cliente']) . '</span>';
                if ($info['eh_colombia']) {
                    $selo = '🇨🇴 COLÔMBIA';
                    if (!empty($info['part_number']) && $info['part_number'] !== $info['part_number_cliente']) {
                        $selo .= ': ' . htmlspecialchars($info['part_number']);
                    }
                    $html .= ' <span class="badge bg-warning text-dark">' . $selo . '</span>';
                }
                return $html;
            }

            // Renderiza a linha de UMA bipagem livre (checkbox + dados), reaproveitado
            // dentro de cada grupo expandido.
            function lotes_renderizar_linha($b, $mapa_equivalencia) {
                $identificacao_yorozu = identificar_part_number_yorozu($b['part_number1'], $b['part_number2']);
                ?>
                <tr>
                    <td>
                        <input type="checkbox" class="form-check-input chk-bipagem" name="ids[]" value="<?php echo (int)$b['id']; ?>">
                    </td>
                    <td><?php echo (int)$b['id']; ?></td>
                    <td>
                        <?php echo lotes_badge_pn_producao($b['part_number1'], $b['part_number2'], $mapa_equivalencia); ?>
                        <?php if ((int)$b['etiquetas_lidas'] > 1): ?>
                        <span class="badge bg-info text-dark" title="<?php echo (int)$b['etiquetas_lidas']; ?> etiquetas lidas para esta peça, contadas como 1 bipagem">
                            <i class="fas fa-copy"></i> x<?php echo (int)$b['etiquetas_lidas']; ?>
                        </span>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($b['part_number2']); ?></span></td>
                    <td>
                        <?php if ($b['resultado'] === 'LIBERADO'): ?>
                        <span class="badge bg-success">LIBERADO</span>
                        <?php else: ?>
                        <span class="badge bg-danger">REJEITADO</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo htmlspecialchars($identificacao_yorozu['descricao'] ?? '-'); ?></td>
                    <td><?php echo htmlspecialchars($identificacao_yorozu['cliente'] ?? '-'); ?></td>
                    <td><?php echo htmlspecialchars($b['data']); ?></td>
                    <td><?php echo htmlspecialchars($b['hora']); ?></td>
                    <td><?php echo htmlspecialchars($b['usuario']); ?></td>
                </tr>
                <?php
            }
            ?>

            <div class="card">
                <div class="card-header fw-bold">
                    <i class="fas fa-list"></i> Bipagens sem Lote, agrupadas por Part Number — página <?php echo $pg['pagina_atual']; ?> de <?php echo $pg['total_paginas']; ?> (<?php echo $total_grupos_livres; ?> part number(s), <?php echo $total_livres; ?> bipagem(ns) no total)
                </div>
                <div class="card-body p-0">
                    <?php if (empty($grupos_livres_pagina)): ?>
                    <div class="alert alert-info m-3 mb-0 text-center">
                        <i class="fas fa-check-circle"></i> Não há bipagens livres no momento. Todas já estão em algum lote.
                    </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>ID</th>
                                    <th>Part Number Produção</th>
                                    <th>Part Number Expedição</th>
                                    <th>Resultado</th>
                                    <th>Descrição</th>
                                    <th>Cliente</th>
                                    <th>Data</th>
                                    <th>Hora</th>
                                    <th>Usuário</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($grupos_livres_pagina as $pn_grupo => $linhas_grupo): ?>
                                <?php $slug_grupo = 'grupo-lote-' . md5($pn_grupo); ?>
                                <?php $primeira_linha_grupo = reset($linhas_grupo); ?>
                                <tr class="grupo-header">
                                    <td>
                                        <input type="checkbox" class="form-check-input chk-grupo" title="Selecionar todas as bipagens deste part number" data-grupo="<?php echo $slug_grupo; ?>">
                                    </td>
                                    <td colspan="9" role="button" data-bs-toggle="collapse" data-bs-target="#<?php echo $slug_grupo; ?>" aria-expanded="false" aria-controls="<?php echo $slug_grupo; ?>">
                                        <i class="fas fa-chevron-right grupo-toggle-icon"></i>
                                        <?php echo lotes_badge_pn_producao($pn_grupo, $primeira_linha_grupo['part_number2'] ?? '', $mapa_equivalencia, 'bg-dark fs-6'); ?>
                                        <span class="badge bg-secondary"><?php echo count($linhas_grupo); ?> bipagem(ns)</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="10" class="p-0 border-0">
                                        <div class="collapse" id="<?php echo $slug_grupo; ?>">
                                            <table class="table table-striped table-sm mb-0 grupo-subtabela">
                                                <tbody>
                                                    <?php foreach ($linhas_grupo as $b): ?>
                                                    <?php lotes_renderizar_linha($b, $mapa_equivalencia); ?>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <?php paginacao_html($pg['pagina_atual'], $pg['total_paginas'], $pg['tamanho_pagina'], $opcoes_tamanho_pagina); ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const checkboxTodos = document.getElementById('selecionarTodos');
        const checkboxesBipagens = document.querySelectorAll('.chk-bipagem');
        const checkboxesGrupo = document.querySelectorAll('.chk-grupo');
        const contador = document.getElementById('contadorSelecionados');
        const btnCriarLote = document.getElementById('btnCriarLote');

        function atualizarContador() {
            const marcados = document.querySelectorAll('.chk-bipagem:checked').length;
            contador.textContent = marcados + ' selecionada(s)';
            btnCriarLote.disabled = marcados === 0;
        }

        checkboxTodos?.addEventListener('change', function() {
            checkboxesBipagens.forEach(chk => chk.checked = checkboxTodos.checked);
            checkboxesGrupo.forEach(chk => chk.checked = checkboxTodos.checked);
            atualizarContador();
        });

        checkboxesBipagens.forEach(chk => chk.addEventListener('change', atualizarContador));

        // Checkbox do cabeçalho de cada grupo: marca/desmarca todas as
        // bipagens daquele part number de uma vez, sem precisar expandir o
        // grupo pra clicar uma por uma.
        checkboxesGrupo.forEach(chkGrupo => chkGrupo.addEventListener('change', function() {
            const container = document.getElementById(chkGrupo.dataset.grupo);
            container?.querySelectorAll('.chk-bipagem').forEach(chk => chk.checked = chkGrupo.checked);
            atualizarContador();
        }));

        document.getElementById('formCriarLote').addEventListener('submit', function(e) {
            const marcados = document.querySelectorAll('.chk-bipagem:checked').length;
            if (marcados === 0) {
                e.preventDefault();
                return;
            }
            if (!confirm('Criar lote com ' + marcados + ' bipagem(ns) selecionada(s)?')) {
                e.preventDefault();
            }
        });
    </script>
</body>
</html>
