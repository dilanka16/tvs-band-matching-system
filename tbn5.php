<?php
session_start();
date_default_timezone_set('Asia/Colombo');

// --- First database connection (GTDBSLTL) ---
$serverName = "192.168.5.253";
$connectionOptions = [
    "Database" => "GTDBSLTL",
    "Uid" => "sa",
    "PWD" => "abcd@abcd",
    "CharacterSet" => "UTF-8"
];
$conn = sqlsrv_connect($serverName, $connectionOptions);
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}

// Time range 07:00 to next day 06:59
$now = new DateTime();
$start = ($now->format('H') < 7) ? new DateTime('yesterday 07:00:00') : new DateTime('today 07:00:00');
$end = clone $start;
$end->modify('+1 day')->modify('-1 second');

// --- Fetch production details ---
$sql = "SELECT ProductionDate, StencilNo, MouldCode, TyreType, TyreSize
        FROM ProductionDetails
        WHERE TyreType IN ('P5','P6','P5N','D1','P6N','D1N','G1N','D1G','RWSK1','RWSKN1','MW4')
        AND CreatedDate BETWEEN ? AND ?
        ORDER BY CreatedDate DESC";

$params = [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
$stmt = sqlsrv_query($conn, $sql, $params);

// --- Band size function ---
function getBandSize($tyreSize) {
    if (!$tyreSize) return '';
    $tyreSize = str_replace(['½', '�'], '1/2', $tyreSize);
    $tyreSize = preg_replace('/\s+/', '', strtoupper($tyreSize));
    $tyreSize = preg_replace('/([A-Z]+\s*){1,3}$/', '', $tyreSize);
    $parts = explode("X", $tyreSize);
    if (count($parts) < 3) return '';
    $part1 = preg_replace('/([0-9])([0-9]\/[0-9])/', '$1 $2', $parts[1]);
    $part2 = preg_replace('/([0-9])([0-9]\/[0-9])/', '$1 $2', $parts[2]);
    return trim($part1 . " x " . $part2);
}

// --- Fetch already scanned barcodes ---
$barcodeList = [];
$dupQuery = "SELECT Barcode FROM ScannedBands WHERE CreatedDate BETWEEN ? AND ?";
$dupStmt = sqlsrv_query($conn, $dupQuery, [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
if ($dupStmt) {
    while ($dupRow = sqlsrv_fetch_array($dupStmt, SQLSRV_FETCH_ASSOC)) {
        $barcodeList[] = $dupRow['Barcode'];
    }
    sqlsrv_free_stmt($dupStmt);
}

// --- Second database connection (DB2) ---
$serverName2 = "DESKTOP-A0253ES\SQLEXPRESS";
$connectionOptions2 = [
    "Database" => "tb",
    "CharacterSet" => "UTF-8",
    "Uid" => "",
    "PWD" => "",
    "TrustServerCertificate" => 1
];
$conn2 = sqlsrv_connect($serverName2, $connectionOptions2);
if ($conn2 === false) {
    die("DB2 Connection failed: " . print_r(sqlsrv_errors(), true));
}

// --- Fetch ScanLog results ---
$dbResultData = [];
$sql2 = "SELECT StencilNo, Result FROM ScanLog";
$stmt2 = sqlsrv_query($conn2, $sql2);
if ($stmt2) {
    while ($row2 = sqlsrv_fetch_array($stmt2, SQLSRV_FETCH_ASSOC)) {
        $dbResultData[trim($row2['StencilNo'])] = $row2['Result'];
    }
    sqlsrv_free_stmt($stmt2);
}
sqlsrv_close($conn2); // Close DB2 connection
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>Stencil and Band Size Report</title>
    <style>
        body { font-family: Arial, sans-serif; background: #eef2f7; padding: 20px; }
        h2 { text-align: center; }
        #searchBar { width: 300px; padding: 10px; margin: 20px auto; display: block; font-size: 16px; }
        table { margin: 0 auto; border-collapse: collapse; width: 95%; background: white; }
        th, td { border: 1px solid #ccc; padding: 12px; text-align: center; }
        th { background: #007BFF; color: white; }
        tr:nth-child(even) { background: #f7f7f7; }
        .matched { color: green; font-weight: bold; }
        .not-matched { color: red; font-weight: bold; animation: blink 1s step-start 0s infinite; font-size: 100px; }
        @keyframes blink { 0% {opacity:1;} 50% {opacity:0;} 100% {opacity:1;} }
        #scanModal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; justify-content: center; align-items: center; }
        #scanModal .modal-content { background: white; padding: 30px; border-radius: 10px; width: 400px; text-align: center; position: relative; }
        #scanModal .close { position: absolute; top: 10px; right: 15px; cursor: pointer; font-size: 20px; }
    </style>
</head>
<body>

<h2>MATCH THE BARCODE</h2>
<input type="text" id="searchBar" onkeyup="filterTable()" placeholder="Search by Stencil No...">

<table id="dataTable">
    <thead>
        <tr>
            <th>Production Date</th>
            <th>Stencil No</th>
            <th>Mould Code</th>
            <th>Tyre Type</th>
            <th>Tyre Size</th>
            <th>Band Size</th>
            <th>Select</th>
            <th>Result</th>
            <th>DBResult</th>
        </tr>
    </thead>
    <tbody>
        <?php
        $index = 0;
        while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $productionDate = $row['ProductionDate'] instanceof DateTime ? $row['ProductionDate']->format('Y-m-d') : '';
            $stencil = trim($row['StencilNo']);
            $mould = htmlspecialchars($row['MouldCode']);
            $type = htmlspecialchars($row['TyreType']);
            $tyresize = htmlspecialchars($row['TyreSize']);
            $band = getBandSize($row['TyreSize']);
            if (empty(trim($band))) continue;

            $matchResult = $_SESSION['scan_results'][$stencil] ?? '';
            $class = ($matchResult === 'BAND Matched & QC APPROVED') ? 'matched' : (($matchResult === 'Not Matched') ? 'not-matched' : '');
            $dbResult = $dbResultData[$stencil] ?? '';

            echo "<tr>
                    <td>$productionDate</td>
                    <td>$stencil</td>
                    <td>$mould</td>
                    <td>$type</td>
                    <td>$tyresize</td>
                    <td>$band</td>
                    <td><button onclick=\"openScanModal('$band', '$stencil')\">Select</button></td>
                    <td id='result_$index' class='$class'>$matchResult</td>
                    <td>$dbResult</td>
                  </tr>";
            $index++;
        }
        ?>
    </tbody>
</table>

<!-- ✅ Modal Section (fixes Select button issue) -->
<div id="scanModal">
    <div class="modal-content">
        <span class="close" onclick="closeModal()">&times;</span>
        <h3>Scan Barcode for <span id="modalStencil"></span></h3>
        <p>Expected Band Size: <strong id="modalBandSize"></strong></p>
        <input type="text" id="modalScanInput" placeholder="Scan Barcode..." autofocus style="padding:10px; font-size:16px; width:80%;" />
        <div id="modalResult" style="margin-top: 15px;"></div>
        <br />
        <button id="okButton" style="padding:10px 20px; font-size:16px;">OK</button>
    </div>
</div>

<script>
const scannedBarcodes = <?php echo json_encode($barcodeList); ?>;

const bandSizeMap = {
          1: "3 x 6 ¼", 2: "3 x 8", 3: "3 1/2 x 8", 4: "4 x 4", 5: "4 x 6 ¼",
        6: "4 x 6 1/2", 7: "4 1/2 x 8", 8: "4 3/4 x 6 1/2", 9: "5 x 5", 10: "5 x 6 ¼",
        11: "5 x 6 1/2", 12: "5 x 8", 13: "5 x 10", 14: "5 x 10 1/2", 15: "5 x 11 ¼",
        16: "5 x 12 1/8", 17: "5 x 15", 18: "5 1/2 x 6 1/2", 19: "5 1/2 x 8", 20: "6 x 6 ¼",
        21: "6 x 6 1/2", 22: "6 x 10", 23: "6 x 10 1/2", 24: "6 x 11 ¼", 25: "6 x 12 1/8",
        26: "6 x 14 1/2", 27: "6 x 15", 28: "6 x 16", 29: "6 x 17 3/4", 30: "6 1/2 x 8",
        31: "7 x 6 ¼", 32: "7 x 6 1/2", 33: "7 x 10 1/2", 34: "7 x 11 ¼", 35: "7 x 12 1/8",
        36: "7 x 15", 37: "7 x 16", 38: "7 x 20", 39: "8 x 11 ¼", 40: "8 x 12 1/8",
        41: "8 x 15", 42: "8 x 16", 43: "9 x 12 1/8", 44: "9 x 15", 45: "9 x 16",
        46: "10 x 16", 47: "10 x 16 1/2", 48: "10 x 22", 49: "10 x 30", 50: "11 x 16",
        51: "12 x 16", 52: "12 x 17 3/4", 53: "12 x 22", 54: "12 x 30", 55: "14 x 16",
        56: "14 x 22", 57: "14 x 30", 58: "15 x 22", 59: "16 x 16", 60: "16 x 22",
        61: "16 x 30", 62: "20 x 30", 63: "50 x 75 M", 64: "50 x 100 M", 65: "50 x 105 M",
        66: "50 x 120 M", 67: "50 x 125 M", 68: "50 x 140 M", 69: "50 x 170 M", 70: "50 x 190 M",
        71: "60 x 170 M", 72: "60 x 190 M", 73: "60 x 220 M", 74: "65 x 305 M", 75: "70 x 190 M",
        76: "75 x 100 M", 77: "75 x 105 M", 78: "75 x 120 M", 79: "75 x 140 M", 80: "75 x 160 M",
        81: "75 x 170 M", 82: "75 x 220 M", 83: "75 x 240 M", 84: "75 x 305 M", 85: "80 x 165 M",
        86: "80 x 170 M", 87: "85 x 100 M", 88: "85 x 105 M", 89: "85 x 170 M", 90: "85-190 (keyway)",
        91: "85 x 190 M", 92: "85 x 270 M", 93: "90 x 145 M", 94: "90 x 150 M", 95: "90 x 170 M",
        96: "90 x 203 M", 97: "90 x 305 M", 98: "100 x 140 M", 99: "100 x 160 M", 100: "100 x 170 M",
        101: "100 x 190 M", 102: "100 x 203 M", 103: "100 x 305 M", 104: "100 x 370 M", 105: "105 x 165 M",
        106: "105 x 170 M", 107: "105 x 185 M", 108: "115 x 305 M", 109: "120 x 100 M", 110: "120 x 105 M",
        111: "120 x 160 M", 112: "120 x 165 M", 113: "120 x 169 M", 114: "120 x 170 M", 115: "120 x 203 M",
        116: "120 x 220 M", 117: "120 x 305 M", 118: "120 x 370 M", 119: "127 x 165 M", 120: "130 x 100 M",
        121: "130 x 105 M", 122: "130 x 140 M", 123: "130 x 170 M", 124: "130 x 203 M", 125: "130 x 305 M",
        126: "135 x 165 M", 127: "140 x 370 M", 128: "145 x 180 M", 129: "145 x 190 M", 130: "145 x 193 M",
        131: "145 x 194 M", 132: "145 x 246 M", 133: "150 x 305 M", 134: "150 x 370 M", 135: "160 x 160 M",
        136: "160 x 410 M", 137: "165 x 145 M", 138: "165 x 245 M", 139: "165 x 246 M", 140: "200 x 410 M",
        141: "200 x 480 M", 142: "203 x 480 M", 143: "220 x 305 M", 144: "250 x 410 M", 145: "250 x 480 M",
        146: "250 x 500 M", 147: "250 x 670 M", 148: "260 x 305 M", 149: "260 x 500 M", 150: "280 x 370",
        151: "280 x 480", 152: "300 x 305 M", 153: "300 x 410 M", 154: "350 x 410 M", 155: "350 x 559 M",
        156: "350 x 670", 157: "400 x 410 M", 158: "400 x 670 M", 159: "406 x 125M", 160: "420 x 480",
        161: "10X3", 162: "12X41/2(2 HOLE)", 163: "12X41/2(4 HOLE)", 164: "14X41/2(5 HOLE)",
        165: "15X5(2 HOLE)", 166: "15X5(4 HOLE)", 167: "16X5(5 HOLE)", 168: "22X7(8 HOLE)",
        169: "22X7(9 HOLE)", 170: "7 X 12 1/8 WHEEL(4 Hole)", 171: "7 X 12 1/8 WHEEL(6 Hole)",
        172: "323X100 Cast Wheel", 173: "406X125 Cast wheel", 174: "16 X 22 WHEEL EDC-627",
        175: "16 X 22 WHEEL EDC-780", 176: "12 X 4 X 8 SKY JACK WITH BREAK",
        177: "12 X 4 X 8 SKY JACK WITHOUT BREAK", 178: "16 X 5 WITH OUT DISK BRAKE",
        179: "16 X 5 WITH DISK BRAKE", 180: "15 X 30 AERO WHEEL EDC - 603",
        181: "16 X 30 AERO WHEEL EDC - 414", 182: "16 X 30 WHEEL EDC 537",
        183: "16 X 30 AERO WHEEL EDC - 608", 184: "16 X 30 AERO WHEEL EDC - 609",
        185: "16 X 30 WHEEL EDC - 610", 186: "16 X 30 WHEEL EDC - 728", 187: "16 X 30 AERO WHEEL EDC - 1049",
        188: "20 X 30 WHEEL EDC - 1117", 189: "31 X 6 X 10 WHEEL EDC - 1202",
        190: "30 X 6 X 10 WHEEL EDC - 1398", 191: "720 X 240 X 480 WHEEL EDC - 1372",
        192: "16 X 30 MHI WHEEL EDC - 1284", 193: "16 X 30 MHI WHEEL EDC - 1285",
        194: "6 X 11 WHEEL", 195: "4 X 11 1/4" 
    };

function normalize(str) {
    if (!str) return '';
    return str.toUpperCase()
        .replace(/½/g, "1/2")
        .replace(/¼/g, "1/4")
        .replace(/¾/g, "3/4")
        .replace(/�/g, "1/2")
        .replace(/([0-9])([0-9]\/[0-9])/g, '$1 $2')
        .replace(/([0-9])X([0-9])/g, '$1 X $2')
        .replace(/\s+/g, ' ')
        .trim();
}

function extractBandNumber(barcode) {
    if (!barcode || barcode.length < 4) return null;
    let after3 = barcode.substring(3);
    let letterPos = after3.search(/[A-Za-z]/);
    if (letterPos === -1) return null;
    let numStr = after3.substring(0, letterPos).replace(/^0+/, '');
    let num = parseInt(numStr, 10);
    if (num === 5) num = 9; // special mapping
    return isNaN(num) ? null : num;
}

function filterTable() {
    const input = document.getElementById("searchBar").value.toUpperCase();
    const rows = document.getElementById("dataTable").getElementsByTagName("tr");
    for (let i = 1; i < rows.length; i++) {
        const cell = rows[i].getElementsByTagName("td")[1];
        if (cell) {
            const txt = cell.textContent || cell.innerText;
            rows[i].style.display = txt.toUpperCase().includes(input) ? "" : "none";
        }
    }
}

let currentStencil = null;
let currentBandSize = null;

function openScanModal(expectedBandSize, stencilNo) {
    currentStencil = stencilNo;
    currentBandSize = expectedBandSize;
    const modal = document.getElementById("scanModal");
    const input = document.getElementById("modalScanInput");
    const resultDiv = document.getElementById("modalResult");
    document.getElementById("modalBandSize").textContent = expectedBandSize;
    document.getElementById("modalStencil").textContent = stencilNo;
    input.value = '';
    resultDiv.innerHTML = '';
    modal.style.display = "flex";
    setTimeout(() => input.focus(), 100);
}

document.getElementById("modalScanInput").addEventListener('input', function () {
    const barcode = this.value.trim();

    // ✅ Check duplicate first
    if (scannedBarcodes.includes(barcode)) {
        document.getElementById("modalResult").innerHTML =
            `<div class="not-matched">BARCODED – This barcode was already scanned</div>`;
        return;
    }

    const bandNum = extractBandNumber(barcode);
    const extractedBandSize = bandSizeMap[bandNum] || 'Unknown';
    const matchResult = normalize(extractedBandSize) === normalize(currentBandSize);
    const status = matchResult ? "BAND Matched & QC APPROVED" : "Not Matched";

    const resultDiv = document.getElementById("modalResult");
    resultDiv.innerHTML = `<div class="${matchResult ? 'matched' : 'not-matched'}">${status}</div>
                           <div style="font-size: 12px;">(${extractedBandSize})</div>`;

    const row = [...document.querySelectorAll("#dataTable tbody tr")].find(r =>
        r.cells[1].textContent.trim() === currentStencil
    );
    if (row) {
        row.cells[7].textContent = status;
        row.cells[7].className = matchResult ? 'matched' : 'not-matched';
    }
});

document.getElementById("okButton").onclick = function () {
    const barcode = document.getElementById("modalScanInput").value.trim();

    if (!barcode) {
        alert("Please scan or enter a barcode before clicking OK.");
        return;
    }

    // ✅ Stop if duplicate
    if (scannedBarcodes.includes(barcode)) {
        alert("BARCODED – This barcode was already scanned");
        return;
    }

    const row = [...document.querySelectorAll("#dataTable tbody tr")].find(r =>
        r.cells[1].textContent.trim() === currentStencil
    );

    if (!row) {
        alert("Selected stencil not found in table.");
        return;
    }

    const productionDate = row.cells[0].textContent;
    const mould = row.cells[2].textContent;
    const type = row.cells[3].textContent;
    const tyresize = row.cells[4].textContent;

    const bandNum = extractBandNumber(barcode);
    const extractedBandSize = bandSizeMap[bandNum] || 'Unknown';
    const matchResult = normalize(extractedBandSize) === normalize(currentBandSize);
    const status = matchResult ? "BAND Matched & QC APPROVED" : "Not Matched";

    // Send to server
    fetch("sendtog.php", {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            date: productionDate,
            StencilNo: currentStencil,
            MouldCode: mould,
            TyreType: type,
            TyreSize: tyresize,
            barcode: barcode,
            result: status
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.status === "success") {
            row.cells[7].textContent = status;
            row.cells[7].className = matchResult ? 'matched' : 'not-matched';
            scannedBarcodes.push(barcode); // Add barcode to prevent future duplicates
            closeModal();
        } else {
            alert("Error saving data: " + data.message);
        }
    })
    .catch(() => alert("Network or server error"));
};

function closeModal() {
    document.getElementById("scanModal").style.display = "none";
    currentStencil = null;
    currentBandSize = null;
}
</script>

</body>
</html>
