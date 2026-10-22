<?php
// ===== MAPA DE EQUIVALÊNCIA DE CÓDIGOS (COLÔMBIA) =====
// Compartilhado por Expedicao.php (validação da bipagem) e leituras.php
// (diferenciação visual de leituras que vieram do fluxo Colômbia).
// Lê codigos_yorozu_colombia.xlsx (colunas: PART NO RENAULT / PART NO YOROZU)
// e monta um mapa bidirecional código normalizado -> código equivalente.

define('ARQUIVO_CODIGOS_EQUIVALENCIA', __DIR__ . '/codigos_yorozu_colombia.xlsx');

// Snapshot dos códigos da planilha, usado quando a extensão ZipArchive não está disponível no servidor
function mapa_equivalencia_snapshot() {
    return [
        ['758258276R', '54401V206AY'], ['510210646R', '54401U610AY'], ['544145529R', '54401U611AY'],
        ['548315238R', '54401Z602AY'], ['548303541R', '54401Z603AY'], ['751224729R', '54401W539AY'],
        ['751227677R', '54401U612AY'], ['751231623R', '54401U613AY'], ['751223992R', '54401W954AY'],
        ['751231015R', '54401W953AY'], ['546605131R', '54401W955AY'], ['546616388R', '54401W956AY'],
        ['554B41657R', '55511Y862AY'], ['552450959R', '55511U597AY'], ['552452903R', '55511U598AY'],
        ['554239250R', '55511V629AY'], ['555924859R', '55511U599AY'], ['555931712R', '55511U600AY'],
        ['552633391R', '55511U602AY'], ['552627336R', '55511U603AY'], ['555097538R', '55511Y863AY'],
        ['555104783R', '55511Y864AY'], ['554333453R', '55511Y162AY'], ['555103574R', '55511Y163AY'],
        ['555185335R', '55511V346AY'], ['552450191R', '55511W815AY'], ['552456970R', '55511W816AY'],
        ['554B46175R', '55511Y865AY'],
    ];
}

// Lê os pares de código diretamente do codigos_yorozu_colombia.xlsx (formato .xlsx = zip + XML)
function ler_pares_equivalencia_do_xlsx($caminho) {
    if (!class_exists('ZipArchive') || !file_exists($caminho)) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($caminho) !== true) {
        return false;
    }

    // Namespace do OOXML pode vir com ou sem prefixo (<row> ou <x:row>) dependendo de quem gerou o arquivo;
    // XPath com namespace registrado por URI funciona nos dois casos.
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    $strings_compartilhadas = [];
    $xml_strings = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml_strings !== false) {
        $sx = simplexml_load_string($xml_strings);
        $sx->registerXPathNamespace('x', $ns);
        foreach ($sx->xpath('//x:si') as $si) {
            $textos = $si->xpath('.//x:t');
            $strings_compartilhadas[] = implode('', array_map(fn($t) => (string)$t, $textos));
        }
    }

    $xml_planilha = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($xml_planilha === false) {
        return false;
    }

    $sx = simplexml_load_string($xml_planilha);
    $sx->registerXPathNamespace('x', $ns);
    $linhas = [];
    foreach ($sx->xpath('//x:sheetData/x:row') as $row) {
        $celulas = [];
        foreach ($row->xpath('x:c') as $c) {
            preg_match('/([A-Z]+)(\d+)/', (string)$c['r'], $m);
            $valores_v = $c->xpath('x:v');
            $valor = !empty($valores_v) ? (string)$valores_v[0] : '';
            if ((string)$c['t'] === 's') {
                $valor = $strings_compartilhadas[(int)$valor] ?? '';
            }
            $celulas[$m[1]] = $valor;
        }
        $linhas[] = $celulas;
    }

    array_shift($linhas); // remove cabeçalho (PART NO RENAULT / PART NO YOROZU)

    $pares = [];
    foreach ($linhas as $l) {
        if (!empty($l['A']) && !empty($l['B'])) {
            $pares[] = [$l['A'], $l['B']];
        }
    }
    return $pares;
}

// Monta o mapa de equivalência bidirecional: cada código normalizado aponta para o seu equivalente
function carregar_mapa_equivalencia() {
    static $mapa = null;
    if ($mapa !== null) {
        return $mapa;
    }

    $pares = ler_pares_equivalencia_do_xlsx(ARQUIVO_CODIGOS_EQUIVALENCIA);
    if ($pares === false || empty($pares)) {
        $pares = mapa_equivalencia_snapshot();
        if (function_exists('log_message')) {
            log_message("warning", "Não foi possível ler " . ARQUIVO_CODIGOS_EQUIVALENCIA . " (ZipArchive indisponível, arquivo ausente ou estrutura inesperada). Usando snapshot interno de códigos equivalentes.");
        }
    }

    $mapa = [];
    foreach ($pares as [$codigo_a, $codigo_b]) {
        $a = strtoupper(preg_replace('/[^A-Z0-9]/', '', $codigo_a));
        $b = strtoupper(preg_replace('/[^A-Z0-9]/', '', $codigo_b));
        if ($a === '' || $b === '') {
            continue;
        }
        $mapa[$a] = $b;
        $mapa[$b] = $a;
    }
    return $mapa;
}

// Indica se uma leitura já registrada (part_number1 = esperado da produção,
// part_number2 = encontrado na expedição) veio do fluxo de equivalência
// Colômbia: ou o próprio código de produção é um código curto de
// equivalência conhecido, ou o código encontrado na expedição é o
// equivalente (Renault<->Yorozu) do código esperado.
function leitura_eh_colombia($part_number1, $part_number2, $mapa_equivalencia) {
    $pn1 = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$part_number1));
    $pn2 = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$part_number2));

    if ($pn1 !== '' && array_key_exists($pn1, $mapa_equivalencia)) {
        return true;
    }

    if ($pn1 !== '' && $pn2 !== '' && $pn2 !== $pn1 && ($mapa_equivalencia[$pn1] ?? null) === $pn2) {
        return true;
    }

    return false;
}

// Para as telas de montagem de lote: dado o part_number1 / part_number2
// gravados, decide o que EXIBIR como "Part Number Produção".
//
// No fluxo Colômbia SEMPRE existem dois códigos do mesmo item: o NOSSO
// (Yorozu, termina em 'AY') e o do CLIENTE (Renault, termina em 'R'). A ordem
// em que caem em part_number1/part_number2 VARIA conforme qual etiqueta trouxe
// cada um:
//   - etiqueta de produção Yorozu + expedição Renault  -> pn1 = Yorozu, pn2 = Renault
//   - etiqueta de produção Renault + expedição Yorozu  -> pn1 = Renault, pn2 = Yorozu
// Por isso a separação é pelo SUFIXO do código, nunca pela coluna. O que faltar
// (ex: pn2 = '-' em linha DUPLICADO) é resolvido pelo mapa de equivalência.
//
// Retorna:
//   [
//     'part_number'          => nosso Part Number Yorozu/Brasil,
//     'part_number_cliente'  => código do cliente (Renault) - badge principal no fluxo Colômbia,
//     'eh_colombia'          => bool,
//   ]
// APENAS exibição - não altera nada gravado no banco nem o payload do lote,
// que continua usando os IDs das bipagens.
function pn_exibicao_lote($part_number1, $part_number2, $mapa_equivalencia) {
    $limpar = function ($s) {
        return strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$s));
    };
    $eh_colombia = leitura_eh_colombia($part_number1, $part_number2, $mapa_equivalencia);

    if (!$eh_colombia) {
        return [
            'part_number' => $part_number1,
            'part_number_cliente' => $part_number1,
            'eh_colombia' => false,
        ];
    }

    $yorozu = '';
    $renault = '';
    foreach ([$part_number1, $part_number2] as $codigo) {
        $norm = $limpar($codigo);
        if ($norm === '' || $norm === '-') {
            continue;
        }
        if (substr($norm, -2) === 'AY') {
            $yorozu = $yorozu !== '' ? $yorozu : $codigo;
        } else {
            $renault = $renault !== '' ? $renault : $codigo;
        }
    }
    // Completa pelo mapa de equivalência (bidirecional, normalizado) o que faltou.
    if ($yorozu === '' && $renault !== '') {
        $yorozu = $mapa_equivalencia[$limpar($renault)] ?? '';
    }
    if ($renault === '' && $yorozu !== '') {
        $renault = $mapa_equivalencia[$limpar($yorozu)] ?? '';
    }
    // Fallback final: se ainda faltar algum, usa o que houver (nunca vazio).
    if ($renault === '') {
        $renault = $yorozu !== '' ? $yorozu : $part_number1;
    }
    if ($yorozu === '') {
        $yorozu = $renault;
    }

    return [
        'part_number' => $yorozu,
        'part_number_cliente' => $renault,
        'eh_colombia' => true,
    ];
}
