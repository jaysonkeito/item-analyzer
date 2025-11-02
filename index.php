<?php
session_start();
require 'db.php';

// Redirect if already logged in
if (isset($_SESSION['user'])) {
    header('Location: item-analyzer.php');
    exit;
}

$action = $_GET['action'] ?? 'login';
$errors = [];

// ----------------------------------------------------------
//  FORM HANDLING
// ----------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $name     = trim($_POST['name'] ?? '');

    // ---------- REGISTER ----------
    if ($action === 'register') {
        if (empty($name))     $errors[] = "Name is required.";
        if (empty($email))    $errors[] = "Email is required.";
        if (empty($password)) $errors[] = "Password is required.";
        if (strlen($password) < 6) $errors[] = "Password must be at least 6 characters.";

        if (empty($errors)) {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                $errors[] = "Email already exists.";
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (name,email,password) VALUES (?,?,?)");
                $stmt->execute([$name, $email, $hash]);
                echo "<script>alert('Registered! Please login.');window.location='index.php';</script>";
                exit;
            }
        }
    }

    // ---------- LOGIN ----------
    if ($action === 'login') {
        if (empty($email))    $errors[] = "Email is required.";
        if (empty($password)) $errors[] = "Password is required.";

        if (empty($errors)) {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['user'] = [
                    'id'    => $user['id'],
                    'name'  => $user['name'],
                    'email' => $user['email']
                ];
                header('Location: item-analyzer.php');
                exit;
            } else {
                $errors[] = "Invalid email or password.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Item Analyzer – <?= ucfirst($action) ?></title>

    <!-- Bootstrap 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        :root {
            --primary: #0d6efd;
            --bg-body: #121212;
            --bg-card: #2d2d2d;
            --bg-input: #2a2a2a;
            --border: #404040;
            --text-light: #f8f9fa;
            --text-muted: #adb5bd;
        }

        body {
            background: var(--bg-body);
            color: var(--text-light);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        /* ---------- CONTAINER & PANEL ---------- */
        .auth-wrapper {
            position: relative;
            width: 100%;
            max-width: 900px;
            height: 520px;
            background: var(--bg-card);
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 10px 30px rgba(0,0,0,.3);
            border: 1px solid var(--border);
        }

        .form-panel {
            position: absolute;
            top: 0;
            width: 60%;
            height: 100%;
            padding: 3rem 2.5rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
            transition: transform .6s ease-in-out, opacity .6s ease-in-out;
        }

        .sign-in-panel { left: 0; }
        .sign-up-panel { right: 0; transform: translateX(100%); opacity: 0; }

        .auth-wrapper.right-panel-active .sign-in-panel {
            transform: translateX(-100%);
            opacity: 0;
        }
        .auth-wrapper.right-panel-active .sign-up-panel {
            transform: translateX(0);
            opacity: 1;
            z-index: 5;
        }

        .overlay-panel {
            position: absolute;
            top: 0;
            right: 0;
            width: 40%;
            height: 100%;
            background: linear-gradient(135deg, var(--primary), #0056b3);
            color: #fff;
            padding: 3rem 2rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
            text-align: center;
            transition: transform .6s ease-in-out;
        }
        .auth-wrapper.right-panel-active .overlay-panel { transform: translateX(-150%); }

        /* ---------- FORM STYLES ---------- */
        .form-panel h1 {
            font-size: 1.75rem;
            font-weight: 600;
            margin-bottom: 1.5rem;
            text-align: center;
        }

        .form-control {
            background: var(--bg-input);
            border: 1px solid #555;
            color: var(--text-light);
            border-radius: 8px;
            padding: .75rem 1rem;
        }
        .form-control::placeholder { color: #888; }
        .form-control:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 .2rem rgba(13,110,253,.25);
            background: #333;
        }

        .input-group { position: relative; }
        .toggle-password {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--text-muted);
            font-size: 1.1rem;
            cursor: pointer;
        }
        .toggle-password:hover { color: #fff; }

        .btn-primary {
            background: var(--primary);
            border: none;
            border-radius: 8px;
            padding: .75rem;
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: .5px;
        }
        .btn-primary:hover { background: #0a58ca; }

        .error-alert {
            background: rgba(220,53,69,.2);
            color: #f8d7da;
            border: 1px solid #dc3545;
            border-radius: 8px;
            padding: .75rem 1rem;
            margin-bottom: 1rem;
            font-size: .9rem;
        }
        .error-alert ul { margin:0; padding-left:1.2rem; }

        .toggle-link {
            color: var(--primary);
            font-size: .9rem;
            margin-top: 1rem;
            text-decoration: none;
        }
        .toggle-link:hover { color: #0a58ca; text-decoration: underline; }

        .overlay-btn {
            background: transparent;
            border: 2px solid #fff;
            color: #fff;
            padding: .75rem 1.5rem;
            border-radius: 8px;
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: .5px;
            margin-top: 1.5rem;
            transition: .3s;
        }
        .overlay-btn:hover {
            background: #fff;
            color: var(--primary);
        }

        /* ---------- MOBILE ---------- */
        @media (max-width: 768px) {
            .auth-wrapper { height: auto; min-height: 500px; }
            .form-panel, .overlay-panel { width: 100%; }
            .form-panel { position: static; transform: none !important; opacity: 1 !important; }
            .sign-up-panel { display: none; }
            .sign-up-panel.active { display: flex; }
            .overlay-panel { display: none; }
        }
    </style>
</head>
<body class="bg-dark">

<div class="auth-wrapper <?= $action==='register'?'right-panel-active':'' ?>" id="authWrapper">

    <!-- ======================  SIGN-IN  ====================== -->
    <div class="form-panel sign-in-panel">
        <form action="index.php?action=login" method="POST">
            <h1>Sign In</h1>

            <?php if (!empty($errors)): ?>
                <div class="error-alert">
                    <ul><?php foreach($errors as $e): ?><li><?=htmlspecialchars($e)?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>

            <div class="mb-3">
                <label class="form-label">Email</label>
                <input type="email" name="email" class="form-control" placeholder="you@example.com"
                       value="<?=htmlspecialchars($email??'')?>" required autofocus>
            </div>

            <div class="mb-3">
                <label class="form-label">Password</label>
                <div class="input-group">
                    <input type="password" name="password" id="loginPass" class="form-control" placeholder="••••••••" required>
                    <button type="button" class="toggle-password" id="toggleLoginPass"><i class="bi bi-eye-slash"></i></button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100">Login</button>

            <a href="index.php?action=register" class="toggle-link d-block text-center mt-3">
                Don't have an account? <strong>Register</strong>
            </a>
        </form>
    </div>

    <!-- ======================  SIGN-UP  ====================== -->
    <div class="form-panel sign-up-panel">
        <form action="index.php?action=register" method="POST">
            <h1>Create Account</h1>

            <?php if (!empty($errors)): ?>
                <div class="error-alert">
                    <ul><?php foreach($errors as $e): ?><li><?=htmlspecialchars($e)?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>

            <div class="mb-3">
                <label class="form-label">Full Name</label>
                <input type="text" name="name" class="form-control" placeholder="John Doe"
                       value="<?=htmlspecialchars($name??'')?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label">Email</label>
                <input type="email" name="email" class="form-control" placeholder="you@example.com"
                       value="<?=htmlspecialchars($email??'')?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label">Password</label>
                <div class="input-group">
                    <input type="password" name="password" id="regPass" class="form-control" placeholder="••••••••" required>
                    <button type="button" class="toggle-password" id="toggleRegPass"><i class="bi bi-eye-slash"></i></button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100">Register</button>

            <a href="index.php" class="toggle-link d-block text-center mt-3">
                Already have an account? <strong>Sign In</strong>
            </a>
        </form>
    </div>

    <!-- ======================  OVERLAY  ====================== -->
    <div class="overlay-panel">
        <h1>Welcome to Item Analyzer</h1>
        <p id="overlayText">
            <?= $action==='login' ?
                'Login to access your OMR analysis dashboard' :
                'Register to start scanning and analyzing exams' ?>
        </p>
        <button class="overlay-btn" id="overlayToggle">
            <?= $action==='login' ? 'Sign Up' : 'Sign In' ?>
        </button>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const wrapper   = document.getElementById('authWrapper');
    const overlayBtn = document.getElementById('overlayToggle');
    const overlayTxt = document.getElementById('overlayText');

    function togglePanel() {
        wrapper.classList.toggle('right-panel-active');

        const isRegister = wrapper.classList.contains('right-panel-active');
        overlayTxt.textContent = isRegister ?
            'Login to access your OMR analysis dashboard' :
            'Register to start scanning and analyzing exams';
        overlayBtn.textContent = isRegister ? 'Sign In' : 'Sign Up';
    }

    // Desktop overlay button
    overlayBtn?.addEventListener('click', togglePanel);

    // Mobile toggle links
    document.querySelectorAll('.toggle-link').forEach(link => {
        link.addEventListener('click', e => {
            e.preventDefault();
            togglePanel();
        });
    });

    // Password eye toggle
    function setupEye(btnId, inputId) {
        const btn   = document.getElementById(btnId);
        const input = document.getElementById(inputId);
        if (!btn || !input) return;

        btn.addEventListener('click', () => {
            const type = input.type === 'password' ? 'text' : 'password';
            input.type = type;
            btn.querySelector('i').classList.toggle('bi-eye');
            btn.querySelector('i').classList.toggle('bi-eye-slash');
        });

        input.addEventListener('input', () => {
            btn.style.display = input.value ? 'block' : 'none';
        });
    }
    setupEye('toggleLoginPass', 'loginPass');
    setupEye('toggleRegPass', 'regPass');
</script>
</body>
</html>