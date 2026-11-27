<?php
// Code partagé par le panel (admin/index.php) et la page publique (share.php).
declare(strict_types=1);

date_default_timezone_set('Europe/Paris');

function config(string $key): string {
  static $cfg = null;
  $cfg ??= require __DIR__ . '/config.php';
  return (string)$cfg[$key];
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// JSON injectable dans un <script> : < > & ' " échappés, un nom contenant </script> ne casse plus la page.
function js(mixed $v): string {
  return json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function db(): ?PDO {
  static $pdo = false;
  if ($pdo !== false) return $pdo;
  try {
    $pdo = new PDO(
      'mysql:host=' . config('db_host') . ';dbname=' . config('db_name') . ';charset=utf8mb4',
      config('db_user'), config('db_pass'),
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
  } catch (PDOException) {
    $pdo = null;
  }
  return $pdo;
}

function random_id(int $bytesLen = 16): string {
  return rtrim(strtr(base64_encode(random_bytes($bytesLen)), '+/', '-_'), '=');
}

function fmt_bytes(int $bytes): string {
  $units = ['B', 'KB', 'MB', 'GB', 'TB'];
  $v = (float)$bytes; $i = 0;
  while ($v >= 1024 && $i < 4) { $v /= 1024; $i++; }
  return ($i === 0 ? (string)$bytes : number_format($v, 2)) . ' ' . $units[$i];
}

function slug_safe(string $s): string {
  $s = mb_strtolower(trim($s));
  $s = preg_replace('/[^a-z0-9\-_]/u', '-', $s);
  $s = preg_replace('/-{2,}/', '-', $s);
  return mb_substr(trim($s, '-'), 0, 80);
}

// Slug auto : lisible + suffixe aléatoire pour ne pas être devinable.
function auto_slug(string $name): string {
  $base = mb_substr(slug_safe($name), 0, 60);
  $rand = bin2hex(random_bytes(3));
  return $base === '' ? $rand : "$base-$rand";
}

// Extensions servies telles quelles à la racine : uniquement des médias (liste blanche, pas de SVG).
const MEDIA_EXT = [
  'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'heic',
  'mp4', 'webm', 'ogg', 'mov', 'm4v', 'mkv',
  'mp3', 'wav', 'flac', 'aac', 'm4a', 'opus', 'weba', 'oga',
];

function media_upload_ok(string $ext, string $mime): bool {
  return in_array($ext, MEDIA_EXT, true)
    && $mime !== 'image/svg+xml'
    && (bool)preg_match('#^(image|video|audio)/#', $mime);
}

function sanitize_filename_for_folder(string $name): string {
  $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $base = pathinfo($name, PATHINFO_FILENAME);
  $base = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $base);
  $base = preg_replace('/_+/', '_', $base);
  $base = mb_substr(trim($base, '_'), 0, 80) ?: 'file';
  $ext  = preg_replace('/[^a-z0-9]/', '', $ext);
  // Tout ce qu'un serveur ou un navigateur pourrait exécuter devient .bin.
  if (preg_match('/^(php\d?|pht(ml)?|phar|phps|s?html?|xht(ml)?|svgz?|xml|xsl|js|mjs|ts|cgi|pl|py|rb|sh|bash|exe|bat|cmd|com|htaccess)$/', $ext)) {
    $ext = 'bin';
  }
  return $base . ($ext !== '' ? ".$ext" : '');
}
