<?php
declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars(is_scalar($value) ? (string)$value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field(array $record, string $key, string $default = ''): string
{
    $value = $record[$key] ?? null;
    return is_scalar($value) ? (string)$value : $default;
}

function pageUrl(int $page, ?string $ip = null, ?string $mailbox = null, ?string $view = null): string
{
    $query = ['page' => $page];
    if ($ip !== null) {
        $query['ip'] = $ip;
    }
    if ($mailbox !== null) {
        $query['mailbox'] = $mailbox;
    }
    if ($view !== null) {
        $query['view'] = $view;
    }
    return '?' . http_build_query($query);
}

$error = null;
$report = [];
$records = [];

try {
    $raw = file_get_contents(__DIR__ . '/data/emailReport261230-365.json');
    if ($raw === false) {
        throw new RuntimeException('JSON report is unavailable');
    }

    $report = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($report) || !isset($report['groups']) || !is_array($report['groups'])) {
        throw new RuntimeException('JSON report has an invalid structure');
    }

    foreach ($report['groups'] as $record) {
        if (!is_array($record)) {
            continue;
        }
        $ip = trim(field($record, 'source_ip'));
        if ($ip === '') {
            continue;
        }
        $record['source_ip'] = $ip;
        $records[] = $record;
    }
} catch (Throwable $exception) {
    $error = 'Unable to load the mail login report.';
    $report = [];
    $records = [];
    error_log($exception->getMessage());
}

$overviewByIp = [];
$overviewByMailbox = [];
$successfulEvents = 0;
$failedEvents = 0;
foreach ($records as $record) {
    $ip = $record['source_ip'];
    if (!isset($overviewByIp[$ip])) {
        $overviewByIp[$ip] = [
            'ip' => $ip,
            'records' => 0,
            'successful_events' => 0,
            'failed_events' => 0,
            'total_events' => 0,
            'mailboxes' => [],
            'last_seen' => '',
        ];
    }

    $eventCount = is_numeric($record['event_count'] ?? null)
        ? max(0, (int)$record['event_count'])
        : 0;
    $status = strtoupper(trim(field($record, 'status')));
    $mailbox = trim(field($record, 'mailbox'));
    if ($mailbox === '') {
        $mailbox = '(unknown)';
    }

    $overviewByIp[$ip]['records']++;
    $overviewByIp[$ip]['total_events'] += $eventCount;
    if ($status === 'SUCCESS') {
        $overviewByIp[$ip]['successful_events'] += $eventCount;
        $successfulEvents += $eventCount;
    } elseif ($status === 'FAILED') {
        $overviewByIp[$ip]['failed_events'] += $eventCount;
        $failedEvents += $eventCount;
    }
    if ($mailbox !== '') {
        $overviewByIp[$ip]['mailboxes'][$mailbox] = true;
    }

    if (!isset($overviewByMailbox[$mailbox])) {
        $overviewByMailbox[$mailbox] = [
            'mailbox' => $mailbox,
            'records' => 0,
            'successful_events' => 0,
            'failed_events' => 0,
            'total_events' => 0,
            'ips' => [],
            'last_seen' => '',
        ];
    }
    $overviewByMailbox[$mailbox]['records']++;
    $overviewByMailbox[$mailbox]['total_events'] += $eventCount;
    if ($status === 'SUCCESS') {
        $overviewByMailbox[$mailbox]['successful_events'] += $eventCount;
    } elseif ($status === 'FAILED') {
        $overviewByMailbox[$mailbox]['failed_events'] += $eventCount;
    }
    $overviewByMailbox[$mailbox]['ips'][$ip] = true;

    $lastSeen = field($record, 'last_seen');
    if ($lastSeen > $overviewByIp[$ip]['last_seen']) {
        $overviewByIp[$ip]['last_seen'] = $lastSeen;
    }
    if ($lastSeen > $overviewByMailbox[$mailbox]['last_seen']) {
        $overviewByMailbox[$mailbox]['last_seen'] = $lastSeen;
    }
}

$overview = array_values($overviewByIp);
usort($overview, static fn(array $a, array $b): int => strnatcasecmp($a['ip'], $b['ip']));
foreach ($overview as &$item) {
    $item['mailbox_count'] = count($item['mailboxes']);
}
unset($item);

$mailboxOverview = array_values($overviewByMailbox);
usort(
    $mailboxOverview,
    static fn(array $a, array $b): int => strnatcasecmp($a['mailbox'], $b['mailbox'])
);
foreach ($mailboxOverview as &$item) {
    $item['ip_count'] = count($item['ips']);
}
unset($item);

$requestedIp = isset($_GET['ip']) && is_string($_GET['ip']) ? $_GET['ip'] : null;
$requestedMailbox = isset($_GET['mailbox']) && is_string($_GET['mailbox']) ? $_GET['mailbox'] : null;
if ($requestedIp !== null) {
    $requestedMailbox = null;
}
$view = isset($_GET['view']) && is_string($_GET['view']) ? $_GET['view'] : 'ips';
$showMailboxes = $requestedIp === null
    && ($requestedMailbox !== null || $view === 'mailboxes');
$selectedRecords = [];
if ($requestedIp !== null) {
    $selectedRecords = array_values(array_filter(
        $records,
        static fn(array $record): bool => $record['source_ip'] === $requestedIp
    ));
} elseif ($requestedMailbox !== null) {
    $selectedRecords = array_values(array_filter(
        $records,
        static function (array $record) use ($requestedMailbox): bool {
            $mailbox = trim(field($record, 'mailbox'));
            return ($mailbox !== '' ? $mailbox : '(unknown)') === $requestedMailbox;
        }
    ));
}

$pageSize = 100;
$pageValue = $_GET['page'] ?? '1';
$requestedPage = is_string($pageValue) && ctype_digit($pageValue)
    ? max(1, (int)$pageValue)
    : 1;
$totalRows = $requestedIp !== null || $requestedMailbox !== null
    ? count($selectedRecords)
    : ($showMailboxes ? count($mailboxOverview) : count($overview));
$totalPages = max(1, (int)ceil($totalRows / $pageSize));
$currentPage = min($requestedPage, $totalPages);
$firstRow = ($currentPage - 1) * $pageSize;
$visibleRows = array_slice(
    $requestedIp !== null || $requestedMailbox !== null
        ? $selectedRecords
        : ($showMailboxes ? $mailboxOverview : $overview),
    $firstRow,
    $pageSize
);
$pageStart = $totalRows === 0 ? 0 : $firstRow + 1;
$pageEnd = min($firstRow + $pageSize, $totalRows);

$selectedSummary = ['records' => count($selectedRecords), 'events' => 0, 'successful' => 0, 'failed' => 0];
foreach ($selectedRecords as $record) {
    $count = is_numeric($record['event_count'] ?? null) ? max(0, (int)$record['event_count']) : 0;
    $selectedSummary['events'] += $count;
    $status = strtoupper(trim(field($record, 'status')));
    if ($status === 'SUCCESS') {
        $selectedSummary['successful'] += $count;
    } elseif ($status === 'FAILED') {
        $selectedSummary['failed'] += $count;
    }
}

$generatedAt = field($report, 'generated_at', 'Unknown');
$period = is_array($report['period'] ?? null) ? $report['period'] : [];
$periodFrom = field($period, 'from', 'Unknown');
$periodTo = field($period, 'to', 'Unknown');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mail Login Report</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f3f6fa; color: #172b4d; }
        .hero { background: linear-gradient(120deg, #123b68, #1769aa); color: #fff; }
        .summary-card, .table-card { border: 0; border-radius: .8rem; box-shadow: 0 5px 20px #163b6412; }
        .summary-value { font-size: 1.5rem; font-weight: 700; }
        .table thead th { white-space: nowrap; background: #f4f7fb; }
        .sort-button { border: 0; background: none; color: inherit; font: inherit; font-weight: 600; padding: .25rem 0; }
        .sort-button:hover, .sort-button:focus { color: #0d6efd; }
        .sort-indicator { color: #64748b; font-size: .75rem; margin-left: .25rem; }
        .ip-link { font-weight: 600; text-decoration: none; }
        .ip-link:hover { text-decoration: underline; }
        .table td { vertical-align: middle; }
        .value-wrap { overflow-wrap: anywhere; }
    </style>
</head>
<body>
<header class="hero py-4 mb-4">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="small text-white-50">OPERATIONS DASHBOARD</div>
                <h1 class="h3 mb-1">Mail Login Report</h1>
                <div class="small text-white-50">
                    Period: <?= e($periodFrom) ?> &ndash; <?= e($periodTo) ?>
                    <span class="mx-1">&middot;</span>
                    Generated: <?= e($generatedAt) ?>
                </div>
            </div>
            <nav class="btn-group" aria-label="Report views">
                <a class="btn btn-outline-light<?= $showMailboxes ? '' : ' active' ?>" href="index.php"<?= $showMailboxes ? '' : ' aria-current="page"' ?>>IP addresses</a>
                <a class="btn btn-outline-light<?= $showMailboxes ? ' active' : '' ?>" href="?view=mailboxes"<?= $showMailboxes ? ' aria-current="page"' : '' ?>>Mailboxes</a>
            </nav>
        </div>
    </div>
</header>

<main class="container pb-5">
    <?php if ($error !== null): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php else: ?>
        <?php if ($requestedIp !== null || $requestedMailbox !== null): ?>
            <a href="<?= $requestedMailbox !== null ? '?view=mailboxes' : 'index.php' ?>" class="btn btn-outline-primary mb-3">&larr; Back to <?= $requestedMailbox !== null ? 'mailbox' : 'IP' ?> overview</a>
            <?php if (!$selectedRecords): ?>
                <div class="alert alert-warning" role="alert">No records found for this <?= $requestedMailbox !== null ? 'mailbox' : 'IP address' ?>.</div>
            <?php else: ?>
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-3">
                    <div>
                        <div class="text-secondary small text-uppercase"><?= $requestedMailbox !== null ? 'Mailbox details' : 'IP address details' ?></div>
                        <h2 class="h4 mb-0 value-wrap"><?= e($requestedMailbox ?? $requestedIp) ?></h2>
                    </div>
                    <div class="d-flex gap-2 flex-wrap">
                        <span class="badge text-bg-primary"><?= number_format($selectedSummary['records']) ?> records</span>
                        <span class="badge text-bg-success"><?= number_format($selectedSummary['successful']) ?> successful events</span>
                        <span class="badge text-bg-danger"><?= number_format($selectedSummary['failed']) ?> failed events</span>
                    </div>
                </div>
                <div class="table-card card p-3">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0" data-sortable>
                            <caption class="visually-hidden">Report records for <?= e($requestedMailbox ?? $requestedIp) ?>. Activate a column heading to sort the current page.</caption>
                            <thead><tr>
                                <th scope="col" data-sort-type="text"><button class="sort-button" type="button">Status <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                                <th scope="col" data-sort-type="text"><button class="sort-button" type="button">Service <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                                <th scope="col" data-sort-type="text"><button class="sort-button" type="button"><?= $requestedMailbox !== null ? 'IP address' : 'Mailbox' ?> <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                                <th scope="col" data-sort-type="number"><button class="sort-button" type="button">Events <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                                <th scope="col" data-sort-type="text"><button class="sort-button" type="button">First seen <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                                <th scope="col" data-sort-type="text"><button class="sort-button" type="button">Last seen <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($visibleRows as $record):
                                $status = trim(field($record, 'status', 'UNKNOWN'));
                                $eventCount = is_numeric($record['event_count'] ?? null) ? max(0, (int)$record['event_count']) : 0;
                                $badge = strtoupper($status) === 'SUCCESS' ? 'success' : (strtoupper($status) === 'FAILED' ? 'danger' : 'secondary');
                                $recordMailbox = trim(field($record, 'mailbox'));
                                $recordMailbox = $recordMailbox !== '' ? $recordMailbox : '(unknown)';
                            ?>
                                <tr>
                                    <td data-sort-value="<?= e($status) ?>"><span class="badge text-bg-<?= e($badge) ?>"><?= e($status) ?></span></td>
                                    <td data-sort-value="<?= e(field($record, 'service', 'Unknown')) ?>"><?= e(field($record, 'service', 'Unknown')) ?></td>
                                    <?php if ($requestedMailbox !== null): ?>
                                        <td class="value-wrap" data-sort-value="<?= e($record['source_ip']) ?>"><a class="ip-link" href="?ip=<?= rawurlencode($record['source_ip']) ?>"><?= e($record['source_ip']) ?></a></td>
                                    <?php else: ?>
                                        <td class="value-wrap" data-sort-value="<?= e($recordMailbox) ?>"><a class="ip-link" href="?mailbox=<?= rawurlencode($recordMailbox) ?>"><?= e($recordMailbox) ?></a></td>
                                    <?php endif; ?>
                                    <td data-sort-value="<?= $eventCount ?>"><?= number_format($eventCount) ?></td>
                                    <td data-sort-value="<?= e(field($record, 'first_seen')) ?>"><?= e(field($record, 'first_seen', 'Unknown')) ?></td>
                                    <td data-sort-value="<?= e(field($record, 'last_seen')) ?>"><?= e(field($record, 'last_seen', 'Unknown')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php if ($totalPages > 1): ?>
                    <nav class="mt-3" aria-label="Report pages">
                        <ul class="pagination justify-content-center mb-0">
                            <li class="page-item<?= $currentPage <= 1 ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e(pageUrl(max(1, $currentPage - 1), $requestedIp, $requestedMailbox)) ?>">Previous</a>
                            </li>
                            <li class="page-item disabled"><span class="page-link">Page <?= number_format($currentPage) ?> of <?= number_format($totalPages) ?> (<?= number_format($pageStart) ?>–<?= number_format($pageEnd) ?> of <?= number_format($totalRows) ?>)</span></li>
                            <li class="page-item<?= $currentPage >= $totalPages ? ' disabled' : '' ?>">
                                <a class="page-link" href="<?= e(pageUrl(min($totalPages, $currentPage + 1), $requestedIp, $requestedMailbox)) ?>">Next</a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        <?php else: ?>
            <div class="row g-3 mb-4">
                <div class="col-sm-6 col-lg-3"><div class="summary-card card p-3 h-100"><div class="text-secondary small">UNIQUE IP ADDRESSES</div><div class="summary-value"><?= number_format(count($overview)) ?></div></div></div>
                <div class="col-sm-6 col-lg-3"><div class="summary-card card p-3 h-100"><div class="text-secondary small">RELATED RECORDS</div><div class="summary-value"><?= number_format(count($records)) ?></div></div></div>
                <div class="col-sm-6 col-lg-3"><div class="summary-card card p-3 h-100"><div class="text-secondary small">SUCCESSFUL EVENTS</div><div class="summary-value text-success"><?= number_format($successfulEvents) ?></div></div></div>
                <div class="col-sm-6 col-lg-3"><div class="summary-card card p-3 h-100"><div class="text-secondary small">FAILED EVENTS</div><div class="summary-value text-danger"><?= number_format($failedEvents) ?></div></div></div>
            </div>
            <div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-3">
                <div>
                    <h2 class="h5 mb-1"><?= $showMailboxes ? 'Mailbox overview' : 'IP address overview' ?></h2>
                    <p class="text-secondary mb-0"><?= $showMailboxes ? 'One row per mailbox. Select a mailbox to view its related report records.' : 'One row per IP address. Select an IP to view related report records.' ?> Sort the current page by any column.</p>
                </div>
                <span class="badge rounded-pill text-bg-primary"><?= number_format($showMailboxes ? count($mailboxOverview) : count($overview)) ?> <?= $showMailboxes ? 'mailboxes' : 'IPs' ?></span>
            </div>
            <div class="table-card card p-3">
                <div class="table-responsive">
                    <table class="table table-hover mb-0" data-sortable>
                        <caption class="visually-hidden">Mail login report summarized by unique <?= $showMailboxes ? 'mailbox' : 'IP address' ?>. Activate a column heading to sort the current page.</caption>
                        <thead><tr>
                            <th scope="col" data-sort-type="text"><button class="sort-button" type="button"><?= $showMailboxes ? 'Mailbox' : 'IP address' ?> <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            <th scope="col" data-sort-type="number"><button class="sort-button" type="button">Records <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            <th scope="col" data-sort-type="number"><button class="sort-button" type="button">Successful events <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            <th scope="col" data-sort-type="number"><button class="sort-button" type="button">Failed events <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            <th scope="col" data-sort-type="number"><button class="sort-button" type="button">Total events <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            <th scope="col" data-sort-type="number"><button class="sort-button" type="button"><?= $showMailboxes ? 'IP addresses' : 'Mailboxes' ?> <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                            <th scope="col" data-sort-type="text"><button class="sort-button" type="button">Last seen <span class="sort-indicator" aria-hidden="true">↕</span></button></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($visibleRows as $item): ?>
                            <tr>
                                <td data-sort-value="<?= e($showMailboxes ? $item['mailbox'] : $item['ip']) ?>">
                                    <?php if ($showMailboxes): ?>
                                        <a class="ip-link" href="?mailbox=<?= rawurlencode($item['mailbox']) ?>"><?= e($item['mailbox']) ?></a>
                                    <?php else: ?>
                                        <a class="ip-link" href="?ip=<?= rawurlencode($item['ip']) ?>"><?= e($item['ip']) ?></a>
                                    <?php endif; ?>
                                </td>
                                <td data-sort-value="<?= $item['records'] ?>"><?= number_format($item['records']) ?></td>
                                <td data-sort-value="<?= $item['successful_events'] ?>"><?= number_format($item['successful_events']) ?></td>
                                <td data-sort-value="<?= $item['failed_events'] ?>"><?= number_format($item['failed_events']) ?></td>
                                <td data-sort-value="<?= $item['total_events'] ?>"><?= number_format($item['total_events']) ?></td>
                                <td data-sort-value="<?= $showMailboxes ? $item['ip_count'] : $item['mailbox_count'] ?>"><?= number_format($showMailboxes ? $item['ip_count'] : $item['mailbox_count']) ?></td>
                                <td data-sort-value="<?= e($item['last_seen']) ?>"><?= e($item['last_seen'] ?: 'Unknown') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav class="mt-3" aria-label="Report pages">
                    <ul class="pagination justify-content-center mb-0">
                        <li class="page-item<?= $currentPage <= 1 ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e(pageUrl(max(1, $currentPage - 1), null, null, $showMailboxes ? 'mailboxes' : null)) ?>">Previous</a>
                        </li>
                        <li class="page-item disabled"><span class="page-link">Page <?= number_format($currentPage) ?> of <?= number_format($totalPages) ?> (<?= number_format($pageStart) ?>–<?= number_format($pageEnd) ?> of <?= number_format($totalRows) ?>)</span></li>
                        <li class="page-item<?= $currentPage >= $totalPages ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e(pageUrl(min($totalPages, $currentPage + 1), null, null, $showMailboxes ? 'mailboxes' : null)) ?>">Next</a>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
            <?php if (!$overview): ?><div class="alert alert-info mt-3">No <?= $showMailboxes ? 'mailbox' : 'IP' ?> records available in the report.</div><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <footer class="text-center text-secondary small mt-5">Mail Login Report</footer>
</main>
<script>
document.querySelectorAll('table[data-sortable] .sort-button').forEach((button) => {
    button.addEventListener('click', () => {
        const table = button.closest('table');
        const header = button.closest('th');
        const column = Array.from(header.parentElement.children).indexOf(header);
        const direction = table.dataset.sortColumn === String(column) && table.dataset.sortDirection === 'asc'
            ? 'desc'
            : 'asc';
        const multiplier = direction === 'asc' ? 1 : -1;
        const type = header.dataset.sortType;
        const body = table.tBodies[0];
        const rows = Array.from(body.rows);

        rows.sort((a, b) => {
            const left = a.cells[column].dataset.sortValue ?? a.cells[column].textContent.trim();
            const right = b.cells[column].dataset.sortValue ?? b.cells[column].textContent.trim();
            if (type === 'number') {
                return (Number(left) - Number(right)) * multiplier;
            }
            return left.localeCompare(right, undefined, { numeric: true, sensitivity: 'base' }) * multiplier;
        });

        rows.forEach((row) => body.appendChild(row));
        table.dataset.sortColumn = String(column);
        table.dataset.sortDirection = direction;
        table.querySelectorAll('thead th').forEach((th) => {
            th.setAttribute('aria-sort', 'none');
            th.querySelector('.sort-indicator').textContent = '↕';
        });
        header.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
        button.querySelector('.sort-indicator').textContent = direction === 'asc' ? '▲' : '▼';
    });
});
</script>
</body>
</html>
