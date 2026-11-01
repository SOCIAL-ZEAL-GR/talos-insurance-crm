<#
Metadata-only SQL Server discovery for a TALOS mapping review.
This script issues SELECT statements against sys.*; it does not restore a backup,
write tables, export customer rows, or transmit anything over the Internet.
Use Windows PowerShell with a SQL login restricted to reading the chosen database.
#>
[CmdletBinding()]
param(
  [Parameter(Mandatory=$true)][string]$Server,
  [Parameter(Mandatory=$true)][string]$Database,
  [string]$Output = (Join-Path $PWD 'bluebyte-schema.json'),
  [switch]$SqlAuthentication
)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Data
$builder = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
$builder.DataSource = $Server
$builder.InitialCatalog = $Database
$builder.ApplicationName = 'TALOS Schema Discovery'
$builder.ApplicationIntent = [System.Data.SqlClient.ApplicationIntent]::ReadOnly
$builder.Encrypt = $true
$builder.TrustServerCertificate = $false
$builder.ConnectTimeout = 15
$builder.PersistSecurityInfo = $false
if ($SqlAuthentication) {
  $credential = Get-Credential -Message 'SQL Server read-only account (credentials are not exported)'
  if (!$credential) { throw 'No SQL credential supplied.' }
  $sqlCredential = New-Object System.Data.SqlClient.SqlCredential($credential.UserName, $credential.Password)
  $connection = New-Object System.Data.SqlClient.SqlConnection($builder.ConnectionString, $sqlCredential)
} else {
  $builder.IntegratedSecurity = $true
  $connection = New-Object System.Data.SqlClient.SqlConnection($builder.ConnectionString)
}
function Read-Metadata([string]$Query) {
  $command = $connection.CreateCommand()
  $command.CommandText = $Query
  $command.CommandTimeout = 30
  $reader = $command.ExecuteReader()
  $results = New-Object System.Collections.Generic.List[object]
  try {
    while ($reader.Read()) {
      $item = [ordered]@{}
      for ($index=0; $index -lt $reader.FieldCount; $index++) {
        $item[$reader.GetName($index)] = if ($reader.IsDBNull($index)) { $null } else { $reader.GetValue($index) }
      }
      $results.Add([pscustomobject]$item)
    }
  } finally { $reader.Close(); $command.Dispose() }
  return $results.ToArray()
}
try {
  $connection.Open()
  $columns = @(Read-Metadata @'
SELECT s.name AS schema_name,t.name AS table_name,c.column_id,c.name AS column_name,
       ty.name AS data_type,c.max_length,c.precision,c.scale,c.is_nullable,c.is_identity
FROM sys.tables t
JOIN sys.schemas s ON s.schema_id=t.schema_id
JOIN sys.columns c ON c.object_id=t.object_id
JOIN sys.types ty ON ty.user_type_id=c.user_type_id
WHERE t.is_ms_shipped=0
ORDER BY s.name,t.name,c.column_id;
'@)
  $keys = @(Read-Metadata @'
SELECT s.name AS schema_name,t.name AS table_name,i.name AS key_name,i.is_primary_key,
       i.is_unique,c.name AS column_name,ic.key_ordinal
FROM sys.tables t
JOIN sys.schemas s ON s.schema_id=t.schema_id
JOIN sys.indexes i ON i.object_id=t.object_id
JOIN sys.index_columns ic ON ic.object_id=i.object_id AND ic.index_id=i.index_id
JOIN sys.columns c ON c.object_id=ic.object_id AND c.column_id=ic.column_id
WHERE t.is_ms_shipped=0 AND (i.is_primary_key=1 OR i.is_unique=1) AND ic.key_ordinal>0
ORDER BY s.name,t.name,i.name,ic.key_ordinal;
'@)
  $relationships = @(Read-Metadata @'
SELECT fk.name AS foreign_key,ps.name AS parent_schema,pt.name AS parent_table,
       pc.name AS parent_column,rs.name AS referenced_schema,rt.name AS referenced_table,
       rc.name AS referenced_column,fkc.constraint_column_id
FROM sys.foreign_key_columns fkc
JOIN sys.foreign_keys fk ON fk.object_id=fkc.constraint_object_id
JOIN sys.tables pt ON pt.object_id=fkc.parent_object_id
JOIN sys.schemas ps ON ps.schema_id=pt.schema_id
JOIN sys.columns pc ON pc.object_id=pt.object_id AND pc.column_id=fkc.parent_column_id
JOIN sys.tables rt ON rt.object_id=fkc.referenced_object_id
JOIN sys.schemas rs ON rs.schema_id=rt.schema_id
JOIN sys.columns rc ON rc.object_id=rt.object_id AND rc.column_id=fkc.referenced_column_id
ORDER BY fk.name,fkc.constraint_column_id;
'@)
  $report = [ordered]@{schema_version='talos.sqlserver.schema.v1';generated_at=[DateTimeOffset]::UtcNow.ToString('o');columns=$columns;keys=$keys;relationships=$relationships;contains_customer_rows=$false}
  $json = $report | ConvertTo-Json -Depth 12
  [System.IO.File]::WriteAllText([System.IO.Path]::GetFullPath($Output),$json,(New-Object System.Text.UTF8Encoding($false)))
  Write-Host ('Saved metadata report: ' + [System.IO.Path]::GetFullPath($Output))
  Write-Host 'No customer rows or credentials were exported.'
} finally { $connection.Dispose() }
