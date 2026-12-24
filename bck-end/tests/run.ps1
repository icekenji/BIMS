# Runs the server tests. In PowerShell:
#   powershell -ExecutionPolicy Bypass -File bck-end\tests\run.ps1
#
# It copies the program to a temporary folder and starts its own database and
# website there, on other ports. The real database, .env and uploaded files are
# never opened. Everything temporary is removed at the end.
param([string]$Xampp = 'C:\xampp', [int]$DbPort = 3398, [int]$WebPort = 8088)

$project = Split-Path $PSScriptRoot
$php = "$Xampp\php\php.exe"
$mysql = "$Xampp\mysql\bin"
$temp = Join-Path ([IO.Path]::GetTempPath()) ('bims-test-' + [Guid]::NewGuid().ToString('N').Substring(0, 8))
$db = $null
$web = $null
$web2 = $null
$result = 1

foreach ($port in $DbPort, $WebPort, ($WebPort + 1)) {
    if (Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue) {
        Write-Host "Port $port is in use. Choose others with -DbPort and -WebPort."
        exit 1
    }
}
function Invoke-Sql([string]$Text, [string]$Database = '') {
    & "$mysql\mysql.exe" --no-defaults -u root -h 127.0.0.1 -P $DbPort --default-character-set=utf8mb4 $Database -e $Text
    if ($LASTEXITCODE) { throw 'The temporary database refused a command.' }
}
try {
    New-Item -ItemType Directory "$temp\app-copy\storage\logs", "$temp\sessions" -Force | Out-Null
    foreach ($name in 'app', 'config', 'database', 'public', 'scripts', 'autoload.php', 'router.php') { # not .env, not storage
        Copy-Item "$project\$name" "$temp\app-copy\$name" -Recurse
    }
    Write-Host 'Starting a temporary database...'
    $init = Start-Process "$mysql\mysql_install_db.exe" -ArgumentList "--datadir=`"$temp\db`"", "--port=$DbPort" -PassThru -WindowStyle Hidden -RedirectStandardOutput "$temp\init.log"
    $init.WaitForExit()
    $ready = $false
    foreach ($try in 1..4) {
        $db = Start-Process "$mysql\mysqld.exe" -ArgumentList '--no-defaults', '--console', "--datadir=`"$temp\db`"", "--port=$DbPort", '--bind-address=127.0.0.1', '--innodb-buffer-pool-size=32M' `
            -PassThru -WindowStyle Hidden -RedirectStandardError "$temp\db.err" -RedirectStandardOutput "$temp\db.log"
        foreach ($wait in 1..100) {
            if ($db.HasExited) { break }
            & "$mysql\mysqladmin.exe" --no-defaults -u root -h 127.0.0.1 -P $DbPort --silent ping 2>$null | Out-Null
            if (-not $LASTEXITCODE) { $ready = $true; break }
            Start-Sleep -Milliseconds 150
        }
        if ($ready) { break }
    }
    if (-not $ready) { throw 'The temporary database did not start.' }

    # Settings for this window only; they replace .env, which is not copied.
    $key = New-Object byte[] 32
    (New-Object Security.Cryptography.RNGCryptoServiceProvider).GetBytes($key)
    $env:APP_KEY = [Convert]::ToBase64String($key)
    $env:BIMS_TEST_PASSWORD = 'Test-' + [Guid]::NewGuid().ToString('N').Substring(0, 12) + '-Aa1'
    $env:BIMS_TEST_URL = "http://127.0.0.1:$WebPort"
    $env:DB_HOST = '127.0.0.1'; $env:DB_PORT = "$DbPort"; $env:DB_NAME = 'bims_test'; $env:DB_USER = 'root'; $env:APP_TIMEZONE = 'Asia/Manila'; $env:TWO_STEP_REQUIRED = 'false'
    $php_env = '-d', 'variables_order=EGPCS'

    Invoke-Sql 'CREATE DATABASE bims_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    foreach ($file in 'bims_schema.sql', 'bims_schema_part2.sql') {
        Invoke-Sql "source $("$temp\app-copy\database\$file" -replace '\\', '/')" 'bims_test'
    }
    & $php @php_env "$temp\app-copy\scripts\create_admin.php" admin $env:BIMS_TEST_PASSWORD | Out-Null
    foreach ($role in 'barangay_admin', 'secretary', 'staff', 'official') {
        & $php @php_env "$temp\app-copy\scripts\create_staff.php" $role $role "Test $role" | Out-Null
    }
    Invoke-Sql "UPDATE staff_accounts a JOIN staff_accounts b ON b.username = 'admin' SET a.password_hash = b.password_hash, a.must_rotate = 0, a.account_status = 'active'" 'bims_test'

    $web = Start-Process $php -ArgumentList '-d', 'variables_order=EGPCS', '-d', "session.save_path=`"$temp\sessions`"", '-S', "127.0.0.1:$WebPort", '-t', 'public', 'router.php' `
        -WorkingDirectory "$temp\app-copy" -PassThru -WindowStyle Hidden -RedirectStandardError "$temp\web.log"
    foreach ($wait in 1..50) {
        try { Invoke-WebRequest "$env:BIMS_TEST_URL/api/health" -UseBasicParsing | Out-Null; break } catch { Start-Sleep -Milliseconds 100 }
    }
    $result = 0
    & $php "$PSScriptRoot\rules_test.php"
    if ($LASTEXITCODE) { $result = 1 }
    & $php @php_env "$temp\app-copy\scripts\check_record_tables.php"
    if ($LASTEXITCODE) { $result = 1 }
    & $php "$PSScriptRoot\tables_test.php"
    if ($LASTEXITCODE) { $result = 1 }
    & $php "$PSScriptRoot\import_undo_test.php"
    if ($LASTEXITCODE) { $result = 1 }
    & $php @php_env "$temp\app-copy\scripts\check_record_tables.php"
    if ($LASTEXITCODE) { $result = 1 }
    & $php @php_env "$PSScriptRoot\files_test.php" "$temp\app-copy"
    if ($LASTEXITCODE) { $result = 1 }
    # Two-step sign-in is off above, so that the other tests can sign in; here it is on.
    $env:TWO_STEP_REQUIRED = 'true'; $first = $env:BIMS_TEST_URL; $env:BIMS_TEST_URL = "http://127.0.0.1:$($WebPort + 1)"
    $web2 = Start-Process $php -ArgumentList '-d', 'variables_order=EGPCS', '-d', "session.save_path=`"$temp\sessions`"", '-S', "127.0.0.1:$($WebPort + 1)", '-t', 'public', 'router.php' `
        -WorkingDirectory "$temp\app-copy" -PassThru -WindowStyle Hidden -RedirectStandardError "$temp\web2.log"
    foreach ($wait in 1..50) {
        try { Invoke-WebRequest "$env:BIMS_TEST_URL/api/health" -UseBasicParsing | Out-Null; break } catch { Start-Sleep -Milliseconds 100 }
    }
    & $php @php_env "$PSScriptRoot\two_step_test.php" "$temp\app-copy"
    if ($LASTEXITCODE) { $result = 1 }
    $env:TWO_STEP_REQUIRED = 'false'; $env:BIMS_TEST_URL = $first
    & $php @php_env "$temp\app-copy\scripts\backup.php" | Out-Null
    & $php "$PSScriptRoot\restore_test.php" "$temp\app-copy"
    if ($LASTEXITCODE) { $result = 1 }
    Get-ChildItem "$temp\app-copy\storage\logs" -Filter *.log | Get-Content | Select-Object -First 10
} catch {
    Write-Host "Stopped: $($_.Exception.Message)"
} finally {
    if ($web -and -not $web.HasExited) { Stop-Process -Id $web.Id }
    if ($web2 -and -not $web2.HasExited) { Stop-Process -Id $web2.Id }
    if ($db -and -not $db.HasExited) {
        & "$mysql\mysqladmin.exe" --no-defaults -u root -h 127.0.0.1 -P $DbPort shutdown 2>$null
        if (-not $db.WaitForExit(15000)) { Stop-Process -Id $db.Id }
    }
    Start-Sleep -Milliseconds 300
    Remove-Item $temp -Recurse -Force -ErrorAction SilentlyContinue
    Remove-Item Env:APP_KEY, Env:BIMS_TEST_PASSWORD, Env:BIMS_TEST_URL, Env:DB_HOST, Env:DB_PORT, Env:DB_NAME, Env:DB_USER, Env:APP_TIMEZONE, Env:TWO_STEP_REQUIRED -ErrorAction SilentlyContinue
}
exit $result
