<#
.SYNOPSIS
    Sao lưu cơ sở dữ liệu MySQL (mysqldump) thành file .sql có gắn dấu thời gian trước ngày bảo vệ.
#>

$ErrorActionPreference = "Stop"

$projectRoot = Split-Path -Parent $PSScriptRoot
$envFile     = Join-Path $projectRoot ".env"
$backupDir   = Join-Path $projectRoot "database\backups"

if (-not (Test-Path $envFile)) {
    Write-Error "Không tìm thấy file .env tại $envFile"
    exit 1
}

# Đọc thông số DB_* từ file .env
$envMap = @{}
Get-Content $envFile | ForEach-Object {
    $line = $_.Trim()
    if ($line -and -not $line.StartsWith("#") -and $line.Contains("=")) {
        $parts = $line.Split("=", 2)
        $key   = $parts[0].Trim()
        $val   = $parts[1].Trim().Trim('"').Trim("'")
        $envMap[$key] = $val
    }
}

$dbHost = if ($envMap["DB_HOST"]) { $envMap["DB_HOST"] } else { "127.0.0.1" }
$dbPort = if ($envMap["DB_PORT"]) { $envMap["DB_PORT"] } else { "3306" }
$dbName = if ($envMap["DB_DATABASE"]) { $envMap["DB_DATABASE"] } else { "lms_project" }
$dbUser = if ($envMap["DB_USERNAME"]) { $envMap["DB_USERNAME"] } else { "root" }
$dbPass = if ($envMap["DB_PASSWORD"]) { $envMap["DB_PASSWORD"] } else { "" }

if (-not (Test-Path $backupDir)) {
    New-Item -ItemType Directory -Path $backupDir -Force | Out-Null
}

$timestamp  = Get-Date -Format "yyyyMMdd_HHmmss"
$outputFile = Join-Path $backupDir "${dbName}_${timestamp}.sql"

# Tìm mysqldump trong PATH hoặc XAMPP mặc định
$mysqldump = (Get-Command mysqldump -ErrorAction SilentlyContinue).Source
if (-not $mysqldump -and (Test-Path "C:\xampp\mysql\bin\mysqldump.exe")) {
    $mysqldump = "C:\xampp\mysql\bin\mysqldump.exe"
}

if (-not $mysqldump) {
    Write-Error "Không tìm thấy mysqldump.exe. Vui lòng thêm MySQL/bin vào PATH hoặc xuất từ phpMyAdmin."
    exit 1
}

$argsList = @(
    "--host=$dbHost",
    "--port=$dbPort",
    "--user=$dbUser",
    "--default-character-set=utf8mb4",
    "--single-transaction",
    "--routines",
    "--triggers",
    $dbName
)

if ($dbPass -ne "") {
    $argsList += "--password=$dbPass"
}

Write-Host "Đang sao lưu cơ sở dữ liệu '$dbName'..." -ForegroundColor Cyan
& $mysqldump @argsList | Out-File -FilePath $outputFile -Encoding utf8

Write-Host "Sao lưu thành công: $outputFile" -ForegroundColor Green

