<?php
// Botão "Voltar" compartilhado: volta para a ÚLTIMA PÁGINA em que o usuário estava
// (não para uma tela fixa). Incluído antes do </body> de cada página.
//
// Como funciona (tudo no navegador, sessionStorage - nada vai para o banco):
//  - guarda uma pilha das páginas visitadas na aba; recarregar ou refiltrar a MESMA
//    página só atualiza o último item (não enche a pilha com cada busca/paginação);
//  - "Voltar" abre a página anterior da pilha, já com os filtros em que ela estava;
//  - sem página anterior (ex.: abriu direto pelo link), cai no início: dashboard para
//    líder/admin, Expedicao.php para os demais;
//  - o botão fica no HEADER, junto dos demais (Dashboard, Sair...): os "Voltar" que já
//    existiam passam a usar a mesma pilha (o href original vira reserva) e, nas telas
//    que não tinham, o botão é inserido como o primeiro do grupo. Nas telas com menu
//    (Expedicao.php) entra como primeiro item do menu.
// $voltar_apenas_limpar = true (login.php): só zera a pilha, sem mostrar botão.
// $voltar_sem_botao = true (Expedicao.php): registra a página na pilha, mas não mostra botão.
$voltar_apenas_limpar = !empty($voltar_apenas_limpar);
$voltar_sem_botao = !empty($voltar_sem_botao);
$voltar_inicio = (function_exists('usuario_e_lider_ou_admin') && usuario_e_lider_ou_admin()) ? 'dashboard.php' : 'Expedicao.php';
?>
<script>
(function () {
    var CHAVE = 'expedtron_pilha_paginas', MAX = 30;
    var INICIO = <?php echo json_encode($voltar_inicio); ?>;
    var SOMENTE_LIMPAR = <?php echo $voltar_apenas_limpar ? 'true' : 'false'; ?>;

    var SEM_BOTAO = <?php echo $voltar_sem_botao ? 'true' : 'false'; ?>;

    function ler() { try { return JSON.parse(sessionStorage.getItem(CHAVE)) || []; } catch (e) { return []; } }
    function gravar(p) { try { sessionStorage.setItem(CHAVE, JSON.stringify(p.slice(-MAX))); } catch (e) {} }

    if (SOMENTE_LIMPAR) { gravar([]); return; }

    // Identidade da página: o arquivo + o registro aberto (id / caminhao_id). Assim a lista de
    // notas e o detalhe de uma nota são páginas diferentes, mas filtro/paginação da mesma
    // lista não empilham.
    var qs = new URLSearchParams(location.search);
    var caminho = location.pathname + (qs.get('id') ? '?id=' + qs.get('id') : '') +
                  (qs.get('caminhao_id') ? '?caminhao_id=' + qs.get('caminhao_id') : '');
    var atual = location.pathname + location.search;
    var pilha = ler();
    var n = pilha.length;
    if (n && pilha[n - 1].c === caminho) {
        pilha[n - 1].u = atual;                        // mesma página (filtro/paginação): só atualiza
    } else if (n >= 2 && pilha[n - 2].c === caminho) {
        pilha.pop(); pilha[pilha.length - 1].u = atual; // voltou para a anterior: desempilha
    } else {
        pilha.push({ c: caminho, u: atual });
    }
    gravar(pilha);
    if (SEM_BOTAO) { return; }

    function voltar(reserva) {
        var p = ler();
        if (p.length >= 2) { location.href = p[p.length - 2].u; return; }
        location.href = reserva || INICIO;
    }

    var temAnterior = pilha.length >= 2;
    // Sem página anterior e o "início" é a própria página: o botão não levaria a lugar nenhum.
    var inutil = !temAnterior && location.pathname.split('/').pop() === INICIO;

    // 1) "Voltar" que já existe no cabeçalho: passa a usar a pilha (href original = reserva).
    var achou = false;
    document.querySelectorAll('.header a.btn').forEach(function (a) {
        if (a.querySelector('.fa-arrow-left') && a.textContent.trim() === 'Voltar') {
            achou = true;
            a.addEventListener('click', function (e) { e.preventDefault(); voltar(a.getAttribute('href')); });
        }
    });
    if (achou || inutil) { return; }

    // 2) Não existe: insere como PRIMEIRO botão do grupo de botões do header.
    var primeiro = document.querySelector('.header a.btn.btn-outline-light');
    var item;
    if (primeiro) {
        item = document.createElement('a');
        item.className = 'btn btn-outline-light me-2';
        item.innerHTML = '<i class="fas fa-arrow-left"></i> Voltar';
        primeiro.parentNode.insertBefore(item, primeiro);
    } else {
        // Telas com menu em vez de botões no header (Expedicao.php).
        var menu = document.querySelector('.navbar-nav');
        if (!menu) { return; }
        var li = document.createElement('li');
        li.className = 'nav-item';
        item = document.createElement('a');
        item.className = 'nav-link';
        item.innerHTML = '<i class="fas fa-arrow-left"></i> Voltar';
        li.appendChild(item);
        menu.insertBefore(li, menu.firstChild);
    }
    item.href = INICIO;
    item.title = 'Voltar para a página anterior';
    item.addEventListener('click', function (e) { e.preventDefault(); voltar(); });
})();
</script>
