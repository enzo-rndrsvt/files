<?php
// Serveur local, mêmes limites d'envoi que le VPS :
// php -d upload_max_filesize=64M -d post_max_size=64M -S localhost:8000 dev/router.php
// Reproduit le routage de deploy/nginx.conf (panel sur /admin/, fichiers servis tels quels, sinon page de dossier).
$root    = dirname(__DIR__);
$storage = realpath((require $root . '/config.php')['storage']);
$path    = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');

if ($path === '/admin') { header('Location: /admin/', true, 301); return true; }
if ($path === '/admin/app.css') { header('Content-Type: text/css'); readfile("$root/admin/app.css"); return true; }
if (str_starts_with($path, '/admin/')) { require "$root/admin/index.php"; return true; }

$file = realpath($storage . $path);
if ($file && is_file($file) && str_starts_with($file, $storage . DIRECTORY_SEPARATOR) && !str_starts_with($file, $storage . DIRECTORY_SEPARATOR . '.parts')) {
  if (!preg_match('/\.pdf$/i', $file)) header('Content-Security-Policy: sandbox');
  header('X-Content-Type-Options: nosniff');
  // Comme nginx : .bin et fichiers sans extension partent en téléchargement, quel que soit leur contenu.
  $bin = in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['', 'bin'], true);
  header('Content-Type: ' . ($bin ? 'application/octet-stream' : (mime_content_type($file) ?: 'application/octet-stream')));
  readfile($file);
  return true;
}

require "$root/share.php";
return true;
