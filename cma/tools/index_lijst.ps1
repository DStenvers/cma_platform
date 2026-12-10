# Leest de indexen van een Access-database (.mdb) met ADOX: een regel per index, "tabel|index|kolommen|primair|uniek".
# Moet in 32-bit PowerShell draaien: Jet 4.0 bestaat niet in 64-bit. Aangeroepen door Cma\Services\IndexAdvisor::existingIndexes().
param([Parameter(Mandatory = $true)][string]$Bestand)
$ErrorActionPreference = 'Stop'
try {
    $cat = New-Object -ComObject ADOX.Catalog
    $cat.ActiveConnection = "Provider=Microsoft.Jet.OLEDB.4.0;Data Source=$Bestand;Mode=Read"
    foreach ($t in $cat.Tables) {
        if ($t.Type -ne 'TABLE') { continue }
        foreach ($i in $t.Indexes) {
            $cols = @()
            foreach ($c in $i.Columns) { $cols += $c.Name }
            '{0}|{1}|{2}|{3}|{4}' -f $t.Name, $i.Name, ($cols -join ','), $i.PrimaryKey, $i.Unique
        }
    }
} catch {
    'FOUT|' + $_.Exception.Message
    exit 1
}
