<?php
// ===== SISTEMA DE VALIDAÇÃO DE PART NUMBER =====
// Versão 5.0-TESTE - Mínimo de 13 caracteres na etiqueta de produção,
// com exceção para códigos curtos que batem EXATAMENTE com um código
// de equivalência conhecido (Renault <-> Yorozu)
// Arquivo único com todas as funcionalidades

// Bufferiza a saída para que os echos de debug do log não quebrem os header() de redirecionamento
ob_start();

// Iniciar sessão
session_start();

// CONFIGURAR TIMEZONE PARA HORÁRIO CORRETO - BRASIL (SÃO PAULO)
date_default_timezone_set('America/Sao_Paulo');

// ===== LOGIN (opcional nesta página) =====
// Fornece usuario_logado()/usuario_e_admin(), usados no menu abaixo para
// mostrar Entrar/Sair e o link de gerenciamento de usuários. Login continua
// não sendo obrigatório para bipar: quem não logar cai em 'SISTEMA' (ver
// $_SESSION['usuario'] ?? 'SISTEMA' mais abaixo).
require_once __DIR__ . '/auth.php';

// Configurações do sistema
define('DB_FILE', 'ValidacaoPN.db');
define('LOG_DIR', 'logs');
define('LOG_FILE', LOG_DIR . '/sistema_validacao.log');

// ===== CONFIGURAÇÃO DE LOGS =====
function setup_logging() {
    if (!file_exists(LOG_DIR)) {
        mkdir(LOG_DIR, 0777, true);
    }
    
    if (!file_exists(LOG_FILE)) {
        $initial_log = "=" . str_repeat("=", 58) . "\n" .
                      "SISTEMA DE VALIDAÇÃO DE PART NUMBER - INICIADO\n" .
                      "=" . str_repeat("=", 58) . "\n";
        file_put_contents(LOG_FILE, $initial_log);
    }
    
    return LOG_FILE;
}

// Função para registrar logs
function log_message($level, $message) {
    $log_file = setup_logging();
    $timestamp = date('Y-m-d H:i:s');
    $level_padded = str_pad(strtoupper($level), 8);
    
    $formatted_message = "$timestamp | $level_padded | $message\n";
    file_put_contents($log_file, $formatted_message, FILE_APPEND);
    
    // Também exibir no console (para depuração)
    if (php_sapi_name() !== 'cli') {
        echo "<!-- LOG: $formatted_message -->";
    }
}

// Inicializar logs
log_message("info", "Sistema de validação de Part Number iniciado");

// ===== CONEXÃO COM BANCO DE DADOS =====
try {
    $conn = new PDO("sqlite:" . DB_FILE);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Verificar se a tabela existe e suas colunas
    $table_info = $conn->query("PRAGMA table_info(validacoes)")->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($table_info)) {
        // Criar tabela completa se não existir
        $sql = "CREATE TABLE IF NOT EXISTS validacoes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            part_number1 TEXT,
            part_number2 TEXT,
            resultado TEXT,
            data TEXT,
            hora TEXT,
            usuario TEXT,
            codigo_expedicao TEXT
        )";
        $conn->exec($sql);
        log_message("info", "Tabela 'validacoes' criada com todas as colunas");
    } else {
        // Verificar se a coluna codigo_expedicao existe
        $coluna_existe = false;
        foreach ($table_info as $coluna) {
            if ($coluna['name'] === 'codigo_expedicao') {
                $coluna_existe = true;
                break;
            }
        }
        
        // Adicionar coluna se não existir
        if (!$coluna_existe) {
            $conn->exec("ALTER TABLE validacoes ADD COLUMN codigo_expedicao TEXT");
            log_message("info", "Coluna 'codigo_expedicao' adicionada à tabela");
        }
    }
    
    log_message("info", "Banco de dados conectado com sucesso");
    
} catch(PDOException $e) {
    log_message("error", "Erro ao conectar ao banco de dados: " . $e->getMessage());
    die("Erro no banco de dados. Verifique os logs.");
}

// ===== EQUIVALÊNCIA DE CÓDIGOS (RENAULT <-> YOROZU) =====
define('ARQUIVO_CODIGOS_EQUIVALENCIA', 'codigos_yorozu_colombia.xlsx');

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
        log_message("warning", "Não foi possível ler " . ARQUIVO_CODIGOS_EQUIVALENCIA . " (ZipArchive indisponível, arquivo ausente ou estrutura inesperada). Usando snapshot interno de códigos equivalentes.");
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

// Verifica se uma etiqueta curta (< 13 caracteres) é EXATAMENTE um dos códigos
// de equivalência conhecidos (Renault ou Yorozu), ignorando um eventual prefixo
// de letras solto antes do código (ex: "P758258276R" -> "758258276R").
// Usada como única exceção ao mínimo de 13 caracteres nesta versão de teste.
function eh_codigo_equivalencia_exato($etiqueta) {
    $sem_prefixo = preg_replace('/^[^0-9]+/', '', $etiqueta);
    $codigo = $sem_prefixo !== '' ? $sem_prefixo : $etiqueta;
    $codigo = strtoupper(preg_replace('/[^A-Z0-9]/', '', $codigo));

    $mapa_equivalencia = carregar_mapa_equivalencia();
    return array_key_exists($codigo, $mapa_equivalencia) ? $codigo : false;
}

// ===== FUNÇÕES AUXILIARES =====
function extrair_part_number_etiqueta_producao($etiqueta) {
    // Etiquetas longas seguem layout fixo: o Part Number começa na posição 3.
    // O comprimento varia por fabricante: Yorozu tem 11 caracteres e termina
    // em "AY"; Renault tem 10 caracteres e termina em "R". Detecta pelo
    // sufixo do próprio código (não depende de o código já estar cadastrado
    // no mapa de equivalência), com fallback para o layout de 10 caracteres.
    if (strlen($etiqueta) >= 13) {
        $corpo = strtoupper(substr($etiqueta, 3));
        if (preg_match('/^[A-Z0-9]{9}AY/', $corpo, $m)) {
            return $m[0];
        }
        if (preg_match('/^[A-Z0-9]{9}R/', $corpo, $m)) {
            return $m[0];
        }
        // Sufixo não reconhecido: mantém o comportamento original (10 caracteres)
        return substr($etiqueta, 3, 10);
    }
    // Exceção ao layout longo: código curto que é EXATAMENTE um código de equivalência
    // conhecido (Renault/Yorozu), possivelmente com um prefixo de letras solto (ex: "P758258276R")
    $codigo_equivalente_exato = eh_codigo_equivalencia_exato($etiqueta);
    if ($codigo_equivalente_exato !== false) {
        return $codigo_equivalente_exato;
    }
    return false;
}

function validar_part_number_etiqueta_expedicao($codigo_expedicao, $part_number_esperado) {
    // Valida se o part number está contido no código de expedição
    // Campo livre - busca o part number em qualquer posição do código
    
    $codigo_upper = strtoupper($codigo_expedicao);
    $pn_esperado_upper = strtoupper($part_number_esperado);
    
    // Verifica se o part number está contido no código de expedição
    $posicao = strpos($codigo_upper, $pn_esperado_upper);
    if ($posicao !== false) {
        return [
            'encontrado' => true,
            'posicao' => $posicao,
            'part_number_encontrado' => $pn_esperado_upper
        ];
    }
    
    // Tenta encontrar por similaridade (para códigos com formatação diferente)
    $codigo_sem_espacos = preg_replace('/[^A-Z0-9]/', '', $codigo_upper);
    $pn_sem_espacos = preg_replace('/[^A-Z0-9]/', '', $pn_esperado_upper);
    
    $posicao = strpos($codigo_sem_espacos, $pn_sem_espacos);
    if ($posicao !== false) {
        return [
            'encontrado' => true,
            'posicao' => $posicao,
            'part_number_encontrado' => $pn_sem_espacos,
            'observacao' => 'Part Number encontrado após remoção de caracteres especiais'
        ];
    }

    // Tenta pelo código equivalente (ex: Part Number Yorozu <-> Part Number Renault)
    $mapa_equivalencia = carregar_mapa_equivalencia();
    $codigo_equivalente = $mapa_equivalencia[$pn_sem_espacos] ?? null;
    if ($codigo_equivalente !== null) {
        $posicao = strpos($codigo_sem_espacos, $codigo_equivalente);
        if ($posicao !== false) {
            return [
                'encontrado' => true,
                'posicao' => $posicao,
                'part_number_encontrado' => $codigo_equivalente,
                'origem' => 'COLOMBIA',
                'observacao' => "[COLÔMBIA] Part Number equivalente reconhecido ($pn_sem_espacos = $codigo_equivalente)"
            ];
        }
    }

    return [
        'encontrado' => false,
        'codigo_buscado' => $codigo_upper,
        'part_number_esperado' => $pn_esperado_upper
    ];
}

function mostrar_modal_erro($mensagem) {
    $_SESSION['modal_erro'] = [
        'titulo' => 'ERRO - PART NUMBER INCORRETO',
        'mensagem' => $mensagem
    ];
}

function mostrar_modal_sucesso($mensagem) {
    $_SESSION['modal_sucesso'] = [
        'titulo' => 'CARGA LIBERADA',
        'mensagem' => $mensagem
    ];
}

// ===== PROCESSAMENTO DE AÇÕES =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    switch($action) {
        case 'ler_etiqueta_producao':
            $etiqueta = strtoupper(str_replace(' ', '', $_POST['etiqueta_producao'] ?? ''));
            
            if (strlen($etiqueta) < 13 && eh_codigo_equivalencia_exato($etiqueta) === false) {
                $_SESSION['aviso'] = "Etiqueta de produção muito curta! Mínimo 13 caracteres.";
                log_message("warning", "Etiqueta produção muito curta: " . strlen($etiqueta) . " caracteres");
                break;
            }

            $part_number = extrair_part_number_etiqueta_producao($etiqueta);

            if (!$part_number) {
                $_SESSION['aviso'] = "Não foi possível extrair o Part Number da etiqueta de produção.";
                break;
            }

            // Só chega aqui com < 13 caracteres se for uma exceção de código de equivalência (Colômbia)
            $origem_colombia = strlen($etiqueta) < 13;

            $_SESSION['etiqueta_producao'] = [
                'codigo_completo' => $etiqueta,
                'part_number' => $part_number,
                'origem_colombia' => $origem_colombia
            ];

            $tag_log = $origem_colombia ? "[COLÔMBIA] " : "";
            log_message("info", "{$tag_log}Etiqueta de produção lida - Código: $etiqueta, PartNumber: $part_number");
            
            // Limpar etiqueta de expedição se existir
            unset($_SESSION['etiqueta_expedicao']);
            unset($_SESSION['resultado_validacao']);
            
            break;
            
        case 'validar_etiqueta_expedicao':
            if (!isset($_SESSION['etiqueta_producao'])) {
                $_SESSION['aviso'] = "Primeiro leia a etiqueta de produção!";
                break;
            }
            
            $codigo_expedicao = $_POST['codigo_expedicao'] ?? '';
            
            if (empty($codigo_expedicao)) {
                $_SESSION['aviso'] = "Digite o código da etiqueta de expedição!";
                log_message("warning", "Tentativa de validar código de expedição vazio");
                break;
            }
            
            $part_number_esperado = $_SESSION['etiqueta_producao']['part_number'];
            
            // Validar se o part number está contido no código de expedição
            $resultado_validacao = validar_part_number_etiqueta_expedicao($codigo_expedicao, $part_number_esperado);
            
            $_SESSION['etiqueta_expedicao'] = [
                'codigo_completo' => $codigo_expedicao,
                'resultado_validacao' => $resultado_validacao
            ];

            // Colômbia se a etiqueta de produção veio de um código curto de equivalência
            // OU se a validação encontrou o Part Number pelo código equivalente
            $eh_colombia = ($_SESSION['etiqueta_producao']['origem_colombia'] ?? false)
                || (($resultado_validacao['origem'] ?? '') === 'COLOMBIA');
            $tag_log = $eh_colombia ? "[COLÔMBIA] " : "";

            log_message("info", "{$tag_log}Etiqueta de expedição validada - Código: $codigo_expedicao, PartNumber Esperado: $part_number_esperado");

            if ($resultado_validacao['encontrado']) {
                // Part number encontrado - CARGA LIBERADA
                $resultado = "LIBERADO";
                $mensagem_sucesso = "Part Number encontrado na etiqueta de expedição! Carga liberada para despacho.";
                if ($eh_colombia) {
                    $mensagem_sucesso .= " (Código equivalente Colômbia)";
                }
                $_SESSION['resultado_validacao'] = [
                    'status' => 'sucesso',
                    'mensagem' => $mensagem_sucesso,
                    'origem_colombia' => $eh_colombia,
                    'detalhes' => $resultado_validacao
                ];

                mostrar_modal_sucesso($mensagem_sucesso);

                // Registrar no banco de dados
                $dt = date('Y-m-d');
                $hr = date('H:i:s');
                $usuario = $_SESSION['usuario'] ?? 'SISTEMA';

                try {
                    $stmt = $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $part_number_esperado,
                        $resultado_validacao['part_number_encontrado'] ?? $part_number_esperado,
                        $resultado,
                        $dt,
                        $hr,
                        $usuario,
                        $codigo_expedicao
                    ]);

                    log_message("info", "{$tag_log}VALIDAÇÃO BEM-SUCEDIDA - PartNumber Esperado: $part_number_esperado, Encontrado em: $codigo_expedicao - CARGA LIBERADA");
                } catch(PDOException $e) {
                    log_message("error", "Erro ao inserir no banco de dados: " . $e->getMessage());
                }

            } else {
                // Part number NÃO encontrado - ERRO
                $resultado = "REJEITADO";
                $_SESSION['resultado_validacao'] = [
                    'status' => 'erro',
                    'mensagem' => "Part Number NÃO encontrado na etiqueta de expedição! Verifique as etiquetas.",
                    'origem_colombia' => $eh_colombia,
                    'detalhes' => $resultado_validacao
                ];
                
                $mensagem_erro = "Part Number NÃO encontrado na etiqueta de expedição!\n";
                $mensagem_erro .= "Esperado: " . $resultado_validacao['part_number_esperado'] . "\n";
                $mensagem_erro .= "Código lido: " . $resultado_validacao['codigo_buscado'];
                
                mostrar_modal_erro($mensagem_erro);
                
                // Registrar no banco de dados
                $dt = date('Y-m-d');
                $hr = date('H:i:s');
                $usuario = $_SESSION['usuario'] ?? 'SISTEMA';
                
                try {
                    $stmt = $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $part_number_esperado, 
                        'NÃO ENCONTRADO',
                        $resultado, 
                        $dt, 
                        $hr, 
                        $usuario,
                        $codigo_expedicao
                    ]);
                    
                    log_message("warning", "{$tag_log}VALIDAÇÃO FALHOU - PartNumber Esperado: $part_number_esperado, Não encontrado em: $codigo_expedicao - CARGA BLOQUEADA");
                } catch(PDOException $e) {
                    log_message("error", "Erro ao inserir no banco de dados: " . $e->getMessage());
                }
            }
            
            break;
            
        case 'finalizar_validacao':
            // Limpar todas as etiquetas e resultados
            log_message("info", "Validação finalizada pelo usuário");
            unset(
                $_SESSION['etiqueta_producao'],
                $_SESSION['etiqueta_expedicao'],
                $_SESSION['resultado_validacao'],
                $_SESSION['modal_erro'],
                $_SESSION['modal_sucesso']
            );
            break;
            
        case 'limpar_tudo':
            log_message("info", "Sistema limpo completamente");
            session_destroy();
            session_start();
            break;
            
        case 'exportar':
            // Gerar relatório CSV
            try {
                $stmt = $conn->query("SELECT * FROM validacoes ORDER BY id DESC");
                $validacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                if (empty($validacoes)) {
                    $_SESSION['aviso'] = "Não há validações para exportar!";
                    break;
                }
                
                $filename = "relatorio_validacoes_" . date('Y-m-d_H-i-s') . ".csv";
                header('Content-Type: text/csv');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                
                $output = fopen('php://output', 'w');
                fputcsv($output, ['ID', 'Part Number Produção', 'Part Number Expedição', 'Resultado', 'Data', 'Hora', 'Usuário', 'Código Expedição'], ';');
                
                foreach ($validacoes as $validacao) {
                    fputcsv($output, $validacao, ';');
                }
                
                fclose($output);
                log_message("info", "Relatório gerado com sucesso: $filename - " . count($validacoes) . " validações");
                exit;
            } catch(PDOException $e) {
                log_message("error", "Erro ao gerar relatório: " . $e->getMessage());
                $_SESSION['aviso'] = "Erro ao gerar relatório. Verifique os logs.";
            }
            break;
            
        case 'visualizar_logs':
            // Ação para AJAX - retorna logs
            if (isset($_POST['ajax'])) {
                $logs = file_exists(LOG_FILE) ? file_get_contents(LOG_FILE) : "Arquivo de log não encontrado.";
                echo htmlspecialchars($logs);
                exit;
            }
            break;
    }
    
    // Redirecionar para evitar reenvio do formulário
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// Ação GET para limpar
if (isset($_GET['limpar'])) {
    log_message("info", "Sistema limpo via GET");
    session_destroy();
    session_start();
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// Ação GET para exportar
if (isset($_GET['exportar'])) {
    try {
        $stmt = $conn->query("SELECT * FROM validacoes ORDER BY id DESC");
        $validacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($validacoes)) {
            $_SESSION['aviso'] = "Não há validações para exportar!";
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        }
        
        $filename = "relatorio_validacoes_" . date('Y-m-d_H-i-s') . ".csv";
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['ID', 'Part Number Produção', 'Part Number Expedição', 'Resultado', 'Data', 'Hora', 'Usuário', 'Código Expedição'], ';');
        
        foreach ($validacoes as $validacao) {
            fputcsv($output, $validacao, ';');
        }
        
        fclose($output);
        log_message("info", "Relatório gerado com sucesso via GET: $filename - " . count($validacoes) . " validações");
        exit;
    } catch(PDOException $e) {
        log_message("error", "Erro ao gerar relatório via GET: " . $e->getMessage());
        $_SESSION['aviso'] = "Erro ao gerar relatório. Verifique os logs.";
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
}

// ===== INICIALIZAR DADOS =====
$etiqueta_producao = $_SESSION['etiqueta_producao'] ?? null;
$etiqueta_expedicao = $_SESSION['etiqueta_expedicao'] ?? null;
$resultado_validacao = $_SESSION['resultado_validacao'] ?? null;
$aviso = $_SESSION['aviso'] ?? null;
$modal_erro = $_SESSION['modal_erro'] ?? null;
$modal_sucesso = $_SESSION['modal_sucesso'] ?? null;

// Limpar mensagens temporárias
unset($_SESSION['aviso'], $_SESSION['modal_erro'], $_SESSION['modal_sucesso']);

// Obter histórico de validações
$validacoes_todas = [];
$filtro = $_GET['filtro'] ?? '';
try {
    if ($filtro) {
        $stmt = $conn->prepare("SELECT * FROM validacoes WHERE part_number1 LIKE ? OR part_number2 LIKE ? OR resultado LIKE ? OR data LIKE ? OR hora LIKE ? OR usuario LIKE ? OR codigo_expedicao LIKE ? ORDER BY id DESC");
        $like = "%$filtro%";
        $stmt->execute([$like, $like, $like, $like, $like, $like, $like]);
        $validacoes_todas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $conn->query("SELECT * FROM validacoes ORDER BY id DESC LIMIT 100");
        $validacoes_todas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch(PDOException $e) {
    log_message("error", "Erro ao buscar histórico: " . $e->getMessage());
    $validacoes_todas = [];
}

// Obter logs para exibição
$logs_conteudo = file_exists(LOG_FILE) ? file_get_contents(LOG_FILE) : "Arquivo de log não encontrado.";
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistema de Validação de Part Number - YAB Industries</title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <style>
        :root {
            --color-primary: #2c3e50;
            --color-secondary: #3498db;
            --color-success: #27ae60;
            --color-warning: #f39c12;
            --color-danger: #e74c3c;
            --color-light: #ecf0f1;
            --color-dark: #2c3e50;
            --color-bg: #f8f9fa;
        }
        
        body {
            background-color: var(--color-bg);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .header {
            background-color: var(--color-primary);
            color: white;
            padding: 20px 0;
            margin-bottom: 30px;
        }
        
        .header h1 {
            font-weight: bold;
            font-size: 2rem;
            margin: 0;
        }
        
        .header .subtitle {
            color: #bdc3c7;
            font-size: 1rem;
        }
        
        .card {
            border: none;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        
        .card-header {
            background-color: white;
            border-bottom: 2px solid var(--color-light);
            font-weight: bold;
            font-size: 1.1rem;
            padding: 15px 20px;
        }
        
        .form-control:focus {
            border-color: var(--color-secondary);
            box-shadow: 0 0 0 0.25rem rgba(52, 152, 219, 0.25);
        }
        
        .btn-primary {
            background-color: var(--color-secondary);
            border: none;
            padding: 10px 20px;
            font-weight: bold;
        }
        
        .btn-primary:hover {
            background-color: #2980b9;
        }
        
        .btn-success {
            background-color: var(--color-success);
            border: none;
            padding: 10px 20px;
            font-weight: bold;
        }
        
        .btn-success:hover {
            background-color: #229954;
        }
        
        .btn-danger {
            background-color: var(--color-danger);
            border: none;
            padding: 10px 20px;
            font-weight: bold;
        }
        
        .btn-warning {
            background-color: var(--color-warning);
            border: none;
            padding: 10px 20px;
            font-weight: bold;
        }
        
        .status-badge {
            font-size: 0.9rem;
            padding: 5px 10px;
            border-radius: 20px;
        }
        
        .footer {
            background-color: var(--color-primary);
            color: #bdc3c7;
            padding: 15px 0;
            margin-top: 30px;
            font-size: 0.9rem;
        }
        
        .info-box {
            background-color: var(--color-light);
            border-radius: 5px;
            padding: 15px;
            margin-bottom: 10px;
        }
        
        .info-label {
            font-weight: bold;
            color: var(--color-dark);
            margin-bottom: 5px;
        }
        
        .info-value {
            font-size: 1.1rem;
            color: var(--color-primary);
        }
        
        .log-content {
            font-family: 'Consolas', 'Monaco', monospace;
            font-size: 12px;
            background-color: #2c3e50;
            color: #ecf0f1;
            padding: 15px;
            border-radius: 5px;
            max-height: 400px;
            overflow-y: auto;
            white-space: pre-wrap;
            word-wrap: break-word;
        }
        
        .etiqueta-box {
            border: 2px solid #dee2e6;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            background-color: white;
        }
        
        .etiqueta-box.ativa {
            border-color: var(--color-secondary);
            background-color: #f8f9fa;
        }
        
        .etiqueta-box.concluida {
            border-color: var(--color-success);
            background-color: #f0fff4;
        }
        
        .comparacao-box {
            border: 3px solid #dee2e6;
            border-radius: 10px;
            padding: 25px;
            text-align: center;
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        }
        
        .comparacao-box.igual {
            border-color: var(--color-success);
            background: linear-gradient(135deg, #d4edda 0%, #c3e6cb 100%);
        }
        
        .comparacao-box.diferente {
            border-color: var(--color-danger);
            background: linear-gradient(135deg, #f8d7da 0%, #f5c6cb 100%);
        }
        
        .part-number-display {
            font-family: 'Courier New', monospace;
            font-size: 1.5rem;
            font-weight: bold;
            letter-spacing: 2px;
            background-color: #2c3e50;
            color: white;
            padding: 10px 15px;
            border-radius: 5px;
            display: inline-block;
            margin: 5px 0;
        }
        
        .icon-grande {
            font-size: 3rem;
            margin-bottom: 15px;
        }
        
        .codigo-expedicao-box {
            font-family: 'Courier New', monospace;
            font-size: 1.1rem;
            background-color: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 5px;
            padding: 15px;
            margin: 10px 0;
            word-break: break-all;
            max-height: 150px;
            overflow-y: auto;
        }
        
        .highlight-partnumber {
            background-color: #fff3cd;
            color: #856404;
            padding: 2px 5px;
            border-radius: 3px;
            font-weight: bold;
            animation: pulse 2s infinite;
        }
        
        @keyframes pulse {
            0% { background-color: #fff3cd; }
            50% { background-color: #ffeaa7; }
            100% { background-color: #fff3cd; }
        }
        
        .detalhes-validacao {
            background-color: #f8f9fa;
            border-left: 4px solid #3498db;
            padding: 15px;
            margin: 15px 0;
            border-radius: 0 5px 5px 0;
        }
    </style>
</head>
<body>
    <!-- Header -->
    <div class="header">
        <div class="container">
            <div class="text-center">
                <h1>VALIDAÇÃO DE EXPEDIÇÃO YAB</h1>
                <div class="subtitle">Sistema de Conferência 200% - Produção vs Expedição</div>
            </div>
        </div>
    </div>

    <!-- Menu -->
    <nav class="navbar navbar-expand-lg navbar-light bg-white shadow-sm mb-4">
        <div class="container">
            <div class="collapse navbar-collapse">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navbarDropdown" role="button" data-bs-toggle="dropdown">
                            <i class="fas fa-cogs"></i> Sistema
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modalValidacoes">
                                <i class="fas fa-history"></i> Histórico de Validações
                            </a></li>
                            <li><a class="dropdown-item" href="?exportar=1">
                                <i class="fas fa-file-export"></i> Exportar Relatório
                            </a></li>
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modalLogs">
                                <i class="fas fa-file-alt"></i> Visualizar Logs
                            </a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="#" onclick="finalizarValidacao()">
                                <i class="fas fa-check-double"></i> Finalizar Validação
                            </a></li>
                            <li><a class="dropdown-item" href="?limpar=1">
                                <i class="fas fa-broom"></i> Limpar Tudo
                            </a></li>
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modalSobre">
                                <i class="fas fa-info-circle"></i> Sobre
                            </a></li>
                            <?php if (usuario_e_admin()): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="usuarios.php">
                                <i class="fas fa-users-cog"></i> Gerenciar Usuários
                            </a></li>
                            <?php endif; ?>
                        </ul>
                    </li>
                </ul>
                <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                    <?php if (usuario_logado()): ?>
                    <li class="nav-item">
                        <span class="nav-link text-muted">
                            <i class="fas fa-user"></i> <?php echo htmlspecialchars(usuario_logado()); ?>
                            <?php if (usuario_e_admin()): ?><span class="badge bg-dark">admin</span><?php endif; ?>
                        </span>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="logout.php"><i class="fas fa-sign-out-alt"></i> Sair</a>
                    </li>
                    <?php else: ?>
                    <li class="nav-item">
                        <a class="nav-link" href="login.php"><i class="fas fa-sign-in-alt"></i> Entrar</a>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container">
        <!-- Mensagens -->
        <?php if ($aviso): ?>
        <div class="alert alert-warning alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($aviso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        
        <?php if ($resultado_validacao && $resultado_validacao['status'] === 'sucesso'): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-check-circle"></i> <strong>VALIDAÇÃO BEM-SUCEDIDA!</strong> Part Number encontrado na etiqueta de expedição.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php elseif ($resultado_validacao && $resultado_validacao['status'] === 'erro'): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-times-circle"></i> <strong>VALIDAÇÃO FALHOU!</strong> Part Number NÃO encontrado na etiqueta de expedição.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <!-- Fluxo de Validação -->
        <div class="row mb-4">
            <!-- Passo 1: Etiqueta de Produção -->
            <div class="col-md-6">
                <div class="etiqueta-box <?php echo $etiqueta_producao ? 'concluida' : 'ativa'; ?>">
                    <h4 class="text-center mb-4">
                        <i class="fas fa-industry"></i> PASSO 1: ETIQUETA DE PRODUÇÃO
                    </h4>
                    
                    <form method="POST" action="" id="formEtiquetaProducao">
                        <input type="hidden" name="action" value="ler_etiqueta_producao">
                        <div class="mb-3">
                            <label class="form-label fw-bold">Código da Etiqueta de Produção:</label>
                            <input type="text" 
                                   class="form-control form-control-lg" 
                                   name="etiqueta_producao" 
                                   id="etiqueta_producao"
                                   placeholder="Digite ou escaneie a etiqueta de produção"
                                   oninput="this.value = this.value.toUpperCase().replace(/\s/g, '')"
                                   autofocus
                                   <?php echo $etiqueta_producao ? 'disabled' : ''; ?>>
                            <div class="form-text">
                                Formato esperado: mínimo 13 caracteres<br>
                                Part Number extraído das posições 3-12
                            </div>
                        </div>
                        
                        <?php if (!$etiqueta_producao): ?>
                        <button type="submit" class="btn btn-primary btn-lg w-100">
                            <i class="fas fa-check"></i> Confirmar Leitura
                        </button>
                        <?php else: ?>
                        <div class="alert alert-success text-center">
                            <i class="fas fa-check-circle fa-2x mb-2"></i><br>
                            <strong>ETIQUETA DE PRODUÇÃO LIDA</strong>
                        </div>
                        <?php endif; ?>
                    </form>
                    
                    <?php if ($etiqueta_producao): ?>
                    <div class="mt-3 text-center">
                        <?php if (!empty($etiqueta_producao['origem_colombia'])): ?>
                        <span class="badge bg-warning text-dark mb-2">🇨🇴 CÓDIGO COLÔMBIA (equivalência)</span><br>
                        <?php endif; ?>
                        <div class="info-label">Part Number Extraído:</div>
                        <div class="part-number-display">
                            <?php echo htmlspecialchars($etiqueta_producao['part_number']); ?>
                        </div>
                        <div class="text-muted mt-2">
                            <small>Código completo: <?php echo htmlspecialchars($etiqueta_producao['codigo_completo']); ?></small>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Passo 2: Etiqueta de Expedição -->
            <div class="col-md-6">
                <div class="etiqueta-box <?php echo $etiqueta_expedicao ? 'concluida' : ($etiqueta_producao ? 'ativa' : ''); ?>">
                    <h4 class="text-center mb-4">
                        <i class="fas fa-shipping-fast"></i> PASSO 2: ETIQUETA DE EXPEDIÇÃO
                    </h4>
                    
                    <?php if ($etiqueta_producao): ?>
                    <form method="POST" action="" id="formEtiquetaExpedicao">
                        <input type="hidden" name="action" value="validar_etiqueta_expedicao">
                        <div class="mb-3">
                            <label class="form-label fw-bold">Código da Etiqueta de Expedição:</label>
                            <input type="text" 
                                   class="form-control form-control-lg" 
                                   name="codigo_expedicao" 
                                   id="codigo_expedicao"
                                   placeholder="Digite ou escaneie a etiqueta de expedição"
                                   oninput="this.value = this.value.toUpperCase()"
                                   <?php echo $etiqueta_expedicao ? 'disabled' : ''; ?>>
                            <div class="form-text">
                                <strong>CAMPO LIVRE:</strong> Qualquer tamanho/formato<br>
                                Sistema buscará o Part Number em qualquer parte do código
                            </div>
                        </div>
                        
                        <?php if (!$etiqueta_expedicao): ?>
                        <button type="submit" class="btn btn-primary btn-lg w-100">
                            <i class="fas fa-search"></i> Buscar e Validar Part Number
                        </button>
                        <?php else: ?>
                        <div class="alert alert-info text-center">
                            <i class="fas fa-clipboard-check fa-2x mb-2"></i><br>
                            <strong>ETIQUETA VALIDADA</strong>
                        </div>
                        <?php endif; ?>
                    </form>
                    
                    <?php if ($etiqueta_expedicao): ?>
                    <div class="mt-3">
                        <div class="info-label text-center">Código de Expedição:</div>
                        <div class="codigo-expedicao-box">
                            <?php 
                            $codigo = htmlspecialchars($etiqueta_expedicao['codigo_completo']);
                            $resultado = $etiqueta_expedicao['resultado_validacao'];
                            
                            if ($resultado['encontrado'] && isset($resultado['part_number_encontrado'])) {
                                $pn = $resultado['part_number_encontrado'];
                                $posicao = $resultado['posicao'];
                                $comprimento = strlen($pn);
                                
                                // Destacar o part number encontrado
                                $parte1 = substr($codigo, 0, $posicao);
                                $parte2 = substr($codigo, $posicao, $comprimento);
                                $parte3 = substr($codigo, $posicao + $comprimento);
                                
                                echo $parte1 . '<span class="highlight-partnumber">' . $parte2 . '</span>' . $parte3;
                            } else {
                                echo $codigo;
                            }
                            ?>
                        </div>
                        
                        <?php if ($resultado['encontrado']): ?>
                        <div class="alert alert-success mt-2">
                            <i class="fas fa-check-circle"></i>
                            <strong>Part Number encontrado!</strong>
                            <?php if (!empty($resultado_validacao['origem_colombia'])): ?>
                            <span class="badge bg-warning text-dark">🇨🇴 COLÔMBIA</span>
                            <?php endif; ?>
                            <br>
                            Posição: <?php echo $resultado['posicao']; ?>
                            <?php if (isset($resultado['observacao'])): ?>
                            <br><small><?php echo htmlspecialchars($resultado['observacao']); ?></small>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <div class="alert alert-danger mt-2">
                            <i class="fas fa-times-circle"></i>
                            <strong>Part Number NÃO encontrado</strong>
                            <?php if (!empty($resultado_validacao['origem_colombia'])): ?>
                            <span class="badge bg-warning text-dark">🇨🇴 COLÔMBIA</span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    
                    <?php else: ?>
                    <div class="alert alert-warning text-center py-4">
                        <i class="fas fa-exclamation-circle fa-3x mb-3"></i><br>
                        <h5>AGUARDANDO ETIQUETA DE PRODUÇÃO</h5>
                        <p>Leia a etiqueta de produção para habilitar a validação de expedição.</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Resultado da Validação -->
        <?php if ($etiqueta_producao && $etiqueta_expedicao): ?>
        <div class="row">
            <div class="col-12">
                <div class="comparacao-box <?php echo ($etiqueta_expedicao['resultado_validacao']['encontrado']) ? 'igual' : 'diferente'; ?>">
                    <h3 class="mb-4">
                        <i class="fas fa-balance-scale"></i> RESULTADO DA VALIDAÇÃO
                    </h3>
                    
                    <div class="row justify-content-center align-items-center">
                        <div class="col-md-4 text-center">
                            <div class="icon-grande">
                                <i class="fas fa-industry"></i>
                            </div>
                            <h5>Produção</h5>
                            <div class="part-number-display">
                                <?php echo htmlspecialchars($etiqueta_producao['part_number']); ?>
                            </div>
                            <small class="text-muted">Part Number Esperado</small>
                        </div>
                        
                        <div class="col-md-2 text-center">
                            <div class="icon-grande">
                                <?php if ($etiqueta_expedicao['resultado_validacao']['encontrado']): ?>
                                <i class="fas fa-search text-success"></i>
                                <?php else: ?>
                                <i class="fas fa-search-minus text-danger"></i>
                                <?php endif; ?>
                            </div>
                            <div>
                                <?php if ($etiqueta_expedicao['resultado_validacao']['encontrado']): ?>
                                <span class="badge bg-success">ENCONTRADO</span>
                                <?php else: ?>
                                <span class="badge bg-danger">NÃO ENCONTRADO</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <div class="col-md-4 text-center">
                            <div class="icon-grande">
                                <i class="fas fa-shipping-fast"></i>
                            </div>
                            <h5>Expedição</h5>
                            <div class="codigo-expedicao-box" style="max-height: 80px;">
                                <?php echo htmlspecialchars(substr($etiqueta_expedicao['codigo_completo'], 0, 50)); ?>
                                <?php if (strlen($etiqueta_expedicao['codigo_completo']) > 50): ?>
                                ...
                                <?php endif; ?>
                            </div>
                            <small class="text-muted">Código de Expedição</small>
                        </div>
                    </div>
                    
                    <div class="mt-4">
                        <?php if ($etiqueta_expedicao['resultado_validacao']['encontrado']): ?>
                        <div class="alert alert-success">
                            <h4 class="alert-heading">
                                <i class="fas fa-check-circle"></i> VALIDAÇÃO BEM-SUCEDIDA
                            </h4>
                            <p class="mb-0">
                                <strong>RESULTADO:</strong> Part Number encontrado na etiqueta de expedição<br>
                                <strong>STATUS:</strong> CARGA LIBERADA PARA DESPACHO<br>
                                <strong>POSIÇÃO:</strong> Caractere <?php echo $etiqueta_expedicao['resultado_validacao']['posicao'] + 1; ?> do código
                            </p>
                        </div>
                        <?php else: ?>
                        <div class="alert alert-danger">
                            <h4 class="alert-heading">
                                <i class="fas fa-times-circle"></i> VALIDAÇÃO FALHOU
                            </h4>
                            <p class="mb-0">
                                <strong>RESULTADO:</strong> Part Number NÃO encontrado na etiqueta de expedição<br>
                                <strong>STATUS:</strong> CARGA NÃO LIBERADA - VERIFIQUE AS ETIQUETAS<br>
                                <strong>DETALHES:</strong> O sistema buscou "<?php echo htmlspecialchars($etiqueta_producao['part_number']); ?>" no código fornecido
                            </p>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <?php if ($etiqueta_expedicao['resultado_validacao']['encontrado']): ?>
                    <div class="detalhes-validacao">
                        <h5><i class="fas fa-info-circle"></i> Detalhes da Validação:</h5>
                        <div class="row">
                            <div class="col-md-6">
                                <strong>Part Number Esperado:</strong><br>
                                <code><?php echo htmlspecialchars($etiqueta_producao['part_number']); ?></code>
                            </div>
                            <div class="col-md-6">
                                <strong>Part Number Encontrado:</strong><br>
                                <code><?php echo htmlspecialchars($etiqueta_expedicao['resultado_validacao']['part_number_encontrado']); ?></code>
                            </div>
                        </div>
                        <div class="row mt-2">
                            <div class="col-md-6">
                                <strong>Posição no Código:</strong><br>
                                Caractere <?php echo $etiqueta_expedicao['resultado_validacao']['posicao'] + 1; ?>
                            </div>
                            <div class="col-md-6">
                                <strong>Tamanho do Código:</strong><br>
                                <?php echo strlen($etiqueta_expedicao['codigo_completo']); ?> caracteres
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <div class="mt-3">
                        <form method="POST" action="" id="formFinalizar">
                            <input type="hidden" name="action" value="finalizar_validacao">
                            <button type="submit" class="btn btn-success btn-lg">
                                <i class="fas fa-check-double"></i> Finalizar Validação
                            </button>
                            <a href="?limpar=1" class="btn btn-danger btn-lg">
                                <i class="fas fa-broom"></i> Limpar Tudo
                            </a>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <?php elseif ($etiqueta_producao && !$etiqueta_expedicao): ?>
        <div class="row">
            <div class="col-12">
                <div class="alert alert-info text-center py-4">
                    <i class="fas fa-arrow-circle-right fa-3x mb-3"></i>
                    <h4>AGUARDANDO ETIQUETA DE EXPEDIÇÃO</h4>
                    <p>Digite ou escaneie o código da etiqueta de expedição para validar.</p>
                    <div class="mt-3">
                        <strong>Part Number a ser buscado:</strong><br>
                        <div class="part-number-display d-inline-block">
                            <?php echo htmlspecialchars($etiqueta_producao['part_number']); ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php else: ?>
        <div class="row">
            <div class="col-12">
                <div class="alert alert-light text-center py-5">
                    <i class="fas fa-play-circle fa-4x text-muted mb-4"></i>
                    <h3 class="text-muted">INICIAR VALIDAÇÃO DE EXPEDIÇÃO</h3>
                    <p class="text-muted">Leia a etiqueta de produção para começar o processo de validação.</p>
                    <div class="mt-3">
                        <div class="row justify-content-center">
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-body">
                                        <h5><i class="fas fa-info-circle"></i> Como funciona:</h5>
                                        <ol class="text-start">
                                            <li>Leia a etiqueta de produção (formato fixo)</li>
                                            <li>Sistema extrai o Part Number</li>
                                            <li>Digite/escaneie a etiqueta de expedição (campo livre)</li>
                                            <li>Sistema busca o Part Number no código</li>
                                            <li>Liberação ou bloqueio da carga</li>
                                        </ol>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Footer -->
    <div class="footer">
        <div class="container text-center">
            Desenvolvido pela TI - Yorozu do Brasil - <?php echo date('Y'); ?> • Validação de Expedição 200%
        </div>
    </div>

    <!-- Modal Histórico de Validações -->
    <div class="modal fade" id="modalValidacoes" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-history"></i> Histórico de Validações</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <input type="text" id="pesquisaValidacoes" class="form-control" placeholder="Pesquisar validações...">
                    </div>
                    <div class="table-responsive">
                        <table class="table table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Part Number Produção</th>
                                    <th>Part Number Expedição</th>
                                    <th>Resultado</th>
                                    <th>Data</th>
                                    <th>Hora</th>
                                    <th>Código Expedição</th>
                                </tr>
                            </thead>
                            <tbody id="tabelaValidacoes">
                                <?php foreach ($validacoes_todas as $validacao): ?>
                                <tr>
                                    <td><?php echo $validacao['id']; ?></td>
                                    <td><span class="badge bg-dark"><?php echo htmlspecialchars($validacao['part_number1']); ?></span></td>
                                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($validacao['part_number2']); ?></span></td>
                                    <td>
                                        <?php if ($validacao['resultado'] === 'LIBERADO'): ?>
                                        <span class="badge bg-success">LIBERADO</span>
                                        <?php else: ?>
                                        <span class="badge bg-danger">REJEITADO</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $validacao['data']; ?></td>
                                    <td><?php echo $validacao['hora']; ?></td>
                                    <td>
                                        <small title="<?php echo htmlspecialchars($validacao['codigo_expedicao']); ?>">
                                            <?php 
                                            $codigo = htmlspecialchars($validacao['codigo_expedicao']);
                                            echo strlen($codigo) > 30 ? substr($codigo, 0, 30) . '...' : $codigo;
                                            ?>
                                        </small>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Logs -->
    <div class="modal fade" id="modalLogs" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-file-alt"></i> Visualizador de Logs</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <button class="btn btn-primary" onclick="atualizarLogs()">
                            <i class="fas fa-sync-alt"></i> Atualizar
                        </button>
                        <button class="btn btn-success" onclick="copiarLogs()">
                            <i class="fas fa-copy"></i> Copiar
                        </button>
                    </div>
                    <div class="log-content" id="conteudoLogs">
                        <?php echo htmlspecialchars($logs_conteudo); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Sobre -->
    <div class="modal fade" id="modalSobre" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-info-circle"></i> Sobre o Sistema</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <h4>Sistema de Validação de Expedição 200%</h4>
                    <p><strong>Versão 5.0 - Validação Flexível</strong></p>
                    <hr>
                    <p>Sistema desenvolvido para validação de part numbers entre etiquetas de produção e expedição.</p>
                    <p><strong>Funcionamento:</strong></p>
                    <ol>
                        <li><strong>Etiqueta de Produção:</strong> Formato fixo (mínimo 13 caracteres)</li>
                        <li><strong>Extração:</strong> Part Number extraído das posições 3-12</li>
                        <li><strong>Etiqueta de Expedição:</strong> Campo livre (qualquer tamanho/formato)</li>
                        <li><strong>Validação:</strong> Sistema busca o Part Number em qualquer parte do código</li>
                        <li><strong>Resultado:</strong> Liberação ou bloqueio da carga</li>
                    </ol>
                    <p><strong>Características:</strong></p>
                    <ul>
                        <li>Busca inteligente de Part Number (case insensitive)</li>
                        <li>Ignora caracteres especiais na busca</li>
                        <li>Destaca visualmente o Part Number encontrado</li>
                        <li>Registro completo de todas as validações</li>
                        <li>Sistema de logs integrado</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Erro (aparece automaticamente) -->
    <?php if ($modal_erro): ?>
    <div class="modal fade show" id="modalErroAuto" tabindex="-1" style="display: block;" data-bs-backdrop="static">
        <div class="modal-dialog modal-lg">
            <div class="modal-content" style="background-color: #e74c3c; color: white;">
                <div class="modal-header border-0">
                    <h5 class="modal-title">
                        <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($modal_erro['titulo']); ?>
                    </h5>
                </div>
                <div class="modal-body text-center py-4">
                    <i class="fas fa-times-circle fa-4x mb-3"></i>
                    <h4>ERRO NA VALIDAÇÃO</h4>
                    <div class="alert alert-light text-dark mt-3 text-start">
                        <pre class="mb-0" style="white-space: pre-wrap;"><?php echo htmlspecialchars($modal_erro['mensagem']); ?></pre>
                    </div>
                    <p class="mt-3">A carga <strong>NÃO</strong> está liberada para despacho.</p>
                </div>
                <div class="modal-footer border-0">
                    <form method="POST" action="" id="formFinalizarErro">
                        <input type="hidden" name="action" value="finalizar_validacao">
                        <button type="submit" class="btn btn-light">
                            <i class="fas fa-times"></i> Fechar e Reiniciar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal Sucesso (aparece automaticamente) -->
    <?php if ($modal_sucesso): ?>
    <div class="modal fade show" id="modalSucessoAuto" tabindex="-1" style="display: block;">
        <div class="modal-dialog">
            <div class="modal-content" style="background-color: #27ae60; color: white;">
                <div class="modal-header border-0">
                    <h5 class="modal-title">
                        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($modal_sucesso['titulo']); ?>
                    </h5>
                </div>
                <div class="modal-body text-center py-4">
                    <i class="fas fa-thumbs-up fa-4x mb-3"></i>
                    <h4><?php echo htmlspecialchars($modal_sucesso['mensagem']); ?></h4>
                    <p class="mt-3">A carga está <strong>LIBERADA</strong> para despacho.</p>
                </div>
                <div class="modal-footer border-0">
                    <form method="POST" action="" id="formFinalizarSucesso">
                        <input type="hidden" name="action" value="finalizar_validacao">
                        <button type="submit" class="btn btn-light">
                            <i class="fas fa-check"></i> OK e Reiniciar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Scripts Customizados -->
    <script>
        // Foco automático
        window.addEventListener('DOMContentLoaded', (event) => {
            if (document.getElementById('etiqueta_producao') && !document.getElementById('etiqueta_producao').disabled) {
                document.getElementById('etiqueta_producao').focus();
            } else if (document.getElementById('codigo_expedicao') && !document.getElementById('codigo_expedicao').disabled) {
                document.getElementById('codigo_expedicao').focus();
            }
        });
        
        // Pesquisa em tempo real
        document.getElementById('pesquisaValidacoes')?.addEventListener('input', function(e) {
            const termo = e.target.value.toLowerCase();
            const linhas = document.querySelectorAll('#tabelaValidacoes tr');
            
            linhas.forEach(linha => {
                const texto = linha.textContent.toLowerCase();
                linha.style.display = texto.includes(termo) ? '' : 'none';
            });
        });
        
        // Funções para logs
        function atualizarLogs() {
            fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: 'action=visualizar_logs&ajax=1'
            })
            .then(response => response.text())
            .then(data => {
                document.getElementById('conteudoLogs').textContent = data;
            })
            .catch(error => console.error('Erro:', error));
        }
        
        function copiarLogs() {
            const conteudo = document.getElementById('conteudoLogs').textContent;
            navigator.clipboard.writeText(conteudo)
                .then(() => alert('Logs copiados para a área de transferência!'))
                .catch(err => console.error('Erro ao copiar:', err));
        }
        
        // Finalizar validação
        function finalizarValidacao() {
            document.getElementById('formFinalizar').submit();
        }
        
        // Auto-submit com Enter
        document.getElementById('etiqueta_producao')?.addEventListener('keypress', function(e) {
            if (e.key === 'Enter' && !this.disabled) {
                document.getElementById('formEtiquetaProducao').submit();
            }
        });
        
        document.getElementById('codigo_expedicao')?.addEventListener('keypress', function(e) {
            if (e.key === 'Enter' && !this.disabled) {
                document.getElementById('formEtiquetaExpedicao').submit();
            }
        });
        
        // Inicializar modais automáticos
        <?php if ($modal_erro): ?>
        var modalErro = new bootstrap.Modal(document.getElementById('modalErroAuto'));
        modalErro.show();
        // Erro exige confirmação manual do operador - sem auto-finalizar aqui
        <?php endif; ?>

        <?php if ($modal_sucesso): ?>
        var modalSucesso = new bootstrap.Modal(document.getElementById('modalSucessoAuto'));
        modalSucesso.show();
        // Auto-finalizar: reinicia o fluxo sozinho, pronto para a próxima etiqueta
        setTimeout(function() {
            document.getElementById('formFinalizarSucesso').submit();
        }, 2000);
        <?php endif; ?>
        
        // Destacar part number no código de expedição (se encontrado)
        <?php if ($etiqueta_expedicao && $etiqueta_expedicao['resultado_validacao']['encontrado']): ?>
        function highlightPartNumber() {
            const codeBox = document.querySelector('.codigo-expedicao-box');
            if (codeBox) {
                const originalText = codeBox.innerHTML;
                const pn = '<?php echo $etiqueta_expedicao["resultado_validacao"]["part_number_encontrado"]; ?>';
                const highlighted = originalText.replace(
                    new RegExp(pn, 'gi'),
                    match => `<span class="highlight-partnumber">${match}</span>`
                );
                codeBox.innerHTML = highlighted;
            }
        }
        highlightPartNumber();
        <?php endif; ?>
    </script>
</body>
</html>
<?php
// Fechar conexão
$conn = null;
?>