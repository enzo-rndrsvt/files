<?php
declare(strict_types=1);
require __DIR__ . '/../lib.php';

$storageDir = config('storage');
$baseUrl    = config('base_url');
$maxList    = 500;

function redirect_to(string $qs = ''): never {
  header('Location: ' . strtok($_SERVER['REQUEST_URI'] ?? '/', '?') . ($qs ? '?' . $qs : ''), true, 303);
  exit;
}
function flash(string $type, string $msg): void { $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg]; }
// Envoi de plusieurs fichiers : chaque fichier terminé s'ajoute au message du précédent au lieu d'en créer un.
function flash_add(string $prefix, string $item): void {
  $last = array_key_last($_SESSION['flash'] ?? []);
  if ($last !== null && str_starts_with($_SESSION['flash'][$last]['msg'], $prefix)) $_SESSION['flash'][$last]['msg'] .= "\n$item";
  else flash('ok', $prefix . $item);
}

// Morceaux de 50 Mo max (Cloudflare gratuit refuse plus de 100 Mo par requête), sous les limites PHP.
$postMax   = ini_parse_quantity(ini_get('post_max_size'));
$chunkSize = min(50 << 20, ini_parse_quantity(ini_get('upload_max_filesize')), $postMax > 0 ? $postMax - (64 << 10) : PHP_INT_MAX);

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('X-Frame-Options: DENY');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

// PHP vide $_POST et $_FILES quand post_max_size est dépassé : sans ce test, on afficherait « CSRF ».
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
  if (!empty($_SESSION['logged_in'])) flash('err', 'Envoi trop gros (max ' . ini_get('post_max_size') . ' par envoi).');
  redirect_to($_SERVER['QUERY_STRING'] ?? '');
}

// ── Auth ─────────────────────────────────────────────────────────────────────
$loginErr = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout') {
  if (hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    $_SESSION = [];
    session_destroy();
  }
  redirect_to();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
  $username = trim((string)($_POST['username'] ?? ''));
  $password = (string)($_POST['password'] ?? '');
  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    $loginErr = "Session expirée, réessaie.";
  } elseif (!$pdo = db()) {
    $loginErr = "Base de données inaccessible.";
  } else {
    $stmt = $pdo->prepare("SELECT pass_hash FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    if ($row && password_verify($password, $row['pass_hash'])) {
      session_regenerate_id(true);
      $_SESSION['logged_in'] = true;
      $_SESSION['username']  = $username;
      redirect_to();
    }
    sleep(1); // freine le brute-force
    $loginErr = "Identifiants incorrects.";
  }
}

if (empty($_SESSION['logged_in'])) {
  $errHtml = $loginErr
    ? '<div class="alert err" style="margin-bottom:16px"><div>⚠️</div><div>' . h($loginErr) . '</div></div>'
    : '';
  ?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <title>File Panel – Connexion</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/admin/app.css">
  <style>
    .login-wrap{display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
    .login-box{width:100%;max-width:360px;background:var(--surface);border:1px solid var(--border);border-radius:var(--r);padding:28px 24px}
    .login-box h2{font-size:16px;font-weight:600;margin:0 0 20px;letter-spacing:-.01em}
    .field{display:flex;flex-direction:column;gap:6px;margin-bottom:14px}
    .field label{font-size:12px;color:var(--muted)}
    .field input{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:9px 12px;border-radius:var(--r);font-family:var(--font);font-size:13px;outline:none;width:100%;transition:border-color .15s}
    .field input:focus{border-color:#444}
    .login-box .btn.primary{width:100%;margin-top:8px}
  </style>
</head>
<body>
<div class="login-wrap">
  <div class="login-box">
    <h2>File Panel</h2>
    <?php echo $errHtml; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="login">
      <div class="field">
        <label for="un">Identifiant</label>
        <input type="text" id="un" name="username" required autocomplete="username" autofocus>
      </div>
      <div class="field">
        <label for="pw">Mot de passe</label>
        <input type="password" id="pw" name="password" required autocomplete="current-password">
      </div>
      <button class="btn primary" type="submit">Se connecter</button>
    </form>
  </div>
</div>
</body>
</html>
  <?php
  exit;
}

$currentUser = $_SESSION['username'] ?? '';

// ── AJAX GET : liste des fichiers d'un dossier (JSON) ───────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'folder_files') {
  header('Content-Type: application/json; charset=utf-8');
  $slug = slug_safe((string)($_GET['slug'] ?? ''));
  $pdo  = db();
  if (!$pdo || $slug === '') { echo json_encode(['ok' => false]); exit; }
  $stmt = $pdo->prepare("SELECT id, slug, name FROM folders WHERE slug = ? LIMIT 1");
  $stmt->execute([$slug]);
  $folder = $stmt->fetch();
  if (!$folder) { echo json_encode(['ok' => false, 'error' => 'not_found']); exit; }
  $fstmt = $pdo->prepare("SELECT id, stored_name, orig_name, size, mime, DATE_FORMAT(uploaded_at,'%d/%m/%Y %H:%i') AS uploaded_fmt FROM folder_files WHERE folder_id = ? ORDER BY uploaded_at DESC");
  $fstmt->execute([$folder['id']]);
  echo json_encode(['ok' => true, 'folder' => $folder, 'files' => $fstmt->fetchAll()]);
  exit;
}

// ── AJAX : save label (JSON, pas de redirect) ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'label') {
  header('Content-Type: application/json; charset=utf-8');
  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'error' => 'csrf']); exit; }
  $filename = basename((string)($_POST['name'] ?? ''));
  $label    = mb_substr(trim((string)($_POST['label'] ?? '')), 0, 255);
  $pdo      = db();
  if (!$pdo || $filename === '' || $filename === '..') { echo json_encode(['ok' => false, 'error' => 'db_unavailable']); exit; }
  if (!is_file($storageDir . '/' . $filename)) { echo json_encode(['ok' => false, 'error' => 'not_found']); exit; }
  $pdo->prepare("INSERT INTO file_labels (filename, label) VALUES (?, ?) ON DUPLICATE KEY UPDATE label = VALUES(label)")
      ->execute([$filename, $label]);
  echo json_encode(['ok' => true]);
  exit;
}

// ── AJAX : envoi par morceaux (JSON) ────────────────────────────────────────
// Le navigateur découpe chaque fichier en morceaux de $chunkSize octets et en envoie plusieurs à la fois.
// Chaque morceau est écrit à sa place dans <id>.part, et <id>.log liste les morceaux reçus.
// Le premier appel (sans morceau) renvoie la liste des morceaux manquants : c'est ce qui permet de reprendre.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'chunk') {
  header('Content-Type: application/json; charset=utf-8');
  $fail = function (string $msg, bool $show = true): never {
    if ($show) flash('err', $msg);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
  };
  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $fail('Session expirée, recharge la page.', false);
  $name  = mb_substr((string)($_POST['name'] ?? ''), 0, 255);
  $size  = (int)($_POST['size'] ?? -1);
  $slug  = slug_safe((string)($_POST['slug'] ?? '')); // vide = racine
  $ext   = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $count = max(1, intdiv($size + $chunkSize - 1, $chunkSize));
  if ($name === '' || $size < 0) $fail('Envoi invalide.');
  if ($slug === '') {
    // Vérifié dès le début pour ne pas envoyer 10 Go pour rien ; le type réel est contrôlé sur le fichier complet.
    if (!in_array($ext, MEDIA_EXT, true)) $fail("$name : type non autorisé à la racine (images, vidéos, sons).");
    $dir = $storageDir;
  } else {
    $pdo  = db() ?? $fail('Base de données inaccessible.');
    $stmt = $pdo->prepare("SELECT id FROM folders WHERE slug = ? LIMIT 1");
    $stmt->execute([$slug]);
    $folderId = $stmt->fetchColumn() ?: $fail('Dossier introuvable.');
    $dir = "$storageDir/$slug";
  }
  // Sur le même disque que les fichiers finaux : le déplacement final est instantané, même pour 10 Go.
  $partsDir = "$storageDir/.parts";
  if (!is_dir($partsDir) && !@mkdir($partsDir, 0750, true)) $fail('Stockage non accessible en écriture.');
  // Même fichier (nom, taille, date de modif) vers la même cible = même envoi : on reprend où il en était.
  $id = "$partsDir/" . hash('sha256', implode("\0", [$currentUser, $slug, $name, $size, (string)($_POST['key'] ?? ''), $chunkSize]));

  $chunk = $_FILES['chunk'] ?? null;
  if (!$chunk) {
    foreach (glob("$partsDir/*") ?: [] as $old) if (filemtime($old) < time() - 7 * 86400) @unlink($old); // envois abandonnés
    if (is_file("$id.done")) foreach (glob("$id.*") ?: [] as $old) @unlink($old); // déjà envoyé une fois : on repart de zéro
    $got = is_file("$id.log") ? array_map('intval', file("$id.log", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
    if (($free = disk_free_space($storageDir)) !== false && $free < $size - count($got) * $chunkSize) $fail("$name : espace disque insuffisant.");
    echo json_encode(['ok' => true, 'missing' => array_values(array_diff(range(0, $count - 1), $got))]);
    exit;
  }

  $index = (int)($_POST['index'] ?? -1);
  $len   = (int)$chunk['size'];
  if ($index < 0 || $index >= $count || $len !== min($chunkSize, $size - $index * $chunkSize)
      || ($chunk['error'] !== UPLOAD_ERR_OK && !($len === 0 && $chunk['error'] === UPLOAD_ERR_NO_FILE))) {
    $fail("$name : morceau invalide.");
  }
  if (!is_file("$id.done")) { // sinon : morceau renvoyé alors que le fichier est déjà terminé (réponse perdue)
    $fh = @fopen("$id.part", 'c');
    $in = $len ? fopen($chunk['tmp_name'], 'rb') : fopen('php://memory', 'rb');
    if (!$fh || fseek($fh, $index * $chunkSize) !== 0 || stream_copy_to_stream($in, $fh) !== $len) $fail("$name : écriture impossible (disque plein ?).");
    fclose($in);
    fclose($fh);
  }

  $lh = fopen("$id.log", 'a+');
  flock($lh, LOCK_EX); // morceaux en parallèle : un seul à la fois note sa réception et détecte la fin
  if (is_file("$id.done")) { echo json_encode(['ok' => true, 'done' => true]); exit; }
  fwrite($lh, "$index\n");
  if (count(array_unique(explode("\n", trim(stream_get_contents($lh, -1, 0))))) < $count) { echo json_encode(['ok' => true]); exit; }

  // Tous les morceaux sont là : contrôle du type réel, puis déplacement à sa place définitive.
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file("$id.part") ?: 'application/octet-stream';
  if ($slug === '' && !media_upload_ok($ext, $mime)) {
    touch("$id.done");
    ftruncate($lh, 0);
    @unlink("$id.part");
    $fail("$name : type non autorisé ($mime).");
  }
  if ($slug === '') {
    do { $final = random_id(16) . ".$ext"; } while (file_exists("$dir/$final"));
  } else {
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $final = sanitize_filename_for_folder($name);
    if (file_exists("$dir/$final")) {
      $base = pathinfo($final, PATHINFO_FILENAME); $e = pathinfo($final, PATHINFO_EXTENSION); $n = 2;
      do { $final = $base . '_' . $n . ($e ? ".$e" : ''); $n++; } while (file_exists("$dir/$final"));
    }
  }
  // En cas d'échec, .part et .log restent : un nouvel essai renvoie le dernier morceau et refait cette étape.
  if (!@rename("$id.part", "$dir/$final")) $fail("$name : déplacement impossible (droits ?).");
  touch("$id.done"); // les morceaux en double qui attendent le verrou s'arrêtent là
  ftruncate($lh, 0);
  @chmod("$dir/$final", 0640);
  if ($slug === '') {
    flash_add('upload:', $baseUrl . '/' . rawurlencode($final));
  } else {
    $pdo->prepare("INSERT INTO folder_files (folder_id, stored_name, orig_name, size, mime) VALUES (?,?,?,?,?)")
        ->execute([$folderId, $final, $name, $size, $mime]);
    flash_add("folder_upload:$slug:", $final);
  }
  echo json_encode(['ok' => true, 'done' => true]);
  exit;
}

// ── POST handling (PRG pattern) ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string)($_POST['action'] ?? '');

  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    flash('err', "Action refusée (CSRF).");
    redirect_to();
  }

  /** DELETE */
  if ($action === 'delete') {
    $name = basename((string)($_POST['name'] ?? ''));
    $path = $storageDir . '/' . $name;
    if ($name === '' || $name === '..' || !is_file($path)) {
      flash('err', "Fichier introuvable.");
    } elseif (!@unlink($path)) {
      flash('err', "Suppression impossible (droits ?).");
    } else {
      db()?->prepare("DELETE FROM file_labels WHERE filename = ?")->execute([$name]);
      flash('ok', "delete:" . $name);
    }
    redirect_to();
  }

  /** NOUVEAU LIEN : renomme le fichier, l'ancienne URL ne marche plus */
  if ($action === 'revoke') {
    $name = basename((string)($_POST['name'] ?? ''));
    $path = $storageDir . '/' . $name;
    if ($name === '' || $name === '..' || !is_file($path)) {
      flash('err', "Fichier introuvable.");
      redirect_to();
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    do { $newName = random_id(16) . ($ext ? ".$ext" : ''); } while (file_exists("$storageDir/$newName"));
    if (!@rename($path, "$storageDir/$newName")) {
      flash('err', "Renommage impossible (droits ?).");
    } else {
      db()?->prepare("UPDATE file_labels SET filename = ? WHERE filename = ?")->execute([$newName, $name]);
      flash('ok', "revoke:" . $baseUrl . '/' . rawurlencode($newName));
    }
    redirect_to();
  }

  /** ADD USER */
  if ($action === 'add_user') {
    $newUser = trim((string)($_POST['new_username'] ?? ''));
    $newPass = (string)($_POST['new_password'] ?? '');
    if ($newUser === '' || strlen($newPass) < 8) {
      flash('err', "Identifiant requis et mot de passe ≥ 8 caractères.");
    } elseif (!$pdo = db()) {
      flash('err', "Base de données inaccessible.");
    } else {
      try {
        $pdo->prepare("INSERT INTO users (username, pass_hash) VALUES (?, ?)")->execute([$newUser, password_hash($newPass, PASSWORD_DEFAULT)]);
        flash('ok', "user_added:" . $newUser);
      } catch (PDOException) {
        flash('err', "Utilisateur déjà existant.");
      }
    }
    redirect_to();
  }

  /** DELETE USER */
  if ($action === 'delete_user') {
    $delUser = trim((string)($_POST['del_username'] ?? ''));
    if ($delUser === $currentUser) {
      flash('err', "Impossible de supprimer votre propre compte.");
    } elseif ($delUser !== '' && ($pdo = db())) {
      $pdo->prepare("DELETE FROM users WHERE username = ?")->execute([$delUser]);
      flash('ok', "user_deleted:" . $delUser);
    }
    redirect_to();
  }

  /** CREATE FOLDER */
  if ($action === 'create_folder') {
    $folderName = mb_substr(trim((string)($_POST['folder_name'] ?? '')), 0, 100);
    $customSlug = slug_safe((string)($_POST['folder_slug'] ?? ''));
    $slug = $customSlug !== '' ? $customSlug : auto_slug($folderName);
    if ($folderName === '') { flash('err', "Nom de dossier requis."); redirect_to('tab=folders'); }
    // « admin » est pris par le panel : le dossier serait inaccessible.
    if ($slug === 'admin' || file_exists("$storageDir/$slug")) {
      flash('err', "Le slug \"$slug\" est déjà utilisé.");
      redirect_to('tab=folders');
    }
    if (!$pdo = db()) { flash('err', "Base de données inaccessible."); redirect_to('tab=folders'); }
    if (!@mkdir("$storageDir/$slug", 0750, true)) { flash('err', "Création du dossier impossible (droits ?)."); redirect_to('tab=folders'); }
    try {
      $pdo->prepare("INSERT INTO folders (slug, name, created_by) VALUES (?, ?, ?)")->execute([$slug, $folderName, $currentUser]);
      flash('ok', "folder_created:$slug:$folderName");
    } catch (PDOException) {
      @rmdir("$storageDir/$slug");
      flash('err', "Slug déjà existant en base.");
    }
    redirect_to('tab=folders');
  }

  /** DELETE FOLDER */
  if ($action === 'delete_folder') {
    $slug = slug_safe((string)($_POST['slug'] ?? ''));
    $pdo  = db();
    if ($pdo && $slug !== '') {
      $stmt = $pdo->prepare("SELECT id FROM folders WHERE slug = ? LIMIT 1");
      $stmt->execute([$slug]);
      if ($stmt->fetch()) {
        $folderDir = "$storageDir/$slug";
        foreach (glob("$folderDir/*") ?: [] as $fn) @unlink($fn);
        @rmdir($folderDir);
        $pdo->prepare("DELETE FROM folders WHERE slug = ?")->execute([$slug]);
        flash('ok', "folder_deleted:$slug");
      }
    }
    redirect_to('tab=folders');
  }

  /** DELETE FILE FROM FOLDER */
  if ($action === 'folder_delete_file') {
    $slug   = slug_safe((string)($_POST['slug'] ?? ''));
    $fileId = (int)($_POST['file_id'] ?? 0);
    $pdo    = db();
    if ($pdo && $slug !== '' && $fileId > 0) {
      $stmt = $pdo->prepare("SELECT ff.stored_name FROM folder_files ff JOIN folders f ON f.id=ff.folder_id WHERE ff.id=? AND f.slug=? LIMIT 1");
      $stmt->execute([$fileId, $slug]);
      if ($row = $stmt->fetch()) {
        @unlink("$storageDir/$slug/" . $row['stored_name']);
        $pdo->prepare("DELETE FROM folder_files WHERE id=?")->execute([$fileId]);
        flash('ok', 'folder_file_deleted:' . $slug);
      }
    }
    redirect_to('tab=folders&folder=' . rawurlencode($slug));
  }

  redirect_to();
}

// ── Flash messages (GET) ─────────────────────────────────────────────────────
$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);

/** LIST : on trie tout avant de couper, pour garder les plus récents */
$files = [];
foreach ((is_dir($storageDir) ? scandir($storageDir) : false) ?: [] as $name) {
  $path = "$storageDir/$name";
  if ($name[0] === '.' || !is_file($path)) continue;
  $mtime   = filemtime($path) ?: 0;
  $files[] = ['name' => $name, 'mtime' => $mtime, 'mtime_str' => date('d/m/Y H:i', $mtime), 'size' => filesize($path) ?: 0];
}
usort($files, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
$files = array_slice($files, 0, $maxList);

// ── Labels + comptes + dossiers depuis la base ───────────────────────────────
$pdo       = db();
$labelMap  = [];
$usersList = [];
$folders   = [];
if ($pdo) {
  if ($files) {
    $names = array_column($files, 'name');
    $stmt  = $pdo->prepare("SELECT filename, label FROM file_labels WHERE filename IN (" . implode(',', array_fill(0, count($names), '?')) . ")");
    $stmt->execute($names);
    $labelMap = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
  }
  $usersList = $pdo->query("SELECT username, DATE_FORMAT(created_at,'%d/%m/%Y %H:%i') AS created_fmt FROM users ORDER BY created_at ASC")->fetchAll();
  $folders   = $pdo->query("SELECT slug, name, created_by, DATE_FORMAT(created_at,'%d/%m/%Y') AS date_fmt, (SELECT COUNT(*) FROM folder_files WHERE folder_id=folders.id) AS file_count FROM folders ORDER BY created_at DESC")->fetchAll();
}
foreach ($files as &$file) $file['label'] = $labelMap[$file['name']] ?? '';
unset($file);

/** ALERTS HTML */
function copy_line(string $url): string {
  $u = h($url);
  return '<div style="margin-top:8px"><code>' . $u . '</code>'
    . ' <a class="btn" style="padding:5px 10px;margin-left:6px" target="_blank" rel="noopener" href="' . $u . '">Ouvrir</a>'
    . ' <button class="btn" type="button" style="padding:5px 10px" data-copy="' . $u . '">Copier</button></div>';
}
$alerts = '';
foreach ($flashes as $flash) {
  $msg = (string)$flash['msg'];
  if ($flash['type'] === 'err') {
    $alerts .= '<div class="alert err"><div>⚠️</div><div>' . h($msg) . '</div></div>';
    continue;
  }
  [$kind, $rest] = array_pad(explode(':', $msg, 2), 2, '');
  $body = match ($kind) {
    'upload'              => (function () use ($rest) {
                               $urls = explode("\n", $rest);
                               return (count($urls) > 1 ? count($urls) . ' fichiers uploadés :' : 'Fichier uploadé :') . implode('', array_map('copy_line', $urls));
                             })(),
    'revoke'              => 'Nouveau lien généré, l\'ancien ne marche plus :' . copy_line($rest),
    'delete'              => 'Supprimé : <strong>' . h($rest) . '</strong>',
    'user_added'          => 'Compte créé : <strong>' . h($rest) . '</strong>',
    'user_deleted'        => 'Compte supprimé : <strong>' . h($rest) . '</strong>',
    'folder_created'      => (function () use ($rest, $baseUrl) {
                               [$slug, $name] = array_pad(explode(':', $rest, 2), 2, '');
                               return 'Dossier <strong>' . h($name) . '</strong> créé.' . copy_line($baseUrl . '/' . $slug);
                             })(),
    'folder_deleted'      => 'Dossier <strong>' . h($rest) . '</strong> supprimé.',
    'folder_upload'       => (function () use ($rest) {
                               [$slug, $names] = array_pad(explode(':', $rest, 2), 2, '');
                               return count(explode("\n", $names)) . ' fichier(s) uploadé(s) dans <strong>' . h($slug) . '</strong>.';
                             })(),
    'folder_file_deleted' => 'Fichier supprimé du dossier.',
    default               => h($msg),
  };
  $alerts .= '<div class="alert ok"><div>✅</div><div>' . $body . '</div></div>';
}

/** Render template */
$activeTab    = ($_GET['tab'] ?? '') === 'folders' ? 'folders' : 'files';
$activeFolder = slug_safe((string)($_GET['folder'] ?? ''));

echo strtr(file_get_contents(__DIR__ . '/app.html'), [
  '{{CSRF}}'               => h($csrf),
  '{{ALERTS}}'             => $alerts,
  '{{CURRENT_USER}}'       => h($currentUser),
  '{{BASE_URL_JSON}}'      => js($baseUrl),
  '{{CSRF_JSON}}'          => js($csrf),
  '{{FILES_JSON}}'         => js($files),
  '{{DB_ENABLED_JSON}}'    => js($pdo !== null),
  '{{CURRENT_USER_JSON}}'  => js($currentUser),
  '{{USERS_JSON}}'         => js($usersList),
  '{{FOLDERS_JSON}}'       => js($folders),
  '{{ACTIVE_TAB_JSON}}'    => js($activeTab),
  '{{ACTIVE_FOLDER_JSON}}' => js($activeFolder),
  '{{CHUNK_JSON}}'         => js($chunkSize),
]);
