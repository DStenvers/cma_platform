# Leest de relaties van een Access-database (.mdb) met DAO: een regel per relatie, "naam|tabel|vreemde tabel|velden|attributen".
# tabel = de kant van "een" (bv. tblDeelname), vreemde tabel = de kant van "veel" (bv. tblAfwezigheid); velden = "ID>fkDeelname,...".
# DAO en niet ADOX: ADOX kent alleen de relaties met referentiele integriteit, DAO ook de andere (in de RINO-database 171 tegen 168).
# Moet in 32-bit PowerShell draaien: Jet 4.0 bestaat niet in 64-bit. Aangeroepen door Cma\Services\RelatieLezer::relaties().
param([Parameter(Mandatory = $true)][string]$Bestand)
$ErrorActionPreference = 'Stop'
try {
    try { $dbe = New-Object -ComObject DAO.DBEngine.36 } catch { $dbe = New-Object -ComObject DAO.DBEngine.120 }
    $db = $dbe.OpenDatabase($Bestand, $false, $true)
    foreach ($r in $db.Relations) {
        $velden = @()
        foreach ($v in $r.Fields) { $velden += $v.Name + '>' + $v.ForeignName }
        '{0}|{1}|{2}|{3}|{4}' -f $r.Name, $r.Table, $r.ForeignTable, ($velden -join ','), $r.Attributes
    }
    $db.Close()
} catch {
    'FOUT|' + $_.Exception.Message
    exit 1
}
