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

<div class="row">
    <div class="col-md-6 offset-md-3">
        <div class="etiqueta-box ativa">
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
                           required>
                    <div class="form-text">
                        Formato esperado: mínimo 13 caracteres<br>
                        Part Number extraído das posições 3-12
                    </div>
                </div>
                
                <button type="submit" class="btn btn-primary btn-lg w-100">
                    <i class="fas fa-check"></i> Confirmar Leitura
                </button>
            </form>
        </div>
    </div>
</div>