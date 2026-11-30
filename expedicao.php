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

// ===== AUTENTICAÇÃO =====
// Login obrigatório para bipar - garante que toda leitura seja atribuída a
// um usuário identificado (ver $_SESSION['usuario'] mais abaixo).
require_once __DIR__ . '/auth.php';
exigir_login();
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/parts_yorozu.php';
require_once __DIR__ . '/codigos_equivalencia.php';

// Configurações do sistema - mesmo arquivo usado por auth.php (ver DB_FILE_AUTH),
// para nunca haver divergência entre as duas conexões.
define('DB_FILE', DB_FILE_AUTH);

// ===== LOGS (gravados no banco, tabela `logs` - função log_message() definida em auth.php) =====
// Inicializar logs
log_message("info", "Sistema de validação de Part Number iniciado");

// ===== CONEXÃO COM BANCO DE DADOS =====
try {
    $conn = new PDO("sqlite:" . DB_FILE);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Ver comentário equivalente em auth.php::get_auth_conn() - evita ficar até
    // 60s (padrão do PDO) esperando em silêncio o lock de outra bipagem.
    $conn->exec("PRAGMA busy_timeout = 5000");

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
            codigo_expedicao TEXT,
            etiquetas_lidas INTEGER NOT NULL DEFAULT 1,
            etiqueta_producao TEXT,
            etiqueta_producao_2 TEXT
        )";
        $conn->exec($sql);
        log_message("info", "Tabela 'validacoes' criada com todas as colunas");
    } else {
        // Adiciona colunas que ainda não existirem (bancos criados antes delas existirem)
        $colunas_existentes = array_column($table_info, 'name');
        $colunas_novas = [
            'codigo_expedicao' => 'TEXT',
            // Quantas etiquetas físicas foram lidas para esta bipagem - normalmente
            // 1, mas peças de "etiqueta dupla" (ver auth.php) somam 2 quando a 2ª
            // etiqueta é mesclada em vez de virar uma bipagem extra.
            'etiquetas_lidas' => 'INTEGER NOT NULL DEFAULT 1',
            // Código completo da etiqueta de produção lida (com número de série),
            // usado para impedir reler a MESMA etiqueta física já liberada (ver
            // verificação em 'ler_etiqueta_producao' abaixo). Diferente do
            // part_number1 (que é só o PN extraído e pode se repetir legitimamente
            // entre peças de etiqueta dupla, cujas 2 etiquetas físicas têm números
            // de série diferentes).
            'etiqueta_producao' => 'TEXT',
            // Código completo da 2ª etiqueta física, para peças de etiqueta dupla
            // cuja 2ª leitura é mesclada nesta mesma linha (não gera linha própria) -
            // sem isto, a 2ª etiqueta física nunca ficaria registrada em lugar
            // nenhum e poderia ser relida sem ser bloqueada.
            'etiqueta_producao_2' => 'TEXT',
            // Marca se a bipagem pertence a um part number de etiqueta dupla,
            // gravada no momento do INSERT (ver 'validar_etiqueta_expedicao'
            // abaixo). Usada só para excluir essas linhas do índice único de
            // 'etiqueta_producao' (ver abaixo) - part numbers de etiqueta
            // dupla podem, em casos raros, ter peças diferentes com o mesmo
            // código de etiqueta, e a checagem de duplicidade por código
            // (que já as protege) é feita na aplicação, não pelo índice.
            'eh_etiqueta_dupla' => 'INTEGER NOT NULL DEFAULT 0',
            // Se esta bipagem pode aparecer na lista de "bipagens sem lote" (telas
            // de criar/editar lote) para ser agrupada num lote. Todas as bipagens
            // feitas pelo próprio sistema nascem com 1 (padrão da coluna). Usada
            // pra excluir dados históricos importados de outro sistema (ex: leituras
            // antigas migradas em bloco, que não devem ser misturadas com bipagens
            // novas na hora de montar um lote) - fica 0 nesses casos, gravado
            // diretamente no banco pelo script de importação, não pela aplicação.
            'elegivel_lote' => 'INTEGER NOT NULL DEFAULT 1',
        ];
        foreach ($colunas_novas as $nome_coluna => $definicao) {
            if (!in_array($nome_coluna, $colunas_existentes, true)) {
                $conn->exec("ALTER TABLE validacoes ADD COLUMN $nome_coluna $definicao");
                log_message("info", "Coluna '$nome_coluna' adicionada à tabela 'validacoes'");
            }
        }
    }

    // Índices para a checagem de duplicidade de etiqueta de produção (ver
    // 'ler_etiqueta_producao' abaixo), que roda a CADA leitura de etiqueta -
    // a ação mais frequente do sistema. Sem índice, essa consulta faz uma
    // varredura completa da tabela `validacoes`, que só cresce (histórico
    // de expedição não é limpo) e fica cada vez mais lenta.
    // Criados só se ainda não existirem (checagem via sqlite_master) para não
    // rodar DDL a cada requisição - CREATE INDEX, mesmo com IF NOT EXISTS,
    // ainda precisa abrir uma transação de schema a cada chamada.
    $indices_existentes = array_column(
        $conn->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'validacoes'")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!in_array('idx_validacoes_etiqueta_producao', $indices_existentes, true)) {
        $conn->exec("CREATE INDEX idx_validacoes_etiqueta_producao ON validacoes(etiqueta_producao)");
    }
    if (!in_array('idx_validacoes_etiqueta_producao_2', $indices_existentes, true)) {
        $conn->exec("CREATE INDEX idx_validacoes_etiqueta_producao_2 ON validacoes(etiqueta_producao_2)");
    }

    // Trava de verdade contra duplicidade: a checagem em 'ler_etiqueta_producao'
    // (abaixo) sozinha tem uma janela de corrida - duas leituras da MESMA
    // etiqueta física, quase simultâneas (dois terminais/usuários), podem
    // passar pela checagem antes de qualquer uma delas gravar no banco. Um
    // índice único parcial (só sobre linhas LIBERADO) faz o próprio SQLite
    // recusar a 2ª gravação, fechando essa brecha. Exclui linhas de etiqueta
    // dupla (eh_etiqueta_dupla = 0) porque, para essas, o mesmo código pode
    // legitimamente aparecer em até 2 peças diferentes (ver comentário da
    // coluna) - a proteção contra duplicidade delas fica só na aplicação (ver
    // 'ler_etiqueta_producao'), sem essa trava de banco como backstop de
    // corrida. Em try/catch porque, se já existir alguma duplicata na base
    // (ex: de antes desta trava existir), a criação falha - preferível seguir
    // sem a trava a derrubar o sistema inteiro; fica logado para alguém
    // limpar os dados manualmente.
    // "_v2": nome novo porque o predicado mudou (antes não filtrava
    // eh_etiqueta_dupla) - força recriar em bancos que já tinham o índice
    // antigo, que fica órfão e é removido explicitamente.
    if (!in_array('idx_validacoes_etiqueta_producao_unica_v2', $indices_existentes, true)) {
        try {
            $conn->exec("DROP INDEX IF EXISTS idx_validacoes_etiqueta_producao_unica");
            $conn->exec("CREATE UNIQUE INDEX idx_validacoes_etiqueta_producao_unica_v2 ON validacoes(etiqueta_producao) WHERE resultado = 'LIBERADO' AND etiqueta_producao IS NOT NULL AND etiqueta_producao != '' AND eh_etiqueta_dupla = 0");
        } catch (PDOException $e) {
            log_message("error", "Não foi possível criar o índice único de etiqueta de produção (provável duplicata já existente na base): " . $e->getMessage());
        }
    }

    log_message("info", "Banco de dados conectado com sucesso");
    
} catch(PDOException $e) {
    log_message("error", "Erro ao conectar ao banco de dados: " . $e->getMessage());
    die("Erro no banco de dados. Verifique os logs.");
}

// ===== EQUIVALÊNCIA DE CÓDIGOS (RENAULT <-> YOROZU) =====
// define('ARQUIVO_CODIGOS_EQUIVALENCIA', ...), mapa_equivalencia_snapshot(),
// ler_pares_equivalencia_do_xlsx() e carregar_mapa_equivalencia() vêm de
// codigos_equivalencia.php (compartilhado com leituras.php).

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

// ===== ETIQUETA DE TERCEIROS (fabricante que só passa pela empresa) =====
// Formato com campos separados por "|", ex:
//   |552867LR0B|100.00|L19063|SEQ:242423|1|000038
// Só os Part Numbers abaixo são aceitos neste formato. O código completo
// (com o SEQ) é único por peça, então serve para a checagem de duplicidade.
const PARTNUMBERS_ETIQUETA_TERCEIROS = ['552867LR0B', '552877LR0B'];

// Retorna o Part Number se a etiqueta (já em maiúsculas, sem espaços) está no
// formato de terceiros e o PN é um dos permitidos; senão false. O "|" inicial
// é opcional (alguns coletores o descartam).
function extrair_part_number_etiqueta_terceiros($etiqueta) {
    $pns = implode('|', PARTNUMBERS_ETIQUETA_TERCEIROS);
    if (preg_match('/^\|?(' . $pns . ')\|[0-9.,]+\|[A-Z0-9]+\|SEQ:[0-9]+\|[0-9]+\|[0-9]+\|?$/', $etiqueta, $m)) {
        return $m[1];
    }
    return false;
}

// ===== FUNÇÕES AUXILIARES =====
// True se o Part Number extraído da etiqueta de produção é do tipo Colômbia
// (código Renault ou Yorozu presente no mapa de equivalência).
function part_number_eh_colombia($part_number) {
    $pn = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$part_number));
    return $pn !== '' && array_key_exists($pn, carregar_mapa_equivalencia());
}
function extrair_part_number_etiqueta_producao($etiqueta) {
    $pn_terceiros = extrair_part_number_etiqueta_terceiros($etiqueta);
    if ($pn_terceiros !== false) {
        return $pn_terceiros;
    }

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

// Verifica se o valor bipado no campo da etiqueta de PRODUÇÃO está fora do
// formato esperado - o sinal mais comum de que o coletor mandou DUAS leituras
// no mesmo bipe (etiquetas concatenadas sem separador), ou de que foi bipado
// algo que não é etiqueta de produção (código de expedição, URL, número solto).
//
// Padrão observado em ~3.800 leituras válidas do histórico: toda etiqueta de
// produção legítima tem no máximo 30 caracteres. Qualquer coisa mais longa é
// quase sempre duas leituras grudadas no mesmo bipe. A checagem é SÓ por
// comprimento - as verificações antigas de "quantos números de série" e
// "termina em número de série" foram removidas.
//
// Retorna null se está no padrão, ou uma string curta com o motivo se não está.
// NÃO se aplica a códigos curtos de equivalência (Colômbia, < 13 caracteres),
// que por definição são só o Part Number, sem número de série - o chamador já
// pula esta checagem nesse caso.
function etiqueta_producao_fora_do_padrao($etiqueta) {
    if (strlen($etiqueta) > 32) {
        return "comprimento " . strlen($etiqueta) . " (máximo legítimo observado: 30)";
    }
    return null;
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

// Gera o relatório em .xlsx com duas abas: "Validacoes" (bipagens, com o
// lote a que pertencem) e "Lotes" (resumo de cada lote criado). Retorna
// diretamente o arquivo para download e encerra a execução.
function gerar_relatorio_exportacao($conn) {
    $stmt = $conn->query("SELECT v.*, l.numero_nota AS numero_nota, l.data_expedicao AS data_expedicao, l.assinado_em AS assinado_em FROM validacoes v LEFT JOIN lotes l ON l.nome = v.lote_nome ORDER BY v.id DESC");
    $validacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($validacoes)) {
        $_SESSION['aviso'] = "Não há validações para exportar!";
        return false;
    }

    $linhas_validacoes = [
        ['ID', 'Part Number Produção', 'Part Number Expedição', 'Resultado', 'Data', 'Hora', 'Usuário', 'Código Expedição', 'Lote', 'Nº da Nota', 'Dia da Expedição', 'Horário da Expedição', 'Descrição (Parts Yorozu)', 'Cliente (Parts Yorozu)']
    ];
    foreach ($validacoes as $v) {
        $identificacao = identificar_part_number_yorozu($v['part_number1'], $v['part_number2']);

        $linhas_validacoes[] = [
            (int)$v['id'],
            (string)$v['part_number1'],
            (string)$v['part_number2'],
            (string)$v['resultado'],
            (string)$v['data'],
            (string)$v['hora'],
            (string)$v['usuario'],
            (string)$v['codigo_expedicao'],
            $v['lote_nome'] !== null ? (string)$v['lote_nome'] : '-',
            ($v['numero_nota'] ?? '') !== '' ? (string)$v['numero_nota'] : '-',
            ($v['data_expedicao'] ?? '') !== '' ? (string)$v['data_expedicao'] : '-',
            !empty($v['assinado_em']) ? substr((string)$v['assinado_em'], 11, 8) : '-',
            $identificacao['descricao'] ?? '-',
            $identificacao['cliente'] ?? '-',
        ];
    }

    $lotes = $conn->query("
        SELECT l.*,
               COUNT(v.id) AS total,
               SUM(CASE WHEN v.resultado = 'LIBERADO' THEN 1 ELSE 0 END) AS liberados,
               SUM(CASE WHEN v.resultado = 'REJEITADO' THEN 1 ELSE 0 END) AS rejeitados
        FROM lotes l
        LEFT JOIN validacoes v ON v.lote_nome = l.nome
        GROUP BY l.id
        ORDER BY l.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $linhas_lotes = [
        ['Nome do Lote', 'Status', 'Criado em', 'Usuário Responsável', 'Qtd. Bipagens', 'Liberados', 'Rejeitados',
         'Placa', 'Motorista', 'Data de Expedição', 'Horário da Expedição', 'Nº da Nota', 'Volume', 'Assinado', 'Assinado em']
    ];
    foreach ($lotes as $l) {
        $linhas_lotes[] = [
            (string)$l['nome'],
            (string)$l['status'],
            (string)$l['criado_em'],
            (string)$l['usuario'],
            (int)$l['total'],
            (int)$l['liberados'],
            (int)$l['rejeitados'],
            $l['placa'] !== null ? (string)$l['placa'] : '-',
            $l['motorista'] !== null ? (string)$l['motorista'] : '-',
            $l['data_expedicao'] !== null ? (string)$l['data_expedicao'] : '-',
            !empty($l['assinado_em']) ? substr((string)$l['assinado_em'], 11, 8) : '-',
            ($l['numero_nota'] ?? '') !== '' ? (string)$l['numero_nota'] : '-',
            $l['volume'] !== null ? (string)$l['volume'] : '-',
            $l['status'] === 'assinado' ? 'Sim' : 'Não',
            $l['assinado_em'] !== null ? (string)$l['assinado_em'] : '-',
        ];
    }

    $movimentacoes = $conn->query("
        SELECT m.acao, m.usuario, m.data_hora, l.nome AS lote_nome
        FROM lote_movimentacoes m
        JOIN lotes l ON l.id = m.lote_id
        ORDER BY m.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $linhas_movimentacoes = [
        ['Lote', 'Ação', 'Usuário', 'Data/Hora']
    ];
    foreach ($movimentacoes as $m) {
        $linhas_movimentacoes[] = [
            (string)$m['lote_nome'],
            (string)$m['acao'],
            (string)$m['usuario'],
            (string)$m['data_hora'],
        ];
    }

    $filename = "relatorio_validacoes_" . date('Y-m-d_H-i-s') . ".xlsx";

    log_message("info", "Relatório .xlsx gerado com sucesso: $filename - " . count($validacoes) . " validações, " . count($lotes) . " lotes, " . count($movimentacoes) . " movimentações");

    exportar_xlsx_multiplas_planilhas([
        'Validacoes' => $linhas_validacoes,
        'Lotes' => $linhas_lotes,
        'Movimentacoes' => $linhas_movimentacoes,
    ], $filename);
}

// ===== PROCESSAMENTO DE AÇÕES =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    switch($action) {
        case 'ler_etiqueta_producao':
            // Nova leitura descarta qualquer confirmação de duplicidade pendente.
            unset($_SESSION['duplicidade_pendente']);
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

            // Códigos curtos de equivalência (Colômbia, ver eh_codigo_equivalencia_exato())
            // são, por definição, só o Part Number - sem nenhum campo extra (número de
            // série, lote, etc.) que diferencie uma peça física da outra. Diferente das
            // etiquetas normais (>=13 caracteres), duas peças DIFERENTES desse fluxo geram
            // o MESMO código sempre, então a checagem de duplicidade abaixo (e o índice
            // único que a reforça, ver conexão acima) não pode ser aplicada aqui -
            // bloquearia peças legítimas, não duplicatas de verdade. Sem forma de
            // diferenciar peças físicas a partir desse código, o fluxo Colômbia fica sem
            // essa proteção específica.
            $eh_codigo_curto_sem_serial = strlen($etiqueta) < 13;
            $eh_dupla = partnumber_tem_etiqueta_dupla($part_number);

            // Etiqueta fora do formato esperado (ver etiqueta_producao_fora_do_padrao()):
            // quase sempre é o coletor mandando duas leituras grudadas no mesmo bipe -
            // a etiqueta concatenada nunca bate com nenhum código já gravado, então a
            // checagem de duplicidade logo abaixo não pega, e a peça acaba contada duas
            // vezes (foi assim que a nota id 3501/3505 foi liberada em dobro).
            //
            // Bloqueio sempre ativo: a etiqueta longa demais é barrada na hora, sem
            // depender de nenhuma env var. A outra metade ("já tem uma igual liberada")
            // é tratada pela checagem de duplicidade logo abaixo.
            // Etiqueta de terceiros já foi validada por formato estrito (acima) - o
            // limite de 32 caracteres não se aplica a ela (tem ~46).
            if (!$eh_codigo_curto_sem_serial && extrair_part_number_etiqueta_terceiros($etiqueta) === false) {
                $motivo_fora_padrao = etiqueta_producao_fora_do_padrao($etiqueta);
                if ($motivo_fora_padrao !== null) {
                    $usuario_fp = $_SESSION['usuario'] ?? 'SISTEMA';
                    log_message(
                        "warning",
                        "Etiqueta de produção fora do padrão - BLOQUEADA"
                        . " - Motivo: $motivo_fora_padrao, Código: $etiqueta, PartNumber: $part_number, Usuário: $usuario_fp"
                    );
                    $_SESSION['aviso'] = "Etiqueta de produção fora do padrão ($motivo_fora_padrao). Bipe uma etiqueta de cada vez, só a etiqueta de produção.";
                    try {
                        $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao, eh_etiqueta_dupla) VALUES (?, ?, 'DUPLICADO', ?, ?, ?, ?, ?, ?)")
                            ->execute([$part_number, '-', date('Y-m-d'), date('H:i:s'), $usuario_fp, '', $etiqueta, $eh_dupla ? 1 : 0]);
                    } catch (PDOException $e) {
                        log_message("error", "Erro ao registrar etiqueta fora do padrão: " . $e->getMessage());
                    }
                    break;
                }
            }

            // Impede reler a MESMA etiqueta de produção (código completo, com número
            // de série) que já foi bipada e liberada com sucesso.
            //
            // Part numbers de etiqueta dupla (ver auth.php) esperam até 2 leituras
            // do MESMO código físico por peça (1ª libera, 2ª mescla - ver
            // 'validar_etiqueta_expedicao' abaixo). A checagem por CÓDIGO (não por
            // contagem "global" do part number) é o que permite isso: uma 2ª leitura
            // do código já visto é a 2ª etiqueta legítima da mesma peça; só a partir
            // da 3ª leitura DESSE MESMO CÓDIGO é que vira duplicidade de verdade.
            // Uma peça DIFERENTE do mesmo part number, com um código de etiqueta
            // diferente, nunca esbarra nessa checagem (é tratada como peça nova),
            // ao contrário da versão anterior desta checagem, que bloqueava pela
            // contagem do part number inteiro e impedia liberar qualquer peça nova
            // depois da primeira.
            if (!$eh_codigo_curto_sem_serial) {
            try {
                $stmt_duplicata = $conn->prepare("SELECT etiquetas_lidas FROM validacoes WHERE (etiqueta_producao = ? OR etiqueta_producao_2 = ?) AND resultado = 'LIBERADO' ORDER BY id DESC LIMIT 1");
                $stmt_duplicata->execute([$etiqueta, $etiqueta]);
                $linha_existente = $stmt_duplicata->fetch(PDO::FETCH_ASSOC);
                // Sem isto, o statement fica com o cursor aberto (mesmo após
                // fetch()) segurando um lock de leitura nesta conexão até o
                // fim da requisição - como Expedicao.php usa uma conexão PDO
                // separada da de auth.php (log_message etc.), esse lock preso
                // bloqueava a próxima escrita na OUTRA conexão por até
                // busy_timeout inteiro, travando a tela sem necessidade.
                $stmt_duplicata->closeCursor();

                $ja_bloqueado = $linha_existente !== false
                    && (!$eh_dupla || (int)$linha_existente['etiquetas_lidas'] >= 2);

                // Modo "permitir duplicadas" (admin): deixa bipar de novo, sem aviso.
                if ($ja_bloqueado && permitir_duplicadas_ativo()) {
                    $ja_bloqueado = false;
                }

                // Etiqueta COLÔMBIA duplicada (com o modo acima desligado): não bloqueia
                // direto - guarda a leitura pendente e a tela pergunta ao operador
                // (Cancelar / Aceitar). Ver 'confirmar_duplicidade' e 'cancelar_duplicidade'.
                // Etiquetas não-Colômbia seguem bloqueadas, sem opção de aceitar.
                if ($ja_bloqueado && part_number_eh_colombia($part_number)) {
                    $_SESSION['duplicidade_pendente'] = [
                        'codigo_completo' => $etiqueta,
                        'part_number' => $part_number,
                        'eh_dupla' => $eh_dupla,
                    ];
                    log_message("warning", "[COLÔMBIA] Duplicidade detectada - aguardando confirmação do operador - Código: $etiqueta, PartNumber: $part_number, Usuário: " . ($_SESSION['usuario'] ?? 'SISTEMA'));
                    break;
                }

                if ($ja_bloqueado) {
                    $_SESSION['aviso'] = "Esta etiqueta de produção já foi bipada e liberada anteriormente. Não é permitido ler a mesma etiqueta duas vezes.";
                    // Loga também eh_dupla e etiquetas_lidas encontradas - útil pra
                    // diferenciar duplicidade de verdade de um part number que
                    // deveria estar cadastrado como etiqueta dupla mas não foi
                    // reconhecido como tal (ex: texto cadastrado não bate 100% com
                    // o Part Number extraído da etiqueta).
                    $usuario_bloqueio = $_SESSION['usuario'] ?? 'SISTEMA';
                    log_message("warning", "Tentativa de reler etiqueta de produção já liberada - Código: $etiqueta, PartNumber: $part_number, EtiquetaDupla: " . ($eh_dupla ? 'SIM' : 'NÃO') . ", EtiquetasLidasAntes: " . (int)$linha_existente['etiquetas_lidas'] . ", Usuário: $usuario_bloqueio");

                    // Registra a tentativa bloqueada como uma linha em 'validacoes'
                    // (resultado 'DUPLICADO'), igual a LIBERADO/REJEITADO - sem isso,
                    // uma tentativa de duplicidade só existia como texto solto em
                    // logs.php, sem aparecer em Leituras (que já tem filtro por
                    // resultado, part number, data etc.) nem no relatório exportado.
                    // Best-effort: se a gravação falhar, não impede o aviso ao usuário.
                    try {
                        $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao, eh_etiqueta_dupla) VALUES (?, ?, 'DUPLICADO', ?, ?, ?, ?, ?, ?)")
                            ->execute([$part_number, '-', date('Y-m-d'), date('H:i:s'), $usuario_bloqueio, '', $etiqueta, $eh_dupla ? 1 : 0]);
                    } catch (PDOException $e) {
                        log_message("error", "Erro ao registrar tentativa de duplicidade: " . $e->getMessage());
                    }
                    break;
                }
            } catch (PDOException $e) {
                // Banco ocupado (outra bipagem escrevendo ao mesmo tempo) - melhor
                // pedir para tentar de novo do que travar a tela sem explicação.
                // O log_message() abaixo usa outra conexão ao mesmo arquivo e pode
                // falhar pelo mesmo motivo - não deixa isso derrubar a página.
                try {
                    log_message("error", "Erro ao checar duplicidade de etiqueta de produção: " . $e->getMessage());
                } catch (PDOException $e2) {
                    // ignora - já vamos mostrar o aviso ao usuário de qualquer forma
                }
                $_SESSION['aviso'] = "Sistema ocupado processando outra bipagem. Tente novamente em alguns segundos.";
                break;
            }
            }

            // Só chega aqui com < 13 caracteres se for uma exceção de código de equivalência (Colômbia)
            $origem_colombia = $eh_codigo_curto_sem_serial;

            $_SESSION['etiqueta_producao'] = [
                'codigo_completo' => $etiqueta,
                'part_number' => $part_number,
                'origem_colombia' => $origem_colombia
            ];

            $tag_log = $origem_colombia ? "[COLÔMBIA] " : "";
            $tag_dupla = $eh_dupla ? " [ETIQUETA DUPLA]" : "";
            log_message("info", "{$tag_log}Etiqueta de produção lida{$tag_dupla} - Código: $etiqueta, PartNumber: $part_number");
            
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

            // A etiqueta de PRODUÇÃO nunca pode ser bipada no campo da etiqueta de
            // EXPEDIÇÃO. A etiqueta de expedição pode (e deve) se repetir entre
            // peças - é a mesma caixa para várias -, então NÃO se bloqueia por ela
            // repetir; bloqueia-se apenas quando o que foi bipado aqui é, na
            // verdade, uma etiqueta de produção. Sem isto dava para "liberar" a
            // carga bipando de novo a própria etiqueta de produção, já que a
            // validação abaixo só checa se o Part Number está contido no código, e
            // a etiqueta de produção contém o Part Number - furando a checagem de
            // duplicidade do passo 1 (ver 'ler_etiqueta_producao' acima).
            //
            // Normaliza igual ao passo 1 (maiúsculas, sem espaços) para bater com o
            // código bipado na produção e com o valor gravado em etiqueta_producao.
            $codigo_expedicao_normalizado = strtoupper(str_replace(' ', '', $codigo_expedicao));
            $codigo_producao_atual = strtoupper(str_replace(' ', '', $_SESSION['etiqueta_producao']['codigo_completo'] ?? ''));
            $pn_esperado_bloqueio = $_SESSION['etiqueta_producao']['part_number'];
            $eh_dupla_bloqueio = partnumber_tem_etiqueta_dupla($pn_esperado_bloqueio);

            // (a) mesma etiqueta bipada na produção e na expedição.
            $eh_etiqueta_producao_no_campo_expedicao =
                $codigo_producao_atual !== '' && $codigo_expedicao_normalizado === $codigo_producao_atual;

            // (b) qualquer etiqueta de produção já bipada e liberada antes
            // (inclusive as de etiqueta dupla - a leitura repetida legítima é a da
            // etiqueta de PRODUÇÃO no passo 1, nunca no campo de expedição).
            if (!$eh_etiqueta_producao_no_campo_expedicao) {
                try {
                    $stmt_prod_relida = $conn->prepare("SELECT 1 FROM validacoes WHERE (etiqueta_producao = ? OR etiqueta_producao_2 = ?) AND resultado = 'LIBERADO' LIMIT 1");
                    $stmt_prod_relida->execute([$codigo_expedicao_normalizado, $codigo_expedicao_normalizado]);
                    $eh_etiqueta_producao_no_campo_expedicao = $stmt_prod_relida->fetchColumn() !== false;
                    $stmt_prod_relida->closeCursor();
                } catch (PDOException $e) {
                    // Banco ocupado - melhor pedir para tentar de novo do que liberar sem checar.
                    try {
                        log_message("error", "Erro ao checar etiqueta de produção no campo de expedição: " . $e->getMessage());
                    } catch (PDOException $e2) {
                        // ignora - o aviso ao usuário já vai aparecer
                    }
                    $_SESSION['aviso'] = "Sistema ocupado processando outra bipagem. Tente novamente em alguns segundos.";
                    break;
                }
            }

            if ($eh_etiqueta_producao_no_campo_expedicao) {
                $usuario_bloqueio = $_SESSION['usuario'] ?? 'SISTEMA';
                $_SESSION['aviso'] = "A etiqueta de produção não pode ser bipada no campo da etiqueta de expedição. Bipe a etiqueta de expedição (da caixa/carga).";
                log_message("warning", "Etiqueta de produção bipada no campo de expedição - Código: $codigo_expedicao_normalizado, PartNumber: $pn_esperado_bloqueio, Usuário: $usuario_bloqueio");

                // Mesmo registro de tentativa bloqueada usado em 'ler_etiqueta_producao'.
                // Best-effort: se a gravação falhar, não impede o aviso ao usuário.
                try {
                    $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao, eh_etiqueta_dupla) VALUES (?, ?, 'DUPLICADO', ?, ?, ?, ?, ?, ?)")
                        ->execute([$pn_esperado_bloqueio, '-', date('Y-m-d'), date('H:i:s'), $usuario_bloqueio, '', $codigo_expedicao_normalizado, $eh_dupla_bloqueio ? 1 : 0]);
                } catch (PDOException $e) {
                    log_message("error", "Erro ao registrar tentativa de duplicidade (campo expedição): " . $e->getMessage());
                }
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

                // Códigos curtos de equivalência (Colômbia) não têm serial e não
                // servem pra garantir unicidade - não gravar em etiqueta_producao
                // nesse caso, senão o índice único (ver conexão acima) bloquearia
                // peças LEGÍTIMAS diferentes com o mesmo código na hora do INSERT.
                // Part numbers de etiqueta dupla, diferente de antes, TÊM o código
                // gravado normalmente: é o que permite a checagem por código em
                // 'ler_etiqueta_producao' (ao invés de por contagem do part number
                // inteiro) - e o índice único (ver conexão acima) já exclui essas
                // linhas via eh_etiqueta_dupla, então não há risco de um código
                // repetido entre peças diferentes ser barrado indevidamente ali.
                $eh_dupla_esperado = partnumber_tem_etiqueta_dupla($part_number_esperado);
                $codigo_etiqueta_para_registro = ($_SESSION['etiqueta_producao']['origem_colombia'] ?? false)
                    ? null
                    : ($_SESSION['etiqueta_producao']['codigo_completo'] ?? '');

                // Part numbers com etiqueta dupla (ver auth.php) têm duas
                // etiquetas físicas por peça - se a mesma pessoa acabou de
                // bipar o mesmo part number e essa bipagem ainda está livre
                // (sem lote), a leitura atual é a 2ª etiqueta da mesma peça:
                // mescla com a existente em vez de criar uma bipagem extra,
                // para não atrapalhar a contagem na hora de montar o lote.
                $duplicidade_confirmada = !empty($_SESSION['etiqueta_producao']['duplicidade_confirmada']);
                // Leitura com duplicidade confirmada nunca é mesclada: é uma peça
                // física própria, que o operador atestou.
                $bipagem_para_mesclar = ($eh_dupla_esperado && !$duplicidade_confirmada)
                    ? buscar_bipagem_livre_recente($part_number_esperado, $usuario)
                    : null;

                if ($bipagem_para_mesclar !== null) {
                    $conn->prepare("UPDATE validacoes SET etiquetas_lidas = etiquetas_lidas + 1, etiqueta_producao_2 = ? WHERE id = ?")
                        ->execute([$codigo_etiqueta_para_registro, $bipagem_para_mesclar['id']]);

                    log_message("info", "{$tag_log}ETIQUETA DUPLA - PartNumber: $part_number_esperado, 2ª etiqueta mesclada com a bipagem #{$bipagem_para_mesclar['id']} (usuário: $usuario) - não gerou bipagem extra");
                } else {
                    try {
                        // Modo "permitir duplicadas": se esta etiqueta já foi liberada
                        // antes, o código vai para etiqueta_producao_duplicada (o
                        // índice único de etiqueta_producao recusaria o INSERT).
                        $etiqueta_ja_liberada = false;
                        if (permitir_duplicadas_ativo() && !$eh_dupla_esperado && $codigo_etiqueta_para_registro !== null && $codigo_etiqueta_para_registro !== '') {
                            $stmt_ja = $conn->prepare("SELECT 1 FROM validacoes WHERE etiqueta_producao = ? AND resultado = 'LIBERADO' LIMIT 1");
                            $stmt_ja->execute([$codigo_etiqueta_para_registro]);
                            $etiqueta_ja_liberada = $stmt_ja->fetchColumn() !== false;
                            $stmt_ja->closeCursor();
                        }
                        // Duplicidade confirmada pelo operador (Colômbia): mesmo tratamento -
                        // código em etiqueta_producao_duplicada, fora do índice único.
                        if ($duplicidade_confirmada && $codigo_etiqueta_para_registro !== null && $codigo_etiqueta_para_registro !== '') {
                            $etiqueta_ja_liberada = true;
                        }

                        $stmt = $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao, eh_etiqueta_dupla, duplicidade_confirmada, etiqueta_producao_duplicada) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmt->execute([
                            $part_number_esperado,
                            $resultado_validacao['part_number_encontrado'] ?? $part_number_esperado,
                            $resultado,
                            $dt,
                            $hr,
                            $usuario,
                            $codigo_expedicao,
                            $etiqueta_ja_liberada ? null : $codigo_etiqueta_para_registro,
                            $eh_dupla_esperado ? 1 : 0,
                            $etiqueta_ja_liberada ? 1 : 0,
                            $etiqueta_ja_liberada ? $codigo_etiqueta_para_registro : null
                        ]);

                        $tag_dupla = $eh_dupla_esperado ? " [ETIQUETA DUPLA - 1ª leitura]" : "";
                        if ($duplicidade_confirmada) {
                            $tag_dupla .= " [DUPLICIDADE CONFIRMADA PELO OPERADOR]";
                        }
                        log_message("info", "{$tag_log}VALIDAÇÃO BEM-SUCEDIDA{$tag_dupla} - PartNumber Esperado: $part_number_esperado, Encontrado em: $codigo_expedicao - CARGA LIBERADA");
                    } catch(PDOException $e) {
                        // Índice único de etiqueta_producao (ver conexão acima) barrou esta
                        // gravação: outra requisição liberou a MESMA etiqueta física primeiro,
                        // entre a checagem de duplicidade (passo 1) e este insert (passo 2) -
                        // ver 'ler_etiqueta_producao'. O modal de sucesso já foi preparado
                        // acima achando que ia dar certo; desfaz isso e avisa o usuário, em
                        // vez de deixar a tela dizer "CARGA LIBERADA" sem ter sido gravada.
                        if (strpos($e->getMessage(), 'UNIQUE constraint failed') !== false) {
                            // Limpa também etiqueta_producao/etiqueta_expedicao - não só o
                            // banner de topo, mas a caixa de comparação do rodapé da página
                            // (renderizada a partir dessas duas) também afirmaria "CARGA
                            // LIBERADA PARA DESPACHO", o que seria falso aqui: nada foi
                            // gravado. Isso joga a tela de volta pro estado inicial (Passo 1),
                            // mostrando só o aviso abaixo - mesmo comportamento já usado
                            // quando a duplicidade é detectada na leitura (passo 1).
                            $codigo_duplicado = $_SESSION['etiqueta_producao']['codigo_completo'] ?? '';
                            unset($_SESSION['modal_sucesso'], $_SESSION['etiqueta_producao'], $_SESSION['etiqueta_expedicao']);
                            $_SESSION['resultado_validacao'] = null;
                            $_SESSION['aviso'] = "Esta etiqueta de produção já foi bipada e liberada por outra pessoa nesse instante. Não é permitido ler a mesma etiqueta duas vezes.";
                            log_message("warning", "{$tag_log}Duplicidade detectada no momento da gravação (corrida entre duas leituras simultâneas) - Código: $codigo_duplicado, PartNumber: $part_number_esperado, Usuário: $usuario");

                            // Mesmo registro de tentativa bloqueada usado em 'ler_etiqueta_producao'
                            // (ver comentário lá) - aqui é o caso raro de corrida entre 2 leituras
                            // simultâneas da mesma etiqueta, detectado só na hora de gravar.
                            try {
                                $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao, eh_etiqueta_dupla) VALUES (?, ?, 'DUPLICADO', ?, ?, ?, ?, ?, ?)")
                                    ->execute([$part_number_esperado, '-', $dt, $hr, $usuario, $codigo_expedicao, $codigo_duplicado, $eh_dupla_esperado ? 1 : 0]);
                            } catch (PDOException $e2) {
                                log_message("error", "Erro ao registrar tentativa de duplicidade (corrida): " . $e2->getMessage());
                            }
                        } else {
                            log_message("error", "Erro ao inserir no banco de dados: " . $e->getMessage());
                        }
                    }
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
                    $stmt = $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $part_number_esperado,
                        'NÃO ENCONTRADO',
                        $resultado,
                        $dt,
                        $hr,
                        $usuario,
                        $codigo_expedicao,
                        $_SESSION['etiqueta_producao']['codigo_completo'] ?? ''
                    ]);
                    
                    log_message("warning", "{$tag_log}VALIDAÇÃO FALHOU - PartNumber Esperado: $part_number_esperado, Não encontrado em: $codigo_expedicao - CARGA BLOQUEADA");
                } catch(PDOException $e) {
                    log_message("error", "Erro ao inserir no banco de dados: " . $e->getMessage());
                }
            }
            
            break;
            
        case 'confirmar_duplicidade':
            $pendente = $_SESSION['duplicidade_pendente'] ?? null;
            if (!$pendente) {
                break;
            }
            unset($_SESSION['duplicidade_pendente']);
            $_SESSION['etiqueta_producao'] = [
                'codigo_completo' => $pendente['codigo_completo'],
                'part_number' => $pendente['part_number'],
                'origem_colombia' => false,
                'duplicidade_confirmada' => true,
            ];
            unset($_SESSION['etiqueta_expedicao'], $_SESSION['resultado_validacao']);
            log_message("warning", "[COLÔMBIA] Duplicidade CONFIRMADA pelo operador - Código: {$pendente['codigo_completo']}, PartNumber: {$pendente['part_number']}, Usuário: " . ($_SESSION['usuario'] ?? 'SISTEMA'));
            break;

        case 'cancelar_duplicidade':
            $pendente = $_SESSION['duplicidade_pendente'] ?? null;
            if (!$pendente) {
                break;
            }
            unset($_SESSION['duplicidade_pendente']);
            $usuario_cancel = $_SESSION['usuario'] ?? 'SISTEMA';
            $_SESSION['aviso'] = "Leitura cancelada: etiqueta de produção já bipada e liberada anteriormente.";
            log_message("warning", "[COLÔMBIA] Duplicidade CANCELADA pelo operador - Código: {$pendente['codigo_completo']}, PartNumber: {$pendente['part_number']}, Usuário: $usuario_cancel");
            // Mesmo registro de tentativa bloqueada do fluxo normal (resultado DUPLICADO).
            try {
                $conn->prepare("INSERT INTO validacoes (part_number1, part_number2, resultado, data, hora, usuario, codigo_expedicao, etiqueta_producao, eh_etiqueta_dupla) VALUES (?, ?, 'DUPLICADO', ?, ?, ?, ?, ?, ?)")
                    ->execute([$pendente['part_number'], '-', date('Y-m-d'), date('H:i:s'), $usuario_cancel, '', $pendente['codigo_completo'], !empty($pendente['eh_dupla']) ? 1 : 0]);
            } catch (PDOException $e) {
                log_message("error", "Erro ao registrar duplicidade cancelada: " . $e->getMessage());
            }
            break;

        case 'alternar_duplicadas':
            if (!usuario_e_admin()) {
                $_SESSION['aviso'] = "Somente administradores podem alterar esta configuração.";
                break;
            }
            $novo_valor = permitir_duplicadas_ativo() ? '0' : '1';
            config_set('permitir_duplicadas', $novo_valor, $_SESSION['usuario'] ?? 'SISTEMA');
            log_message("warning", "Modo 'permitir duplicadas' " . ($novo_valor === '1' ? 'LIGADO' : 'DESLIGADO') . " por " . ($_SESSION['usuario'] ?? 'SISTEMA'));
            $_SESSION['aviso'] = $novo_valor === '1'
                ? "Bipagem de etiquetas duplicadas LIBERADA: etiquetas já lidas passam a ser aceitas sem aviso."
                : "Bipagem de etiquetas duplicadas DESATIVADA: etiquetas já lidas voltam a ser bloqueadas.";
            break;

        case 'finalizar_validacao':
            // Limpar todas as etiquetas e resultados
            log_message("info", "Validação finalizada pelo usuário");
            unset(
                $_SESSION['etiqueta_producao'],
                $_SESSION['etiqueta_expedicao'],
                $_SESSION['resultado_validacao'],
                $_SESSION['modal_erro'],
                $_SESSION['modal_sucesso'],
                $_SESSION['duplicidade_pendente']
            );
            break;
            
        case 'limpar_tudo':
            log_message("info", "Sistema limpo completamente");
            session_destroy();
            session_start();
            break;
            
        case 'exportar':
            if (!usuario_e_lider_ou_admin()) {
                $_SESSION['aviso'] = "Você não tem permissão para exportar relatórios.";
                break;
            }
            try {
                gerar_relatorio_exportacao($conn);
                // gerar_relatorio_exportacao() já encerra a execução (exit) em caso de sucesso;
                // se retornar, é porque não havia dados (aviso já setado na sessão).
            } catch(PDOException $e) {
                log_message("error", "Erro ao gerar relatório: " . $e->getMessage());
                $_SESSION['aviso'] = "Erro ao gerar relatório. Verifique os logs.";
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
    if (!usuario_e_lider_ou_admin()) {
        $_SESSION['aviso'] = "Você não tem permissão para exportar relatórios.";
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
    try {
        gerar_relatorio_exportacao($conn);
        // Sem dados: cai aqui com aviso já setado na sessão.
        header('Location: ' . $_SERVER['PHP_SELF']);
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
$modo_duplicadas = usuario_e_admin() ? permitir_duplicadas_ativo() : false;
$duplicidade_pendente = $_SESSION['duplicidade_pendente'] ?? null;

// Limpar mensagens temporárias
unset($_SESSION['aviso'], $_SESSION['modal_erro'], $_SESSION['modal_sucesso']);

// Obter histórico de validações - usuário comum só bipa, não vê histórico
$validacoes_todas = [];
if (usuario_e_lider_ou_admin()) {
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
}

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

        /* Evita que o teclado virtual (mobile) cubra o modal: em vez de
           centralizar e usar 100vh (que não acompanha o encolhimento da
           viewport quando o teclado abre), o modal fica ancorado no topo
           e sua altura é limitada pela altura visível real (--vh-real,
           atualizada via JS com window.visualViewport). */
        @media (max-width: 767.98px) {
            .modal-dialog {
                margin: 0.5rem auto;
                max-height: calc(var(--vh-real, 1vh) * 100 - 1rem);
            }
            .modal-content {
                max-height: calc(var(--vh-real, 1vh) * 100 - 1rem);
                overflow-y: auto;
            }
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
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMenu" aria-controls="navbarMenu" aria-expanded="false" aria-label="Abrir menu">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarMenu">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navbarDropdown" role="button" data-bs-toggle="dropdown">
                            <i class="fas fa-cogs"></i> Sistema
                        </a>
                        <ul class="dropdown-menu">
                            <?php if (usuario_e_lider_ou_admin()): ?>
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modalValidacoes">
                                <i class="fas fa-history"></i> Histórico de Validações
                            </a></li>
                            <li><a class="dropdown-item" href="?exportar=1">
                                <i class="fas fa-file-export"></i> Exportar Relatório
                            </a></li>
                            <li><a class="dropdown-item" href="logs.php">
                                <i class="fas fa-file-alt"></i> Visualizar Logs
                            </a></li>
                            <li><hr class="dropdown-divider"></li>
                            <?php endif; ?>
                            <li><a class="dropdown-item" href="#" onclick="finalizarValidacao()">
                                <i class="fas fa-check-double"></i> Finalizar Validação
                            </a></li>
                            <li><a class="dropdown-item" href="?limpar=1">
                                <i class="fas fa-broom"></i> Limpar Tudo
                            </a></li>
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modalSobre">
                                <i class="fas fa-info-circle"></i> Sobre
                            </a></li>
                            <?php if (usuario_e_lider_ou_admin()): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="lotes.php">
                                <i class="fas fa-boxes"></i> Criar Lote
                            </a></li>
                            <li><a class="dropdown-item" href="dashboard.php">
                                <i class="fas fa-chart-bar"></i> Dashboard de Lotes
                            </a></li>
                            <li><a class="dropdown-item" href="leituras.php">
                                <i class="fas fa-list-check"></i> Leituras
                            </a></li>
                            <li><a class="dropdown-item" href="partnumbers_duplos.php">
                                <i class="fas fa-copy"></i> Part Numbers Etiqueta Dupla
                            </a></li>
                            <?php endif; ?>
                            <?php if (usuario_e_admin()): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="usuarios.php">
                                <i class="fas fa-users-cog"></i> Gerenciar Usuários
                            </a></li>
                            <li>
                                <form method="POST" action="" class="m-0">
                                    <input type="hidden" name="action" value="alternar_duplicadas">
                                    <button type="submit" class="dropdown-item">
                                        <i class="fas fa-clone"></i> Bipagens duplicadas:
                                        <?php if ($modo_duplicadas): ?>
                                        <span class="badge bg-danger">LIBERADAS</span>
                                        <?php else: ?>
                                        <span class="badge bg-secondary">bloqueadas</span>
                                        <?php endif; ?>
                                    </button>
                                </form>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </li>
                </ul>
                <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                    <?php if (usuario_logado()): ?>
                    <li class="nav-item">
                        <span class="nav-link text-muted">
                            <i class="fas fa-user"></i> <?php echo htmlspecialchars(usuario_logado()); ?>
                            <?php if (usuario_e_admin()): ?><span class="badge bg-dark">admin</span>
                            <?php elseif (usuario_tipo() === 'lider'): ?><span class="badge bg-primary">líder</span>
                            <?php endif; ?>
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
                        <?php if (!empty($etiqueta_producao['duplicidade_confirmada'])): ?>
                        <span class="badge bg-danger mb-2"><i class="fas fa-exclamation-triangle"></i> DUPLICIDADE CONFIRMADA PELO OPERADOR</span><br>
                        <?php endif; ?>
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
    <?php if (usuario_e_lider_ou_admin()): ?>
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
                                    <th>Lote</th>
                                    <th>Descrição</th>
                                    <th>Cliente</th>
                                </tr>
                            </thead>
                            <tbody id="tabelaValidacoes">
                                <?php foreach ($validacoes_todas as $validacao): ?>
                                <?php $identificacao_yorozu = identificar_part_number_yorozu($validacao['part_number1'], $validacao['part_number2']); ?>
                                <tr>
                                    <td><?php echo $validacao['id']; ?></td>
                                    <td>
                                        <span class="badge bg-dark"><?php echo htmlspecialchars($validacao['part_number1']); ?></span>
                                        <?php echo badge_duplicidade_confirmada($validacao); ?>
                                    </td>
                                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($validacao['part_number2']); ?></span></td>
                                    <td>
                                        <?php if ($validacao['resultado'] === 'LIBERADO'): ?>
                                        <span class="badge bg-success">LIBERADO</span>
                                        <?php elseif ($validacao['resultado'] === 'DUPLICADO'): ?>
                                        <span class="badge bg-warning text-dark">DUPLICADO</span>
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
                                    <td>
                                        <?php if (!empty($validacao['lote_nome'])): ?>
                                        <span class="badge bg-info text-dark"><?php echo htmlspecialchars($validacao['lote_nome']); ?></span>
                                        <?php else: ?>
                                        <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($identificacao_yorozu['descricao'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($identificacao_yorozu['cliente'] ?? '-'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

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

    <!-- Modal Duplicidade Colômbia (no meio da tela, exige Cancelar ou Aceitar) -->
    <?php if ($duplicidade_pendente): ?>
    <div class="modal fade" id="modalDuplicidade" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content border-warning border-3">
                <div class="modal-header bg-warning border-0">
                    <h5 class="modal-title fw-bold">
                        <i class="fas fa-exclamation-triangle"></i> 🇨🇴 ETIQUETA DUPLICADA - CONFIRMAR LEITURA
                    </h5>
                </div>
                <div class="modal-body text-center py-4">
                    <i class="fas fa-copy fa-4x text-warning mb-3"></i>
                    <h4>Esta etiqueta já foi bipada e liberada anteriormente.</h4>
                    <p class="mb-1">Part Number:</p>
                    <div class="part-number-display"><?php echo htmlspecialchars($duplicidade_pendente['part_number']); ?></div>
                    <div class="text-muted mt-2"><small>Código completo: <?php echo htmlspecialchars($duplicidade_pendente['codigo_completo']); ?></small></div>
                    <p class="mt-4 mb-0 fs-5"><strong>Realmente é uma nova peça?</strong><br>
                        <small class="text-muted">Ao aceitar, a leitura segue normalmente e fica registrada com a ressalva "duplicidade confirmada pelo operador".</small>
                    </p>
                </div>
                <div class="modal-footer border-0 justify-content-center gap-3 pb-4">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="cancelar_duplicidade">
                        <button type="submit" class="btn btn-danger btn-lg px-5"><i class="fas fa-times"></i> Cancelar</button>
                    </form>
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="confirmar_duplicidade">
                        <button type="submit" class="btn btn-success btn-lg px-5"><i class="fas fa-check"></i> Aceitar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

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
        // Mantém --vh-real com a altura da área realmente visível (exclui o
        // teclado virtual). window.visualViewport reflete isso; window.innerHeight
        // não muda quando o teclado abre em vários navegadores mobile.
        function atualizarVhReal() {
            const altura = (window.visualViewport ? window.visualViewport.height : window.innerHeight);
            document.documentElement.style.setProperty('--vh-real', (altura * 0.01) + 'px');
        }
        atualizarVhReal();
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', atualizarVhReal);
        } else {
            window.addEventListener('resize', atualizarVhReal);
        }

        // Quando o teclado abre e cobre o campo em foco (comum em modais no
        // celular), rola o campo para dentro da área visível.
        document.addEventListener('focusin', function(e) {
            if (e.target.matches('input, textarea, select')) {
                setTimeout(() => {
                    e.target.scrollIntoView({ block: 'center', behavior: 'smooth' });
                }, 300);
            }
        });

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
        <?php if ($duplicidade_pendente): ?>
        new bootstrap.Modal(document.getElementById('modalDuplicidade'), { backdrop: 'static', keyboard: false }).show();
        <?php endif; ?>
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