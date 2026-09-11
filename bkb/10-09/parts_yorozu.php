<?php
// ===== IDENTIFICAÇÃO DE PART NUMBER (Parts Yorozu.xlsx) =====
// Lê a planilha "Parts Yorozu.xlsx" (colunas: PART NUMBER, DESCRIÇÃO,
// CLIENTE) e monta um mapa normalizado de part number -> descrição/cliente,
// usado para enriquecer o relatório exportado.
//
// Usa DOMDocument/DOMXPath (em vez de SimpleXML) porque SimpleXML não
// propaga registerXPathNamespace() para os nós filhos retornados por um
// xpath() anterior - com um namespace padrão (sem prefixo) como o desta
// planilha, isso falha silenciosamente/gera warning ao consultar os nós
// filhos. DOMXPath não tem essa limitação.

define('ARQUIVO_IDENTIFICACAO_PARTS_YOROZU', __DIR__ . '/Parts Yorozu.xlsx');

function normalizar_codigo_parts_yorozu($codigo) {
    return strtoupper(preg_replace('/[^A-Z0-9]/i', '', $codigo));
}

function ler_linhas_planilha_xlsx($caminho_arquivo, $planilha = 'xl/worksheets/sheet1.xml') {
    if (!class_exists('ZipArchive') || !file_exists($caminho_arquivo)) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($caminho_arquivo) !== true) {
        return false;
    }

    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    $strings_compartilhadas = [];
    $xml_strings = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml_strings !== false) {
        $doc = new DOMDocument();
        $doc->loadXML($xml_strings);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('x', $ns);
        foreach ($xpath->query('//x:si') as $si) {
            $textos = $xpath->query('.//x:t', $si);
            $texto = '';
            foreach ($textos as $t) {
                $texto .= $t->textContent;
            }
            $strings_compartilhadas[] = $texto;
        }
    }

    $xml_planilha = $zip->getFromName($planilha);
    $zip->close();
    if ($xml_planilha === false) {
        return false;
    }

    $doc = new DOMDocument();
    $doc->loadXML($xml_planilha);
    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('x', $ns);

    $linhas = [];
    foreach ($xpath->query('//x:sheetData/x:row') as $row) {
        $celulas = [];
        foreach ($xpath->query('x:c', $row) as $c) {
            preg_match('/([A-Z]+)(\d+)/', $c->getAttribute('r'), $m);
            $coluna = $m[1] ?? null;
            if ($coluna === null) {
                continue;
            }
            $no_valor = $xpath->query('x:v', $c)->item(0);
            $valor = $no_valor !== null ? $no_valor->textContent : '';
            if ($c->getAttribute('t') === 's') {
                $valor = $strings_compartilhadas[(int)$valor] ?? '';
            }
            $celulas[$coluna] = $valor;
        }
        $linhas[] = $celulas;
    }

    return $linhas;
}

// Monta o mapa: código normalizado -> ['descricao' => ..., 'cliente' => ...]
function carregar_mapa_identificacao_yorozu() {
    static $mapa = null;
    if ($mapa !== null) {
        return $mapa;
    }

    $mapa = [];
    $linhas = ler_linhas_planilha_xlsx(ARQUIVO_IDENTIFICACAO_PARTS_YOROZU);
    if ($linhas === false || empty($linhas)) {
        if (function_exists('log_message')) {
            log_message('warning', 'Não foi possível ler Parts Yorozu.xlsx. Relatórios sairão sem a coluna de identificação.');
        }
        return $mapa;
    }

    array_shift($linhas); // remove cabeçalho (PART NUMBER / DESCRIÇÃO / CLIENTE)

    foreach ($linhas as $l) {
        $codigo = trim($l['A'] ?? '');
        if ($codigo === '') {
            continue;
        }
        $codigo_normalizado = normalizar_codigo_parts_yorozu($codigo);
        if ($codigo_normalizado === '') {
            continue;
        }
        $mapa[$codigo_normalizado] = [
            'descricao' => trim($l['B'] ?? ''),
            'cliente' => trim($l['C'] ?? ''),
        ];
    }

    return $mapa;
}

// Busca a identificação de um part number, tentando primeiro o código
// principal e depois um código alternativo (ex.: equivalente encontrado
// na etiqueta de expedição).
function identificar_part_number_yorozu($codigo_principal, $codigo_alternativo = null) {
    $mapa = carregar_mapa_identificacao_yorozu();

    $codigo = normalizar_codigo_parts_yorozu((string)$codigo_principal);
    if ($codigo !== '' && isset($mapa[$codigo])) {
        return $mapa[$codigo];
    }

    if ($codigo_alternativo !== null) {
        $codigo_alt = normalizar_codigo_parts_yorozu((string)$codigo_alternativo);
        if ($codigo_alt !== '' && isset($mapa[$codigo_alt])) {
            return $mapa[$codigo_alt];
        }
    }

    return null;
}
