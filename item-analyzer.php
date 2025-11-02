<?php
session_start();
require 'db.php';

// === AUTO-MIGRATE: Add responses column if missing ===
try {
    $pdo->query("SELECT responses FROM exams LIMIT 1");
} catch (Exception $e) {
    $pdo->exec("ALTER TABLE exams ADD COLUMN responses LONGTEXT");
}

// === LOGOUT ===
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    session_destroy();
    header('Location: index.php');
    exit;
}

// === SECURITY ===
if (!isset($_SESSION['user'])) {
    header('Location: index.php');
    exit;
}

$userId = $_SESSION['user']['id'];
$page = $_GET['page'] ?? 'home';
$examId = $_GET['id'] ?? null;

// === HELPER: Load Exam ===
function loadExam($pdo, $id, $userId) {
    $stmt = $pdo->prepare("SELECT * FROM exams WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $userId]);
    return $stmt->fetch();
}

// === ITEM ANALYSIS (CORE) ===
function calculateItemStats($responses, $items) {
    $n = count($responses);
    $itemStats = [];
    $scores = [];

    foreach ($responses as $idx => $resp) {
        $score = array_sum($resp);
        $scores[$idx] = $score;
        foreach ($items as $item) {
            if (!isset($itemStats[$item])) {
                $itemStats[$item] = ['correct' => 0, 'wrong' => 0, 'attempted' => 0];
            }
            if (isset($resp[$item])) {
                $itemStats[$item]['attempted']++;
                if ($resp[$item] == 1) {
                    $itemStats[$item]['correct']++;
                } else {
                    $itemStats[$item]['wrong']++;
                }
            }
        }
    }

    foreach ($items as $item) {
        $p = $n > 0 ? round(($itemStats[$item]['correct'] / $n) * 100, 2) : 0;
        $itemStats[$item]['p'] = $p;
        $itemStats[$item]['level'] = $p >= 81 ? 'VE' : ($p <= 20 ? 'VD' : 'MD');
    }

    arsort($scores);
    $sortedIndices = array_keys($scores);
    $groupSize = max(1, round(0.27 * $n));
    $topIndices = array_slice($sortedIndices, 0, $groupSize);
    $bottomIndices = array_slice($sortedIndices, -$groupSize);

    foreach ($items as $item) {
        $u = $l = 0;
        foreach ($topIndices as $idx) if (($responses[$idx][$item] ?? 0) == 1) $u++;
        foreach ($bottomIndices as $idx) if (($responses[$idx][$item] ?? 0) == 1) $l++;
        $d = $groupSize > 0 ? round(($u / $groupSize) - ($l / $groupSize), 2) : 0;
        $itemStats[$item]['d'] = $d;
        $itemStats[$item]['disc'] = $d >= 0.40 ? 'VG' : ($d >= 0.30 ? 'G' : ($d >= 0.20 ? 'NI' : 'R'));
    }

    return ['stats' => $itemStats, 'groupSize' => $groupSize, 'totalStudents' => $n];
}

// === BATCH PROCESSING ===
if ($page === 'process-batch' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_FILES['key']['error'] !== 0 || $_FILES['omr']['error'] !== 0) {
        $_SESSION['flash'] = "File upload failed.";
    } else {
        $keyFile = $_FILES['key']['tmp_name'];
        $omrFile = $_FILES['omr']['tmp_name'];
        $ext = strtolower(pathinfo($_FILES['omr']['name'], PATHINFO_EXTENSION));

        $key = [];
        if (($h = fopen($keyFile, 'r')) !== false) {
            fgetcsv($h);
            while (($row = fgetcsv($h)) !== false) {
                if (count($row) >= 2) $key[trim($row[0])] = trim($row[1]);
            }
            fclose($h);
        }
        if (empty($key)) {
            $_SESSION['flash'] = "Invalid answer key.";
        } else {
            $items = array_keys($key);
            $tempDir = sys_get_temp_dir() . '/item_analyzer_' . uniqid();
            mkdir($tempDir, 0777, true);
            $images = [];

            if ($ext === 'zip') {
                $zip = new ZipArchive();
                if ($zip->open($omrFile)) {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $name = $zip->getNameIndex($i);
                        if (preg_match('/\.(jpe?g|png)$/i', $name)) {
                            copy("zip://$omrFile#$name", "$tempDir/" . basename($name));
                        }
                    }
                    $zip->close();
                }
            } elseif ($ext === 'pdf') {
                exec("pdftoppm -jpeg -r 200 '$omrFile' '$tempDir/page'", $out);
                $images = glob("$tempDir/page-*.jpg");
            }

            $images = glob("$tempDir/*.{jpg,png}", GLOB_BRACE) ?: [];

            if (empty($images)) {
                $_SESSION['flash'] = "No images found.";
            } else {
                $responses = [];
                foreach ($images as $imgPath) {
                    $img = imagecreatefromstring(file_get_contents($imgPath));
                    if (!$img) continue;

                    $w = imagesx($img); $h = imagesy($img);
                    $map = generateBubbleMap($items, $w, $h);
                    $answers = [];

                    foreach ($map as $item => $opts) {
                        $best = null; $maxDark = 0;
                        foreach ($opts as $opt => $r) {
                            $dark = 0;
                            for ($y = max(0, $r['y']); $y < min($r['y'] + $r['h'], $h); $y++) {
                                for ($x = max(0, $r['x']); $x < min($r['x'] + $r['w'], $w); $x++) {
                                    $rgb = imagecolorat($img, $x, $y);
                                    $gray = (0.3 * (($rgb >> 16) & 0xFF) + 0.59 * (($rgb >> 8) & 0xFF) + 0.11 * ($rgb & 0xFF));
                                    if ($gray < 120) $dark++;
                                }
                            }
                            if ($dark > $maxDark) { $maxDark = $dark; $best = $opt; }
                        }
                        $answers[$item] = ($best === $key[$item]) ? 1 : 0;
                    }
                    $responses[] = $answers;
                    imagedestroy($img);
                }

                array_map('unlink', $images);
                rmdir($tempDir);

                if (!empty($responses)) {
                    $result = calculateItemStats($responses, $items);
                    $stats = $result['stats'];
                    $title = 'Item Analysis - ' . date('M j, Y');
                    $stmt = $pdo->prepare("INSERT INTO exams (user_id, type, title, students, items, stats, responses) VALUES (?, 'physical', ?, ?, ?, ?, ?)");
                    $stmt->execute([$userId, $title, count($responses), count($items), json_encode($stats), json_encode($responses)]);
                    header("Location: ?page=report&id=" . $pdo->lastInsertId());
                    exit;
                } else {
                    $_SESSION['flash'] = "No valid sheets detected.";
                }
            }
        }
    }
    header("Location: ?page=batch");
    exit;
}

// === LIVE SCAN: START ===
if ($page === 'live-start' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_FILES['key']['error'] !== 0) {
        $_SESSION['flash'] = "Upload failed.";
    } else {
        $key = [];
        if (($h = fopen($_FILES['key']['tmp_name'], 'r')) !== false) {
            fgetcsv($h);
            while (($row = fgetcsv($h)) !== false) {
                if (count($row) >= 2) $key[trim($row[0])] = trim($row[1]);
            }
            fclose($h);
        }

        if (empty($key)) {
            $_SESSION['flash'] = "Invalid CSV.";
        } else {
            $_SESSION['omr_key'] = $key;
            $_SESSION['omr_items'] = array_keys($key);
            $_SESSION['omr_responses'] = [];
            header("Location: ?page=live-scan");
            exit;
        }
    }
    header("Location: ?page=live");
    exit;
}

// === LIVE SCAN: SAVE ===
if ($page === 'live-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $key = $_SESSION['omr_key'];
    $resp = [];
    foreach ($_SESSION['omr_items'] as $item) {
        $resp[$item] = ($input[$item] ?? '') === $key[$item] ? 1 : 0;
    }
    $_SESSION['omr_responses'][] = $resp;
    echo json_encode(['status' => 'saved', 'count' => count($_SESSION['omr_responses'])]);
    exit;
}

// === LIVE SCAN: FINISH ===
if ($page === 'live-finish') {
    $responses = $_SESSION['omr_responses'] ?? [];
    if (empty($responses)) {
        $_SESSION['flash'] = "No data.";
        header("Location: ?");
        exit;
    }

    $items = $_SESSION['omr_items'];
    $result = calculateItemStats($responses, $items);
    $stats = $result['stats'];
    $title = 'Item Analysis - Live Scan';
    $stmt = $pdo->prepare("INSERT INTO exams (user_id, type, title, students, items, stats, responses) VALUES (?, 'physical', ?, ?, ?, ?, ?)");
    $stmt->execute([$userId, $title, count($responses), count($items), json_encode($stats), json_encode($responses)]);

    unset($_SESSION['omr_key'], $_SESSION['omr_responses'], $_SESSION['omr_items']);
    header("Location: ?page=report&id=" . $pdo->lastInsertId());
    exit;
}

// === EXPORT TO EXCEL ===
if ($page === 'export' && $examId) {
    $exam = loadExam($pdo, $examId, $userId);
    if (!$exam) exit('Not found');

    $responses = json_decode($exam['responses'], true);
    $stats = json_decode($exam['stats'], true);
    $items = array_keys($stats);

    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="Item_Analysis_' . preg_replace('/[^a-zA-Z0-9]/', '_', $exam['title']) . '.xls"');

    echo "<table border='1'>";
    echo "<tr><th>Students</th>" . implode('', array_map(fn($i) => "<th>$i</th>", $items)) . "<th>Score</th></tr>";

    foreach ($responses as $idx => $resp) {
        $score = array_sum($resp);
        echo "<tr><td>" . ($idx + 1) . "</td>";
        foreach ($items as $item) echo "<td>" . ($resp[$item] ?? '') . "</td>";
        echo "<td>$score</td></tr>";
    }

    echo "<tr><td colspan='" . (count($items) + 2) . "'></td></tr>";
    echo "<tr><td>Difficulty Level</td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['p']}</td>", $items)) . "<td></td></tr>";
    echo "<tr><td></td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['level']}</td>", $items)) . "<td></td></tr>";
    echo "<tr><td>Discriminant Index</td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['d']}</td>", $items)) . "<td></td></tr>";
    echo "<tr><td></td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['disc']}</td>", $items)) . "<td></td></tr>";
    echo "<tr><td>No. of correct</td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['correct']}</td>", $items)) . "<td></td></tr>";
    echo "<tr><td>No. of wrong</td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['wrong']}</td>", $items)) . "<td></td></tr>";
    echo "<tr><td>Students attempted</td>" . implode('', array_map(fn($i) => "<td>{$stats[$i]['attempted']}</td>", $items)) . "<td></td></tr>";
    echo "</table>";
    exit;
}

// === BUBBLE MAP ===
function generateBubbleMap($items, $w = 640, $h = 480) {
    $map = [];
    $cols = 10;
    $startX = 60; $startY = 80;
    $gapX = 50; $gapY = 40;
    $size = 28;

    foreach ($items as $idx => $item) {
        $row = floor($idx / $cols);
        $col = $idx % $cols;
        $baseX = $startX + $col * $gapX;
        $baseY = $startY + $row * $gapY;

        $map[$item] = [
            'A' => ['x' => $baseX,      'y' => $baseY,      'w' => $size, 'h' => $size],
            'B' => ['x' => $baseX + 38, 'y' => $baseY,      'w' => $size, 'h' => $size],
            'C' => ['x' => $baseX + 76, 'y' => $baseY,      'w' => $size, 'h' => $size],
            'D' => ['x' => $baseX + 114,'y' => $baseY,     'w' => $size, 'h' => $size],
        ];
    }
    return $map;
}

// Flash message
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Item Analyzer – Dashboard</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2"></script>
    <style>
    :root {
        --bs-dark-rgb: 33, 37, 41;
        --primary: #0d6efd;
        --success: #28a745;
        --warning: #ffc107;
        --danger: #dc3545;
        --text-light: #f8f9fa;
        --text-muted: #adb5bd;
        --bg-card: #2d2d2d;
        --bg-sidebar: #1a1a1a;
        --bg-body: #121212;
    }
    body { 
        background: var(--bg-body); 
        color: var(--text-light); 
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
        line-height: 1.6;
    }
    .sidebar { 
        background: var(--bg-sidebar); 
        min-height: 100vh; 
        border-right: 1px solid #333;
    }
    .nav-link { 
        color: #ddd; 
        padding: 0.75rem 1.25rem; 
        border-radius: 0.5rem; 
        margin: 0.25rem 1rem; 
        font-weight: 500;
        transition: all 0.2s ease;
    }
    .nav-link:hover, .nav-link.active { 
        background: #404040; 
        color: white; 
        text-decoration: none;
    }
    .nav-link i { 
        width: 24px; 
        font-size: 1.1rem;
    }
    .card { 
        background: var(--bg-card); 
        border: 1px solid #404040; 
        border-radius: 12px; 
        color: var(--text-light);
    }
    .card-header { 
        background: #333; 
        border-bottom: 1px solid #444; 
        font-weight: 600; 
        color: #fff;
        font-size: 1.1rem;
    }
    .list-group-item { 
        background: #1e1e1e; 
        border-color: #333; 
        color: var(--text-light); 
        padding: 1rem;
    }
    .list-group-item:hover { 
        background: #252525; 
        color: white;
    }
    .btn-primary { 
        background: var(--primary); 
        border: none; 
        font-weight: 500;
    }
    .btn-success { 
        background: var(--success); 
        border: none; 
        font-weight: 500;
    }
    .badge { 
        font-size: 0.85rem; 
        font-weight: 600;
    }
    .text-muted { 
        color: var(--text-muted) !important; 
        font-size: 0.9rem;
    }
    .table-dark th, .table-dark td {
        color: var(--text-light) !important;
    }
    .table-hover tbody tr:hover {
        background-color: #333 !important;
        color: white;
    }
    #video { 
        max-height: 60vh; 
        object-fit: contain; 
        background: #000; 
        border-radius: 12px; 
        border: 2px solid #444;
    }
    .toast-container { 
        position: fixed; 
        top: 1rem; 
        right: 1rem; 
        z-index: 1055; 
    }
    .form-control, .form-select {
        background-color: #2a2a2a;
        border: 1px solid #555;
        color: white;
    }
    .form-control:focus {
        background-color: #333;
        border-color: var(--primary);
        color: white;
        box-shadow: 0 0 0 0.2rem rgba(13, 110, 253, 0.25);
    }
    .form-label {
        color: #ddd;
        font-weight: 500;
    }
    small {
        color: var(--text-muted);
    }
    a {
        color: #0d6efd;
    }
    a:hover {
        color: #0a58ca;
    }
</style>
</head>
<body class="bg-dark text-light">

<div class="container-fluid">
    <div class="row">

        <!-- Sidebar -->
        <nav class="col-md-3 col-lg-2 d-md-block sidebar collapse" id="sidebarMenu">
            <div class="position-sticky pt-4">
                <h4 class="text-center text-danger mb-4">Item Analyzer</h4>
                <ul class="nav flex-column">
                    <li class="nav-item"><a class="nav-link <?= $page === 'home' || !$page ? 'active' : '' ?>" href="?"><i class="bi bi-grid"></i> Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link <?= $page === 'batch' ? 'active' : '' ?>" href="?page=batch"><i class="bi bi-file-zip"></i> Batch Upload</a></li>
                    <li class="nav-item"><a class="nav-link <?= in_array($page, ['live', 'live-scan']) ? 'active' : '' ?>" href="?page=live"><i class="bi bi-camera"></i> Live Scan</a></li>
                    <li class="nav-item"><a class="nav-link" href="?logout=1"><i class="bi bi-box-arrow-right"></i> Logout</a></li>
                </ul>
            </div>
        </nav>

        <!-- Main content -->
        <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 py-4">

            <!-- Toast Messages -->
            <div class="toast-container">
                <?php if ($flash): ?>
                <div class="toast show align-items-center text-bg-<?= strpos($flash, 'failed') || strpos($flash, 'Invalid') ? 'danger' : 'success' ?> border-0" role="alert">
                    <div class="d-flex">
                        <div class="toast-body"><?= htmlspecialchars($flash) ?></div>
                        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- Home Dashboard -->
            <?php if ($page === 'home' || !$page): ?>
            <h2 class="mb-4">Dashboard</h2>

            <?php
            $stmt = $pdo->prepare("SELECT * FROM exams WHERE user_id = ? ORDER BY id DESC");
            $stmt->execute([$userId]);
            $exams = $stmt->fetchAll();
            $totalExams = count($exams);
            $totalStudents = array_sum(array_column($exams, 'students'));
            $totalItems = array_sum(array_column($exams, 'items'));
            $rejectCount = 0;
            foreach ($exams as $e) {
                $stats = json_decode($e['stats'], true);
                $rejectCount += count(array_filter($stats, fn($s) => $s['disc'] == 'R'));
            }
            ?>

            <!-- Stats Cards -->
            <div class="row mb-4 g-3">
                <div class="col-6 col-md-3">
                    <div class="card text-center">
                        <div class="card-body">
                            <h5 class="card-title"><?= $totalExams ?></h5>
                            <p class="text-muted small">Total Exams</p>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card text-center">
                        <div class="card-body">
                            <h5 class="card-title"><?= $totalStudents ?></h5>
                            <p class="text-muted small">Students Scanned</p>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card text-center">
                        <div class="card-body">
                            <h5 class="card-title"><?= $totalItems ?></h5>
                            <p class="text-muted small">Items Analyzed</p>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card text-center">
                        <div class="card-body">
                            <h5 class="card-title text-danger"><?= $rejectCount ?></h5>
                            <p class="text-muted small">Items to Revise</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Difficulty Distribution Chart -->
            <div class="card mb-4">
                <div class="card-header">Item Difficulty Distribution</div>
                <div class="card-body">
                    <canvas id="difficultyChart" height="100"></canvas>
                </div>
            </div>

            <!-- Recent Exams -->
            <div class="card">
                <div class="card-header d-flex justify-content-between">
                    <strong>Recent Analyses</strong>
                    <a href="?page=batch" class="btn btn-sm btn-outline-primary">New Analysis</a>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach (array_slice($exams, 0, 5) as $exam): 
                        $stats = json_decode($exam['stats'], true);
                        $avgP = round(array_sum(array_column($stats, 'p')) / count($stats), 1);
                        $difficulty = $avgP >= 81 ? 'Easy' : ($avgP <= 20 ? 'Very Hard' : ($avgP <= 50 ? 'Hard' : 'Medium'));
                        $color = match($difficulty) {
                            'Easy' => 'success', 'Medium' => 'warning', 'Hard' => 'danger', 'Very Hard' => 'primary'
                        };
                    ?>
                    <a href="?page=report&id=<?= $exam['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                        <div>
                            <span class="badge bg-<?= $color ?> rounded-pill me-2"><?= substr($difficulty, 0, 1) ?></span>
                            <?= htmlspecialchars($exam['title']) ?>
                            <br><small class="text-muted">Avg P%: <?= $avgP ?>%</small>
                        </div>
                        <div class="text-end">
                            <small><?= $exam['students'] ?> students</small><br>
                            <small class="text-success"><?= $exam['items'] ?> items</small>
                        </div>
                    </a>
                    <?php endforeach; ?>
                    <?php if (empty($exams)): ?>
                    <div class="list-group-item text-center text-muted">No analyses yet. <a href="?page=batch">Start one</a></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Batch Upload -->
            <?php if ($page === 'batch'): ?>
            <h2 class="mb-4">Batch Upload</h2>
            <div class="card">
                <div class="card-body">
                    <form action="?page=process-batch" method="POST" enctype="multipart/form-data">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Answer Key (CSV)</label>
                                <input type="file" name="key" accept=".csv" class="form-control" required>
                                <small class="text-muted">Format: Item,Answer (e.g., Q1,A)</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">OMR Sheets</label>
                                <input type="file" name="omr" accept=".zip,.pdf" class="form-control" required>
                                <small class="text-muted">ZIP of images or PDF</small>
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn btn-primary">Analyze</button>
                                <a href="?" class="btn btn-secondary">Back</a>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Live Scan Start -->
            <?php if ($page === 'live'): ?>
            <h2 class="mb-4">Live Scan</h2>
            <div class="card">
                <div class="card-body">
                    <form action="?page=live-start" method="POST" enctype="multipart/form-data">
                        <label class="form-label">Upload Answer Key (CSV)</label>
                        <input type="file" name="key" accept=".csv" class="form-control mb-3" required>
                        <button type="submit" class="btn btn-success w-100">Start Scanning</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Live Scan View -->
            <?php if ($page === 'live-scan'): ?>
            <h2 class="mb-4">Live Scanning – Sheet #<span id="sheetNum"><?= count($_SESSION['omr_responses']) + 1 ?></span></h2>
            <div class="row">
                <div class="col-lg-8">
                    <video id="video" autoplay playsinline class="w-100 rounded shadow"></video>
                    <canvas id="canvas" class="d-none"></canvas>
                    <div id="result" class="mt-3"></div>
                </div>
                <div class="col-lg-4">
                    <div class="card">
                        <div class="card-body text-center">
                            <p><strong>Scanned:</strong> <span id="count">0</span></p>
                            <button id="saveBtn" class="btn btn-success w-100 mb-2 d-none">Save & Next</button>
                            <a href="?page=live-finish" class="btn btn-primary w-100">Finish Analysis</a>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Report View -->
            <?php if ($page === 'report' && $examId):
                $exam = loadExam($pdo, $examId, $userId);
                if (!$exam) { echo "<div class='alert alert-danger'>Exam not found.</div>"; exit; }
                $stats = json_decode($exam['stats'], true);
                $items = array_keys($stats);
                $reject = count(array_filter($stats, fn($s) => $s['disc'] == 'R'));
                $groupSize = round(0.27 * $exam['students']);
                $avgP = round(array_sum(array_column($stats, 'p')) / count($stats), 1);
            ?>
            <h2 class="mb-4">Analysis Report</h2>

            <div class="row g-3 mb-4 text-center text-md-start">
                <div class="col-6 col-md-3"><strong>Students:</strong> <span class="fs-4"><?= $exam['students'] ?></span></div>
                <div class="col-6 col-md-3"><strong>Items:</strong> <span class="fs-4"><?= count($items) ?></span></div>
                <div class="col-6 col-md-3"><strong>27% Group:</strong> <span class="fs-4"><?= $groupSize ?></span></div>
                <div class="col-6 col-md-3"><strong>Revise:</strong> <span class="badge bg-danger fs-5"><?= $reject ?></span></div>
            </div>

            <div class="d-flex gap-2 mb-3">
                <a href="?page=export&id=<?= $examId ?>" class="btn btn-success">
                    <i class="bi bi-file-excel"></i> Export Excel
                </a>
            </div>

            <div class="card mb-4">
                <div class="card-body">
                    <canvas id="chart"></canvas>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-dark table-striped table-hover">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>P%</th>
                            <th>Level</th>
                            <th>D</th>
                            <th>Quality</th>
                            <th>Correct</th>
                            <th>Wrong</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($stats as $i => $s): ?>
                        <tr class="<?= $s['disc']=='R'?'table-danger':'' ?>">
                            <td><strong><?= $i ?></strong></td>
                            <td><?= $s['p'] ?>%</td>
                            <td><span class="badge bg-<?= $s['level']=='VE'?'success':($s['level']=='MD'?'warning':'danger') ?>"><?= $s['level'] ?></span></td>
                            <td><?= $s['d'] ?></td>
                            <td><span class="badge bg-<?= $s['disc']=='VG'?'success':($s['disc']=='R'?'danger':'warning') ?>"><?= $s['disc'] ?></span></td>
                            <td><?= $s['correct'] ?></td>
                            <td><?= $s['wrong'] ?></td>
                            <td><strong class="<?= $s['disc']=='R'?'text-danger':'' ?>"><?= $s['disc']=='R'?'REVISE':($s['disc']=='NI'?'REVIEW':'KEEP') ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

        </main>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Auto-hide toast
    document.querySelectorAll('.toast').forEach(t => new bootstrap.Toast(t, {delay: 4000}).show());

    // Dashboard Chart
    <?php if ($page === 'home' || !$page):
        $levels = ['VD' => 0, 'MD' => 0, 'VE' => 0];
        foreach ($exams as $e) {
            $stats = json_decode($e['stats'], true);
            foreach ($stats as $s) {
                $levels[$s['level']]++;
            }
        }
        $total = array_sum($levels);
    ?>
    new Chart(document.getElementById('difficultyChart'), {
        type: 'bar',
        data: {
            labels: ['Very Difficult', 'Moderate', 'Very Easy'],
            datasets: [{
                label: 'Items',
                data: [<?= $levels['VD'] ?>, <?= $levels['MD'] ?>, <?= $levels['VE'] ?>],
                backgroundColor: ['#dc3545', '#ffc107', '#28a745']
            }]
        },
        options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });
    <?php endif; ?>

    // Report Chart
    <?php if ($page === 'report' && $examId): ?>
    new Chart(document.getElementById('chart'), {
        type: 'bar',
        data: { 
            labels: <?= json_encode($items) ?>, 
            datasets: [{ 
                label: 'P% (Difficulty)', 
                data: <?= json_encode(array_column($stats, 'p')) ?>, 
                backgroundColor: 'rgba(13, 110, 253, 0.7)',
                borderRadius: 4
            }] 
        },
        options: { 
            responsive: true,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, max: 100, title: { display: true, text: 'P% (Lower = Harder)' } } }
        }
    });
    <?php endif; ?>

    // Live Scan
    <?php if ($page === 'live-scan'): ?>
    const video = document.getElementById('video');
    const canvas = document.getElementById('canvas');
    const ctx = canvas.getContext('2d');
    const result = document.getElementById('result');
    const saveBtn = document.getElementById('saveBtn');
    const countSpan = document.getElementById('count');
    const sheetNum = document.getElementById('sheetNum');
    const positions = <?= json_encode(generateBubbleMap($_SESSION['omr_items'])) ?>;

    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
        .then(stream => video.srcObject = stream)
        .catch(() => result.innerHTML = '<div class="alert alert-danger">Camera access denied.</div>');

    setInterval(scan, 700);

    function scan() {
        if (video.readyState === video.HAVE_ENOUGH_DATA) {
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            ctx.drawImage(video, 0, 0);
            const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
            const answers = detectBubbles(imgData);
            if (Object.keys(answers).length > 3 && saveBtn.classList.contains('d-none')) {
                showResult(answers);
            }
        }
    }

    function detectBubbles(imgData) {
        const answers = {};
        Object.keys(positions).forEach(item => {
            let maxDark = 0; let best = null;
            ['A','B','C','D'].forEach(opt => {
                const r = positions[item][opt];
                let dark = 0;
                for (let y = r.y; y < r.y + r.h; y++) {
                    for (let x = r.x; x < r.x + r.w; x++) {
                        if (x >= imgData.width || y >= imgData.height) continue;
                        const i = (y * imgData.width + x) * 4;
                        const gray = 0.3*imgData.data[i] + 0.59*imgData.data[i+1] + 0.11*imgData.data[i+2];
                        if (gray < 100) dark++;
                    }
                }
                if (dark > maxDark) { maxDark = dark; best = opt; }
            });
            if (maxDark > 180) answers[item] = best;
        });
        return answers;
    }

    function showResult(answers) {
        let html = '<div class="table-responsive"><table class="table table-sm table-dark"><thead><tr><th>Item</th><th>Answer</th></tr></thead><tbody>';
        Object.keys(answers).forEach(i => html += `<tr><td><strong>${i}</strong></td><td>${answers[i]}</td></tr>`);
        html += '</tbody></table></div>';
        result.innerHTML = html;
        saveBtn.classList.remove('d-none');
        saveBtn.onclick = () => {
            fetch('?page=live-save', {
                method: 'POST',
                body: JSON.stringify(answers),
                headers: { 'Content-Type': 'application/json' }
            }).then(r => r.json()).then(d => {
                countSpan.textContent = d.count;
                sheetNum.textContent = d.count + 1;
                result.innerHTML = '<div class="alert alert-success">Saved!</div>';
                saveBtn.classList.add('d-none');
            });
        };
    }
    <?php endif; ?>
</script>
</body>
</html>