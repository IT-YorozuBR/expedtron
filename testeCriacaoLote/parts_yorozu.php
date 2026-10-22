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

    // Fallback: se o .xlsx não pôde ser lido (ZipArchive ausente, arquivo
    // fora do lugar no Docker, estrutura inesperada), usa o snapshot embutido
    // para a tela de lotes não ficar sem a coluna de cliente.
    if (empty($mapa)) {
        $mapa = mapa_identificacao_yorozu_snapshot();
    }

    return $mapa;
}

// Snapshot embutido de "Parts Yorozu.xlsx" (código normalizado -> cliente/
// descrição). O .xlsx continua sendo a fonte de verdade; isto só entra em
// cena quando a leitura dele falha. Manter em sincronia ao atualizar a
// planilha.
function mapa_identificacao_yorozu_snapshot() {
    $linhas = [
        ['544010169R', 'RENAULT', 'FRONT HJF'],
        ['544013837R', 'RENAULT', 'FRONT XBB'],
        ['544018158R', 'RENAULT', 'FRONT X1312'],
        ['545003610R', 'RENAULT', 'TV LINK HJF'],
        ['545010033R', 'RENAULT', 'TV LINK HJF'],
        ['548626112R', 'RENAULT', 'QQLINK HJF D'],
        ['548637695R', 'RENAULT', 'QQLINK HJF E'],
        ['555012027R', 'RENAULT', 'RR HJF GEN3'],
        ['555012708R', 'RENAULT', 'RR HJF GEN1'],
        ['555017974R', 'RENAULT', 'RR BEAN X1312'],
        ['555119263R', 'RENAULT', 'H79'],
        ['555119496R', 'RENAULT', 'HJD'],
        ['555119718R', 'RENAULT', 'RR BEAM XBB'],
        ['554012728R', 'RENAULT', 'U79 PH2'],
        ['554033820R', 'RENAULT', 'U79 4X4'],
        ['544017LR0A', 'NISSAN', 'FRONT P13C'],
        ['545007LR0A', 'NISSAN', 'TV LINK P13C'],
        ['545017LR0A', 'NISSAN', 'TV LINK P13C'],
        ['545247LR0A', 'NISSAN', 'QQLINK P13C'],
        ['545257LR0A', 'NISSAN', 'QQLINK P13C'],
        ['555017LR0A', 'NISSAN', 'RR P13C'],
        ['552867LR0B', 'NISSAN', 'REVENDA'],
        ['552877LR0B', 'NISSAN', 'REVENDA'],
        ['544019LH0B', 'NISSAN', 'SPRING SEAT'],
        ['544015RA0A', 'NISSAN', 'FRONT SUSP P02F'],
        ['545005RA0D', 'NISSAN', 'TV LINK P02F'],
        ['545015RA0D', 'NISSAN', 'TV LINK P02F'],
        ['545009XA0B', 'NISSAN', 'TV LINK P02F MEX'],
        ['545019XA0B', 'NISSAN', 'TV LINK P02F MEX'],
        ['555015RA0D', 'NISSAN', 'RR P02F'],
        ['50200T14M010M1', 'HONDA', 'FR SUBFRAME 2TG'],
        ['51350T14M020', 'HONDA', 'LWR ARM LH 2TG'],
        ['51360T14M020', 'HONDA', 'LWR ARM RH 2TG'],
        ['502003M6M020M1', 'HONDA', 'FR SUBFRAME 2GN'],
        ['513503M6M020', 'HONDA', 'LWR ARM RH 2GN'],
        ['513603M6M020', 'HONDA', 'LWR ARM LH 2GN'],
        ['545005JL0A', 'NISSAN', 'LINK COMPL-FR SUSP,LWR'],
        ['545015JL0A', 'NISSAN', 'LINK COMPL-FR SUSP,LWR'],
        ['545245JL0A', 'NISSAN', 'LINK COMPL-FR SUSP,UPR'],
        ['545255JL0A', 'NISSAN', 'LINK COMPL-FR SUSP,UPR'],
        ['551105JL0A', 'NISSAN', 'LINK COMPL-LWR,RR SUSP'],
        ['551205JL0A', 'NISSAN', 'LINK COMPL-UPR,RR SUSP'],
        ['551206KL0A', 'NISSAN', 'LINK COMPL-UPR,RR SUSP'],
        ['551305JL0A', 'NISSAN', 'ROD COMPL-PANHARD'],
    ];

    $mapa = [];
    foreach ($linhas as [$codigo, $cliente, $descricao]) {
        $mapa[normalizar_codigo_parts_yorozu($codigo)] = [
            'descricao' => $descricao,
            'cliente' => $cliente,
        ];
    }
    return $mapa;
}

// ===== IDENTIFICAÇÃO DE CLIENTE POR PART NUMBER =====
// Cliente das peças do fluxo Colômbia (código Yorozu interno, termina em AY).
const CLIENTE_RENAULT_COLOMBIA = 'RENAULT COLÔMBIA';

// Clientes conhecidos, na ordem preferida de exibição/filtro.
const CLIENTES_YOROZU_CONHECIDOS = ['RENAULT', CLIENTE_RENAULT_COLOMBIA, 'NISSAN', 'HONDA'];

// Cliente de um único código, via planilha "Parts Yorozu.xlsx".
// Tenta match exato e, se falhar, match por prefixo nos dois sentidos - a
// etiqueta às vezes traz o código truncado (ex.: "50200T14M0" na bipagem vs
// "50200T14M010M1" na planilha). Retorna o nome do cliente ou null.
function cliente_por_codigo_yorozu($codigo, $mapa = null) {
    if ($mapa === null) {
        $mapa = carregar_mapa_identificacao_yorozu();
    }
    $n = normalizar_codigo_parts_yorozu((string)$codigo);
    if ($n === '') {
        return null;
    }
    if (isset($mapa[$n]) && $mapa[$n]['cliente'] !== '') {
        return $mapa[$n]['cliente'];
    }
    foreach ($mapa as $codigo_planilha => $info) {
        if (($info['cliente'] ?? '') === '') {
            continue;
        }
        if (strlen($n) >= 8 && (strpos($codigo_planilha, $n) === 0 || strpos($n, $codigo_planilha) === 0)) {
            return $info['cliente'];
        }
    }
    return null;
}

// Palpite de cliente pelo sufixo do código, para part numbers que não estão
// na planilha (a planilha tem poucas dezenas de itens). Convenções vistas na
// base: termina em "AY" = código Yorozu do fluxo Colômbia -> RENAULT COLÔMBIA
// (tem prioridade: numa bipagem Colômbia um lado é "...AY" e o outro é o
// Renault "...R"); "<9 dígitos>R" = Renault; sufixos tipo
// "LR0A"/"RA0D"/"LH0B"/"JL0A" = Nissan; códigos Honda de subframe/braço
// terminam em "M0"/"...M020"/"M010M1" ou têm "T<n>M0". Retorna cliente ou null.
function cliente_por_heuristica_sufixo($part_number1, $part_number2 = null) {
    $codigos = [
        normalizar_codigo_parts_yorozu((string)$part_number1),
        normalizar_codigo_parts_yorozu((string)$part_number2),
    ];
    foreach ($codigos as $n) {
        if ($n !== '' && preg_match('/AY$/', $n)) {
            return CLIENTE_RENAULT_COLOMBIA;
        }
    }
    foreach ($codigos as $n) {
        if ($n !== '' && preg_match('/\d{9}R$/', $n)) {
            return 'RENAULT';
        }
    }
    foreach ($codigos as $n) {
        if ($n === '') {
            continue;
        }
        if (preg_match('/[A-Z]{2}0[A-Z0-9]$/', $n)) {
            return 'NISSAN';
        }
        if (preg_match('/M0(\d0M1)?$/', $n) || preg_match('/T\d+M0/', $n)) {
            return 'HONDA';
        }
    }
    return null;
}

// Ajustes manuais de cliente por part number (tabela part_number_clientes,
// editada em clientes_partnumbers.php). Mapa código normalizado -> cliente.
// Precisa de get_auth_conn() (auth.php); se não houver conexão, devolve vazio
// e o resto da identificação segue normal.
function carregar_overrides_cliente_pn($forcar_releitura = false) {
    static $mapa = null;
    if ($mapa !== null && !$forcar_releitura) {
        return $mapa;
    }
    $mapa = [];
    if (!function_exists('get_auth_conn')) {
        return $mapa;
    }
    try {
        $conn = get_auth_conn();
        $conn->exec("CREATE TABLE IF NOT EXISTS part_number_clientes (
            codigo TEXT PRIMARY KEY,
            cliente TEXT NOT NULL,
            atualizado_por TEXT,
            atualizado_em TEXT NOT NULL
        )");
        foreach ($conn->query("SELECT codigo, cliente FROM part_number_clientes") as $r) {
            $mapa[$r['codigo']] = $r['cliente'];
        }
    } catch (Throwable $e) {
        // Sem overrides; identificação segue pela planilha/heurística.
    }
    return $mapa;
}

// Cliente de uma bipagem (par part_number1 / part_number2). Ordem:
//   0. ajuste manual (part_number_clientes) em qualquer um dos dois códigos;
//   1. match na planilha (exato ou prefixo) em qualquer um dos dois códigos;
//   2. fluxo Colômbia: troca o código pelo equivalente Renault<->Yorozu e
//      tenta a planilha de novo;
//   3. heurística por sufixo.
// Retorna o nome do cliente (ex.: "RENAULT") ou null se não der para dizer.
function cliente_da_bipagem($part_number1, $part_number2 = null) {
    $mapa = carregar_mapa_identificacao_yorozu();

    $overrides = carregar_overrides_cliente_pn();
    foreach ([$part_number1, $part_number2] as $codigo) {
        $n = normalizar_codigo_parts_yorozu((string)$codigo);
        if ($n !== '' && isset($overrides[$n])) {
            return $overrides[$n];
        }
    }

    foreach ([$part_number1, $part_number2] as $codigo) {
        $cli = cliente_por_codigo_yorozu($codigo, $mapa);
        if ($cli !== null) {
            return $cli;
        }
    }

    if (function_exists('carregar_mapa_equivalencia')) {
        $eq = carregar_mapa_equivalencia();
        foreach ([$part_number1, $part_number2] as $codigo) {
            $n = normalizar_codigo_parts_yorozu((string)$codigo);
            if ($n !== '' && isset($eq[$n])) {
                $cli = cliente_por_codigo_yorozu($eq[$n], $mapa);
                if ($cli !== null) {
                    return $cli;
                }
            }
        }
    }

    return cliente_por_heuristica_sufixo($part_number1, $part_number2);
}

// Resolve o cliente de UM part number e diz de onde veio a informação.
// Usado na tela de ajuste manual (clientes_partnumbers.php). Retorna
// ['cliente' => string|null, 'origem' => 'manual'|'planilha'|'equivalencia'|
// 'heuristica'|'nenhum'].
function classificar_cliente_codigo($codigo) {
    $n = normalizar_codigo_parts_yorozu((string)$codigo);

    $overrides = carregar_overrides_cliente_pn();
    if ($n !== '' && isset($overrides[$n])) {
        return ['cliente' => $overrides[$n], 'origem' => 'manual'];
    }

    $mapa = carregar_mapa_identificacao_yorozu();
    $cli = cliente_por_codigo_yorozu($codigo, $mapa);
    if ($cli !== null) {
        return ['cliente' => $cli, 'origem' => 'planilha'];
    }

    if (function_exists('carregar_mapa_equivalencia')) {
        $eq = carregar_mapa_equivalencia();
        if ($n !== '' && isset($eq[$n])) {
            $cli = cliente_por_codigo_yorozu($eq[$n], $mapa);
            if ($cli !== null) {
                return ['cliente' => $cli, 'origem' => 'equivalencia'];
            }
        }
    }

    $cli = cliente_por_heuristica_sufixo($codigo, $codigo);
    if ($cli !== null) {
        return ['cliente' => $cli, 'origem' => 'heuristica'];
    }

    return ['cliente' => null, 'origem' => 'nenhum'];
}

// Grava (ou remove) o ajuste manual de cliente de um part number.
// $cliente === '' ou null remove o override (volta para automático).
// Retorna true se algo mudou no banco.
function salvar_override_cliente_pn($codigo, $cliente, $usuario) {
    if (!function_exists('get_auth_conn')) {
        return false;
    }
    $n = normalizar_codigo_parts_yorozu((string)$codigo);
    if ($n === '') {
        return false;
    }
    $conn = get_auth_conn();
    $cliente = trim((string)$cliente);

    $atual = $conn->prepare("SELECT cliente FROM part_number_clientes WHERE codigo = ?");
    $atual->execute([$n]);
    $atual = $atual->fetchColumn();
    $atual = $atual === false ? null : $atual;

    if ($cliente === '') {
        if ($atual === null) {
            return false;
        }
        $conn->prepare("DELETE FROM part_number_clientes WHERE codigo = ?")->execute([$n]);
        return true;
    }

    if ($atual === $cliente) {
        return false;
    }

    $conn->prepare("
        INSERT INTO part_number_clientes (codigo, cliente, atualizado_por, atualizado_em)
        VALUES (?, ?, ?, ?)
        ON CONFLICT(codigo) DO UPDATE SET
            cliente = excluded.cliente,
            atualizado_por = excluded.atualizado_por,
            atualizado_em = excluded.atualizado_em
    ")->execute([$n, $cliente, $usuario, date('Y-m-d H:i:s')]);
    return true;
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
