<?php
// ===== IMPORTAÇÃO DE PEDIDO EDI (FIRM ORDER) =====
// Cria um lote "esperado" a partir de um arquivo de pedido EDI (TSV recebido
// do cliente, ver pasta edi/ para exemplos), antes de qualquer bipagem
// existir. O arquivo nunca é gravado em disco - é lido e parseado em
// memória, e descartado ao fim da requisição.
//
// Fluxo em 2 passos dentro desta mesma página:
// 1) action=preview: usuário sobe o arquivo; parseamos e agrupamos as
//    linhas por Delivery Note No, mostrando os grupos encontrados para o
//    usuário escolher quais formam o lote.
// 2) action=criar: usuário confirma os grupos selecionados (itens já vieram
//    num campo hidden, sem reprocessar o arquivo) e o lote é criado via
//    criar_lote_a_partir_de_itens_esperados() (auth.php). A bipagem em si
//    acontece depois, normalmente em Expedicao.php, e é vinculada ao lote
//    em lote_bipagens.php - ver progresso em confirmar_lote.php.
require_once __DIR__ . '/auth.php';
exigir_lider();

// Tamanho máximo aceito para o arquivo de pedido - bem acima do observado
// nos exemplos (poucos KB), só para não aceitar algo claramente errado.
const EDI_TAMANHO_MAXIMO_BYTES = 5 * 1024 * 1024;

// Colunas do EDI usadas pelo sistema, por nome (a ordem das colunas no
// arquivo pode variar entre remessas - por isso lemos pelo cabeçalho, não
// por posição fixa).
const EDI_COLUNAS_OBRIGATORIAS = ['Parts No', 'Delivery Qty'];

// Faz o parse do conteúdo (TSV com cabeçalho na 1ª linha) e devolve a lista
// de itens válidos (array de arrays), ou uma string com o erro.
function edi_parsear_conteudo($conteudo) {
    $linhas = preg_split('/\r\n|\r|\n/', (string)$conteudo);
    $linhas = array_values(array_filter($linhas, function ($l) { return trim($l) !== ''; }));

    if (empty($linhas)) {
        return "Arquivo vazio.";
    }

    $cabecalho = explode("\t", array_shift($linhas));
    $indices = [];
    foreach ($cabecalho as $i => $nome) {
        $indices[trim($nome)] = $i;
    }

    foreach (EDI_COLUNAS_OBRIGATORIAS as $coluna) {
        if (!isset($indices[$coluna])) {
            return "Arquivo não parece um pedido EDI válido (coluna \"$coluna\" não encontrada no cabeçalho).";
        }
    }

    $campo = function ($campos, $nome) use ($indices) {
        $i = $indices[$nome] ?? null;
        return $i !== null ? trim($campos[$i] ?? '') : '';
    };

    $itens = [];
    foreach ($linhas as $linha) {
        $campos = explode("\t", $linha);

        $part_number = $campo($campos, 'Parts No');
        $quantidade = (int)$campo($campos, 'Delivery Qty');
        if ($part_number === '' || $quantidade <= 0) {
            // Linha sem part number ou quantidade inválida - ignorada
            // silenciosamente (cabeçalhos duplicados, linhas em branco no
            // meio do arquivo, etc.).
            continue;
        }

        $itens[] = [
            'part_number' => $part_number,
            'quantidade' => $quantidade,
            'parts_name' => $campo($campos, 'Parts Name'),
            'numero_caixas' => $campo($campos, 'Number of Boxes'),
            'ran_no' => $campo($campos, 'RAN No'),
            'delivery_note_no' => $campo($campos, 'Delivery Note No'),
            'delivery_order_date' => $campo($campos, 'Delivery Order Date'),
            'parts_pick_up_date' => $campo($campos, 'Parts Pick Up Date'),
        ];
    }

    if (empty($itens)) {
        return "Nenhuma linha válida encontrada no arquivo (verifique se as colunas Parts No / Delivery Qty estão preenchidas).";
    }

    return $itens;
}

// Agrupa os itens parseados por Delivery Note No (chave natural de um grupo
// de entrega - vira o numero_nota do lote, ver criar_lote_a_partir_de_itens_esperados()).
// Itens sem Delivery Note No caem num grupo "(sem número de nota)".
function edi_agrupar_por_nota(array $itens) {
    $grupos = [];
    foreach ($itens as $item) {
        $chave = $item['delivery_note_no'] !== '' ? $item['delivery_note_no'] : '(sem número de nota)';
        if (!isset($grupos[$chave])) {
            $grupos[$chave] = [];
        }
        $grupos[$chave][] = $item;
    }
    return $grupos;
}

$erro = null;
$etapa = 'upload';
$grupos = [];
$itens_json_para_reenvio = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'preview') {
    $arquivo = $_FILES['arquivo_edi'] ?? null;

    if ($arquivo === null || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $erro = "Selecione um arquivo de pedido EDI para importar.";
    } elseif ($arquivo['error'] !== UPLOAD_ERR_OK) {
        $erro = "Falha ao receber o arquivo (código {$arquivo['error']}). Tente novamente.";
    } elseif ($arquivo['size'] > EDI_TAMANHO_MAXIMO_BYTES) {
        $erro = "Arquivo maior que o limite permitido (" . (int)(EDI_TAMANHO_MAXIMO_BYTES / 1024 / 1024) . "MB).";
    } else {
        $conteudo = file_get_contents($arquivo['tmp_name']);
        $resultado = edi_parsear_conteudo($conteudo);

        if (is_string($resultado)) {
            $erro = $resultado;
        } else {
            $grupos = edi_agrupar_por_nota($resultado);
            $etapa = 'preview';
            $itens_json_para_reenvio = json_encode($resultado);
            log_message('info', "Usuário '" . usuario_logado() . "' fez upload do pedido EDI '{$arquivo['name']}' (" . count($resultado) . " item(ns), " . count($grupos) . " grupo(s) por nota)");
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'criar') {
    $itens_todos = json_decode($_POST['itens_json'] ?? '[]', true);
    $grupos_selecionados = $_POST['grupos_selecionados'] ?? [];

    if (!is_array($itens_todos) || empty($itens_todos)) {
        $erro = "Não foi possível recuperar os itens do arquivo. Suba o arquivo novamente.";
    } elseif (empty($grupos_selecionados)) {
        $erro = "Selecione ao menos um grupo (nota) para criar o lote.";
    } else {
        $itens_selecionados = array_values(array_filter($itens_todos, function ($item) use ($grupos_selecionados) {
            $chave = ($item['delivery_note_no'] ?? '') !== '' ? $item['delivery_note_no'] : '(sem número de nota)';
            return in_array($chave, $grupos_selecionados, true);
        }));

        $resultado = criar_lote_a_partir_de_itens_esperados($itens_selecionados, usuario_logado());

        if (is_array($resultado)) {
            $_SESSION['sucesso'] = "Lote <strong>" . htmlspecialchars($resultado['nome']) . "</strong> criado a partir do pedido EDI (" . count($itens_selecionados) . " item(ns)). Agora é só bipar as peças e vincular ao lote.";
            header('Location: dashboard.php');
            exit;
        }

        $erro = $resultado;
        // Mantém a tela de preview com os grupos, para o usuário corrigir a seleção sem subir o arquivo de novo.
        $grupos = edi_agrupar_por_nota($itens_todos);
        $etapa = 'preview';
        $itens_json_para_reenvio = json_encode($itens_todos);
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Importar Pedido EDI - Sistema de Validação de Expedição YAB</title>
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
        .grupo-card {
            border: 1px solid #dee2e6;
            border-radius: 8px;
            margin-bottom: 12px;
        }
        .grupo-card-header {
            background-color: #f8f9fa;
            padding: 10px 15px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="container d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h3 mb-0"><i class="fas fa-file-import"></i> Importar Pedido EDI</h1>
                <div style="color:#bdc3c7;">Logado como: <?php echo htmlspecialchars(usuario_logado()); ?></div>
            </div>
            <div>
                <a href="lotes.php" class="btn btn-outline-light me-2"><i class="fas fa-arrow-left"></i> Criação de Lotes</a>
                <a href="dashboard.php" class="btn btn-outline-light me-2"><i class="fas fa-chart-bar"></i> Dashboard</a>
                <a href="logout.php" class="btn btn-outline-light"><i class="fas fa-sign-out-alt"></i> Sair</a>
            </div>
        </div>
    </div>

    <div class="container" style="max-width: 900px;">
        <?php if ($erro): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($erro); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <?php if ($etapa === 'upload'): ?>
        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-upload"></i> Selecionar arquivo do pedido
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Suba o arquivo de pedido EDI (Firm Order) recebido do cliente. O sistema vai ler as peças pedidas,
                    agrupar por número de nota (Delivery Note No) e deixar você escolher quais grupos formam o lote.
                    Nenhuma bipagem é feita aqui - o lote nasce "esperando" as peças, que precisam ser bipadas depois
                    em Expedição e vinculadas ao lote.
                </p>
                <form method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="preview">
                    <div class="mb-3">
                        <input type="file" name="arquivo_edi" class="form-control form-control-lg" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg">
                        <i class="fas fa-magnifying-glass"></i> Analisar Arquivo
                    </button>
                </form>
            </div>
        </div>
        <?php else: ?>
        <form method="POST" action="" id="formCriarLoteEdi">
            <input type="hidden" name="action" value="criar">
            <input type="hidden" name="itens_json" value="<?php echo htmlspecialchars($itens_json_para_reenvio); ?>">

            <div class="card mb-3">
                <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                    <span><i class="fas fa-list"></i> Grupos encontrados no arquivo (<?php echo count($grupos); ?>)</span>
                    <button type="submit" class="btn btn-primary" id="btnCriarLote" disabled>
                        <i class="fas fa-box-open"></i> Criar Lote com Selecionados
                    </button>
                </div>
                <div class="card-body">
                    <p class="text-muted mb-3">
                        Marque os grupos que devem entrar no <strong>mesmo lote</strong>. Se marcar mais de um grupo com
                        número de nota diferente, o número da nota do lote fica em branco (preencha manualmente na
                        confirmação de dados). Grupos não marcados podem ser importados depois, subindo o arquivo de novo.
                    </p>

                    <?php foreach ($grupos as $chave_grupo => $itens_grupo): ?>
                    <?php
                        $total_qtd = array_sum(array_column($itens_grupo, 'quantidade'));
                        $datas_coleta = array_unique(array_filter(array_column($itens_grupo, 'parts_pick_up_date')));
                        $slug_grupo = 'grupo-edi-' . md5($chave_grupo);
                    ?>
                    <div class="grupo-card">
                        <div class="grupo-card-header">
                            <input type="checkbox" class="form-check-input chk-grupo" name="grupos_selecionados[]"
                                   value="<?php echo htmlspecialchars($chave_grupo); ?>" id="<?php echo $slug_grupo; ?>-chk">
                            <label class="form-check-label fw-bold flex-grow-1" for="<?php echo $slug_grupo; ?>-chk" style="cursor:pointer;">
                                <i class="fas fa-file-invoice"></i> Nota <?php echo htmlspecialchars($chave_grupo); ?>
                            </label>
                            <span class="badge bg-secondary"><?php echo count($itens_grupo); ?> linha(s) do pedido</span>
                            <span class="badge bg-dark"><?php echo $total_qtd; ?> peça(s)</span>
                            <?php if (!empty($datas_coleta)): ?>
                            <span class="badge bg-info text-dark"><?php echo htmlspecialchars(implode(', ', $datas_coleta)); ?></span>
                            <?php endif; ?>
                            <a href="#<?php echo $slug_grupo; ?>" data-bs-toggle="collapse" class="btn btn-sm btn-outline-secondary">
                                <i class="fas fa-eye"></i> Ver itens
                            </a>
                        </div>
                        <div class="collapse" id="<?php echo $slug_grupo; ?>">
                            <div class="table-responsive">
                                <table class="table table-sm table-striped mb-0">
                                    <thead>
                                        <tr>
                                            <th>Part Number</th>
                                            <th>Descrição</th>
                                            <th class="text-end">Qtd Pedida</th>
                                            <th class="text-end">Caixas</th>
                                            <th>RAN No</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($itens_grupo as $item): ?>
                                        <tr>
                                            <td><span class="badge bg-dark"><?php echo htmlspecialchars($item['part_number']); ?></span></td>
                                            <td><?php echo htmlspecialchars($item['parts_name']); ?></td>
                                            <td class="text-end"><?php echo (int)$item['quantidade']; ?></td>
                                            <td class="text-end"><?php echo htmlspecialchars($item['numero_caixas']); ?></td>
                                            <td><?php echo htmlspecialchars($item['ran_no']); ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </form>
        <div>
            <a href="upload_edi.php" class="btn btn-outline-secondary"><i class="fas fa-rotate-left"></i> Subir outro arquivo</a>
        </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const checkboxesGrupo = document.querySelectorAll('.chk-grupo');
        const btnCriarLote = document.getElementById('btnCriarLote');

        function atualizarBotao() {
            if (!btnCriarLote) return;
            const marcados = document.querySelectorAll('.chk-grupo:checked').length;
            btnCriarLote.disabled = marcados === 0;
        }

        checkboxesGrupo.forEach(chk => chk.addEventListener('change', atualizarBotao));
        atualizarBotao();
    </script>
<?php include __DIR__ . '/voltar.php'; ?>
</body>
</html>
