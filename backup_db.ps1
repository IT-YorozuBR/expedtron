# Backup diário do ValidacaoPN.db (SQLite): copia consistente local
# (via VACUUM INTO, ver backup_db.php) + réplica no compartilhamento de
# rede, com rotação de 30 dias.
#
# Agendar no Windows Task Scheduler: diário, "Run whether user is logged
# on or not" (não depende de sessão RDP aberta).

$ErrorActionPreference = 'Stop'

$ProjectRoot   = $PSScriptRoot
$BackupScript  = Join-Path $ProjectRoot 'backup_db.php'
$LocalDir      = Join-Path $ProjectRoot 'backups'
$NetworkDir    = '\\vm-fs\SharedFolder\10_Share\05-IT\Expedtron\bkp-bancos'
$RetentionDays = 30
$LogFile       = Join-Path $LocalDir 'backup.log'

$PhpCommand = Get-Command php -ErrorAction SilentlyContinue
if ($PhpCommand) {
    $PhpExe = $PhpCommand.Source
} else {
    $PhpExe = 'C:\php-8.5.1-nts-Win32-vs17-x64\php.exe'
}

function Write-Log {
    param([string]$Message)
    $linha = "[{0}] {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
    Add-Content -Path $LogFile -Value $linha -Encoding utf8
    Write-Host $linha
}

if (-not (Test-Path $LocalDir)) {
    New-Item -ItemType Directory -Path $LocalDir -Force | Out-Null
}

$dataHoje     = Get-Date -Format 'yyyyMMdd'
$nomeArquivo  = "ValidacaoPN_$dataHoje.db"
$destinoLocal = Join-Path $LocalDir $nomeArquivo

try {
    if (-not (Test-Path $PhpExe)) {
        throw "php.exe não encontrado em '$PhpExe'"
    }
    & $PhpExe $BackupScript $destinoLocal
    if ($LASTEXITCODE -ne 0) {
        throw "backup_db.php retornou código $LASTEXITCODE"
    }
    $tamanho = (Get-Item $destinoLocal).Length
    Write-Log "Backup local gerado: $destinoLocal ($tamanho bytes)"
} catch {
    Write-Log "ERRO ao gerar backup local: $($_.Exception.Message)"
    exit 1
}

try {
    if (-not (Test-Path $NetworkDir)) {
        throw "Compartilhamento de rede inacessível: $NetworkDir"
    }
    Copy-Item -Path $destinoLocal -Destination (Join-Path $NetworkDir $nomeArquivo) -Force
    Write-Log "Backup copiado para a rede: $(Join-Path $NetworkDir $nomeArquivo)"
} catch {
    Write-Log "AVISO: falha ao copiar backup para a rede - $($_.Exception.Message)"
}

# Rotação - apaga backups com mais de $RetentionDays dias, local e na rede.
$limite = (Get-Date).AddDays(-$RetentionDays)

Get-ChildItem -Path $LocalDir -Filter 'ValidacaoPN_*.db' |
    Where-Object { $_.LastWriteTime -lt $limite } |
    ForEach-Object {
        Remove-Item $_.FullName -Force
        Write-Log "Backup local antigo removido: $($_.Name)"
    }

try {
    if (Test-Path $NetworkDir) {
        Get-ChildItem -Path $NetworkDir -Filter 'ValidacaoPN_*.db' |
            Where-Object { $_.LastWriteTime -lt $limite } |
            ForEach-Object {
                Remove-Item $_.FullName -Force
                Write-Log "Backup de rede antigo removido: $($_.Name)"
            }
    }
} catch {
    Write-Log "AVISO: falha na rotação de backups na rede - $($_.Exception.Message)"
}

Write-Log "Backup concluído."
