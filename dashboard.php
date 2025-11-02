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

// === ITEM ANALYSIS (CORE) - IMPROVED ===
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
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <title>Item Analyzer</title>
    <link rel="icon" type="image/png" href="resources/NorsuSmartMapLogo.png">
    <link rel="stylesheet" href="https://unpkg.com/leaflet/dist/leaflet.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.css">
    <style>
        :root {
            --primary-color: #0078D4;
            --secondary-color: #005BA1;
            --accent-color: #E6F0FA;
            --text-color: #212529;
            --light-bg: #F8FAFC;
        }
        body, html {
            margin: 0; padding: 0; height: 100%; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background-color: var(--light-bg); color: var(--text-color); overflow-x: hidden;
        }
        header {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            color: white; padding: 0.5rem 1rem; box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            display: flex; justify-content: space-between; align-items: center; position: fixed; top: 0; width: 100%; z-index: 2000;
        }
        .header-left { display: flex; align-items: center; gap: 0.5rem; }
        .header-left img { height: 40px; border-radius: 8px; }
        .hamburger { display: flex; flex-direction: column; cursor: pointer; padding: 0; background: none; border: none; }
        .hamburger span { width: 25px; height: 3px; background: white; margin: 3px 0; transition: all 0.3s ease; border-radius: 2px; }
        .hamburger.active span:nth-child(1) { transform: rotate(45deg) translate(5px, 5px); }
        .hamburger.active span:nth-child(2) { opacity: 0; }
        .hamburger.active span:nth-child(3) { transform: rotate(-45deg) translate(7px, -6px); }
        .header-right { position: relative; }
        .profile-icon { background: none; border: none; color: white; font-size: 1.8rem; cursor: pointer; padding: 0.5rem; }
        .profile-modal {
            position: absolute; top: 113%; right: 0; background: white; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            padding: 1rem; z-index: 2000; width: 350px; display: none; color: var(--text-color);
        }
        .profile-modal.show { display: block; animation: slideDown 0.3s ease; }
        .profile-modal .profile-content { display: flex; align-items: center; gap: 1rem; }
        .profile-modal .profile-content i { font-size: 2rem; color: var(--primary-color); }
        .profile-modal hr { margin: 0.5rem 0; border-color: #e0e0e0; }
        .profile-modal .btn { display: flex; align-items: center; justify-content: center; width: 100%; text-align: center; margin: 0.2rem 0; border-radius: 8px; }
        .profile-modal .button-content { display: flex; align-items: center; justify-content: center; gap: 8px; }
        .profile-modal .button-content i { font-size: 1.2rem; }
        .sidebar {
            position: fixed; top: 60px; margin-top: 12px; left: -250px; width: 250px; height: calc(100% - 60px);
            background: white; box-shadow: 2px 0 5px rgba(0,0,0,0.1); transition: left 0.3s ease; z-index: 1500;
        }
        .sidebar.open { left: 0; }
        .sidebar .nav-link {
            display: flex; align-items: center; padding: 1rem; color: var(--text-color); text-decoration: none;
            transition: all 0.3s ease; font-size: 1rem; font-weight: 500;
        }
        .sidebar .nav-link i { margin-right: 0.75rem; font-size: 1.2rem; }
        .sidebar .nav-link:hover, .sidebar .nav-link.active { background: var(--accent-color); color: var(--primary-color); }
        .main-content { margin-left: 0; padding-top: 60px; transition: margin-left 0.3s ease; }
        .main-content.shifted { margin-left: 250px; }
        .view-section { display: none; padding: 1rem; padding-bottom: 80px; transition: opacity 0.3s ease; }
        .view-section.active { display: block; opacity: 1; }
        .card { border: none; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); transition: transform 0.3s ease; }
        .card:hover { transform: translateY(-3px); }
        .form-control { border-radius: 8px; border: 1px solid var(--primary-color); padding: 0.75rem; }
        .form-control:focus { border-color: var(--secondary-color); box-shadow: 0 0 0 0.2rem rgba(0,120,212,0.25); }
        .btn-primary { background-color: var(--primary-color); border-color: var(--primary-color); border-radius: 8px; padding: 0.75rem 1.5rem; font-weight: 500; }
        .btn-primary:hover { background-color: var(--secondary-color); border-color: var(--secondary-color); }
        .btn-secondary { background-color: #6c757d; border-color: #6c757d; border-radius: 8px; padding: 0.75rem; font-weight: 500; }
        .btn-secondary:hover { background-color: #5a6268; border-color: #5a6268; }
        .btn-info { background-color: #17a2b8; border-color: #17a2b8; }
        .btn-success { background-color: #28a745; border-color: #28a745; }
        .toast { position: fixed; top: 20px; right: 20px; min-width: 300px; z-index: 1055; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15); background-color: var(--primary-color); color: white; }
        #video { width: 100%; max-height: 60vh; object-fit: contain; border-radius: 12px; background: #000; }
        .badge { font-size: 0.9rem; }
        .table th { background: var(--primary-color); color: white; }
        @media (max-width: 768px) {
            .sidebar { width: 200px; left: -200px; }
            .sidebar.open { left: 0; }
            .main-content { margin-left: 0 !important; }
            .header-left img { height: 30px; }
            .profile-modal { width: 270px; }
            #video { max-height: 50vh; }
        }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body>
<header>
    <div class="header-left">
        <button class="hamburger" id="hamburger" aria-label="Toggle sidebar">
            <span></span><span></span><span></span>
        </button>
        <h1>Item Analyzer</h1>
        <img src="resources/NorsuSmartMapLogo.png" alt="Logo">
    </div>
    <div class="header-right">
        <button class="profile-icon"><i class="fas fa-user-circle"></i></button>
        <div class="profile-modal">
            <div class="profile-content">
                <div>
                    <p><strong>Name:</strong> <?= htmlspecialchars($_SESSION['user']['name']) ?></p>
                    <p><strong>Email:</strong> <?= htmlspecialchars($_SESSION['user']['email'] ?? 'N/A') ?></p>
                </div>
            </div>
            <hr>
            <a href="?logout=1" class="btn btn-danger">
                <span class="button-content"><i class="fas fa-sign-out-alt"></i> Log Out</span>
            </a>
        </div>
    </div>
</header>

<div class="sidebar">
    <a href="#" class="nav-link active" onclick="showView('homeView')"><i class="fas fa-home"></i> Home</a>
    <a href="#" class="nav-link" onclick="showView('batchView')"><i class="fas fa-file-upload"></i> Batch Upload</a>
    <a href="#" class="nav-link" onclick="showView('liveView')"><i class="fas fa-camera"></i> Live Scan</a>
</div>

<div class="main-content">
    <?php if ($flash): ?>
        <div class="toast show" id="toastMessage"><div class="toast-body text-center"><?= htmlspecialchars($flash) ?></div></div>
    <?php endif; ?>

    <!-- Home View -->
    <div id="homeView" class="view-section container mt-4 active">
        <div class="text-center mb-5">
            <h3 class="text-primary fw-bold">Item Analyzer</h3>
            <p class="text-muted">Analyze OMR sheets with AI-powered bubble detection</p>
        </div>

        <div class="row g-4">
            <div class="col-md-6">
                <div class="card h-100 shadow-sm border-0 text-center p-4">
                    <i class="fas fa-file-zip fa-3x text-info mb-3"></i>
                    <h5>Batch Upload</h5>
                    <p class="text-muted small">ZIP or PDF of scanned sheets</p>
                    <a href="?page=batch" class="btn btn-info w-100">Start Batch</a>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 shadow-sm border-0 text-center p-4">
                    <i class="fas fa-camera fa-3x text-success mb-3"></i>
                    <h5>Live Scan</h5>
                    <p class="text-muted small">Scan sheets one by one</p>
                    <a href="?page=live" class="btn btn-success w-100">Start Camera</a>
                </div>
            </div>
        </div>

        <div class="mt-5">
            <h5>Recent Analyses</h5>
            <?php
            $stmt = $pdo->prepare("SELECT id, title, students, items, created_at FROM exams WHERE user_id = ? ORDER BY id DESC LIMIT 5");
            $stmt->execute([$userId]);
            $recents = $stmt->fetchAll();
            if ($recents): ?>
                <div class="list-group">
                    <?php foreach ($recents as $r): ?>
                        <a href="?page=report&id=<?= $r['id'] ?>" class="list-group-item list-group-item-action">
                            <div class="d-flex w-100 justify-content-between">
                                <h6 class="mb-1"><?= htmlspecialchars($r['title']) ?></h6>
                                <small><?= date('M j', strtotime($r['created_at'])) ?></small>
                            </div>
                            <p class="mb-1 text-muted"><?= $r['students'] ?> students • <?= $r['items'] ?> items</p>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="text-muted text-center">No analyses yet.</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Batch View -->
    <div id="batchView" class="view-section container mt-4">
        <h3 class="text-primary mb-4">Batch Item Analysis</h3>
        <form action="?page=process-batch" method="POST" enctype="multipart/form-data" class="card p-4 shadow-sm">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Answer Key (CSV)</label>
                    <input type="file" name="key" accept=".csv" class="form-control" required>
                    <small class="text-muted">Format: Item,Correct → I1,A</small>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Scanned Sheets</label>
                    <input type="file" name="omr" accept=".zip,.pdf" class="form-control" required>
                    <small class="text-muted">ZIP of images or PDF</small>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-info btn-lg">Analyze Items</button>
                    <a href="?" class="btn btn-secondary btn-lg ms-2">Back</a>
                </div>
            </div>
        </form>
    </div>

    <!-- Live View -->
    <div id="liveView" class="view-section container mt-4">
        <h3 class="text-primary mb-4">Live Item Analysis</h3>
        <form action="?page=live-start" method="POST" enctype="multipart/form-data" class="card p-4 shadow-sm">
            <label class="form-label">Upload Answer Key (CSV)</label>
            <input type="file" name="key" accept=".csv" class="form-control mb-3" required>
            <button type="submit" class="btn btn-success btn-lg w-100">Start Live Analysis</button>
        </form>
    </div>

    <!-- Live Scan View -->
    <?php if ($page === 'live-scan'): ?>
    <div id="liveScanView" class="view-section container mt-4 active">
        <div class="row g-3">
            <div class="col-lg-8">
                <h4 class="text-center">Sheet #<span id="sheetNum"><?= count($_SESSION['omr_responses']) + 1 ?></span></h4>
                <video id="video" autoplay playsinline class="img-fluid rounded shadow"></video>
                <canvas id="canvas" class="d-none"></canvas>
                <div id="result" class="mt-3"></div>
            </div>
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-body">
                        <p><strong>Scanned:</strong> <span id="count">0</span></p>
                        <button id="saveBtn" class="btn btn-success w-100 mb-2 d-none">Save & Next</button>
                        <a href="?page=live-finish" class="btn btn-primary w-100">Finish Analysis</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Report View -->
    <?php if ($page === 'report' && $examId):
        $exam = loadExam($pdo, $examId, $userId);
        if (!$exam) { echo "<div class='alert alert-danger'>Not found.</div>"; exit; }
        $stats = json_decode($exam['stats'], true);
        $items = array_keys($stats);
        $reject = count(array_filter($stats, fn($s) => $s['disc'] == 'R'));
        $groupSize = round(0.27 * $exam['students']);
        $avgP = round(array_sum(array_column($stats, 'p')) / count($stats), 1);
    ?>
    <div id="reportView" class="view-section container mt-4 active">
        <h3 class="text-primary mb-4">Item Analysis Report</h3>

        <div class="row g-3 mb-4 text-center text-md-start">
            <div class="col-6 col-md-3"><strong>Students:</strong> <span class="fs-4"><?= $exam['students'] ?></span></div>
            <div class="col-6 col-md-3"><strong>Items:</strong> <span class="fs-4"><?= count($items) ?></span></div>
            <div class="col-6 col-md-3"><strong>27% Group:</strong> <span class="fs-4"><?= $groupSize ?></span></div>
            <div class="col-6 col-md-3"><strong>Reject:</strong> <span class="badge bg-danger fs-5"><?= $reject ?></span></div>
        </div>

        <div class="d-flex gap-2 mb-3">
            <a href="?page=export&id=<?= $examId ?>" class="btn btn-success">
                <i class="fas fa-file-excel"></i> Export Excel
            </a>
        </div>

        <div class="card mb-4 shadow-sm">
            <div class="card-body">
                <canvas id="chart"></canvas>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-bordered table-hover">
                <thead class="table-dark">
                    <tr>
                        <th>Item</th>
                        <th>P% (Diff.)</th>
                        <th>Level</th>
                        <th>D (Disc.)</th>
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

        <div class="card mt-4">
            <div class="card-header">Interpretation</div>
            <div class="card-body">
                <table class="table table-sm">
                    <tr><th>P%</th><td>0–20% VD</td><td>21–80% MD</td><td>81–100% VE</td></tr>
                    <tr><th>D</th><td>≥0.40 VG</td><td>0.30–0.39 G</td><td>0.20–0.29 NI</td><td><0.20 R</td></tr>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    const hamburger = document.getElementById('hamburger');
    const sidebar = document.querySelector('.sidebar');
    const mainContent = document.querySelector('.main-content');
    const profileIcon = document.querySelector('.profile-icon');
    const profileModal = document.querySelector('.profile-modal');

    hamburger.addEventListener('click', () => {
        hamburger.classList.toggle('active');
        sidebar.classList.toggle('open');
        if (window.innerWidth > 768) mainContent.classList.toggle('shifted');
    });

    profileIcon.addEventListener('click', () => {
        profileModal.classList.toggle('show');
    });

    document.addEventListener('click', (e) => {
        if (!sidebar.contains(e.target) && !hamburger.contains(e.target) && window.innerWidth <= 768) {
            sidebar.classList.remove('open');
            hamburger.classList.remove('active');
        }
        if (!profileModal.contains(e.target) && !profileIcon.contains(e.target)) {
            profileModal.classList.remove('show');
        }
    });

    const toast = document.getElementById('toastMessage');
    if (toast) setTimeout(() => toast.classList.remove('show'), 3000);

    function showView(viewId) {
        document.querySelectorAll('.view-section').forEach(s => s.classList.remove('active'));
        document.getElementById(viewId).classList.add('active');
        document.querySelectorAll('.sidebar .nav-link').forEach(l => l.classList.remove('active'));
        document.querySelector(`.sidebar .nav-link[onclick*="${viewId}"]`).classList.add('active');
        if (window.innerWidth <= 768) { sidebar.classList.remove('open'); hamburger.classList.remove('active'); }
    }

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
        let html = '<div class="table-responsive"><table class="table table-sm"><thead class="table-light"><tr><th>Item</th><th>Answer</th></tr></thead><tbody>';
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

    <?php if ($page === 'report' && $examId): ?>
    new Chart(document.getElementById('chart'), {
        type: 'bar',
        data: { 
            labels: <?= json_encode($items) ?>, 
            datasets: [{ 
                label: 'Difficulty % (P%)', 
                data: <?= json_encode(array_column($stats, 'p')) ?>, 
                backgroundColor: 'rgba(0, 120, 212, 0.7)',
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
</script>
</body>
</html>