<?php
// ===== SISTEMA DE VALIDAÇÃO DE PART NUMBER =====
// Versão 7.0 - Validação Completa com NF, RAN, Ordem e Volume - YAB Industries
// Arquivo único com todas as funcionalidades

// Iniciar sessão
session_start();

// CONFIGURAR TIMEZONE PARA HORÁRIO CORRETO - BRASIL (SÃO PAULO)
date_default_timezone_set('America/Sao_Paulo');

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
            chave_nf TEXT,
            numero_nf TEXT,
            numero_ran TEXT,
            numero_ordem TEXT,
            volume_nf TEXT,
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
        // Lista de colunas para verificar/adicionar
        $colunas_necessarias = [
            'chave_nf' => "ALTER TABLE validacoes ADD COLUMN chave_nf TEXT",
            'numero_nf' => "ALTER TABLE validacoes ADD COLUMN numero_nf TEXT",
            'numero_ran' => "ALTER TABLE validacoes ADD COLUMN numero_ran TEXT",
            'numero_ordem' => "ALTER TABLE validacoes ADD COLUMN numero_ordem TEXT",
            'volume_nf' => "ALTER TABLE validacoes ADD COLUMN volume_nf TEXT",
            'codigo_expedicao' => "ALTER TABLE validacoes ADD COLUMN codigo_expedicao TEXT"
        ];
        
        // Verificar e adicionar colunas que não existem
        $colunas_existentes = array_column($table_info, 'name');
        
        foreach ($colunas_necessarias as $coluna => $sql_alter) {
            if (!in_array($coluna, $colunas_existentes)) {
                $conn->exec($sql_alter);
                log_message("info", "Coluna '$coluna' adicionada à tabela");
            }
        }
    }
    
    log_message("info", "Banco de dados conectado com sucesso");
    
} catch(PDOException $e) {
    log_message("error", "Erro ao conectar ao banco de dados: " . $e->getMessage());
    die("Erro no banco de dados. Verifique os logs.");
}

// ===== FUNÇÕES AUXILIARES =====
function validar_chave_nf($chave) {
    // Remove caracteres não numéricos
    $chave_limpa = preg_replace('/[^0-9]/', '', $chave);
    
    // Verifica se tem 44 dígitos (tamanho padrão da chave NF-e)
    if (strlen($chave_limpa) !== 44) {
        return [
            'valida' => false,
            'erro' => 'Chave NF deve conter 44 dígitos',
            'chave_limpa' => $chave_limpa
        ];
    }
    
    // Verifica o código da UF (primeiros 2 dígitos)
    $uf = substr($chave_limpa, 0, 2);
    if ($uf < 11 || $uf > 99) {
        return [
            'valida' => false,
            'erro' => 'Código da UF inválido',
            'chave_limpa' => $chave_limpa
        ];
    }
    
    // Verifica o formato AAMM (ano e mês)
    $aamm = substr($chave_limpa, 2, 4);
    $ano = substr($aamm, 0, 2);
    $mes = substr($aamm, 2, 2);
    
    if ($mes < 1 || $mes > 12) {
        return [
            'valida' => false,
            'erro' => 'Mês inválido na chave NF',
            'chave_limpa' => $chave_limpa
        ];
    }
    
    // Extrai o número da NF (posições 25-33, 9 dígitos)
    $numero_nf = substr($chave_limpa, 25, 9);
    
    // Formata a chave para exibição
    $chave_formatada = substr($chave_limpa, 0, 4) . ' ' .
                       substr($chave_limpa, 4, 4) . ' ' .
                       substr($chave_limpa, 8, 4) . ' ' .
                       substr($chave_limpa, 12, 4) . ' ' .
                       substr($chave_limpa, 16, 4) . ' ' .
                       substr($chave_limpa, 20, 4) . ' ' .
                       substr($chave_limpa, 24, 4) . ' ' .
                       substr($chave_limpa, 28, 4) . ' ' .
                       substr($chave_limpa, 32, 4) . ' ' .
                       substr($chave_limpa, 36, 4) . ' ' .
                       substr($chave_limpa, 40, 4);
    
    return [
        'valida' => true,
        'chave_limpa' => $chave_limpa,
        'chave_formatada' => $chave_formatada,
        'uf' => $uf,
        'aamm' => $aamm,
        'cnpj' => substr($chave_limpa, 6, 14),
        'modelo' => substr($chave_limpa, 20, 2),
        'serie' => substr($chave_limpa, 22, 3),
        'numero_nf' => $numero_nf,
        'codigo' => substr($chave_limpa, 34, 8),
        'dv' => substr($chave_limpa, 43, 1)
    ];
}

function extrair_dados_etiqueta_producao($etiqueta) {
    // Extrai o part number da etiqueta de produção (posições 3-12)
    // Extrai o número da ordem (começa com M)
    
    $dados = [
        'part_number' => false,
        'numero_ordem' => false,
        'codigo_completo' => $etiqueta
    ];
    
    if (strlen($etiqueta) >= 13) {
        $dados['part_number'] = substr($etiqueta, 3, 10);
    }
    
    // Procura pelo número da ordem (começa com M seguido de números)
    if (preg_match('/M\d+/', $etiqueta, $matches)) {
        $dados['numero_ordem'] = $matches[0];
    }
    
    return $dados;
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
        case 'registrar_dados_nf':
            $chave_nf = $_POST['chave_nf'] ?? '';
            $numero_ran = strtoupper(trim($_POST['numero_ran'] ?? ''));
            $volume_nf = $_POST['volume_nf'] ?? '';
            
            // Validação da chave NF
            if (empty($chave_nf)) {
                $_SESSION['aviso'] = "Digite a chave da nota fiscal!";
                log_message("warning", "Tentativa de registrar chave NF vazia");
                break;
            }
            
            $validacao_chave = validar_chave_nf($chave_nf);
            
            if (!$validacao_chave['valida']) {
                $_SESSION['aviso'] = "Chave NF inválida: " . $validacao_chave['erro'];
                log_message("warning", "Chave NF inválida: " . $validacao_chave['erro']);
                break;
            }
            
            // Validação do RAN
            if (empty($numero_ran)) {
                $_SESSION['aviso'] = "Informe o número do RAN!";
                log_message("warning", "Tentativa de registrar sem número RAN");
                break;
            }
            
            // Validação do volume
            if (empty($volume_nf) || !is_numeric($volume_nf) || $volume_nf <= 0) {
                $_SESSION['aviso'] = "Informe um volume válido (maior que 0)!";
                log_message("warning", "Volume NF inválido: " . $volume_nf);
                break;
            }
            
            $_SESSION['dados_nf'] = [
                'chave' => $validacao_chave,
                'numero_ran' => $numero_ran,
                'volume_nf' => $volume_nf,
                'numero_nf' => $validacao_chave['numero_nf']
            ];
            
            // Limpar todas as outras sessões
            unset(
                $_SESSION['etiqueta_producao'],
                $_SESSION['etiqueta_expedicao'],
                $_SESSION['resultado_validacao']
            );
            
            log_message("info", "Dados NF registrados - NF: " . $validacao_chave['numero_nf'] . 
                      ", RAN: " . $numero_ran . ", Volume: " . $volume_nf);
            break;
            
        case 'ler_etiqueta_producao':
            // Verifica se tem dados NF registrados
            if (!isset($_SESSION['dados_nf'])) {
                $_SESSION['aviso'] = "Primeiro registre os dados da nota fiscal!";
                log_message("warning", "Tentativa de ler etiqueta sem dados NF");
                break;
            }
            
            $etiqueta = strtoupper(str_replace(' ', '', $_POST['etiqueta_producao'] ?? ''));
            
            if (strlen($etiqueta) < 13) {
                $_SESSION['aviso'] = "Etiqueta de produção muito curta! Mínimo 13 caracteres.";
                log_message("warning", "Etiqueta produção muito curta: " . strlen($etiqueta) . " caracteres");
                break;
            }
            
            $dados_etiqueta = extrair_dados_etiqueta_producao($etiqueta);
            
            if (!$dados_etiqueta['part_number']) {
                $_SESSION['aviso'] = "Não foi possível extrair o Part Number da etiqueta de produção.";
                break;
            }
            
            $_SESSION['etiqueta_producao'] = $dados_etiqueta;
            
            log_message("info", "Etiqueta de produção lida - PartNumber: " . $dados_etiqueta['part_number'] . 
                      ", Ordem: " . ($dados_etiqueta['numero_ordem'] ?: 'N/A'));
            
            // Limpar etiqueta de expedição se existir
            unset($_SESSION['etiqueta_expedicao']);
            unset($_SESSION['resultado_validacao']);
            
            break;
            
        case 'validar_etiqueta_expedicao':
            if (!isset($_SESSION['dados_nf'])) {
                $_SESSION['aviso'] = "Primeiro registre os dados da nota fiscal!";
                break;
            }
            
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
            
            log_message("info", "Etiqueta de expedição validada - Código: " . substr($codigo_expedicao, 0, 50) . 
                      ", PartNumber Esperado: " . $part_number_esperado);
            
            if ($resultado_validacao['encontrado']) {
                // Part number encontrado - CARGA LIBERADA
                $resultado = "LIBERADO";
                $_SESSION['resultado_validacao'] = [
                    'status' => 'sucesso',
                    'mensagem' => "Part Number encontrado na etiqueta de expedição! Carga liberada para despacho.",
                    'detalhes' => $resultado_validacao
                ];
                
                mostrar_modal_sucesso("Part Number encontrado na etiqueta de expedição! Carga liberada para despacho.");
                
                // Registrar no banco de dados
                $dt = date('Y-m-d');
                $hr = date('H:i:s');
                $usuario = $_SESSION['usuario'] ?? 'SISTEMA';
                $dados_nf = $_SESSION['dados_nf'];
                $etiqueta_producao = $_SESSION['etiqueta_producao'];
                
                try {
                    $stmt = $conn->prepare("INSERT INTO validacoes (chave_nf, numero_nf, numero_ran, numero_ordem, volume_nf, part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $dados_nf['chave']['chave_limpa'],
                        $dados_nf['numero_nf'],
                        $dados_nf['numero_ran'],
                        $etiqueta_producao['numero_ordem'] ?: 'N/A',
                        $dados_nf['volume_nf'],
                        $part_number_esperado, 
                        $resultado_validacao['part_number_encontrado'] ?? $part_number_esperado,
                        $resultado, 
                        $dt, 
                        $hr, 
                        $usuario,
                        $codigo_expedicao
                    ]);
                    
                    $id_registro = $conn->lastInsertId();
                    
                    // Log detalhado com número da NF
                    log_message("info", "VALIDAÇÃO BEM-SUCEDIDA - ID: $id_registro, NF: " . $dados_nf['numero_nf'] . 
                              ", RAN: " . $dados_nf['numero_ran'] . ", Ordem: " . ($etiqueta_producao['numero_ordem'] ?: 'N/A') .
                              ", Volume: " . $dados_nf['volume_nf'] . ", PartNumber: " . $part_number_esperado . " - CARGA LIBERADA");
                } catch(PDOException $e) {
                    log_message("error", "Erro ao inserir no banco de dados: " . $e->getMessage());
                }
                
            } else {
                // Part number NÃO encontrado - ERRO
                $resultado = "REJEITADO";
                $_SESSION['resultado_validacao'] = [
                    'status' => 'erro',
                    'mensagem' => "Part Number NÃO encontrado na etiqueta de expedição! Verifique as etiquetas.",
                    'detalhes' => $resultado_validacao
                ];
                
                $mensagem_erro = "Part Number NÃO encontrado na etiqueta de expedição!\n";
                $mensagem_erro .= "NF: " . ($_SESSION['dados_nf']['chave']['numero_nf'] ?? 'N/A') . "\n";
                $mensagem_erro .= "RAN: " . ($_SESSION['dados_nf']['numero_ran'] ?? 'N/A') . "\n";
                $mensagem_erro .= "Volume: " . ($_SESSION['dados_nf']['volume_nf'] ?? 'N/A') . "\n";
                $mensagem_erro .= "Ordem: " . ($_SESSION['etiqueta_producao']['numero_ordem'] ?? 'N/A') . "\n";
                $mensagem_erro .= "Esperado: " . $resultado_validacao['part_number_esperado'] . "\n";
                $mensagem_erro .= "Código lido: " . $resultado_validacao['codigo_buscado'];
                
                mostrar_modal_erro($mensagem_erro);
                
                // Registrar no banco de dados
                $dt = date('Y-m-d');
                $hr = date('H:i:s');
                $usuario = $_SESSION['usuario'] ?? 'SISTEMA';
                $dados_nf = $_SESSION['dados_nf'];
                $etiqueta_producao = $_SESSION['etiqueta_producao'];
                
                try {
                    $stmt = $conn->prepare("INSERT INTO validacoes (chave_nf, numero_nf, numero_ran, numero_ordem, volume_nf, part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $dados_nf['chave']['chave_limpa'],
                        $dados_nf['numero_nf'],
                        $dados_nf['numero_ran'],
                        $etiqueta_producao['numero_ordem'] ?: 'N/A',
                        $dados_nf['volume_nf'],
                        $part_number_esperado, 
                        'NÃO ENCONTRADO',
                        $resultado, 
                        $dt, 
                        $hr, 
                        $usuario,
                        $codigo_expedicao
                    ]);
                    
                    $id_registro = $conn->lastInsertId();
                    
                    // Log detalhado com número da NF
                    log_message("warning", "VALIDAÇÃO FALHOU - ID: $id_registro, NF: " . $dados_nf['numero_nf'] . 
                              ", RAN: " . $dados_nf['numero_ran'] . ", Ordem: " . ($etiqueta_producao['numero_ordem'] ?: 'N/A') .
                              ", Volume: " . $dados_nf['volume_nf'] . ", PartNumber: " . $part_number_esperado . " - CARGA BLOQUEADA");
                } catch(PDOException $e) {
                    log_message("error", "Erro ao inserir no banco de dados: " . $e->getMessage());
                }
            }
            
            break;
            
        case 'finalizar_validacao':
            // Limpar todas as etiquetas e resultados (mantém dados NF para nova validação)
            log_message("info", "Validação finalizada pelo usuário");
            unset(
                $_SESSION['etiqueta_producao'],
                $_SESSION['etiqueta_expedicao'],
                $_SESSION['resultado_validacao'],
                $_SESSION['modal_erro'],
                $_SESSION['modal_sucesso']
            );
            break;
            
        case 'nova_nota_fiscal':
            // Limpa tudo incluindo os dados NF para nova nota
            log_message("info", "Nova nota fiscal iniciada");
            session_destroy();
            session_start();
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
                fputcsv($output, ['ID', 'Chave NF', 'Número NF', 'RAN', 'Número Ordem', 'Volume', 'Part Number Produção', 'Part Number Expedição', 'Resultado', 'Data', 'Hora', 'Usuário', 'Código Expedição'], ';');
                
                foreach ($validacoes as $validacao) {
                    // Formata a chave NF para exibição
                    $chave_formatada = $validacao['chave_nf'];
                    if (strlen($chave_formatada) === 44) {
                        $chave_formatada = substr($chave_formatada, 0, 4) . ' ' .
                                         substr($chave_formatada, 4, 4) . ' ' .
                                         substr($chave_formatada, 8, 4) . ' ' .
                                         substr($chave_formatada, 12, 4) . ' ' .
                                         substr($chave_formatada, 16, 4) . ' ' .
                                         substr($chave_formatada, 20, 4) . ' ' .
                                         substr($chave_formatada, 24, 4) . ' ' .
                                         substr($chave_formatada, 28, 4) . ' ' .
                                         substr($chave_formatada, 32, 4) . ' ' .
                                         substr($chave_formatada, 36, 4) . ' ' .
                                         substr($chave_formatada, 40, 4);
                    }
                    
                    fputcsv($output, [
                        $validacao['id'],
                        $chave_formatada,
                        $validacao['numero_nf'],
                        $validacao['numero_ran'],
                        $validacao['numero_ordem'],
                        $validacao['volume_nf'],
                        $validacao['part_number1'],
                        $validacao['part_number2'],
                        $validacao['resultado'],
                        $validacao['data'],
                        $validacao['hora'],
                        $validacao['usuario'],
                        $validacao['codigo_expedicao']
                    ], ';');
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
        fputcsv($output, ['ID', 'Chave NF', 'Número NF', 'RAN', 'Número Ordem', 'Volume', 'Part Number Produção', 'Part Number Expedição', 'Resultado', 'Data', 'Hora', 'Usuário', 'Código Expedição'], ';');
        
        foreach ($validacoes as $validacao) {
            // Formata a chave NF para exibição
            $chave_formatada = $validacao['chave_nf'];
            if (strlen($chave_formatada) === 44) {
                $chave_formatada = substr($chave_formatada, 0, 4) . ' ' .
                                 substr($chave_formatada, 4, 4) . ' ' .
                                 substr($chave_formatada, 8, 4) . ' ' .
                                 substr($chave_formatada, 12, 4) . ' ' .
                                 substr($chave_formatada, 16, 4) . ' ' .
                                 substr($chave_formatada, 20, 4) . ' ' .
                                 substr($chave_formatada, 24, 4) . ' ' .
                                 substr($chave_formatada, 28, 4) . ' ' .
                                 substr($chave_formatada, 32, 4) . ' ' .
                                 substr($chave_formatada, 36, 4) . ' ' .
                                 substr($chave_formatada, 40, 4);
            }
            
            fputcsv($output, [
                $validacao['id'],
                $chave_formatada,
                $validacao['numero_nf'],
                $validacao['numero_ran'],
                $validacao['numero_ordem'],
                $validacao['volume_nf'],
                $validacao['part_number1'],
                $validacao['part_number2'],
                $validacao['resultado'],
                $validacao['data'],
                $validacao['hora'],
                $validacao['usuario'],
                $validacao['codigo_expedicao']
            ], ';');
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
$dados_nf = $_SESSION['dados_nf'] ?? null;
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
        $stmt = $conn->prepare("SELECT * FROM validacoes WHERE numero_nf LIKE ? OR numero_ran LIKE ? OR numero_ordem LIKE ? OR part_number1 LIKE ? OR part_number2 LIKE ? OR resultado LIKE ? OR data LIKE ? OR hora LIKE ? OR usuario LIKE ? OR codigo_expedicao LIKE ? ORDER BY id DESC");
        $like = "%$filtro%";
        $stmt->execute([$like, $like, $like, $like, $like, $like, $like, $like, $like, $like]);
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
    <title>Yorozu Automotiva do Brasil - Validação de Part Number</title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --secondary: #64748b;
            --success: #059669;
            --success-light: #d1fae5;
            --warning: #d97706;
            --warning-light: #fef3c7;
            --danger: #dc2626;
            --danger-light: #fee2e2;
            --dark: #0f172a;
            --gray: #64748b;
            --gray-light: #f1f5f9;
            --gray-border: #e2e8f0;
            --white: #ffffff;
            
            --nf-color: #7c3aed;
            --ran-color: #0891b2;
            --ordem-color: #b45309;
            --volume-color: #059669;
        }
        
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            color: var(--dark);
        }
        
        /* Header */
        .app-header {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            padding: 1rem 0;
            margin-bottom: 2rem;
        }
        
        .app-title {
            color: white;
            font-size: 1.8rem;
            font-weight: 600;
            margin: 0;
        }
        
        .app-subtitle {
            color: rgba(255, 255, 255, 0.9);
            font-size: 0.9rem;
            margin-top: 0.25rem;
        }
        
        /* Container */
        .app-container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 0 1.5rem;
        }
        
        /* Cards */
        .glass-card {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-radius: 1rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
            border: 1px solid rgba(255, 255, 255, 0.3);
            overflow: hidden;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        
        .glass-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 30px 50px rgba(0, 0, 0, 0.25);
        }
        
        .card-header-modern {
            padding: 1.5rem;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            border-bottom: none;
        }
        
        .card-header-modern h3 {
            margin: 0;
            font-size: 1.25rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .card-body-modern {
            padding: 1.5rem;
        }
        
        /* Form Elements */
        .modern-input {
            border: 2px solid var(--gray-border);
            border-radius: 0.75rem;
            padding: 0.75rem 1rem;
            font-size: 1rem;
            transition: all 0.3s ease;
            background: white;
        }
        
        .modern-input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
            outline: none;
        }
        
        .modern-input:disabled {
            background-color: var(--gray-light);
            border-color: var(--gray-border);
            cursor: not-allowed;
        }
        
        .modern-label {
            font-weight: 600;
            font-size: 0.9rem;
            color: var(--secondary);
            margin-bottom: 0.5rem;
            display: block;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .modern-btn {
            border: none;
            border-radius: 0.75rem;
            padding: 0.875rem 1.5rem;
            font-weight: 600;
            font-size: 1rem;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            cursor: pointer;
            width: 100%;
        }
        
        .btn-primary-modern {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
        }
        
        .btn-primary-modern:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(37, 99, 235, 0.3);
        }
        
        .btn-success-modern {
            background: linear-gradient(135deg, var(--success), #047857);
            color: white;
        }
        
        .btn-warning-modern {
            background: linear-gradient(135deg, var(--warning), #b45309);
            color: white;
        }
        
        .btn-danger-modern {
            background: linear-gradient(135deg, var(--danger), #b91c1c);
            color: white;
        }
        
        .btn-outline-modern {
            background: transparent;
            border: 2px solid white;
            color: white;
        }
        
        .btn-outline-modern:hover {
            background: white;
            color: var(--primary);
        }
        
        /* Progress Steps */
        .progress-steps {
            display: flex;
            justify-content: space-between;
            margin: 2rem 0;
            position: relative;
            padding: 0 1rem;
        }
        
        .progress-steps::before {
            content: '';
            position: absolute;
            top: 1.5rem;
            left: 0;
            right: 0;
            height: 3px;
            background: rgba(255, 255, 255, 0.3);
            z-index: 1;
        }
        
        .step-item {
            position: relative;
            z-index: 2;
            flex: 1;
            text-align: center;
        }
        
        .step-circle {
            width: 3rem;
            height: 3rem;
            background: rgba(255, 255, 255, 0.3);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 0.75rem;
            color: white;
            font-weight: 600;
            font-size: 1.25rem;
            border: 3px solid transparent;
            transition: all 0.3s ease;
        }
        
        .step-item.active .step-circle {
            background: white;
            color: var(--primary);
            border-color: white;
            transform: scale(1.1);
        }
        
        .step-item.completed .step-circle {
            background: var(--success);
            color: white;
        }
        
        .step-label {
            color: white;
            font-weight: 500;
            font-size: 0.9rem;
        }
        
        .step-item.completed .step-label {
            color: white;
        }
        
        /* Data Display */
        .data-badge {
            display: inline-flex;
            align-items: center;
            padding: 0.5rem 1rem;
            border-radius: 2rem;
            font-weight: 600;
            font-size: 0.9rem;
            margin: 0.25rem;
            background: white;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
        }
        
        .badge-nf {
            background: var(--nf-color);
            color: white;
        }
        
        .badge-ran {
            background: var(--ran-color);
            color: white;
        }
        
        .badge-ordem {
            background: var(--ordem-color);
            color: white;
        }
        
        .badge-volume {
            background: var(--volume-color);
            color: white;
        }
        
        .data-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
            margin: 1rem 0;
        }
        
        .data-item {
            background: var(--gray-light);
            border-radius: 0.75rem;
            padding: 1rem;
            text-align: center;
        }
        
        .data-label {
            font-size: 0.8rem;
            text-transform: uppercase;
            color: var(--secondary);
            letter-spacing: 0.5px;
            margin-bottom: 0.5rem;
        }
        
        .data-value {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--dark);
            font-family: 'Courier New', monospace;
        }
        
        .part-number-highlight {
            background: var(--dark);
            color: white;
            padding: 0.75rem 1.5rem;
            border-radius: 0.5rem;
            font-family: 'Courier New', monospace;
            font-size: 1.5rem;
            font-weight: 600;
            letter-spacing: 1px;
            display: inline-block;
        }
        
        .code-display {
            background: var(--gray-light);
            border: 2px dashed var(--gray-border);
            border-radius: 0.75rem;
            padding: 1rem;
            font-family: 'Courier New', monospace;
            font-size: 0.9rem;
            word-break: break-all;
            max-height: 100px;
            overflow-y: auto;
        }
        
        .result-box {
            border-radius: 1rem;
            padding: 2rem;
            text-align: center;
            animation: slideIn 0.5s ease;
        }
        
        .result-box.success {
            background: linear-gradient(135deg, var(--success-light), #a7f3d0);
            border: 2px solid var(--success);
        }
        
        .result-box.error {
            background: linear-gradient(135deg, var(--danger-light), #fecaca);
            border: 2px solid var(--danger);
        }
        
        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .search-box {
            background: white;
            border-radius: 0.75rem;
            padding: 1rem;
            margin-bottom: 1rem;
        }
        
        .floating-btn {
            position: fixed;
            bottom: 2rem;
            right: 2rem;
            z-index: 1000;
        }
        
        .action-menu {
            display: flex;
            gap: 0.5rem;
            justify-content: flex-end;
            padding: 1rem;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 0.5rem;
        }
        
        .log-viewer {
            background: var(--dark);
            color: #10b981;
            padding: 1rem;
            border-radius: 0.5rem;
            font-family: 'Courier New', monospace;
            font-size: 0.85rem;
            max-height: 400px;
            overflow-y: auto;
            white-space: pre-wrap;
        }
        
        /* Modal Custom */
        .modal-modern .modal-content {
            border-radius: 1rem;
            border: none;
            overflow: hidden;
        }
        
        .modal-header-modern {
            padding: 1.5rem;
            border-bottom: none;
        }
        
        .modal-body-modern {
            padding: 2rem;
        }
        
        .modal-footer-modern {
            padding: 1.5rem;
            border-top: none;
        }
        
        /* Animations */
        .pulse-animation {
            animation: pulse 2s infinite;
        }
        
        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(37, 99, 235, 0.7);
            }
            70% {
                box-shadow: 0 0 0 10px rgba(37, 99, 235, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(37, 99, 235, 0);
            }
        }
        
        /* Responsive */
        @media (max-width: 768px) {
            .app-title {
                font-size: 1.4rem;
            }
            
            .progress-steps {
                flex-direction: column;
                gap: 1rem;
            }
            
            .progress-steps::before {
                display: none;
            }
            
            .step-item {
                display: flex;
                align-items: center;
                gap: 1rem;
                text-align: left;
            }
            
            .step-circle {
                margin: 0;
            }
            
            .action-menu {
                flex-direction: column;
            }
        }
        
        /* Scrollbar */
        ::-webkit-scrollbar {
            width: 8px;
            height: 8px;
        }
        
        ::-webkit-scrollbar-track {
            background: var(--gray-light);
            border-radius: 4px;
        }
        
        ::-webkit-scrollbar-thumb {
            background: var(--secondary);
            border-radius: 4px;
        }
        
        ::-webkit-scrollbar-thumb:hover {
            background: var(--primary);
        }
    </style>
</head>
<body>
    <!-- Header -->
    <header class="app-header">
        <div class="app-container">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h1 class="app-title">
                        <i class="fas fa-check-circle me-2"></i>
                        Yorozu Automotiva do Brasil - Validação de Part Number
                    </h1>
                    <div class="app-subtitle">Sistema de Validação de Part Number</div>
                </div>
                <div class="action-menu">
                    <button class="btn btn-outline-modern btn-sm" data-bs-toggle="modal" data-bs-target="#modalValidacoes">
                        <i class="fas fa-history me-2"></i>Histórico
                    </button>
                    <a href="?exportar=1" class="btn btn-outline-modern btn-sm">
                        <i class="fas fa-file-export me-2"></i>Exportar
                    </a>
                    <button class="btn btn-outline-modern btn-sm" data-bs-toggle="modal" data-bs-target="#modalLogs">
                        <i class="fas fa-file-alt me-2"></i>Logs
                    </button>
                    <a href="?limpar=1" class="btn btn-outline-modern btn-sm">
                        <i class="fas fa-broom me-2"></i>Limpar
                    </a>
                </div>
            </div>
        </div>
    </header>

    <main class="app-container">
        <!-- Progress Steps -->
        <div class="progress-steps">
            <div class="step-item <?php echo $dados_nf ? 'completed' : 'active'; ?>">
                <div class="step-circle">
                    <?php if ($dados_nf): ?>
                        <i class="fas fa-check"></i>
                    <?php else: ?>
                        1
                    <?php endif; ?>
                </div>
                <div class="step-label">Dados NF</div>
            </div>
            <div class="step-item <?php echo $etiqueta_producao ? 'completed' : ($dados_nf ? 'active' : ''); ?>">
                <div class="step-circle">
                    <?php if ($etiqueta_producao): ?>
                        <i class="fas fa-check"></i>
                    <?php else: ?>
                        2
                    <?php endif; ?>
                </div>
                <div class="step-label">Produção</div>
            </div>
            <div class="step-item <?php echo $etiqueta_expedicao ? 'completed' : ($etiqueta_producao ? 'active' : ''); ?>">
                <div class="step-circle">
                    <?php if ($etiqueta_expedicao): ?>
                        <i class="fas fa-check"></i>
                    <?php else: ?>
                        3
                    <?php endif; ?>
                </div>
                <div class="step-label">Expedição</div>
            </div>
        </div>

        <!-- Alerts -->
        <?php if ($aviso): ?>
        <div class="alert alert-warning alert-dismissible fade show glass-card mb-4" role="alert">
            <i class="fas fa-exclamation-triangle me-2"></i>
            <?php echo htmlspecialchars($aviso); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <?php if ($resultado_validacao && $resultado_validacao['status'] === 'sucesso'): ?>
        <div class="alert alert-success alert-dismissible fade show glass-card mb-4" role="alert">
            <i class="fas fa-check-circle me-2"></i>
            <strong>VALIDAÇÃO BEM-SUCEDIDA!</strong> Part Number encontrado na etiqueta de expedição.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php elseif ($resultado_validacao && $resultado_validacao['status'] === 'erro'): ?>
        <div class="alert alert-danger alert-dismissible fade show glass-card mb-4" role="alert">
            <i class="fas fa-times-circle me-2"></i>
            <strong>VALIDAÇÃO FALHOU!</strong> Part Number NÃO encontrado na etiqueta de expedição.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <!-- Step 1: NF Data -->
        <?php if (!$dados_nf): ?>
        <div class="glass-card">
            <div class="card-header-modern">
                <h3>
                    <i class="fas fa-file-invoice"></i>
                    PASSO 1: REGISTRAR DADOS DA NOTA FISCAL
                </h3>
            </div>
            <div class="card-body-modern">
                <form method="POST" action="" id="formDadosNF">
                    <input type="hidden" name="action" value="registrar_dados_nf">
                    
                    <div class="row g-4">
                        <div class="col-md-6">
                            <label class="modern-label">
                                <i class="fas fa-key me-2"></i>Chave da Nota Fiscal (44 dígitos)
                            </label>
                            <input type="text" 
                                   class="modern-input form-control form-control-lg" 
                                   name="chave_nf" 
                                   id="chave_nf"
                                   placeholder="Digite ou escaneie a chave da NF"
                                   oninput="formatarChaveNF(this)"
                                   autofocus>
                            <div class="form-text mt-2">
                                <span class="badge bg-secondary">Formato: 44 dígitos</span>
                                <span class="badge bg-info ms-2">Validação automática</span>
                            </div>
                        </div>
                        
                        <div class="col-md-6">
                            <label class="modern-label">
                                <i class="fas fa-barcode me-2"></i>Número do RAN
                            </label>
                            <input type="text" 
                                   class="modern-input form-control form-control-lg" 
                                   name="numero_ran" 
                                   id="numero_ran"
                                   placeholder="Digite o RAN"
                                   oninput="this.value = this.value.toUpperCase()">
                            <div class="form-text mt-2">
                                <span class="badge bg-secondary">Romaneio de Acompanhamento</span>
                            </div>
                        </div>
                        
                        <div class="col-md-6">
                            <label class="modern-label">
                                <i class="fas fa-cubes me-2"></i>Volume da Nota
                            </label>
                            <input type="number" 
                                   class="modern-input form-control form-control-lg" 
                                   name="volume_nf" 
                                   id="volume_nf"
                                   placeholder="Digite o volume"
                                   min="1"
                                   value="1">
                        </div>
                        
                        <div class="col-md-6">
                            <div class="info-box bg-light p-3 rounded">
                                <small class="text-muted">
                                    <i class="fas fa-info-circle me-2"></i>
                                    Informações extraídas automaticamente:
                                </small>
                                <div class="mt-2">
                                    <span class="badge badge-nf me-2">Número NF</span>
                                    <span class="badge badge-ordem">Ordem (M)</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <button type="submit" class="modern-btn btn-primary-modern mt-4">
                        <i class="fas fa-check-circle"></i>
                        Registrar Dados da Nota Fiscal
                    </button>
                </form>
            </div>
        </div>
        <?php else: ?>
        <!-- NF Data Display -->
        <div class="glass-card mb-4">
            <div class="card-header-modern">
                <h3>
                    <i class="fas fa-file-invoice"></i>
                    DADOS DA NOTA FISCAL
                </h3>
            </div>
            <div class="card-body-modern">
                <div class="data-grid">
                    <div class="data-item">
                        <div class="data-label">Número NF</div>
                        <div class="data-value" style="color: var(--nf-color);"><?php echo htmlspecialchars($dados_nf['numero_nf']); ?></div>
                    </div>
                    <div class="data-item">
                        <div class="data-label">RAN</div>
                        <div class="data-value" style="color: var(--ran-color);"><?php echo htmlspecialchars($dados_nf['numero_ran']); ?></div>
                    </div>
                    <div class="data-item">
                        <div class="data-label">Volume</div>
                        <div class="data-value" style="color: var(--volume-color);"><?php echo htmlspecialchars($dados_nf['volume_nf']); ?></div>
                    </div>
                </div>
                
                <div class="text-center mt-3">
                    <div class="data-label">Chave NF</div>
                    <div class="code-display">
                        <?php echo htmlspecialchars($dados_nf['chave']['chave_formatada']); ?>
                    </div>
                </div>
                
                <div class="text-center mt-3">
                    <form method="POST" action="" style="display: inline-block;">
                        <input type="hidden" name="action" value="nova_nota_fiscal">
                        <button type="submit" class="btn btn-warning-modern modern-btn" style="width: auto;">
                            <i class="fas fa-file-invoice"></i>
                            Nova NF
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Step 2: Production Label -->
        <div class="row g-4">
            <div class="col-md-6">
                <div class="glass-card">
                    <div class="card-header-modern" style="background: linear-gradient(135deg, #059669, #047857);">
                        <h3>
                            <i class="fas fa-industry"></i>
                            PASSO 2: ETIQUETA DE PRODUÇÃO
                        </h3>
                    </div>
                    <div class="card-body-modern">
                        <?php if (!$etiqueta_producao): ?>
                        <form method="POST" action="" id="formEtiquetaProducao">
                            <input type="hidden" name="action" value="ler_etiqueta_producao">
                            
                            <label class="modern-label">
                                <i class="fas fa-qrcode me-2"></i>Código da Etiqueta
                            </label>
                            <input type="text" 
                                   class="modern-input form-control form-control-lg mb-3" 
                                   name="etiqueta_producao" 
                                   id="etiqueta_producao"
                                   placeholder="Digite ou escaneie a etiqueta"
                                   oninput="this.value = this.value.toUpperCase().replace(/\s/g, '')"
                                   autofocus>
                            
                            <div class="form-text mb-3">
                                <span class="badge bg-secondary">Mínimo 13 caracteres</span>
                                <span class="badge bg-info ms-2">Extrai Part Number e Ordem</span>
                            </div>
                            
                            <button type="submit" class="modern-btn btn-success-modern">
                                <i class="fas fa-check-circle"></i>
                                Confirmar Leitura
                            </button>
                        </form>
                        <?php else: ?>
                        <div class="text-center">
                            <div class="data-item mb-3">
                                <div class="data-label">Part Number</div>
                                <div class="part-number-highlight">
                                    <?php echo htmlspecialchars($etiqueta_producao['part_number']); ?>
                                </div>
                            </div>
                            
                            <?php if ($etiqueta_producao['numero_ordem']): ?>
                            <div class="data-item">
                                <div class="data-label">Número da Ordem</div>
                                <div class="data-value" style="color: var(--ordem-color);">
                                    <?php echo htmlspecialchars($etiqueta_producao['numero_ordem']); ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <div class="code-display mt-3">
                                <small class="text-muted">Código completo:</small><br>
                                <?php echo htmlspecialchars($etiqueta_producao['codigo_completo']); ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Step 3: Shipping Label -->
            <div class="col-md-6">
                <div class="glass-card">
                    <div class="card-header-modern" style="background: linear-gradient(135deg, #2563eb, #1d4ed8);">
                        <h3>
                            <i class="fas fa-shipping-fast"></i>
                            PASSO 3: ETIQUETA DE EXPEDIÇÃO
                        </h3>
                    </div>
                    <div class="card-body-modern">
                        <?php if ($etiqueta_producao): ?>
                            <?php if (!$etiqueta_expedicao): ?>
                            <form method="POST" action="" id="formEtiquetaExpedicao">
                                <input type="hidden" name="action" value="validar_etiqueta_expedicao">
                                
                                <label class="modern-label">
                                    <i class="fas fa-barcode me-2"></i>Código de Expedição
                                </label>
                                <input type="text" 
                                       class="modern-input form-control form-control-lg mb-3" 
                                       name="codigo_expedicao" 
                                       id="codigo_expedicao"
                                       placeholder="Digite ou escaneie o código"
                                       oninput="this.value = this.value.toUpperCase()"
                                       autofocus>
                                
                                <div class="form-text mb-3">
                                    <span class="badge bg-secondary">Campo livre</span>
                                    <span class="badge bg-info ms-2">Busca automática do Part Number</span>
                                </div>
                                
                                <button type="submit" class="modern-btn btn-primary-modern">
                                    <i class="fas fa-search"></i>
                                    Buscar e Validar Part Number
                                </button>
                            </form>
                            <?php else: ?>
                            <div class="text-center">
                                <div class="data-label">Código de Expedição</div>
                                <div class="code-display mb-3">
                                    <?php 
                                    $codigo = htmlspecialchars($etiqueta_expedicao['codigo_completo']);
                                    $resultado = $etiqueta_expedicao['resultado_validacao'];
                                    
                                    if ($resultado['encontrado'] && isset($resultado['part_number_encontrado'])) {
                                        $pn = $resultado['part_number_encontrado'];
                                        $posicao = $resultado['posicao'];
                                        $comprimento = strlen($pn);
                                        
                                        $parte1 = substr($codigo, 0, $posicao);
                                        $parte2 = substr($codigo, $posicao, $comprimento);
                                        $parte3 = substr($codigo, $posicao + $comprimento);
                                        
                                        echo $parte1 . '<span class="bg-warning p-1 rounded">' . $parte2 . '</span>' . $parte3;
                                    } else {
                                        echo $codigo;
                                    }
                                    ?>
                                </div>
                                
                                <?php if ($resultado['encontrado']): ?>
                                <div class="alert alert-success">
                                    <i class="fas fa-check-circle me-2"></i>
                                    <strong>Part Number encontrado!</strong><br>
                                    Posição: <?php echo $resultado['posicao'] + 1; ?>
                                    <?php if (isset($resultado['observacao'])): ?>
                                    <br><small><?php echo htmlspecialchars($resultado['observacao']); ?></small>
                                    <?php endif; ?>
                                </div>
                                <?php else: ?>
                                <div class="alert alert-danger">
                                    <i class="fas fa-times-circle me-2"></i>
                                    <strong>Part Number NÃO encontrado!</strong>
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        <?php else: ?>
                        <div class="text-center py-5">
                            <i class="fas fa-arrow-up fa-3x text-muted mb-3"></i>
                            <h5 class="text-muted">Aguardando etiqueta de produção</h5>
                            <p class="text-muted">Leia a etiqueta de produção primeiro</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Complete Validation Result -->
        <?php if ($etiqueta_producao && $etiqueta_expedicao): ?>
        <div class="glass-card mt-4">
            <div class="card-header-modern" style="background: linear-gradient(135deg, #7c3aed, #6d28d9);">
                <h3>
                    <i class="fas fa-check-double"></i>
                    RESULTADO DA VALIDAÇÃO
                </h3>
            </div>
            <div class="card-body-modern">
                <div class="result-box <?php echo ($etiqueta_expedicao['resultado_validacao']['encontrado']) ? 'success' : 'error'; ?>">
                    <div class="row align-items-center">
                        <div class="col-md-4">
                            <i class="fas fa-industry fa-3x mb-3"></i>
                            <h5>Produção</h5>
                            <div class="part-number-highlight" style="font-size: 1rem;">
                                <?php echo htmlspecialchars($etiqueta_producao['part_number']); ?>
                            </div>
                            <small class="text-muted">Esperado</small>
                        </div>
                        
                        <div class="col-md-4">
                            <?php if ($etiqueta_expedicao['resultado_validacao']['encontrado']): ?>
                            <i class="fas fa-check-circle fa-4x text-success"></i>
                            <h4 class="text-success mt-2">LIBERADO</h4>
                            <?php else: ?>
                            <i class="fas fa-times-circle fa-4x text-danger"></i>
                            <h4 class="text-danger mt-2">BLOQUEADO</h4>
                            <?php endif; ?>
                        </div>
                        
                        <div class="col-md-4">
                            <i class="fas fa-shipping-fast fa-3x mb-3"></i>
                            <h5>Expedição</h5>
                            <div class="code-display">
                                <?php echo htmlspecialchars(substr($etiqueta_expedicao['codigo_completo'], 0, 30)); ?>
                                <?php if (strlen($etiqueta_expedicao['codigo_completo']) > 30): ?>...<?php endif; ?>
                            </div>
                        </div>
                    </div>
                    
                    <div class="data-grid mt-4">
                        <div class="data-item">
                            <div class="data-label">NF</div>
                            <div class="data-value"><?php echo $dados_nf['numero_nf']; ?></div>
                        </div>
                        <div class="data-item">
                            <div class="data-label">RAN</div>
                            <div class="data-value"><?php echo $dados_nf['numero_ran']; ?></div>
                        </div>
                        <div class="data-item">
                            <div class="data-label">Volume</div>
                            <div class="data-value"><?php echo $dados_nf['volume_nf']; ?></div>
                        </div>
                    </div>
                </div>
                
                <div class="text-center mt-4">
                    <form method="POST" action="" style="display: inline-block;">
                        <input type="hidden" name="action" value="finalizar_validacao">
                        <button type="submit" class="modern-btn btn-success-modern" style="width: auto;">
                            <i class="fas fa-check-double"></i>
                            Finalizar Validação
                        </button>
                    </form>
                    <form method="POST" action="" style="display: inline-block;">
                        <input type="hidden" name="action" value="nova_nota_fiscal">
                        <button type="submit" class="modern-btn btn-warning-modern" style="width: auto;">
                            <i class="fas fa-file-invoice"></i>
                            Nova NF
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>

    <!-- Floating Action Button -->
    <button class="floating-btn modern-btn btn-primary-modern" style="width: auto;" onclick="window.scrollTo({top: 0, behavior: 'smooth'})">
        <i class="fas fa-arrow-up"></i>
    </button>

    <!-- Modal Histórico -->
    <div class="modal fade modal-modern" id="modalValidacoes" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header-modern bg-primary text-white">
                    <h5 class="modal-title">
                        <i class="fas fa-history me-2"></i>
                        Histórico de Validações
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body-modern">
                    <div class="search-box">
                        <input type="text" id="pesquisaValidacoes" class="modern-input form-control" placeholder="Pesquisar por NF, RAN, Ordem, PartNumber...">
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead class="table-light">
                                <tr>
                                    <th>ID</th>
                                    <th>NF</th>
                                    <th>RAN</th>
                                    <th>Ordem</th>
                                    <th>Volume</th>
                                    <th>Part Number Prod.</th>
                                    <th>Part Number Exp.</th>
                                    <th>Resultado</th>
                                    <th>Data/Hora</th>
                                </tr>
                            </thead>
                            <tbody id="tabelaValidacoes">
                                <?php foreach ($validacoes_todas as $validacao): ?>
                                <tr>
                                    <td><?php echo $validacao['id']; ?></td>
                                    <td><span class="badge badge-nf"><?php echo htmlspecialchars($validacao['numero_nf']); ?></span></td>
                                    <td><span class="badge badge-ran"><?php echo htmlspecialchars($validacao['numero_ran']); ?></span></td>
                                    <td>
                                        <?php if ($validacao['numero_ordem'] && $validacao['numero_ordem'] !== 'N/A'): ?>
                                        <span class="badge badge-ordem"><?php echo htmlspecialchars($validacao['numero_ordem']); ?></span>
                                        <?php else: ?>
                                        <span class="badge bg-secondary">N/A</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge badge-volume"><?php echo htmlspecialchars($validacao['volume_nf']); ?></span></td>
                                    <td><code><?php echo htmlspecialchars($validacao['part_number1']); ?></code></td>
                                    <td><code><?php echo htmlspecialchars($validacao['part_number2']); ?></code></td>
                                    <td>
                                        <?php if ($validacao['resultado'] === 'LIBERADO'): ?>
                                        <span class="badge bg-success">LIBERADO</span>
                                        <?php else: ?>
                                        <span class="badge bg-danger">REJEITADO</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $validacao['data'] . ' ' . $validacao['hora']; ?></td>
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
    <div class="modal fade modal-modern" id="modalLogs" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header-modern bg-dark text-white">
                    <h5 class="modal-title">
                        <i class="fas fa-file-alt me-2"></i>
                        Logs do Sistema
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body-modern">
                    <div class="mb-3">
                        <button class="btn btn-primary-modern" onclick="atualizarLogs()">
                            <i class="fas fa-sync-alt me-2"></i>Atualizar
                        </button>
                        <button class="btn btn-success-modern ms-2" onclick="copiarLogs()">
                            <i class="fas fa-copy me-2"></i>Copiar
                        </button>
                    </div>
                    <div class="log-viewer" id="conteudoLogs">
                        <?php echo htmlspecialchars($logs_conteudo); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Erro -->
    <?php if ($modal_erro): ?>
    <div class="modal fade show" id="modalErroAuto" tabindex="-1" style="display: block;">
        <div class="modal-dialog">
            <div class="modal-content" style="background: linear-gradient(135deg, #fee2e2, #fecaca);">
                <div class="modal-header-modern border-0">
                    <h5 class="modal-title text-danger">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <?php echo htmlspecialchars($modal_erro['titulo']); ?>
                    </h5>
                </div>
                <div class="modal-body-modern text-center">
                    <i class="fas fa-times-circle fa-5x text-danger mb-4"></i>
                    <pre class="bg-white p-3 rounded text-start"><?php echo htmlspecialchars($modal_erro['mensagem']); ?></pre>
                </div>
                <div class="modal-footer-modern border-0">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="finalizar_validacao">
                        <button type="submit" class="modern-btn btn-danger-modern">
                            <i class="fas fa-times me-2"></i>Fechar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal Sucesso -->
    <?php if ($modal_sucesso): ?>
    <div class="modal fade show" id="modalSucessoAuto" tabindex="-1" style="display: block;">
        <div class="modal-dialog">
            <div class="modal-content" style="background: linear-gradient(135deg, #d1fae5, #a7f3d0);">
                <div class="modal-header-modern border-0">
                    <h5 class="modal-title text-success">
                        <i class="fas fa-check-circle me-2"></i>
                        <?php echo htmlspecialchars($modal_sucesso['titulo']); ?>
                    </h5>
                </div>
                <div class="modal-body-modern text-center">
                    <i class="fas fa-thumbs-up fa-5x text-success mb-4"></i>
                    <h4><?php echo htmlspecialchars($modal_sucesso['mensagem']); ?></h4>
                </div>
                <div class="modal-footer-modern border-0">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="finalizar_validacao">
                        <button type="submit" class="modern-btn btn-success-modern">
                            <i class="fas fa-check me-2"></i>OK
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Formatar chave NF
        function formatarChaveNF(input) {
            let value = input.value.replace(/\D/g, '');
            let formatted = '';
            
            for (let i = 0; i < value.length && i < 44; i++) {
                if (i > 0 && i % 4 === 0) {
                    formatted += ' ';
                }
                formatted += value[i];
            }
            
            input.value = formatted;
        }
        
        // Foco automático
        window.addEventListener('DOMContentLoaded', () => {
            if (document.getElementById('chave_nf')) {
                document.getElementById('chave_nf').focus();
            } else if (document.getElementById('etiqueta_producao') && !document.getElementById('etiqueta_producao').disabled) {
                document.getElementById('etiqueta_producao').focus();
            } else if (document.getElementById('codigo_expedicao') && !document.getElementById('codigo_expedicao').disabled) {
                document.getElementById('codigo_expedicao').focus();
            }
        });
        
        // Pesquisa no histórico
        document.getElementById('pesquisaValidacoes')?.addEventListener('input', function(e) {
            const termo = e.target.value.toLowerCase();
            const linhas = document.querySelectorAll('#tabelaValidacoes tr');
            
            linhas.forEach(linha => {
                const texto = linha.textContent.toLowerCase();
                linha.style.display = texto.includes(termo) ? '' : 'none';
            });
        });
        
        // Logs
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
                .then(() => alert('Logs copiados!'))
                .catch(err => console.error('Erro:', err));
        }
        
        // Auto-submit com Enter
        document.getElementById('chave_nf')?.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                document.getElementById('numero_ran').focus();
            }
        });
        
        document.getElementById('numero_ran')?.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                document.getElementById('volume_nf').focus();
            }
        });
        
        document.getElementById('volume_nf')?.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                document.getElementById('formDadosNF').submit();
            }
        });
        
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
        
        // Modais automáticos
        <?php if ($modal_erro): ?>
        var modalErro = new bootstrap.Modal(document.getElementById('modalErroAuto'));
        modalErro.show();
        <?php endif; ?>
        
        <?php if ($modal_sucesso): ?>
        var modalSucesso = new bootstrap.Modal(document.getElementById('modalSucessoAuto'));
        modalSucesso.show();
        <?php endif; ?>
        
        // Smooth scroll
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                e.preventDefault();
                document.querySelector(this.getAttribute('href')).scrollIntoView({
                    behavior: 'smooth'
                });
            });
        });
    </script>
</body>
</html>
<?php
// Fechar conexão
$conn = null;
?>