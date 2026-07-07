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
if ($prodRes) {
    while ($r = $prodRes->fetch_assoc()) {
        $prodTablesMap[strtolower($r['TABLE_NAME'])] = $r['TABLE_NAME'];
    }
}

$backupTables = [];
$bkRes = $conn->query("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = '".$conn->real_escape_string($backupDb)."'");
if ($bkRes) {
    while ($r = $bkRes->fetch_assoc()) {
        $backupTables[] = $r['TABLE_NAME'];
    }
}

// if export requested
if (isset($_GET['export'])) {
    header("Content-Type: application/sql");
    header("Content-Disposition: attachment; filename=compare_all_data_sync.sql");

    foreach ($backupTables as $bkTable) {
        $key = strtolower($bkTable);
        if (!isset($prodTablesMap[$key])) continue;
        $prodTable = $prodTablesMap[$key];

        $bkTableEsc   = "`".$backupDb."`.`".$bkTable."`";
        $prodTableEsc = "`".$prodDb."`.`".$prodTable."`";

        $checkIdBk = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema='".$conn->real_escape_string($backupDb)."' AND table_name='".$conn->real_escape_string($bkTable)."' AND column_name='id' LIMIT 1");
        $checkIdPr = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema='".$conn->real_escape_string($prodDb)."' AND table_name='".$conn->real_escape_string($prodTable)."' AND column_name='id' LIMIT 1");
        if (!$checkIdBk || $checkIdBk->num_rows == 0 || !$checkIdPr || $checkIdPr->num_rows == 0) continue;

        $colRes = $conn->query("SHOW COLUMNS FROM {$bkTableEsc}");
        $bkCols = [];
        while ($col = $colRes->fetch_assoc()) $bkCols[] = $col['Field'];

        $colResPr = $conn->query("SHOW COLUMNS FROM {$prodTableEsc}");
        $prCols = [];
        while ($col = $colResPr->fetch_assoc()) $prCols[] = $col['Field'];

        $commonCols = array_intersect($bkCols, $prCols);
        $diffCols = [];
        foreach ($commonCols as $c) {
            if ($c !== 'id') $diffCols[] = $c;
        }

        // 1. Deleted (in backup, missing in prod) -> Insert back into prod
        $sqlDel = "SELECT r.* FROM {$bkTableEsc} r LEFT JOIN {$prodTableEsc} p ON r.id = p.id WHERE p.id IS NULL";
        $resDel = $conn->query($sqlDel);
        if ($resDel && $resDel->num_rows > 0) {
            echo "-- [DELETED] Table: {$prodTable} (Insert back to prod)\n";
            while ($row = $resDel->fetch_assoc()) {
                $cols = array_map(fn($c) => "`$c`", array_keys($row));
                $vals = array_map(function($v) use ($conn) {
                    if ($v === null) return "NULL";
                    return "'".$conn->real_escape_string($v)."'";
                }, array_values($row));
                echo "INSERT IGNORE INTO `{$prodTable}` (".implode(", ", $cols).") VALUES (".implode(", ", $vals).");\n";
            }
            echo "\n";
        }

        // 2. Added (in prod, missing in backup) -> Delete from prod
        $sqlAdd = "SELECT p.* FROM {$prodTableEsc} p LEFT JOIN {$bkTableEsc} r ON p.id = r.id WHERE r.id IS NULL";
        $resAdd = $conn->query($sqlAdd);
        if ($resAdd && $resAdd->num_rows > 0) {
            echo "-- [ADDED] Table: {$prodTable} (Delete from prod to match backup)\n";
            while ($row = $resAdd->fetch_assoc()) {
                echo "DELETE FROM `{$prodTable}` WHERE `id` = '".$conn->real_escape_string($row['id'])."';\n";
            }
            echo "\n";
        }

        // 3. Modified (in both, but data differs) -> Update prod
        if (!empty($diffCols)) {
            $joinConds = [];
            foreach ($diffCols as $col) {
                $joinConds[] = "NOT (r.`{$col}` <=> p.`{$col}`)";
            }
            $diffCond = implode(" OR ", $joinConds);
            $sqlMod = "SELECT r.* FROM {$bkTableEsc} r INNER JOIN {$prodTableEsc} p ON r.id = p.id WHERE {$diffCond}";
            $resMod = $conn->query($sqlMod);
            if ($resMod && $resMod->num_rows > 0) {
                echo "-- [MODIFIED] Table: {$prodTable} (Update prod to match backup)\n";
                while ($row = $resMod->fetch_assoc()) {
                    $updates = [];
                    foreach ($row as $colName => $val) {
                        if ($colName === 'id' || !in_array($colName, $commonCols)) continue;
                        $vStr = ($val === null) ? "NULL" : "'".$conn->real_escape_string($val)."'";
                        $updates[] = "`$colName` = $vStr";
                    }
                    if (!empty($updates)) {
                        echo "UPDATE `{$prodTable}` SET ".implode(", ", $updates)." WHERE `id` = '".$conn->real_escape_string($row['id'])."';\n";
                    }
                }
                echo "\n";
            }
        }
    }
    exit;
}
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>Compare All Data Report</title>
  <style>
    body{font-family:Arial, sans-serif; padding:20px;}
    h1{margin-bottom:0}
    h2{margin-top:32px; color:#333; border-bottom: 2px solid #ccc; padding-bottom: 5px;}
    h3{margin-top:20px; color:#555; font-size: 16px;}
    pre{background:#f9f9f9; padding:12px; border:1px solid #ddd; white-space:pre-wrap}
    table{border-collapse:collapse; width:100%; margin:16px 0 32px}
    th,td{border:1px solid #ddd; padding:8px; font-size:13px}
    th{background:#f2f2f2}
    .btn{display:inline-block; padding:10px 20px; background:#28a745; color:white; text-decoration:none; border-radius:5px;}
    .btn:hover{background:#218838;}
    .badge-del { background: #dc3545; color: #fff; padding: 2px 6px; border-radius: 4px; font-size: 11px; margin-right: 5px; }
    .badge-add { background: #28a745; color: #fff; padding: 2px 6px; border-radius: 4px; font-size: 11px; margin-right: 5px; }
    .badge-mod { background: #ffc107; color: #000; padding: 2px 6px; border-radius: 4px; font-size: 11px; margin-right: 5px; }
    .diff-old { background: #ffe6e6; text-decoration: line-through; padding: 2px; }
    .diff-new { background: #e6ffe6; padding: 2px; margin-top: 4px; }
    .small{color:#666; font-size:14px; margin-bottom: 15px; margin-top: 5px;}
  </style>
</head>
<body>

<h1>Compare All Data Report</h1>
<div class='small'>Backup DB: <b><?= htmlspecialchars($backupDb) ?></b> &nbsp;|&nbsp; Prod DB: <b><?= htmlspecialchars($prodDb) ?></b></div>
<p><a class="btn" href="?export=1">⬇️ Export Sync SQL</a></p>

<?php
echo "<h2>Process Log</h2><pre>";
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

    $checkIdBk = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema='".$conn->real_escape_string($backupDb)."' AND table_name='".$conn->real_escape_string($bkTable)."' AND column_name='id' LIMIT 1");
    $checkIdPr = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema='".$conn->real_escape_string($prodDb)."' AND table_name='".$conn->real_escape_string($prodTableActual)."' AND column_name='id' LIMIT 1");
    if (!$checkIdBk || $checkIdBk->num_rows == 0 || !$checkIdPr || $checkIdPr->num_rows == 0) {
        echo "   ⚠️ Column `id` not found in one of the tables. Skipping.\n\n";
        continue;
    }

    $prodTableEsc = "`".$prodDb."`.`".$prodTableActual."`";
    
    // Get common columns
    $colRes = $conn->query("SHOW COLUMNS FROM {$bkTableEsc}");
    $bkCols = [];
    while ($col = $colRes->fetch_assoc()) $bkCols[] = $col['Field'];
    $colResPr = $conn->query("SHOW COLUMNS FROM {$prodTableEsc}");
    $prCols = [];
    while ($col = $colResPr->fetch_assoc()) $prCols[] = $col['Field'];
    $commonCols = array_intersect($bkCols, $prCols);
    $diffCols = [];
    foreach ($commonCols as $c) {
        if ($c !== 'id') $diffCols[] = $c;
    }

    // 1. Deleted
    $sqlDel = "SELECT r.* FROM {$bkTableEsc} r LEFT JOIN {$prodTableEsc} p ON r.id = p.id WHERE p.id IS NULL";
    $resDel = $conn->query($sqlDel);
    $numDel = $resDel ? $resDel->num_rows : 0;
    
    // 2. Added
    $sqlAdd = "SELECT p.* FROM {$prodTableEsc} p LEFT JOIN {$bkTableEsc} r ON p.id = r.id WHERE r.id IS NULL";
    $resAdd = $conn->query($sqlAdd);
    $numAdd = $resAdd ? $resAdd->num_rows : 0;

    // 3. Modified
    $numMod = 0;
    $resMod = null;
    if (!empty($diffCols)) {
        $joinConds = [];
        $selects = ["r.id AS id"];
        foreach ($diffCols as $col) {
            $joinConds[] = "NOT (r.`{$col}` <=> p.`{$col}`)";
            $selects[] = "r.`{$col}` AS `bk_{$col}`";
            $selects[] = "p.`{$col}` AS `pr_{$col}`";
        }
        $diffCond = implode(" OR ", $joinConds);
        $sqlMod = "SELECT ".implode(", ", $selects)." FROM {$bkTableEsc} r INNER JOIN {$prodTableEsc} p ON r.id = p.id WHERE {$diffCond}";
        $resMod = $conn->query($sqlMod);
        $numMod = $resMod ? $resMod->num_rows : 0;
    }

    if ($numDel > 0 || $numAdd > 0 || $numMod > 0) {
        echo "   ❌ Found: {$numDel} deleted, {$numAdd} added, {$numMod} modified.\n\n";
        echo "</pre>";

        echo "<h2>Table: {$bkTable} &rarr; {$prodTableActual}</h2>";

        // Render Deleted
        if ($numDel > 0) {
            echo "<h3><span class='badge-del'>DELETED</span> Rows (in Backup, missing in Prod)</h3>";
            echo "<table><tr>";
            $fields = [];
            while ($fi = $resDel->fetch_field()) {
                $fields[] = $fi->name;
                echo "<th>".htmlspecialchars($fi->name)."</th>";
            }
            echo "</tr>";
            while ($row = $resDel->fetch_assoc()) {
                echo "<tr>";
                foreach ($fields as $fn) echo "<td>".htmlspecialchars((string)$row[$fn])."</td>";
                echo "</tr>";
            }
            echo "</table>";
        }

        // Render Added
        if ($numAdd > 0) {
            echo "<h3><span class='badge-add'>ADDED</span> Rows (in Prod, missing in Backup)</h3>";
            echo "<table><tr>";
            $fields = [];
            while ($fi = $resAdd->fetch_field()) {
                $fields[] = $fi->name;
                echo "<th>".htmlspecialchars($fi->name)."</th>";
            }
            echo "</tr>";
            while ($row = $resAdd->fetch_assoc()) {
                echo "<tr>";
                foreach ($fields as $fn) echo "<td>".htmlspecialchars((string)$row[$fn])."</td>";
                echo "</tr>";
            }
            echo "</table>";
        }

        // Render Modified
        if ($numMod > 0 && $resMod) {
            echo "<h3><span class='badge-mod'>MODIFIED</span> Rows (Differences between Backup and Prod)</h3>";
            echo "<table><tr><th>id</th>";
            foreach ($diffCols as $col) echo "<th>".htmlspecialchars($col)."</th>";
            echo "</tr>";
            while ($row = $resMod->fetch_assoc()) {
                echo "<tr><td>".htmlspecialchars((string)$row['id'])."</td>";
                foreach ($diffCols as $col) {
                    $bkVal = $row["bk_{$col}"];
                    $prVal = $row["pr_{$col}"];
                    if ($bkVal !== $prVal) {
                        echo "<td>";
                        echo "<div class='diff-old'>Backup: ".htmlspecialchars((string)$bkVal)."</div>";
                        echo "<div class='diff-new'>Prod: ".htmlspecialchars((string)$prVal)."</div>";
                        echo "</td>";
                    } else {
                        echo "<td style='color:#999'>".htmlspecialchars((string)$bkVal)."</td>";
                    }
                }
                echo "</tr>";
            }
            echo "</table>";
        }

        echo "<pre>";
    } else {
        echo "   ✅ Data is identical.\n\n";
    }
}

echo "</pre>";
?>

</body>
</html>
<?php $conn->close(); ?>
