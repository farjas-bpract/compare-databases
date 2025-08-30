<?php
$host = "localhost";
$user = "root";
$pass = "Bpract@1234";
$backupDb = "backup_db";
$prodDb   = "production_db";

mysqli_report(MYSQLI_REPORT_OFF);
$conn = new mysqli($host, $user, $pass);
if ($conn->connect_error) die("Connection failed: " . $conn->connect_error);
$conn->set_charset('utf8mb4');

$prodTablesMap = [];
$prodRes = $conn->query("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = '".$conn->real_escape_string($prodDb)."'");
while ($r = $prodRes->fetch_assoc()) {
    $prodTablesMap[strtolower($r['TABLE_NAME'])] = $r['TABLE_NAME'];
}

$backupTables = [];
$bkRes = $conn->query("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = '".$conn->real_escape_string($backupDb)."'");
while ($r = $bkRes->fetch_assoc()) {
    $backupTables[] = $r['TABLE_NAME'];
}

// if export requested
if (isset($_GET['export'])) {
    header("Content-Type: application/sql");
    header("Content-Disposition: attachment; filename=restore_deleted_rows.sql");

    foreach ($backupTables as $bkTable) {
        $key = strtolower($bkTable);
        if (!isset($prodTablesMap[$key])) continue;
        $prodTable = $prodTablesMap[$key];

        $bkTableEsc   = "`".$backupDb."`.`".$bkTable."`";
        $prodTableEsc = "`".$prodDb."`.`".$prodTable."`";

        $sql = "SELECT r.* FROM {$bkTableEsc} r
                LEFT JOIN {$prodTableEsc} p ON r.id = p.id
                WHERE p.id IS NULL";

        $result = $conn->query($sql);
        if ($result && $result->num_rows > 0) {
            echo "-- Table: {$prodTable}\n";
            while ($row = $result->fetch_assoc()) {
                $cols = array_map(fn($c) => "`$c`", array_keys($row));
                $vals = array_map(function($v) use ($conn) {
                    if ($v === null) return "NULL";
                    return "'".$conn->real_escape_string($v)."'";
                }, array_values($row));

                echo "INSERT INTO `{$prodTable}` (".implode(", ", $cols).") VALUES (".implode(", ", $vals).");\n";
            }
            echo "\n";
        }
    }
    exit;
}

// normal HTML report
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>Deleted Rows Report</title>
  <style>
    body{font-family:Arial, sans-serif; padding:20px;}
    h1{margin-bottom:0}
    h2{margin-top:32px; color:#333}
    pre{background:#f9f9f9; padding:12px; border:1px solid #ddd; white-space:pre-wrap}
    table{border-collapse:collapse; width:100%; margin:16px 0 32px}
    th,td{border:1px solid #ddd; padding:8px; font-size:13px}
    th{background:#f2f2f2}
    .btn{display:inline-block; padding:10px 20px; background:#007bff; color:white; text-decoration:none; border-radius:5px;}
    .btn:hover{background:#0056b3;}
  </style>
</head>
<body>

<h1>Deleted Rows Report</h1>
<p><a class="btn" href="?export=1">⬇️ Export SQL</a></p>

<?php
// helper: fetch server var
function getVar($conn, $name) {
    $res = $conn->query("SHOW VARIABLES LIKE '".$conn->real_escape_string($name)."'");
    if ($res && $row = $res->fetch_assoc()) return $row['Value'];
    return null;
}

// build prod tables map (lowercase => actual)
$prodTablesMap = [];
$prodRes = $conn->query("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = '".$conn->real_escape_string($prodDb)."'");
if ($prodRes) {
    while ($r = $prodRes->fetch_assoc()) {
        $prodTablesMap[strtolower($r['TABLE_NAME'])] = $r['TABLE_NAME'];
    }
}

// list backup tables
$backupTables = [];
$bkRes = $conn->query("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = '".$conn->real_escape_string($backupDb)."'");
if ($bkRes) {
    while ($r = $bkRes->fetch_assoc()) {
        $backupTables[] = $r['TABLE_NAME'];
    }
}

$lc = getVar($conn, 'lower_case_table_names');

echo "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Deleted Rows Report</title>";
echo "<style>
body{font-family:Arial, sans-serif; padding:20px;}
h1{margin-bottom:0}
h2{margin-top:32px; color:#333}
pre{background:#f9f9f9; padding:12px; border:1px solid #ddd; white-space:pre-wrap}
table{border-collapse:collapse; width:100%; margin:16px 0 32px}
th,td{border:1px solid #ddd; padding:8px; font-size:13px}
th{background:#f2f2f2}
.small{color:#666; font-size:12px}
</style></head><body>";

echo "<h1>Deleted Rows Report</h1>";
echo "<div class='small'>Backup DB: <b>$backupDb</b> &nbsp;|&nbsp; Prod DB: <b>$prodDb</b></div>";

echo "<h2>Process Log</h2><pre>";
echo "MySQL variable lower_case_table_names = ".($lc === null ? 'unknown' : $lc)." (0 means case-sensitive on Linux)\n";
echo "Found ".count($backupTables)." tables in backup, ".count($prodTablesMap)." tables in production.\n\n";

foreach ($backupTables as $bkTable) {
    $bkTableEsc = "`".$backupDb."`.`".$bkTable."`";
    $key = strtolower($bkTable);
    $prodTableActual = isset($prodTablesMap[$key]) ? $prodTablesMap[$key] : null;

    echo "🔍 Checking table: {$bkTable}\n";

    if ($prodTableActual === null) {
        echo "   ⚠️ Not found in production (case-insensitive check). Skipping.\n\n";
        continue;
    }

    echo "   ✅ Matched production table: {$prodTableActual}\n";

    // Test that both tables have an `id` column
    $checkIdBk = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema='".$conn->real_escape_string($backupDb)."' AND table_name='".$conn->real_escape_string($bkTable)."' AND column_name='id' LIMIT 1");
    $checkIdPr = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema='".$conn->real_escape_string($prodDb)."' AND table_name='".$conn->real_escape_string($prodTableActual)."' AND column_name='id' LIMIT 1");
    if (!$checkIdBk || $checkIdBk->num_rows == 0 || !$checkIdPr || $checkIdPr->num_rows == 0) {
        echo "   ⚠️ Column `id` not found in one of the tables. Skipping.\n\n";
        continue;
    }

    $prodTableEsc = "`".$prodDb."`.`".$prodTableActual."`";

    // Build SELECT for deleted rows (in backup, missing in prod)
    $sql = "SELECT r.* FROM {$bkTableEsc} AS r
            LEFT JOIN {$prodTableEsc} AS p ON r.`id` = p.`id`
            WHERE p.`id` IS NULL";

    $result = $conn->query($sql);
    if ($result === false) {
        echo "   ❗ Query error: ".$conn->error."\n\n";
        continue;
    }

    $num = $result->num_rows;
    if ($num > 0) {
        echo "   ❌ Found {$num} deleted rows.\n\n";
        echo "</pre>";

        // render table
        echo "<h2>Table: {$bkTable} &rarr; {$prodTableActual} (Deleted Rows)</h2>";
        echo "<table><tr>";
        // headers
        $fields = [];
        while ($fi = $result->fetch_field()) {
            $fields[] = $fi->name;
            echo "<th>".htmlspecialchars($fi->name)."</th>";
        }
        echo "</tr>";

        // rows
        while ($row = $result->fetch_assoc()) {
            echo "<tr>";
            foreach ($fields as $fn) {
                $val = isset($row[$fn]) ? $row[$fn] : null;
                echo "<td>".htmlspecialchars((string)$val)."</td>";
            }
            echo "</tr>";
        }
        echo "</table>";

        echo "<pre>";
    } else {
        echo "   ✅ No deleted rows.\n\n";
    }
}

echo "</pre>";
echo "</body></html>";
?>

</body>
</html>
<?php $conn->close(); ?>

