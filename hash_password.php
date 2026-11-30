
<?php
$hash = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';

    if ($password !== '') {
        $hash = password_hash($password, PASSWORD_DEFAULT);
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Generator Hash Password</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f4eeee;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            margin: 0;
        }

        .container {
            background: white;
            width: 400px;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 5px 20px #0002;
        }

        h2 {
            color: #681b2b;
            text-align: center;
        }

        input, button, textarea {
            width: 100%;
            padding: 12px;
            margin-top: 12px;
            box-sizing: border-box;
            border-radius: 6px;
        }

        input, textarea {
            border: 1px solid #ccc;
        }

        button {
            background: #681b2b;
            color: white;
            border: none;
            cursor: pointer;
        }

        textarea {
            height: 100px;
            resize: vertical;
        }

        .result {
            margin-top: 20px;
            color: #333;
        }
    </style>
</head>
<body>

<div class="container">
    <h2>Generator Hash Password</h2>

    <form method="POST">
        <input
            type="password"
            name="password"
            placeholder="Masukkan password"
            required
        >

        <button type="submit">Buat Hash</button>
    </form>

    <?php if ($hash !== ''): ?>
        <div class="result">
            <strong>Kode Hash:</strong>
            <textarea id="hash" readonly><?= htmlspecialchars($hash) ?></textarea>

            <button type="button" onclick="salinHash()">
                Salin Hash
            </button>
        </div>
    <?php endif; ?>
</div>

<script>
function salinHash() {
    const hash = document.getElementById('hash');
    hash.select();
    navigator.clipboard.writeText(hash.value);
    alert('Hash berhasil disalin!');
}
</script>

</body>
</html>
