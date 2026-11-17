// Funções JavaScript do sistema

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

// Destacar part number no código de expedição
function highlightPartNumberInCode() {
    const codeBox = document.querySelector('.codigo-expedicao-box');
    if (codeBox) {
        const pnElements = codeBox.querySelectorAll('.part-number-highlight');
        pnElements.forEach(el => {
            el.classList.add('highlight-partnumber');
        });
    }
}

// Inicializar modais automáticos
function initAutoModals() {
    const modalErro = document.getElementById('modalErroAuto');
    const modalSucesso = document.getElementById('modalSucessoAuto');
    
    if (modalErro) {
        new bootstrap.Modal(modalErro).show();
    }
    
    if (modalSucesso) {
        new bootstrap.Modal(modalSucesso).show();
    }
}

// Chamar funções de inicialização
window.addEventListener('DOMContentLoaded', () => {
    highlightPartNumberInCode();
    initAutoModals();
});