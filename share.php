<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// ── Parse le slug depuis l'URL (/mon-dossier → mon-dossier) ─────────────────
$uri   = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
$parts = explode('/', trim($uri, '/'));
$slug  = mb_strtolower(preg_replace('/[^a-zA-Z0-9\-_]/', '', $parts[0] ?? ''));

$folder = null;
$files  = [];
if ($slug !== '') {
  $pdo = db();
  if (!$pdo) {
    http_response_code(503);
    exit('Service temporairement indisponible.');
  }
  $stmt = $pdo->prepare("SELECT id, slug, name, DATE_FORMAT(created_at,'%d/%m/%Y') AS date_fmt FROM folders WHERE slug = ? LIMIT 1");
  $stmt->execute([$slug]);
  $folder = $stmt->fetch() ?: null;
  if ($folder) {
    $fstmt = $pdo->prepare("SELECT stored_name, orig_name, size, mime, DATE_FORMAT(uploaded_at,'%d/%m/%Y %H:%i') AS uploaded_fmt FROM folder_files WHERE folder_id = ? ORDER BY uploaded_at DESC");
    $fstmt->execute([$folder['id']]);
    $files = $fstmt->fetchAll();
  }
}
if (!$folder) http_response_code(404);

$baseUrl   = config('base_url');
$pageTitle = $folder ? h($folder['name']) . ' — File Panel' : '404 Not Found';
$fileCount = count($files);
$hasAudio  = false;
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <title><?php echo $pageTitle; ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    :root{
      --bg:#0a0a0a; --surface:#111; --surface2:#161616;
      --border:#1e1e1e; --border-hi:#2e2e2e;
      --text:#ededed; --muted:#666; --accent:#fff;
      --r:8px;
      --font:ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;
      --mono:ui-monospace,"SF Mono",Menlo,Consolas,monospace;
    }
    *,::before,::after{box-sizing:border-box}
    body{margin:0;font-family:var(--font);font-size:14px;line-height:1.5;background:var(--bg);color:var(--text);-webkit-font-smoothing:antialiased}
    a{color:inherit;text-decoration:none}
    .wrap{max-width:1140px;width:100%;margin:0 auto;padding:32px 20px 48px}
    .topbar{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;padding-bottom:24px;border-bottom:1px solid var(--border);margin-bottom:24px}
    .brand{display:flex;gap:12px;align-items:center}
    .dot{width:8px;height:8px;border-radius:50%;background:var(--text);flex-shrink:0}
    h1{font-size:15px;font-weight:600;margin:0;letter-spacing:-.01em}
    .sub{color:var(--muted);font-size:12px;margin-top:2px}
    .pill{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:var(--r);border:1px solid var(--border);background:var(--surface);color:var(--muted);font-size:12px;font-family:var(--mono)}
    .count-bar{margin:20px 0 14px;font-size:12px;font-family:var(--mono);color:var(--muted)}
    /* Grid */
    .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px}
    /* Card */
    .card{background:var(--surface);border:1px solid var(--border);border-radius:var(--r);overflow:hidden;display:flex;flex-direction:column;transition:border-color .12s,background .1s}
    .card:hover{background:var(--surface2);border-color:var(--border-hi)}
    .thumb{width:100%;aspect-ratio:16/9;object-fit:cover;background:var(--surface2);display:block;border-bottom:1px solid var(--border)}
    .file-thumb{aspect-ratio:16/9;background:var(--surface2);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:center}
    .file-ext{font-family:var(--mono);font-size:18px;font-weight:700;color:var(--muted);letter-spacing:.05em}
    .audio-thumb{aspect-ratio:unset;display:flex;flex-direction:column;justify-content:center;gap:10px;padding:16px 16px 14px;background:linear-gradient(135deg,#111 0%,#161616 100%);min-height:110px;border-bottom:1px solid var(--border)}
    .ws-wave{width:100%}
    .ws-controls{display:flex;align-items:center;justify-content:space-between;gap:8px}
    .ws-footer-left,.ws-footer-right{flex:1} .ws-footer-right{text-align:right}
    .ws-play{flex-shrink:0;width:36px;height:36px;border-radius:50%;border:1px solid var(--border-hi);background:var(--surface);color:var(--text);font-size:11px;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:background .15s,border-color .15s,transform .1s;padding:0 0 0 2px}
    .ws-play:hover{background:#1e1e1e;border-color:#555} .ws-play:active{transform:scale(.92)}
    .ws-icon{font-size:11px;opacity:.4}
    .ws-time{font-size:11px;color:var(--muted);font-family:var(--mono);letter-spacing:.03em}
    .meta{padding:12px;flex:1;display:flex;flex-direction:column;gap:4px}
    .name{font-size:13px;font-weight:500;color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .small{font-size:11px;color:var(--muted);font-family:var(--mono)}
    .btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:8px 14px;border-radius:var(--r);border:1px solid var(--border);background:var(--surface2);color:var(--text);font-family:var(--font);font-size:13px;font-weight:500;cursor:pointer;user-select:none;white-space:nowrap;text-decoration:none;transition:background .1s,border-color .1s,opacity .1s}
    .btn:hover{background:#1e1e1e;border-color:var(--border-hi)} .btn:active{opacity:.7}
    .actions{display:flex;gap:6px;margin-top:10px;flex-wrap:wrap}
    .actions .btn{flex:1;font-size:12px;padding:7px 10px}
    .empty{color:var(--muted);font-size:14px;padding:40px 0;text-align:center}
    .not-found{text-align:center;padding:80px 20px}
    .not-found h2{font-size:28px;font-weight:700;margin:0 0 10px;color:var(--muted)}
    @media(max-width:560px){.grid{grid-template-columns:1fr}}
  </style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div class="brand">
      <div class="dot"></div>
      <div>
        <h1><?php echo $folder ? h($folder['name']) : 'File Panel'; ?></h1>
        <?php if ($folder): ?>
        <div class="sub">Dossier partagé • <?php echo $fileCount; ?> fichier(s)</div>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($folder): ?>
    <span class="pill"><?php echo h($folder['date_fmt']); ?></span>
    <?php endif; ?>
  </div>

  <?php if (!$folder): ?>
  <div class="not-found">
    <h2>404</h2>
    <p>Ce dossier n'existe pas ou a été supprimé.</p>
  </div>
  <?php elseif ($fileCount === 0): ?>
  <div class="empty">Ce dossier est vide.</div>
  <?php else: ?>
  <div class="count-bar"><?php echo $fileCount; ?> fichier(s)</div>
  <div class="grid" id="grid">
    <?php foreach ($files as $i => $f):
      $fileUrl  = $baseUrl . '/' . rawurlencode($folder['slug']) . '/' . rawurlencode($f['stored_name']);
      $origName = h($f['orig_name'] ?: $f['stored_name']);
      $ext      = strtolower(pathinfo($f['stored_name'], PATHINFO_EXTENSION));
      $isVideo  = in_array($ext, ['mp4','webm','ogg','mov','m4v'], true);
      $isAudio  = in_array($ext, ['mp3','wav','flac','aac','m4a','opus','weba','oga'], true);
      $isImage  = in_array($ext, ['jpg','jpeg','png','gif','webp','avif','bmp','tif','tiff'], true);
      $hasAudio = $hasAudio || $isAudio;
    ?>
    <div class="card">
      <?php if ($isVideo): ?>
        <video class="thumb" src="<?php echo h($fileUrl); ?>" controls preload="metadata" muted></video>
      <?php elseif ($isAudio): ?>
        <div class="audio-thumb" data-ws-id="ws-<?php echo $i; ?>" data-ws-url="<?php echo h($fileUrl); ?>">
          <div class="ws-wave" id="ws-<?php echo $i; ?>"></div>
          <div class="ws-controls">
            <div class="ws-footer-left"><span class="ws-icon">🎵</span></div>
            <button class="ws-play" type="button" aria-label="Play/Pause">▶</button>
            <div class="ws-footer-right"><span class="ws-time">0:00 / 0:00</span></div>
          </div>
        </div>
      <?php elseif ($isImage): ?>
        <img class="thumb" src="<?php echo h($fileUrl); ?>" loading="lazy" decoding="async" alt="">
      <?php else: ?>
        <div class="file-thumb"><span class="file-ext"><?php echo h(strtoupper($ext) ?: 'FILE'); ?></span></div>
      <?php endif; ?>
      <div class="meta">
        <div class="name" title="<?php echo $origName; ?>"><?php echo $origName; ?></div>
        <div class="small"><?php echo h($f['uploaded_fmt']); ?> • <?php echo h(fmt_bytes((int)$f['size'])); ?></div>
        <div class="actions">
          <a class="btn" href="<?php echo h($fileUrl); ?>" target="_blank" rel="noopener">Ouvrir</a>
          <a class="btn" href="<?php echo h($fileUrl); ?>" download>Télécharger</a>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <?php if ($hasAudio): // wavesurfer seulement s'il y a de l'audio ?>
  <script src="https://unpkg.com/wavesurfer.js@7.12.12/dist/wavesurfer.min.js"></script>
  <script>
    function fmtTime(s){ const m=Math.floor(s/60); return m+':'+String(Math.floor(s%60)).padStart(2,'0'); }
    function initWave(container){
      const ws = WaveSurfer.create({container:'#'+container.getAttribute('data-ws-id'),url:container.getAttribute('data-ws-url'),waveColor:'#2e2e2e',progressColor:'#ededed',height:40,barWidth:2,barGap:1,barRadius:2,cursorColor:'transparent',interact:true});
      const playBtn  = container.querySelector('.ws-play');
      const timeSpan = container.querySelector('.ws-time');
      playBtn.addEventListener('click', () => ws.playPause());
      ws.on('play',       () => { playBtn.textContent = '⏸'; });
      ws.on('pause',      () => { playBtn.textContent = '▶'; });
      ws.on('finish',     () => { playBtn.textContent = '▶'; });
      ws.on('decode',    dur => { timeSpan.textContent = '0:00 / ' + fmtTime(dur); });
      ws.on('timeupdate', t  => { timeSpan.textContent = fmtTime(t) + ' / ' + fmtTime(ws.getDuration()); });
    }
    // WaveSurfer télécharge tout le fichier : seulement quand la carte devient visible.
    const observer = new IntersectionObserver(entries => entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      observer.unobserve(entry.target);
      initWave(entry.target);
    }), { rootMargin: '200px' });
    document.querySelectorAll('[data-ws-id]').forEach(el => observer.observe(el));
  </script>
  <?php endif; ?>
  <?php endif; ?>
</div>
</body>
</html>
