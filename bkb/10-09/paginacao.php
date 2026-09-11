<?php
// ===== PAGINAÇÃO =====
// Controles de paginação (Bootstrap) reaproveitados por lotes.php e dashboard.php.
// Preserva os demais parâmetros da querystring atual ao trocar de página/tamanho.

function paginacao_montar_url($pagina, $tamanho_pagina) {
    $params = $_GET;
    $params['pagina'] = $pagina;
    $params['tamanho_pagina'] = $tamanho_pagina;
    return '?' . http_build_query($params);
}

function paginacao_html($pagina_atual, $total_paginas, $tamanho_pagina, $opcoes_tamanho_pagina) {
    echo '<nav class="d-flex justify-content-between align-items-center flex-wrap gap-2 my-3">';

    echo '<div class="d-flex align-items-center gap-2">';
    echo '<label class="mb-0 small text-muted">Itens por página:</label>';
    echo '<select class="form-select form-select-sm w-auto" onchange="window.location.href=this.value">';
    foreach ($opcoes_tamanho_pagina as $opcao) {
        $url = paginacao_montar_url(1, $opcao);
        $selecionado = $opcao === $tamanho_pagina ? 'selected' : '';
        echo '<option value="' . htmlspecialchars($url) . '" ' . $selecionado . '>' . (int)$opcao . '</option>';
    }
    echo '</select>';
    echo '</div>';

    if ($total_paginas > 1) {
        echo '<ul class="pagination pagination-sm mb-0">';

        $classe_anterior = $pagina_atual <= 1 ? 'disabled' : '';
        echo '<li class="page-item ' . $classe_anterior . '"><a class="page-link" href="' . htmlspecialchars(paginacao_montar_url(max(1, $pagina_atual - 1), $tamanho_pagina)) . '">&laquo; Anterior</a></li>';

        $inicio = max(1, $pagina_atual - 2);
        $fim = min($total_paginas, $pagina_atual + 2);

        if ($inicio > 1) {
            echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(paginacao_montar_url(1, $tamanho_pagina)) . '">1</a></li>';
            if ($inicio > 2) {
                echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
        }

        for ($p = $inicio; $p <= $fim; $p++) {
            $ativo = $p === $pagina_atual ? 'active' : '';
            echo '<li class="page-item ' . $ativo . '"><a class="page-link" href="' . htmlspecialchars(paginacao_montar_url($p, $tamanho_pagina)) . '">' . $p . '</a></li>';
        }

        if ($fim < $total_paginas) {
            if ($fim < $total_paginas - 1) {
                echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
            echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(paginacao_montar_url($total_paginas, $tamanho_pagina)) . '">' . $total_paginas . '</a></li>';
        }

        $classe_proxima = $pagina_atual >= $total_paginas ? 'disabled' : '';
        echo '<li class="page-item ' . $classe_proxima . '"><a class="page-link" href="' . htmlspecialchars(paginacao_montar_url(min($total_paginas, $pagina_atual + 1), $tamanho_pagina)) . '">Próxima &raquo;</a></li>';

        echo '</ul>';
    } else {
        echo '<span></span>';
    }

    echo '</nav>';
}

// Calcula página atual (clamped) e offset a partir de $_GET e do total de itens.
function paginacao_calcular($total_itens, $opcoes_tamanho_pagina, $tamanho_pagina_padrao) {
    $tamanho_pagina = (int)($_GET['tamanho_pagina'] ?? $tamanho_pagina_padrao);
    if (!in_array($tamanho_pagina, $opcoes_tamanho_pagina, true)) {
        $tamanho_pagina = $tamanho_pagina_padrao;
    }

    $total_paginas = max(1, (int)ceil($total_itens / $tamanho_pagina));

    $pagina_atual = (int)($_GET['pagina'] ?? 1);
    if ($pagina_atual < 1) {
        $pagina_atual = 1;
    }
    if ($pagina_atual > $total_paginas) {
        $pagina_atual = $total_paginas;
    }

    $offset = ($pagina_atual - 1) * $tamanho_pagina;

    return [
        'tamanho_pagina' => $tamanho_pagina,
        'total_paginas' => $total_paginas,
        'pagina_atual' => $pagina_atual,
        'offset' => $offset,
    ];
}

// Agrupa uma lista de linhas de 'validacoes' (já filtrada/ordenada) por
// part_number1, preservando a ordem original entre grupos (pela primeira
// aparição de cada part number) e dentro de cada grupo. Usada por
// leituras.php, lotes.php e lote_bipagens.php para exibir listas grandes
// retraídas por part number (um grupo por PN, expansível), em vez de uma
// linha solta por bipagem.
function agrupar_por_part_number(array $linhas) {
    $grupos = [];
    foreach ($linhas as $l) {
        $pn = $l['part_number1'];
        if (!isset($grupos[$pn])) {
            $grupos[$pn] = [];
        }
        $grupos[$pn][] = $l;
    }
    return $grupos;
}
