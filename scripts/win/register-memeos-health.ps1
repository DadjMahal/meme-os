# Реєструє планову задачу «MEME OS local site health»: кожні 5 хвилин перевіряє,
# що memeos.local веде на живий edge-проксі, і за потреби переписує свій рядок у hosts.
# Запускати через цей файл у підвищеному PowerShell (або fix-memeos-local.cmd один раз).
$script = 'C:\Users\seria\Desktop\FreePi\memeos-work\local-hosts.ps1'
$taskName = 'MEME OS local site health'
$log = 'C:\Users\seria\Desktop\FreePi\memeos-work\memeos-health.log'

if (-not (Test-Path $script)) { Write-Output "НЕМАЄ скрипта: $script"; exit 1 }

Unregister-ScheduledTask -TaskName $taskName -Confirm:$false -ErrorAction SilentlyContinue

$action = New-ScheduledTaskAction -Execute "powershell.exe" `
    -Argument "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$script`" -Log `"$log`""

$triggerLogon = New-ScheduledTaskTrigger -AtLogOn
$triggerRepeat = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) `
    -RepetitionInterval (New-TimeSpan -Minutes 5) -RepetitionDuration (New-TimeSpan -Days 3650)

$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
    -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5)

Register-ScheduledTask -TaskName $taskName -Action $action -Trigger @($triggerLogon, $triggerRepeat) `
    -Settings $settings -RunLevel Highest `
    -Description "Тримає memeos.local у hosts актуальним (MEME OS, Sprint 01)" | Out-Null

Start-ScheduledTask -TaskName $taskName
Start-Sleep -Seconds 8

$info = Get-ScheduledTask -TaskName $taskName
Write-Output ("Задача: {0} [{1}]" -f $info.TaskName, $info.State)
$last = Get-ScheduledTaskInfo -TaskName $taskName
Write-Output ("Останній запуск: {0}, результат: {1}" -f $last.LastRunTime, $last.LastTaskResult)
Get-Content "$env:SystemRoot\System32\drivers\etc\hosts" | Select-String -Pattern "memeos\.local" |
    ForEach-Object { Write-Output ("  " + $_.Line) }
