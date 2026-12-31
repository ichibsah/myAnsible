<?php
declare(strict_types=1);
// Replace data/overview.json with a backend-generated JSON file, or set OVERVIEW_JSON_URL to a trusted HTTPS endpoint.
function loadData(): array {
    $url = getenv('OVERVIEW_JSON_URL');
    if ($url !== false && $url !== '') {
        if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') throw new RuntimeException('Invalid backend URL');
        $context = stream_context_create(['http'=>['timeout'=>5,'follow_location'=>0,'header'=>"Accept: application/json\r\n"]]);
        $raw = @file_get_contents($url, false, $context);
    } else {
        $raw = @file_get_contents(__DIR__ . '/data/overview.json');
    }
    if ($raw === false) throw new RuntimeException('Data source unavailable');
    $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) throw new RuntimeException('Invalid JSON structure');
    return $data;
}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function statusClass(string $status): string { return match(strtolower($status)) { 'healthy','online','active','ok' => 'success', 'warning','degraded' => 'warning', 'offline','down','error' => 'danger', default => 'secondary' }; }
$error = null; $data = ['title'=>'Service Overview','items'=>[]];
try { $data = loadData(); } catch (Throwable $ex) { $error = 'Unable to load overview data. Check the backend JSON source.'; error_log($ex->getMessage()); }
$items = array_values(array_filter($data['items'], 'is_array'));
$id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : null;
$selected = null;
if ($id !== null) foreach ($items as $item) { if (isset($item['id']) && (string)$item['id'] === $id) { $selected = $item; break; } }
$title = is_scalar($data['title'] ?? null) ? (string)$data['title'] : 'Service Overview';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($title) ?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><style>body{background:#f4f7fb}.brand{background:linear-gradient(120deg,#0b3b78,#1266ba);color:white}.card{border:0;border-radius:1rem;box-shadow:0 8px 25px rgba(21,48,89,.06)}.item-link{text-decoration:none;color:inherit}.item-link:hover .card{box-shadow:0 10px 30px rgba(21,48,89,.15);transform:translateY(-2px)}.item-link .card{transition:.15s}.small-label{font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:#64748b}.value{overflow-wrap:anywhere}</style></head><body>
<header class="brand py-4 mb-4"><div class="container"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2"><div><div class="text-white-50 small">OPERATIONS DASHBOARD</div><h1 class="h3 mb-0"><?= e($title) ?></h1></div><span class="badge bg-light text-primary px-3 py-2">Overview</span></div></div></header>
<main class="container pb-5">
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($id !== null): ?>
<a href="index.php" class="btn btn-outline-primary mb-3">&larr; Back to overview</a>
<?php if ($selected === null): ?><div class="alert alert-warning">Item not found.</div>
<?php else: ?><div class="card p-4"><div class="d-flex justify-content-between align-items-start gap-2 flex-wrap"><div><div class="small-label">Details</div><h2 class="h4 mb-2"><?= e($selected['name'] ?? 'Unnamed item') ?></h2></div><span class="badge text-bg-<?= statusClass((string)($selected['status'] ?? 'unknown')) ?>"><?= e($selected['status'] ?? 'Unknown') ?></span></div><p class="text-secondary"><?= e($selected['description'] ?? '') ?></p><hr><h3 class="h6 mb-3">Information</h3><dl class="row mb-0">
<?php foreach (($selected['details'] ?? []) as $key=>$value): if (!is_scalar($value) && $value !== null) continue; ?><dt class="col-sm-4 text-secondary"><?= e($key) ?></dt><dd class="col-sm-8 value"><?= e($value ?? 'N/A') ?></dd><?php endforeach; ?>
</dl></div><?php endif; ?>
<?php else: ?>
<div class="d-flex justify-content-between align-items-center mb-3"><div><h2 class="h5 mb-1">All items</h2><p class="text-secondary mb-0">Select an item to view its details.</p></div><span class="badge rounded-pill text-bg-primary"><?= count($items) ?> items</span></div>
<div class="row g-3"><?php foreach ($items as $item): if (!isset($item['id']) || !is_scalar($item['id'])) continue; ?><div class="col-12"><a class="item-link" href="?id=<?= rawurlencode((string)$item['id']) ?>"><article class="card p-3"><div class="d-flex align-items-center justify-content-between gap-3"><div><h3 class="h6 mb-1"><?= e($item['name'] ?? 'Unnamed item') ?></h3><div class="text-secondary small"><?= e($item['summary'] ?? '') ?></div></div><div class="d-flex align-items-center gap-3"><span class="badge text-bg-<?= statusClass((string)($item['status'] ?? 'unknown')) ?>"><?= e($item['status'] ?? 'Unknown') ?></span><span class="text-primary fs-4" aria-hidden="true">&rsaquo;</span></div></div></article></a></div><?php endforeach; ?></div>
<?php if (!$items && !$error): ?><div class="alert alert-info mt-3">No items available.</div><?php endif; ?>
<?php endif; ?>
<footer class="text-center text-secondary small mt-5">Powered by PHP &amp; Bootstrap</footer></main></body></html>
