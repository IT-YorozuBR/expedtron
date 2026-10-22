<?php
// ===== GERADOR DE XLSX COM MÚLTIPLAS PLANILHAS =====
// Escreve um arquivo .xlsx (zip + XML OOXML) "na mão", sem depender de
// bibliotecas externas, seguindo o mesmo princípio já usado no sistema
// para LER planilhas .xlsx via ZipArchive (ver ler_pares_equivalencia_do_xlsx).
// Cada aba é um array de linhas; cada linha é um array de valores (a
// primeira linha normalmente é o cabeçalho).

function xlsx_col_letra($indice) {
    $letra = '';
    while ($indice > 0) {
        $resto = ($indice - 1) % 26;
        $letra = chr(65 + $resto) . $letra;
        $indice = intdiv($indice - 1, 26);
    }
    return $letra;
}

function xlsx_escapar($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function xlsx_montar_planilha_xml($linhas) {
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

    $numero_linha = 1;
    foreach ($linhas as $linha) {
        $xml .= '<row r="' . $numero_linha . '">';
        $numero_coluna = 1;
        foreach ($linha as $valor) {
            $ref = xlsx_col_letra($numero_coluna) . $numero_linha;
            if (is_int($valor) || is_float($valor)) {
                $xml .= '<c r="' . $ref . '"><v>' . xlsx_escapar($valor) . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_escapar($valor) . '</t></is></c>';
            }
            $numero_coluna++;
        }
        $xml .= '</row>';
        $numero_linha++;
    }

    $xml .= '</sheetData></worksheet>';
    return $xml;
}

function xlsx_content_types($quantidade_abas) {
    $overrides = '';
    for ($i = 1; $i <= $quantidade_abas; $i++) {
        $overrides .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
        '<Default Extension="xml" ContentType="application/xml"/>' .
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
        '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' .
        $overrides .
        '</Types>';
}

function xlsx_rels_raiz() {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
        '</Relationships>';
}

function xlsx_workbook_xml($nomes_abas) {
    $sheets = '';
    $i = 1;
    foreach ($nomes_abas as $nome) {
        $sheets .= '<sheet name="' . xlsx_escapar($nome) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $i++;
    }
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
        '<sheets>' . $sheets . '</sheets></workbook>';
}

function xlsx_workbook_rels($quantidade_abas) {
    $rels = '';
    for ($i = 1; $i <= $quantidade_abas; $i++) {
        $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
    }
    $rels .= '<Relationship Id="rId' . ($quantidade_abas + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>';
}

function xlsx_styles_xml() {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
        '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
        '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>' .
        '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>' .
        '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' .
        '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' .
        '<cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>' .
        '</styleSheet>';
}

// Gera e envia (download) um .xlsx com múltiplas planilhas.
// $planilhas: array associativo ['Nome da Aba' => [[linha1...], [linha2...], ...]]
function exportar_xlsx_multiplas_planilhas($planilhas, $nome_arquivo) {
    if (!class_exists('ZipArchive')) {
        die('A extensão ZipArchive do PHP não está disponível neste servidor. Não é possível gerar o arquivo .xlsx.');
    }

    // Descarta qualquer saída já bufferizada (ex.: comentários de debug do
    // log) para que nada seja misturado ao binário do .xlsx.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $arquivo_temp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($arquivo_temp, ZipArchive::OVERWRITE);

    $quantidade_abas = count($planilhas);

    $zip->addFromString('[Content_Types].xml', xlsx_content_types($quantidade_abas));
    $zip->addFromString('_rels/.rels', xlsx_rels_raiz());
    $zip->addFromString('xl/workbook.xml', xlsx_workbook_xml(array_keys($planilhas)));
    $zip->addFromString('xl/_rels/workbook.xml.rels', xlsx_workbook_rels($quantidade_abas));
    $zip->addFromString('xl/styles.xml', xlsx_styles_xml());

    $i = 1;
    foreach ($planilhas as $linhas) {
        $zip->addFromString("xl/worksheets/sheet{$i}.xml", xlsx_montar_planilha_xml($linhas));
        $i++;
    }

    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nome_arquivo . '"');
    header('Content-Length: ' . filesize($arquivo_temp));
    readfile($arquivo_temp);
    unlink($arquivo_temp);
    exit;
}
