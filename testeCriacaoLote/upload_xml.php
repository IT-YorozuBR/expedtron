<?php
// ===== IMPORTAÇÃO DE NOTA FISCAL (XML NF-e) =====
// Mesma lógica de upload_edi.php (ver esse arquivo para o raciocínio geral),
// só que a fonte é o XML da Nota Fiscal Eletrônica (padrão SEFAZ, elemento
// raiz <nfeProc>/<NFe>) em vez do TSV de pedido EDI. Cada XML já É uma nota
// fiscal completa (nNF), então o "agrupamento" natural aqui é por arquivo/nota,
// não por uma coluna dentro do arquivo como no EDI - mas a tela funciona do
// mesmo jeito: usuário sobe um ou mais XMLs, o sistema lê e agrupa por nota,
// e o usuário escolhe quais notas formam o lote.
//
// Fluxo em 2 passos dentro desta mesma página:
// 1) action=preview: usuário sobe um ou mais arquivos XML; parseamos cada um
//    (part number = prod/cProd, quantidade = soma de prod/qCom por part
//    number dentro da mesma nota) e agrupamos por nNF (número da nota).
// 2) action=criar: usuário confirma as notas selecionadas (itens já vieram
//    num campo hidden, sem reprocessar os arquivos) e UM LOTE É CRIADO PARA
//    CADA NOTA selecionada (1 XML = 1 nota = 1 lote), via
//    criar_lote_a_partir_de_itens_esperados() (auth.php) - mesma função
//    usada pelo import de EDI, chamada uma vez por nota. A bipagem em si
//    acontece depois, normalmente em Expedicao.php, e é vinculada a cada
//    lote em lote_bipagens.php.
require_once __DIR__ . '/auth.php';
exigir_lider();

// Tamanho máximo aceito por arquivo XML.
const NFE_TAMANHO_MAXIMO_BYTES = 5 * 1024 * 1024;

// Máximo de arquivos por upload - só para não deixar alguém subir milhares
// de uma vez e travar a página de preview.
const NFE_MAXIMO_ARQUIVOS = 50;

const NFE_NAMESPACE = 'http://www.portalfiscal.inf.br/nfe';

// Faz o parse de um XML de NF-e e devolve a lista de itens (um por part
// number, já somando quantidades repetidas dentro da mesma nota - ver
// comentário equivalente em criar_lote_a_partir_de_itens_esperados()), ou
// uma string com o erro. Aceita tanto o XML "processado" (<nfeProc>, com
// protocolo de autorização) quanto o XML "cru" da NF-e (<NFe> direto).
function nfe_parsear_conteudo($conteudo) {
    libxml_use_internal_errors(true);
    $sx = simplexml_load_string((string)$conteudo);
    libxml_clear_errors();

    if ($sx === false) {
        return "Arquivo XML inválido ou corrompido.";
    }

    $sx->registerXPathNamespace('n', NFE_NAMESPACE);

    $nNF_nos = $sx->xpath('//n:ide/n:nNF');
    $nNF = !empty($nNF_nos) ? trim((string)$nNF_nos[0]) : '';
    if ($nNF === '') {
        return "Não foi possível encontrar o número da nota fiscal (tag nNF) no XML. Confirme que é um XML de NF-e válido.";
    }

    // Informações complementares (<infAdic><infCpl>): em algum ponto do texto
    // livre há sempre "{número} janela {data}" (ex.: "3 janela 27/08"). É o que
    // o operador usa para identificar a carga - extraímos para o título do lote.
    $infCpl_nos = $sx->xpath('//n:infAdic/n:infCpl');
    $infCpl = !empty($infCpl_nos) ? (string)$infCpl_nos[0] : '';
    $janela = '';
    if (preg_match('/(\d+)\s+janela\s+(\d{1,2}\/\d{1,2}(?:\/\d{2,4})?)/i', $infCpl, $m_janela)) {
        $janela = $m_janela[1] . ' janela ' . $m_janela[2];
    }

    $dets = $sx->xpath('//n:det');
    if (empty($dets)) {
        return "Nenhum item (tag det) encontrado no XML.";
    }

    $itens = [];
    foreach ($dets as $det) {
        $det->registerXPathNamespace('n', NFE_NAMESPACE);

        $cProd_nos = $det->xpath('n:prod/n:cProd');
        $xProd_nos = $det->xpath('n:prod/n:xProd');
        $qCom_nos = $det->xpath('n:prod/n:qCom');

        $part_number = !empty($cProd_nos) ? trim((string)$cProd_nos[0]) : '';
        $quantidade_nf = !empty($qCom_nos) ? (int)round((float)(string)$qCom_nos[0]) : 0;
        $descricao = !empty($xProd_nos) ? trim((string)$xProd_nos[0]) : '';

        if ($part_number === '' || $quantidade_nf <= 0) {
            continue;
        }

        // AMBIENTE DE TESTE (testeCriacaoLote): a quantidade esperada de cada
        // linha é forçada para 1, independentemente do qCom da NF-e. Assim UMA
        // bipagem por linha de item já fecha o lote - ex.: a NF-e 92957 tem 4
        // linhas <det> (2x 555015RA0D + 2x 544015RA0A) e passa a pedir só 4
        // bipagens, não a soma dos qCom. Em produção, usar $quantidade_nf.
        $quantidade = 1;

        // Cada <det> vira sua própria linha, mesmo que o part number se
        // repita em outro <det> da mesma nota (ex.: duas linhas de 32 peças
        // do mesmo código) - não funde numa linha só, ver comentário em
        // criar_lote_a_partir_de_itens_esperados() (auth.php) sobre o motivo.
        $nItem = trim((string)($det['nItem'] ?? ''));
        $itens[] = [
            'part_number' => $part_number,
            'quantidade' => $quantidade,
            'parts_name' => $descricao,
            'numero_caixas' => '',
            'ran_no' => $nItem !== '' ? "item $nItem" : '',
            'delivery_note_no' => $nNF,
            'janela' => $janela,
        ];
    }

    if (empty($itens)) {
        return "Nenhum item válido encontrado no XML (verifique as tags cProd/qCom).";
    }

    return $itens;
}

// Agrupa os itens parseados (de um ou mais XMLs) por número da nota (nNF) -
// mesmo papel de edi_agrupar_por_nota() em upload_edi.php.
function nfe_agrupar_por_nota(array $itens) {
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
$avisos = [];
$etapa = 'upload';
$grupos = [];
$itens_json_para_reenvio = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'preview') {
    $arquivos = $_FILES['arquivos_xml'] ?? null;
    $nomes = $arquivos['name'] ?? [];
    $nomes = is_array($nomes) ? array_filter($nomes, function ($n) { return $n !== ''; }) : [];

    if ($arquivos === null || empty($nomes)) {
        $erro = "Selecione ao menos um arquivo XML de NF-e para importar.";
    } elseif (count($nomes) > NFE_MAXIMO_ARQUIVOS) {
        $erro = "Máximo de " . NFE_MAXIMO_ARQUIVOS . " arquivos por importação.";
    } else {
        $todos_itens = [];
        foreach (array_keys($nomes) as $i) {
            $nome_arquivo = $arquivos['name'][$i];
            $erro_upload = $arquivos['error'][$i];
            $tamanho = $arquivos['size'][$i];
            $tmp_name = $arquivos['tmp_name'][$i];

            if ($erro_upload !== UPLOAD_ERR_OK) {
                $avisos[] = "$nome_arquivo: falha ao receber o arquivo (código $erro_upload).";
                continue;
            }
            if ($tamanho > NFE_TAMANHO_MAXIMO_BYTES) {
                $avisos[] = "$nome_arquivo: maior que o limite permitido (" . (int)(NFE_TAMANHO_MAXIMO_BYTES / 1024 / 1024) . "MB).";
                continue;
            }

            $conteudo = file_get_contents($tmp_name);
            $resultado = nfe_parsear_conteudo($conteudo);

            if (is_string($resultado)) {
                $avisos[] = "$nome_arquivo: $resultado";
                continue;
            }

            $todos_itens = array_merge($todos_itens, $resultado);
        }

        if (empty($todos_itens)) {
            $erro = "Nenhum XML válido foi lido" . (!empty($avisos) ? " (" . implode(' ', $avisos) . ")" : ".");
        } else {
            $grupos = nfe_agrupar_por_nota($todos_itens);
            $etapa = 'preview';
            $itens_json_para_reenvio = json_encode($todos_itens);
            log_message('info', "Usuário '" . usuario_logado() . "' fez upload de " . count($nomes) . " XML(s) de NF-e (" . count($todos_itens) . " item(ns), " . count($grupos) . " nota(s))");
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'criar') {
    $itens_todos = json_decode($_POST['itens_json'] ?? '[]', true);
    $grupos_selecionados = $_POST['grupos_selecionados'] ?? [];

    if (!is_array($itens_todos) || empty($itens_todos)) {
        $erro = "Não foi possível recuperar os itens dos XMLs. Suba os arquivos novamente.";
    } elseif (empty($grupos_selecionados)) {
        $erro = "Selecione ao menos uma nota para criar o lote.";
    } else {
        // Cada nota selecionada vira o SEU PRÓPRIO lote (1 lote = 1 NF-e),
        // mesmo quando o usuário marca várias de uma vez - diferente do EDI
        // (onde mesclar linhas de notas diferentes num único lote faz sentido
        // porque nem sempre há uma nota por pedido), aqui cada XML já É uma
        // nota fiscal fechada, então não faz sentido misturar os itens de
        // duas notas dentro de um mesmo lote.
        $lotes_criados = [];
        $erros_criacao = [];

        foreach ($grupos_selecionados as $chave_grupo) {
            $itens_do_grupo = array_values(array_filter($itens_todos, function ($item) use ($chave_grupo) {
                $chave = ($item['delivery_note_no'] ?? '') !== '' ? $item['delivery_note_no'] : '(sem número de nota)';
                return $chave === $chave_grupo;
            }));

            if (empty($itens_do_grupo)) {
                continue;
            }

            // Título do lote: "{num} janela {data}" (do <infCpl>) + os part
            // numbers distintos da nota. Se o XML não trouxer a "janela", cai
            // para "NF-e {numero}".
            $janela_grupo = '';
            foreach ($itens_do_grupo as $it_g) {
                if (!empty($it_g['janela'])) {
                    $janela_grupo = $it_g['janela'];
                    break;
                }
            }
            $pns_distintos_grupo = array_values(array_unique(array_column($itens_do_grupo, 'part_number')));
            $prefixo_titulo = $janela_grupo !== '' ? $janela_grupo : ('NF-e ' . $chave_grupo);
            $titulo_lote_novo = $prefixo_titulo . ' · ' . implode(', ', $pns_distintos_grupo);

            $resultado = criar_lote_a_partir_de_itens_esperados($itens_do_grupo, usuario_logado(), $titulo_lote_novo);

            if (is_array($resultado)) {
                $lotes_criados[] = $resultado['nome'];
            } else {
                $erros_criacao[] = "NF-e $chave_grupo: $resultado";
            }
        }

        if (!empty($lotes_criados)) {
            $mensagem = count($lotes_criados) === 1
                ? "Lote <strong>" . htmlspecialchars($lotes_criados[0]) . "</strong> criado a partir de NF-e."
                : "Lotes criados a partir de NF-e (1 lote por nota): <strong>" . implode('</strong>, <strong>', array_map('htmlspecialchars', $lotes_criados)) . "</strong>.";
            $mensagem .= " Agora é só bipar as peças e vincular a cada lote.";
            if (!empty($erros_criacao)) {
                $mensagem .= "<br>Não foi possível criar lote para: " . htmlspecialchars(implode(' | ', $erros_criacao));
            }
            $_SESSION['sucesso'] = $mensagem;
            header('Location: dashboard.php');
            exit;
        }

        $erro = !empty($erros_criacao) ? implode(' | ', $erros_criacao) : "Não foi possível criar nenhum lote.";
        // Mantém a tela de preview com os grupos, para o usuário corrigir a seleção sem subir os arquivos de novo.
        $grupos = nfe_agrupar_por_nota($itens_todos);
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
    <title>Importar NF-e (XML) - Sistema de Validação de Expedição YAB</title>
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
                <h1 class="h3 mb-0"><i class="fas fa-file-code"></i> Importar NF-e (XML)</h1>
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

        <?php if (!empty($avisos)): ?>
        <div class="alert alert-warning alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle"></i>
            <ul class="mb-0">
                <?php foreach ($avisos as $aviso): ?>
                <li><?php echo htmlspecialchars($aviso); ?></li>
                <?php endforeach; ?>
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <?php if ($etapa === 'upload'): ?>
        <div class="card">
            <div class="card-header fw-bold">
                <i class="fas fa-upload"></i> Selecionar arquivo(s) XML da nota fiscal
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Suba um ou mais XMLs de NF-e (o próprio XML autorizado pela SEFAZ). O sistema lê o número da nota
                    (nNF) e os itens (part number/quantidade) de cada arquivo, agrupa por nota e deixa você escolher
                    quais formam o lote. Nenhuma bipagem é feita aqui - o lote nasce "esperando" as peças, que
                    precisam ser bipadas depois em Expedição e vinculadas ao lote.
                </p>
                <form method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="preview">
                    <div class="mb-3">
                        <input type="file" name="arquivos_xml[]" class="form-control form-control-lg" accept=".xml" multiple required>
                        <div class="form-text">Pode selecionar vários arquivos de uma vez (um XML = uma nota fiscal).</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg">
                        <i class="fas fa-magnifying-glass"></i> Analisar Arquivo(s)
                    </button>
                </form>
            </div>
        </div>
        <?php else: ?>
        <form method="POST" action="" id="formCriarLoteNfe">
            <input type="hidden" name="action" value="criar">
            <input type="hidden" name="itens_json" value="<?php echo htmlspecialchars($itens_json_para_reenvio); ?>">

            <div class="card mb-3">
                <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                    <span><i class="fas fa-list"></i> Notas encontradas (<?php echo count($grupos); ?>)</span>
                    <button type="submit" class="btn btn-primary" id="btnCriarLote" disabled>
                        <i class="fas fa-box-open"></i> Criar Lote(s) com Selecionadas
                    </button>
                </div>
                <div class="card-body">
                    <p class="text-muted mb-3">
                        Marque as notas que devem virar lote. <strong>Cada nota marcada gera o seu próprio lote</strong>
                        (1 lote por NF-e), mesmo marcando várias de uma vez. Notas não marcadas podem ser importadas
                        depois, subindo os arquivos de novo.
                    </p>

                    <?php foreach ($grupos as $chave_grupo => $itens_grupo): ?>
                    <?php
                        $total_qtd = array_sum(array_column($itens_grupo, 'quantidade'));
                        $slug_grupo = 'grupo-nfe-' . md5($chave_grupo);
                        $janela_preview = '';
                        foreach ($itens_grupo as $it_prev) {
                            if (!empty($it_prev['janela'])) { $janela_preview = $it_prev['janela']; break; }
                        }
                    ?>
                    <div class="grupo-card">
                        <div class="grupo-card-header">
                            <input type="checkbox" class="form-check-input chk-grupo" name="grupos_selecionados[]"
                                   value="<?php echo htmlspecialchars($chave_grupo); ?>" id="<?php echo $slug_grupo; ?>-chk">
                            <label class="form-check-label fw-bold flex-grow-1" for="<?php echo $slug_grupo; ?>-chk" style="cursor:pointer;">
                                <i class="fas fa-file-invoice"></i> NF-e <?php echo htmlspecialchars($chave_grupo); ?>
                                <?php if ($janela_preview !== ''): ?>
                                <span class="badge bg-dark ms-1"><?php echo htmlspecialchars($janela_preview); ?></span>
                                <?php endif; ?>
                            </label>
                            <span class="badge bg-secondary"><?php echo count($itens_grupo); ?> linha(s) do pedido</span>
                            <span class="badge bg-dark"><?php echo $total_qtd; ?> peça(s)</span>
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
                                            <th>Item NF-e</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($itens_grupo as $item): ?>
                                        <tr>
                                            <td><span class="badge bg-dark"><?php echo htmlspecialchars($item['part_number']); ?></span></td>
                                            <td><?php echo htmlspecialchars($item['parts_name']); ?></td>
                                            <td class="text-end"><?php echo (int)$item['quantidade']; ?></td>
                                            <td class="text-muted"><?php echo htmlspecialchars($item['ran_no']); ?></td>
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
            <a href="upload_xml.php" class="btn btn-outline-secondary"><i class="fas fa-rotate-left"></i> Subir outro(s) arquivo(s)</a>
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
</body>
</html>
