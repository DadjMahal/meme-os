<#
  MEME OS — резолвінг memeos.local у Windows hosts (ідемпотентно, лише свій домен).

  Навіщо: домен обслуговує спільний edge-проксі всередині WSL (`~/projects/_edge`),
  тому Windows має знати, куди йти за `memeos.local`.

  Що робить:
    1) вибирає адресу: спершу localhost-релей WSL (127.0.0.1), інакше поточний IP WSL;
    2) переписує ЛИШЕ записи про memeos.local — чужі домени в тих самих рядках
       зберігаються, рядки інших проєктів не змінюються;
    3) пише через тимчасовий файл (hosts не може лишитися обрізаним),
       перед записом кладе резервну копію поруч із hosts;
    4) скидає DNS-кеш і друкує перевірку.

  Права: запис у hosts потребує адміністратора → запускати через fix-memeos-local.cmd.
  Без адміністратора безпечно перевірити: -DryRun (нічого не пише).

  Приклади:
    powershell -ExecutionPolicy Bypass -File local-hosts.ps1 -DryRun
    powershell -ExecutionPolicy Bypass -File local-hosts.ps1
    powershell -ExecutionPolicy Bypass -File local-hosts.ps1 -UseIp 172.18.45.237
#>
param(
    [string[]]$OwnNames = @('memeos.local'),
    [string]$UseIp = "",
    [string]$HostsPath = (Join-Path $env:SystemRoot 'System32\drivers\etc\hosts'),
    [string]$BackupDir = "",
    [string]$Log = "",
    [switch]$DryRun
)

[Console]::OutputEncoding = [Text.Encoding]::UTF8
$ErrorActionPreference = 'Stop'

$script:report = New-Object System.Collections.Generic.List[string]
function Say {
    param([string]$Message)
    Write-Host $Message
    $script:report.Add($Message)
}

function Test-Port {
    param([string]$Target, [int]$Port)
    $client = New-Object Net.Sockets.TcpClient
    try {
        $async = $client.BeginConnect($Target, $Port, $null, $null)
        if ($async.AsyncWaitHandle.WaitOne(1500)) { $client.EndConnect($async); return $true }
        return $false
    } catch { return $false } finally { $client.Dispose() }
}

$exitCode = 0
try {
    # 1. Куди йти: localhost-релей WSL найстабільніший (IP WSL змінюється після рестарту).
    if ($UseIp) {
        $target = $UseIp
    } elseif (Test-Port '127.0.0.1' 443) {
        $target = '127.0.0.1'
    } else {
        $raw = (& wsl.exe -d Ubuntu-26.04 -- hostname -I 2>$null)
        $ip = ''
        if ($raw) { $ip = ($raw -join ' ').Trim().Split(' ')[0] }
        if ($ip -and (Test-Port $ip 443)) { $target = $ip }
        else {
            Say "ПОМИЛКА: ні 127.0.0.1:443, ні IP WSL ($ip) не відповідають — стек edge не працює."
            Say "Підніміть: wsl -d Ubuntu-26.04 -- bash -lc 'cd ~/projects/_edge && ./edge.sh up'"
            $exitCode = 1
        }
    }

    if ($exitCode -eq 0) {
        # 2. Переписуємо лише свої записи, чужі імена в тих самих рядках зберігаємо.
        $lines = [IO.File]::ReadAllLines($HostsPath)
        $out = New-Object System.Collections.Generic.List[string]
        foreach ($line in $lines) {
            $trimmed = $line.Trim()
            if ($trimmed -eq '' -or $trimmed.StartsWith('#')) { $out.Add($line); continue }

            $parts = $trimmed -split '\s+'
            if ($parts.Count -lt 2) { $out.Add($line); continue }

            $names = @($parts[1..($parts.Count - 1)] | Where-Object { $_ -ne '' })
            $keep = @($names | Where-Object { $OwnNames -notcontains $_ })

            if ($keep.Count -eq 0) { continue }
            elseif ($keep.Count -eq $names.Count) { $out.Add($line) }
            else { $out.Add(($parts[0] + ' ' + ($keep -join ' '))) }
        }
        $out.Add("$target " + ($OwnNames -join ' '))
        $content = ($out -join "`r`n") + "`r`n"

        if ($DryRun) {
            Say "[DryRun] нічого не записано; було б записано $($out.Count) рядків, ціль $target"
            $out | Select-String ($OwnNames -join '|') | ForEach-Object { Say ("  " + $_.Line) }
        } else {
            # 3. Запис через тимчасовий файл + резервна копія.
            if (-not $BackupDir) { $BackupDir = Split-Path -Parent $HostsPath }
            $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
            try { Copy-Item -LiteralPath $HostsPath -Destination (Join-Path $BackupDir "hosts.bak-$stamp") -Force } catch { }
            $tmp = Join-Path $env:TEMP "hosts.memeos.$stamp"
            [IO.File]::WriteAllText($tmp, $content, [Text.Encoding]::ASCII)
            if ((Get-Item $tmp).Length -lt 100) { throw "Тимчасовий файл підозріло малий — нічого не записано" }
            Copy-Item -LiteralPath $tmp -Destination $HostsPath -Force
            Remove-Item -LiteralPath $tmp -Force
            ipconfig /flushdns | Out-Null

            # 4. Перевірка
            Say "hosts: $target -> $($OwnNames -join ', ')  (рядків: $($out.Count), бекап: hosts.bak-$stamp)"
            [IO.File]::ReadAllLines($HostsPath) | Select-String ($OwnNames -join '|') |
                ForEach-Object { Say ("  " + $_.Line) }

            foreach ($name in $OwnNames) {
                Say ("  {0}:443 -> {1}" -f $name, (Test-Port $name 443))
                try {
                    $r = Invoke-WebRequest -Uri "https://$name/login" -UseBasicParsing -TimeoutSec 20
                    Say ("  https://{0}/login -> {1}" -f $name, [int]$r.StatusCode)
                } catch {
                    $code = 'немає відповіді'
                    if ($_.Exception.Response) { $code = [int]$_.Exception.Response.StatusCode }
                    Say ("  https://{0}/login -> {1}" -f $name, $code)
                }
            }
        }
    }
} catch {
    Say ("ПОМИЛКА: " + $_.Exception.Message)
    $exitCode = 1
} finally {
    if ($Log) {
        $prefix = (Get-Date -Format 'yyyy-MM-dd HH:mm:ss')
        ($script:report | ForEach-Object { "$prefix  $_" }) | Out-File -LiteralPath $Log -Append -Encoding utf8
    }
}

exit $exitCode
