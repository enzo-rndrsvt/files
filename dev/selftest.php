<?php
// php dev/selftest.php : s'arrête avec le code 1 au premier échec.
declare(strict_types=1);
require __DIR__ . '/../lib.php';

function check(bool $ok, string $what): void {
  if (!$ok) { fwrite(STDERR, "ECHEC : $what\n"); exit(1); }
}

// js() : le JSON injecté dans <script> ne peut pas fermer la balise
$out = js(['label' => '</script><script>alert(1)</script>', 'q' => "a'b\"c&d"]);
check(!str_contains($out, '<') && !str_contains($out, '>'), 'js() échappe < et >');
check(!str_contains($out, "'") && !str_contains($out, '&d'), "js() échappe ' et &");
check(json_decode($out, true)['label'] === '</script><script>alert(1)</script>', 'js() reste du JSON valide');

// Extensions : tout est accepté, sauf ce qui pourrait s'exécuter (→ .bin)
foreach (['a.zip' => 'zip', 'a.PDF' => 'pdf', 'a.tar.gz' => 'gz', 'a.mp4' => 'mp4', 'README' => '', 'a.php' => 'bin', 'a.svg' => 'bin', 'a.HTML' => 'bin', 'a.jpg.php' => 'bin'] as $n => $e) {
  check(safe_ext($n) === $e, "safe_ext($n) = $e");
}

// Noms dans les dossiers
check(sanitize_filename_for_folder('Rapport final.pdf') === 'Rapport_final.pdf', 'nom simple');
check(sanitize_filename_for_folder('../../etc/passwd') === 'passwd', 'remontée de dossier');
foreach (['x.php', 'x.php5', 'x.phtml', 'x.html', 'x.xhtml', 'x.shtml', 'x.svg', 'x.js', 'x.htaccess'] as $n) {
  check(str_ends_with(sanitize_filename_for_folder($n), '.bin'), "$n devient .bin");
}
check(sanitize_filename_for_folder('.htaccess') === 'file.bin', 'fichier caché .htaccess');
check(sanitize_filename_for_folder('été.jpg') === 't.jpg', 'accents retirés');

// Slugs
check(slug_safe('Mes Vacances 2024 !') === 'mes-vacances-2024', 'slug_safe');
check((bool)preg_match('/^mes-vacances-[0-9a-f]{6}$/', auto_slug('Mes vacances')), 'auto_slug ajoute un suffixe');
check((bool)preg_match('/^[0-9a-f]{6}$/', auto_slug('🎉')), 'auto_slug sans caractère utilisable');
check(auto_slug('a') !== auto_slug('a'), 'auto_slug aléatoire');

check((bool)preg_match('/^[A-Za-z0-9_-]{22}$/', random_id(16)), 'random_id');
check(fmt_bytes(512) === '512 B' && fmt_bytes(1536) === '1.50 KB', 'fmt_bytes');

echo "OK\n";
