<?php
/**
 * ga_api.php
 * REST API untuk Gantt Chart D&D
 *
 * Dipanggil via AJAX dari gantt.html (iframe Scriptcase)
 *
 * Actions:
 *   GET  ?action=get_batches              → list semua DRAFT batch
 *   GET  ?action=get_schedule&batch_id=X  → detail jadwal (dengan filter)
 *   GET  ?action=get_filter_options       → opsi filter (mesin, proses)
 *   POST ?action=update_slot              → update start/end setelah drag
 *   POST ?action=lock_slot               → toggle is_locked pada proses
 *   POST ?action=confirm                 → konfirmasi skenario → deploy ke real
 *   POST ?action=run_engine              → trigger GA dari browser (via exec)
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$action = $_REQUEST['action'] ?? '';

try {
    $pdo = getDB();

    switch ($action) {
        case 'get_batches':
            getBatches($pdo);
            break;

        case 'get_schedule':
            // Ambil semua parameter GET di sini
            $batchId    = (int) ($_GET['batch_id'] ?? 0);
            $machines   = $_GET['machines']    ?? [];
            $processIds = $_GET['process_ids'] ?? [];
            $woNo       = trim($_GET['wo_no']  ?? '');
            $dateFrom   = $_GET['date_from']   ?? '';
            $dateTo     = $_GET['date_to']     ?? '';
            
            getSchedule($pdo, $batchId, $machines, $processIds, $woNo, $dateFrom, $dateTo);
            break;

        case 'get_filter_options':
            $batchId = (int) ($_GET['batch_id'] ?? 0);
            getFilterOptions($pdo, $batchId);
            break;

        case 'update_slot':
            updateSlot($pdo);
            break;

        case 'lock_slot':
            lockSlot($pdo);
            break;

        case 'confirm':
            confirmScenario($pdo);
            break;

        case 'get_locked_count':
            // Ambil parameter GET di sini sebelum masuk fungsi
            $batchId = (int) ($_GET['batch_id'] ?? 0);
            getLockedCount($pdo, $batchId);
            break;

        case 'run_engine':
            runEngine();
            break;

        case 'rerun_engine':
            rerunEngine($pdo);
            break;

        default:
            jsonError('Action tidak dikenal: ' . $action, 400);
    }

} catch (Throwable $e) {
    gaLog('API Error [' . $action . ']: ' . $e->getMessage(), 'ERROR');
    jsonError('Server error: ' . $e->getMessage(), 500);
}

// ============================================================
// GET: DAFTAR BATCH DRAFT
// ============================================================
function getBatches(PDO $pdo): void
{
    $rows = $pdo->query("
        SELECT
            b.ga_batch_id,
            b.batch_code,
            b.scenario_id,
            b.run_by,
            b.run_at,
            b.fitness_score,
            b.total_wo,
            b.total_late_wo,
            b.status,
            b.confirmed_by,
            b.confirmed_at,
            b.notes
        FROM " . DB_TMPRD . ".ga_run_batch b
        WHERE b.status IN ('DRAFT', 'CONFIRMED')
        ORDER BY b.run_at DESC
        LIMIT 50
    ")->fetchAll();

    jsonOk($rows);
}

// ============================================================
// GET: DETAIL JADWAL DENGAN FILTER
// ============================================================
// ============================================================
// GET: DETAIL JADWAL DENGAN FILTER
// ============================================================
function getSchedule(
    PDO $pdo,
    int $batchId,
    array $machines,
    array $processIds,
    string $woNo,
    string $dateFrom,
    string $dateTo
): void {
    if (!$batchId) {
        jsonError('batch_id diperlukan', 400);
        return;
    }

    // Base query — JOIN ke m_machine dan m_process untuk nama
    $sql = "
        SELECT
            gs.ga_sch_id,
            gs.ga_batch_id,
            gs.wo_id,
            gs.wopc_id,
            gs.wo_no,
            gs.duedate,
            gs.is_vvip,
            gs.process_seq,
            gs.process_id,
            COALESCE(mp.process_name, CONCAT('Proses #', gs.process_id)) AS process_name,
            gs.machine_id,
            COALESCE(mm.machine_name, CONCAT('Mesin #', gs.machine_id)) AS machine_name,
            gs.qty_plan,
            gs.qty_per_hour,
            gs.duration_min,
            gs.start_plan,
            gs.end_plan,
            gs.shift_id,
            gs.is_overtime,
            gs.is_sunday,
            gs.is_locked,
            gs.is_subkon,
            gs.subkon_vendor_id,
            COALESCE(sv.vendor_name, '') AS subkon_vendor_name,
            gs.batch_group_id,
            gs.update_log
        FROM " . DB_TMPRD . ".ga_schedule gs
        LEFT JOIN " . DB_TMMST . ".m_process mp  ON gs.process_id  = mp.process_id
        LEFT JOIN " . DB_TMMST . ".m_machine mm  ON gs.machine_id  = mm.machine_id
        LEFT JOIN " . DB_TMMST . ".m_vendor sv ON gs.subkon_vendor_id = sv.vendor_id
        WHERE gs.ga_batch_id = :batch_id
    ";

    $params = [':batch_id' => $batchId];

    // Filter mesin
    if (!empty($machines)) {
        $placeholders = implode(',', array_map(static fn($i) => ":m{$i}", array_keys($machines)));
        $sql .= " AND gs.machine_id IN ({$placeholders})";
        foreach ($machines as $i => $mid) {
            $params[":m{$i}"] = (int) $mid;
        }
    }

    // Filter proses
    if (!empty($processIds)) {
        $placeholders = implode(',', array_map(static fn($i) => ":p{$i}", array_keys($processIds)));
        $sql .= " AND gs.process_id IN ({$placeholders})";
        foreach ($processIds as $i => $pid) {
            $params[":p{$i}"] = (int) $pid;
        }
    }

    // Filter WO No
    if ($woNo !== '') {
        $sql .= " AND gs.wo_no LIKE :wo_no";
        $params[':wo_no'] = '%' . $woNo . '%';
    }

    // Filter tanggal
    if ($dateFrom !== '') {
        $sql .= " AND gs.end_plan >= :date_from";
        $params[':date_from'] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '') {
        $sql .= " AND gs.start_plan <= :date_to";
        $params[':date_to'] = $dateTo . ' 23:59:59';
    }

    $sql .= " ORDER BY gs.machine_id, gs.start_plan ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Tambahkan flag warning jika melewati duedate
    foreach ($rows as &$row) {
        $row['is_late'] = 0;
        if (!empty($row['duedate']) && !empty($row['end_plan'])) {
            $row['is_late'] = (strtotime($row['end_plan']) > strtotime($row['duedate'])) ? 1 : 0;
        }
    }

    jsonOk($rows);
}

// ============================================================
// GET: OPSI FILTER (mesin & proses unik dalam batch)
// ============================================================
function getFilterOptions(PDO $pdo, int $batchId): void
{
    if (!$batchId) {
        jsonError('batch_id diperlukan', 400);
        return;
    }

    // Mesin unik
    $machines = $pdo->prepare("
        SELECT DISTINCT gs.machine_id,
            COALESCE(mm.machine_name, CONCAT('Mesin #', gs.machine_id)) AS machine_name
        FROM " . DB_TMPRD . ".ga_schedule gs
        LEFT JOIN " . DB_TMMST . ".m_machine mm ON gs.machine_id = mm.machine_id
        WHERE gs.ga_batch_id = ? AND gs.machine_id IS NOT NULL
        ORDER BY machine_name
    ");
    $machines->execute([$batchId]);

    // Proses unik
    $processes = $pdo->prepare("
        SELECT DISTINCT gs.process_id,
            COALESCE(mp.process_name, CONCAT('Proses #', gs.process_id)) AS process_name
        FROM " . DB_TMPRD . ".ga_schedule gs
        LEFT JOIN " . DB_TMMST . ".m_process mp ON gs.process_id = mp.process_id
        WHERE gs.ga_batch_id = ? AND gs.process_id IS NOT NULL
        ORDER BY process_name
    ");
    $processes->execute([$batchId]);

    jsonOk([
        'machines'   => $machines->fetchAll(),
        'processes'  => $processes->fetchAll(),
    ]);
}

// ============================================================
// POST: UPDATE SLOT SETELAH DRAG & DROP
// ============================================================
function updateSlot(PDO $pdo): void
{
    $body = json_decode(file_get_contents('php://input'), true) ?? [];

    $gaSchId    = (int)    ($body['ga_sch_id']  ?? 0);
    $startPlan  = (string) ($body['start_plan'] ?? '');
    $endPlan    = (string) ($body['end_plan']   ?? '');
    $updatedBy  = (string) ($body['updated_by'] ?? 'ppic');

    if (!$gaSchId || !$startPlan || !$endPlan) {
        jsonError('ga_sch_id, start_plan, end_plan diperlukan', 400);
        return;
    }

    // Cek apakah proses ini terkunci
    $check = $pdo->prepare("SELECT is_locked, is_locked FROM " . DB_TMPRD . ".ga_schedule WHERE ga_sch_id = ?");
    $check->execute([$gaSchId]);
    $row = $check->fetch();

    if (!$row) {
        jsonError('ga_sch_id tidak ditemukan', 404);
        return;
    }
    if ($row['is_locked']) {
        jsonError('Proses ini terkunci (is_locked=1), tidak bisa digeser', 403);
        return;
    }

    // Hitung durasi baru
    $durationMin = (int) ceil((strtotime($endPlan) - strtotime($startPlan)) / 60);

    // Deteksi hari Minggu
    $isSunday = ((int) date('N', strtotime($startPlan)) === 7) ? 1 : 0;

    $stmt = $pdo->prepare("
        UPDATE " . DB_TMPRD . ".ga_schedule
        SET start_plan   = ?,
            end_plan     = ?,
            duration_min = ?,
            is_sunday    = ?,
            update_log   = NOW()
        WHERE ga_sch_id = ?
    ");
    $stmt->execute([$startPlan, $endPlan, $durationMin, $isSunday, $gaSchId]);

    gaLog("Slot updated: ga_sch_id={$gaSchId}, start={$startPlan}, end={$endPlan}, by={$updatedBy}");

    jsonOk(['updated' => true, 'ga_sch_id' => $gaSchId]);
}

// ============================================================
// POST: LOCK / UNLOCK PROSES
// ============================================================
function lockSlot(PDO $pdo): void
{
    $body = json_decode(file_get_contents('php://input'), true) ?? [];

    $gaSchId   = (int)  ($body['ga_sch_id'] ?? 0);
    $isLocked  = (int)  ($body['is_locked'] ?? 1);  // 1=kunci, 0=buka
    $lockedBy  = (string)($body['locked_by'] ?? 'ppic');

    if (!$gaSchId) {
        jsonError('ga_sch_id diperlukan', 400);
        return;
    }

    $stmt = $pdo->prepare("
        UPDATE " . DB_TMPRD . ".ga_schedule
        SET is_locked = ?, update_log = NOW()
        WHERE ga_sch_id = ?
    ");
    $stmt->execute([$isLocked ? 1 : 0, $gaSchId]);

    $action = $isLocked ? 'dikunci' : 'dibuka';
    gaLog("Slot {$action}: ga_sch_id={$gaSchId}, by={$lockedBy}");

    jsonOk(['updated' => true, 'ga_sch_id' => $gaSchId, 'is_locked' => $isLocked]);
}

// ============================================================
// POST: CONFIRM SKENARIO → DEPLOY KE prd_wo_process
// ============================================================
function confirmScenario(PDO $pdo): void
{
    $body = json_decode(file_get_contents('php://input'), true) ?? [];

    $batchId     = (int)    ($body['ga_batch_id']  ?? 0);
    $confirmedBy = (string) ($body['confirmed_by'] ?? 'ppic');

    if (!$batchId) {
        jsonError('ga_batch_id diperlukan', 400);
        return;
    }

    // Cek batch ada dan masih DRAFT
    $batch = $pdo->prepare("
        SELECT ga_batch_id, scenario_id, status
        FROM " . DB_TMPRD . ".ga_run_batch
        WHERE ga_batch_id = ?
    ");
    $batch->execute([$batchId]);
    $batchRow = $batch->fetch();

    if (!$batchRow) {
        jsonError('Batch tidak ditemukan', 404);
        return;
    }
    if ($batchRow['status'] !== 'DRAFT') {
        jsonError('Batch sudah ' . $batchRow['status'] . ', tidak bisa dikonfirmasi ulang', 409);
        return;
    }

    $pdo->beginTransaction();

    try {
        // 1. Ambil semua proses dari ga_schedule yang tidak terkunci bawaan
        $procs = $pdo->prepare("
            SELECT wopc_id, start_plan, end_plan, duration_min, shift_id
            FROM " . DB_TMPRD . ".ga_schedule
            WHERE ga_batch_id = ? AND is_subkon = 0
        ");
        $procs->execute([$batchId]);
        $procRows = $procs->fetchAll();

        // 2. UPDATE prd_wo_process
        $stmtUpdate = $pdo->prepare("
            UPDATE " . DB_TMPRD . ".prd_wo_process
            SET start_plan    = ?,
                end_plan      = ?,
                duration_plan = SEC_TO_TIME(? * 60),
                update_log    = NOW(),
                update_by     = ?
            WHERE wopc_id = ? AND is_completed = 0 AND start_actual IS NULL
        ");

        $updatedCount = 0;
        foreach ($procRows as $p) {
            $stmtUpdate->execute([
                $p['start_plan'],
                $p['end_plan'],
                $p['duration_min'],
                $confirmedBy,
                $p['wopc_id'],
            ]);
            $updatedCount += $stmtUpdate->rowCount();
        }

        // 3. Update stat_confirm=1 untuk semua WO yang ada di batch
        $pdo->prepare("
            UPDATE " . DB_TMPRD . ".prd_wo pw
            JOIN " . DB_TMPRD . ".ga_schedule gs ON gs.wo_id = pw.wo_id
            SET pw.stat_confirm = 1, pw.update_log = NOW(), pw.update_by = ?
            WHERE gs.ga_batch_id = ?
        ")->execute([$confirmedBy, $batchId]);

        // 4. Tandai batch sebagai CONFIRMED
        $pdo->prepare("
            UPDATE " . DB_TMPRD . ".ga_run_batch
            SET status = 'CONFIRMED',
                confirmed_by = ?,
                confirmed_at = NOW()
            WHERE ga_batch_id = ?
        ")->execute([$confirmedBy, $batchId]);

        $pdo->commit();

        gaLog("Skenario {$batchRow['scenario_id']} dikonfirmasi oleh {$confirmedBy}. {$updatedCount} proses diupdate.");

        jsonOk([
            'confirmed'     => true,
            'ga_batch_id'   => $batchId,
            'scenario_id'   => $batchRow['scenario_id'],
            'updated_procs' => $updatedCount,
            'confirmed_by'  => $confirmedBy,
        ]);

    } catch (Throwable $e) {
        $pdo->rollBack();
        gaLog('Confirm error: ' . $e->getMessage(), 'ERROR');
        jsonError('Gagal konfirmasi: ' . $e->getMessage(), 500);
    }
}

// ============================================================
// POST: TRIGGER GA ENGINE DARI BROWSER
// ============================================================
function runEngine(): void
{
    $body      = json_decode(file_get_contents('php://input'), true) ?? [];
    $scenario  = $body['scenario'] ?? 'all';
    $runBy     = $body['run_by']   ?? 'ppic';

    // Validasi
    $allowed = array_merge(ALL_SCENARIOS, ['all']);
    if (!in_array($scenario, $allowed, true)) {
        jsonError('Scenario tidak valid', 400);
        return;
    }

    $phpBin    = '/usr/bin/php';
    $engineFile = escapeshellarg(__DIR__ . '/engine_utama.php');
    $scenArg    = escapeshellarg($scenario);
    $runByArg   = escapeshellarg($runBy);
    $logFile    = escapeshellarg(LOG_FILE);

    $cmd = "{$phpBin} {$engineFile} --scenario={$scenArg} --run_by={$runByArg} >> {$logFile} 2>&1 &";

    exec($cmd);

    gaLog("Engine GA ditrigger dari API: scenario={$scenario}, run_by={$runBy}");

    jsonOk([
        'triggered' => true,
        'message'   => 'GA Engine berjalan di background. Refresh dalam beberapa menit.',
        'scenario'  => $scenario,
    ]);
}

// ============================================================
// POST: RE-RUN GA — PERTAHANKAN SLOT YANG DIKUNCI PPIC
// ============================================================
function rerunEngine(PDO $pdo): void
{
    $body        = json_decode(file_get_contents('php://input'), true) ?? [];
    $batchId     = (int)    ($body['base_batch_id'] ?? 0);
    $scenario    = (string) ($body['scenario']      ?? '');
    $runBy       = (string) ($body['run_by']         ?? 'ppic');

    if (!$batchId) {
        jsonError('base_batch_id diperlukan', 400);
        return;
    }

    // Validasi batch ada
    $batchRow = $pdo->prepare("
        SELECT ga_batch_id, scenario_id, status
        FROM " . DB_TMPRD . ".ga_run_batch
        WHERE ga_batch_id = ?
    ");
    $batchRow->execute([$batchId]);
    $batch = $batchRow->fetch();

    if (!$batch) {
        jsonError('Batch tidak ditemukan', 404);
        return;
    }

    // Pakai skenario dari batch jika tidak dikirim
    if ($scenario === '') {
        $scenario = $batch['scenario_id'];
    }

    // Validasi skenario
    if (!in_array($scenario, ALL_SCENARIOS, true)) {
        jsonError("Scenario tidak valid: {$scenario}", 400);
        return;
    }

    // Hitung berapa proses yang dikunci di batch ini
    $countStmt = $pdo->prepare("
        SELECT COUNT(*) FROM " . DB_TMPRD . ".ga_schedule
        WHERE ga_batch_id = ? AND is_locked = 1
    ");
    $countStmt->execute([$batchId]);
    $lockedCount = (int) $countStmt->fetchColumn();

    if ($lockedCount === 0) {
        jsonError(
            'Tidak ada proses yang dikunci di batch ini. ' .
            'Kunci minimal 1 proses lewat tombol "Kunci Posisi" di Gantt terlebih dahulu.',
            400
        );
        return;
    }

    // Trigger engine di background dengan base_batch_id
    $phpBin     = '/usr/bin/php';
    $engineFile = escapeshellarg(realpath(__DIR__ . '/../engine_utama.php'));
    $scenArg    = escapeshellarg($scenario);
    $runByArg   = escapeshellarg($runBy);
    $batchArg   = escapeshellarg((string) $batchId);
    $logFile    = escapeshellarg(LOG_FILE);

    $cmd = "{$phpBin} {$engineFile}"
         . " --scenario={$scenArg}"
         . " --run_by={$runByArg}"
         . " --base_batch_id={$batchArg}"
         . " >> {$logFile} 2>&1 &";

    exec($cmd);

    gaLog(sprintf(
        'Re-run GA triggered: batch #%d, scenario=%s, locked=%d, run_by=%s',
        $batchId, $scenario, $lockedCount, $runBy
    ));

    jsonOk([
        'triggered'      => true,
        'base_batch_id'  => $batchId,
        'scenario'       => $scenario,
        'locked_count'   => $lockedCount,
        'message'        => sprintf(
            'GA re-run dimulai. %d proses terkunci akan dipertahankan. ' .
            'Refresh Gantt dalam beberapa menit.',
            $lockedCount
        ),
    ]);
}

// ============================================================
// GET: HITUNG LOCKED ITEMS DI SUATU BATCH
// ============================================================
function getLockedCount(PDO $pdo, int $batchId): void
{
    if (!$batchId) { 
        jsonError('batch_id diperlukan', 400); 
        return; 
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM " . DB_TMPRD . ".ga_schedule
        WHERE ga_batch_id = ? AND is_locked = 1
    ");
    $stmt->execute([$batchId]);
    jsonOk(['locked_count' => (int) $stmt->fetchColumn()]);
}
function jsonOk($data): void
{
    echo json_encode(['status' => 'ok', 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * @SuppressWarnings(PHPMD.ExitExpression)
 */
function jsonError(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit();
}