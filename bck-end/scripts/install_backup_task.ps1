# Lets BIMS make backups by itself, with Windows Task Scheduler.
#
#   powershell -ExecutionPolicy Bypass -File scripts\install_backup_task.ps1
#   powershell -ExecutionPolicy Bypass -File scripts\install_backup_task.ps1 -Remove
#
# How often is chosen on the System Status page. This task only looks every 15
# minutes whether a backup is due. It runs while you are signed in to Windows;
# a backup missed while the computer was off is made soon after. MySQL must be
# running. On Linux use cron instead:
#   */15 * * * * php /path/to/scripts/backup.php --due
[CmdletBinding(SupportsShouldProcess)]
param([string]$Php = 'C:\xampp\php\php-win.exe', [switch]$Remove)
$ErrorActionPreference = 'Stop'
$name = 'BIMS automatic backup'
$earlier = 'BIMS daily backup' # made by older versions of this file

foreach ($task in $earlier, $name) {
    if (($Remove -or $task -eq $earlier) -and (Get-ScheduledTask -TaskName $task -ErrorAction SilentlyContinue)) {
        if ($PSCmdlet.ShouldProcess($task, 'Remove scheduled task')) { Unregister-ScheduledTask -TaskName $task -Confirm:$false; "Removed: $task" }
    }
}
if ($Remove) { return }

$script = Join-Path $PSScriptRoot 'backup.php'
if (-not (Test-Path $Php)) { throw "PHP was not found at $Php. Use -Php to give its location." }
$task = @{
    Action    = New-ScheduledTaskAction -Execute $Php -Argument "`"$script`" --due" -WorkingDirectory (Split-Path $PSScriptRoot)
    Trigger   = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 15)
    Settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 1)
    Principal = New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive
}
if ($PSCmdlet.ShouldProcess($name, 'Create scheduled task')) {
    Register-ScheduledTask -TaskName $name -Description 'Makes a BIMS backup when one is due. How often is chosen on the System Status page.' -Force @task | Out-Null
    Start-ScheduledTask -TaskName $name
    "Installed: $name. Choose how often on the System Status page."
}
