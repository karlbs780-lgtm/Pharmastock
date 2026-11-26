$ErrorActionPreference = "Stop"
$csc = "C:\Windows\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
$root = Split-Path -Parent $PSScriptRoot
$livrableDir = Join-Path $root "Livrable"
$stageDir = Join-Path $env:TEMP ("pharmastock_stage_" + [guid]::NewGuid().ToString("N"))

if (Test-Path $livrableDir) { Remove-Item -Recurse -Force $livrableDir }
New-Item -ItemType Directory -Path $livrableDir | Out-Null
New-Item -ItemType Directory -Path $stageDir | Out-Null

# 1. Copier uniquement les fichiers de distribution propres dans le dossier de staging
$excludeDirs = @('Livrable', 'launcher', 'backups', '.git', '.vscode')
Get-ChildItem -Path $root -Force | Where-Object { $excludeDirs -notcontains $_.Name } | ForEach-Object {
    Copy-Item -Path $_.FullName -Destination (Join-Path $stageDir $_.Name) -Recurse -Force
}
New-Item -ItemType Directory -Path (Join-Path $stageDir "backups") -Force | Out-Null

# 2. Compiler PharmaStock.exe directement dans le staging (et mettre à jour la racine si non verrouillée)
& $csc /nologo /target:winexe /optimize+ /win32icon:"$root\assets\PharmaStock.ico" /out:"$stageDir\PharmaStock.exe" /r:System.Drawing.dll /r:System.Windows.Forms.dll "$root\launcher\PharmaStockLauncher.cs"
try { Copy-Item -Path "$stageDir\PharmaStock.exe" -Destination "$root\PharmaStock.exe" -Force -ErrorAction Stop } catch { Write-Output "Note: PharmaStock.exe en cours d'execution a la racine (mis a jour dans Livrable/)." }

# 3. Créer l'archive portable ZIP avec chemins relatifs propres (slash '/')
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$portableZip = Join-Path $livrableDir "PharmaStock_v1.0_Portable.zip"
if (Test-Path $portableZip) { Remove-Item -Force $portableZip }

$zip = [System.IO.Compression.ZipFile]::Open($portableZip, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    $files = Get-ChildItem -Path $stageDir -Recurse -File
    foreach ($f in $files) {
        $rel = $f.FullName.Substring($stageDir.Length + 1).Replace('\', '/')
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $f.FullName, $rel, [System.IO.Compression.CompressionLevel]::Optimal) | Out-Null
    }
} finally {
    $zip.Dispose()
}

# 4. Compiler l'installateur autonome Setup_PharmaStock_v1.0.exe embarquant l'archive complète
$setupExe = Join-Path $livrableDir "Setup_PharmaStock_v1.0.exe"
& $csc /nologo /target:winexe /optimize+ /win32icon:"$root\assets\PharmaStock.ico" `
    /r:System.Drawing.dll /r:System.Windows.Forms.dll /r:System.IO.Compression.dll /r:System.IO.Compression.FileSystem.dll `
    /resource:"$portableZip,Payload.zip" `
    /out:"$setupExe" "$root\launcher\SetupWizard.cs"

# 5. Joindre le guide d'installation dans Livrable/
Copy-Item -Path (Join-Path $root "GUIDE_LIVRAISON_ET_INSTALLATION.md") -Destination (Join-Path $livrableDir "LISEZMOI_INSTALLATION.md") -Force

Remove-Item -Recurse -Force $stageDir
Write-Output "=== LIVRABLE GENERE AVEC SUCCES DANS $livrableDir ==="
Get-ChildItem $livrableDir | Select-Object Name, Length
