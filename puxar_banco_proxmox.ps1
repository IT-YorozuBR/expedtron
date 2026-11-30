# Busca no Proxmox a copia do ValidacaoPN.db e guarda no in0112.
# Roda NO in0112 (Windows), via Agendador de Tarefas, a cada 15 min.
#
# NAO mexe no banco em uso do in0112: so grava na pasta $DestDir.
# Usa o scp que ja vem no Windows 10/11 e login por CHAVE (sem senha).

$ErrorActionPreference = 'Stop'

# ======================= AJUSTE AQUI =======================
$Origem        = 'root@172.16.190.143:/root/expedtron/data/sync/ValidacaoPN_sync.db'
$DestDir       = 'C:\expedtron-replica'      # pasta no in0112 (sera criada)
$Chave         = "$env:USERPROFILE\.ssh\id_ed25519"
$RetentionDays = 7
# ===========================================================

$LogFile = Join-Path $DestDir 'sync.log'
function Write-Log {
    param([string]$Message)
    $linha = "[{0}] {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
    Add-Content -Path $LogFile -Value $linha -Encoding utf8
    Write-Host $linha
}

if (-not (Test-Path $DestDir)) { New-Item -ItemType Directory -Path $DestDir -Force | Out-Null }

$tmp     = Join-Path $DestDir 'ValidacaoPN_replica.db.tmp'
$replica = Join-Path $DestDir 'ValidacaoPN_replica.db'

try {
    if (Test-Path $tmp) { Remove-Item $tmp -Force }

    & scp -q -i $Chave -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new $Origem $tmp
    if ($LASTEXITCODE -ne 0) { throw "scp retornou codigo $LASTEXITCODE" }

    $tam = (Get-Item $tmp).Length
    if ($tam -lt 1000000) { throw "arquivo baixado muito pequeno ($tam bytes)" }

    Move-Item -Path $tmp -Destination $replica -Force

    # uma copia por dia (a primeira do dia)
    $diaria = Join-Path $DestDir ("ValidacaoPN_{0}.db" -f (Get-Date -Format 'yyyyMMdd'))
    if (-not (Test-Path $diaria)) { Copy-Item $replica $diaria }

    Write-Log "OK - $tam bytes em $replica"
} catch {
    if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue }
    Write-Log "ERRO: $($_.Exception.Message)"
    exit 1
}

# rotacao das copias diarias
$limite = (Get-Date).AddDays(-$RetentionDays)
Get-ChildItem -Path $DestDir -Filter 'ValidacaoPN_20*.db' |
    Where-Object { $_.LastWriteTime -lt $limite } |
    ForEach-Object { Remove-Item $_.FullName -Force; Write-Log "Removida copia antiga: $($_.Name)" }
