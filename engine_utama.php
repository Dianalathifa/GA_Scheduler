<?php
/**
 * engine_utama.php
 * Controller Utama GA Scheduler
 *
 * Dipanggil dari:
 * - CLI manual  : php engine_utama.php --scenario=all --run_by=admin
 * - Scriptcase  : via exec() atau Blank Application form
 *
 * Parameter:
 *   --scenario  : SCN-1 | SCN-2A | SCN-2B | SCN-3 | all (default: all)
 *   --run_by    : username PPIC (default: system)
 *   --wo_ids    : opsional, filter WO tertentu: 50,51,52
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/GAGenerator.php';
require_once __DIR__ . '/GAScheduler.php';
require_once __DIR__ . '/GAEvolusi.php';

// ============================================================
// PARSE ARGUMENTS
// ============================================================
$opts = getopt('', ['scenario:', 'run_by:', 'wo_ids:', 'base_batch_id:']);

$scenarioArg  = $opts['scenario']      ?? 'all';
$runBy        = $opts['run_by']        ?? 'system';
$woIdsArg     = $opts['wo_ids']        ?? '';
$baseBatchId  = (int) ($opts['base_batch_id'] ?? 0);

// Tentukan skenario yang akan dijalankan
if ($scenarioArg === 'all') {
    $scenarios = ALL_SCENARIOS;
} else {
    $scenarios = array_map('trim', explode(',', strtoupper($scenarioArg)));
    $scenarios = array_filter($scenarios, static function (string $s): bool {
        return in_array($s, ALL_SCENARIOS, true);
    });
}

if (empty($scenarios)) {
    gaLog("ERROR: Scenario tidak valid: {$scenarioArg}. Gunakan: " . implode(', ', ALL_SCENARIOS), 'ERROR');
    exit(1);
}

gaLog('========================================================');
gaLog("GA Scheduler dijalankan oleh: {$runBy}");
gaLog('Skenario: ' . implode(', ', $scenarios));
if ($baseBatchId > 0) {
    gaLog("Mode RE-RUN: Base batch #{$baseBatchId} — slot terkunci PPIC akan dipertahankan");
}
gaLog('========================================================');

$timeStart = microtime(true);

// ============================================================
// INISIALISASI
// ============================================================
try {
    $pdo = getDB();
} catch (Throwable $e) {
    gaLog('Koneksi DB gagal: ' . $e->getMessage(), 'FATAL');
    exit(1);
}

$generator = new GAGenerator($pdo, $baseBatchId);
$scheduler = new GAScheduler();
$evolusi   = new GAEvolusi($generator, $scheduler);

// Cek apakah ada WO
$woIds = $generator->getWoIds();
if (empty($woIds)) {
    gaLog('Tidak ada WO stat_confirm=0. Proses dihentikan.', 'WARN');
    echo json_encode(['status' => 'no_wo', 'message' => 'Tidak ada WO yang perlu dijadwalkan']);
    exit(0);
}

gaLog('Total WO yang dijadwalkan: ' . count($woIds));
if ($baseBatchId > 0) {
    gaLog('Proses terkunci PPIC (tidak akan digeser GA): ' . $generator->getPpicLockedCount());
}

// ============================================================
// JALANKAN GA PER SKENARIO
// ============================================================
$results = [];

foreach ($scenarios as $scenario) {
    gaLog("──── Mulai skenario: {$scenario} ────");

    try {
        $config = getScenarioConfig($scenario);
        $result = $evolusi->run($config);

        // Simpan ke database
        $batchId = saveToDB($pdo, $scenario, $runBy, $result, $woIds);

        $results[$scenario] = [
            'status'       => 'success',
            'ga_batch_id'  => $batchId,
            'fitness'      => $result['best_fitness'],
            'generations'  => $result['generations_run'],
            'stats'        => $result['stats'],
        ];

        gaLog("✓ {$scenario} selesai. batch_id={$batchId}, {$result['stats']}");

    } catch (Throwable $e) {
        gaLog("ERROR di skenario {$scenario}: " . $e->getMessage(), 'ERROR');
        gaLog($e->getTraceAsString(), 'ERROR');
        $results[$scenario] = [
            'status'  => 'error',
            'message' => $e->getMessage(),
        ];
    }
}

$elapsed = round(microtime(true) - $timeStart, 2);
gaLog("GA selesai. Total waktu: {$elapsed} detik");
gaLog('========================================================');

// Output JSON untuk Scriptcase
echo json_encode([
    'status'    => 'done',
    'elapsed_s' => $elapsed,
    'results'   => $results,
], JSON_PRETTY_PRINT);

exit(0);

// ============================================================
// HELPER: Simpan Hasil GA ke DB
// ============================================================
function saveToDB(
    PDO    $pdo,
    string $scenario,
    string $runBy,
    array  $result,
    array  $woIds
): int {
    $pdo->beginTransaction();

    try {
        $schedule  = $result['best_schedule'];
        // GANTI MENJADI INI:
        $batchCode = 'SIM-' . strtoupper($scenario) . '-' . date('Ymd-His') . '-' . str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT);
        // Hitung statistik
        $totalWo   = count($woIds);
        $lateWo    = 0;
        foreach ($schedule['wo_summary'] ?? [] as $s) {
            if (!empty($s['finish_ts']) && !empty($s['duedate_ts'])
                && $s['finish_ts'] > $s['duedate_ts']
            ) {
                $lateWo++;
            }
        }

        // ── Supersede batch DRAFT lama untuk skenario yang sama ──
        $pdo->prepare("
            UPDATE " . DB_TMPRD . ".ga_run_batch
            SET status = 'SUPERSEDED', update_log = NOW()
            WHERE scenario_id = ? AND status = 'DRAFT'
        ")->execute([$scenario]);

        // ── INSERT ga_run_batch ──
        $stmtBatch = $pdo->prepare("
            INSERT INTO " . DB_TMPRD . ".ga_run_batch
                (batch_code, scenario_id, run_by, fitness_score, ga_generations,
                 total_wo, total_late_wo, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'DRAFT')
        ");
        $stmtBatch->execute([
            $batchCode,
            $scenario,
            $runBy,
            $result['best_fitness'],
            $result['generations_run'],
            $totalWo,
            $lateWo,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        // ── INSERT ga_schedule (per proses per WO) ──
        $stmtSch = $pdo->prepare("
            INSERT INTO " . DB_TMPRD . ".ga_schedule
                (ga_batch_id, wo_id, wopc_id, wo_no, duedate, is_vvip,
                 process_seq, process_id, machine_id,
                 qty_plan, qty_per_hour, duration_min,
                 start_plan, end_plan, shift_id,
                 is_overtime, is_sunday, is_locked, is_subkon,
                 subkon_vendor_id, batch_group_id)
            VALUES
                (?, ?, ?, ?, ?, ?,
                 ?, ?, ?,
                 ?, ?, ?,
                 ?, ?, ?,
                 ?, ?, ?, ?,
                 ?, ?)
        ");

        foreach ($schedule['processes'] as $proc) {
            $woId  = $proc['wo_id'];
            $woSum = $schedule['wo_summary'][$woId] ?? [];

            // Ambil wo_no dari generator (akses via DB langsung)
            // wo_no dan duedate sudah tersedia dari schedule jika disimpan di summary
            // Untuk versi ini, kita skip dan bisa di-enrich di ga_api.php via JOIN

            $stmtSch->execute([
                $batchId,
                $woId,
                $proc['wopc_id'],
                null,   // wo_no → di-enrich saat read
                $woSum['duedate_ts'] ? date('Y-m-d H:i:s', $woSum['duedate_ts']) : null,
                $woSum['is_vvip'] ? 1 : 0,
                $proc['process_seq'],
                $proc['process_id'],
                $proc['machine_id'],
                $proc['qty_plan'],
                $proc['qty_per_hour'],
                $proc['duration_min'],
                date('Y-m-d H:i:s', $proc['start_plan']),
                date('Y-m-d H:i:s', $proc['end_plan']),
                $proc['shift_id'],
                $proc['is_overtime'] ? 1 : 0,
                $proc['is_sunday']   ? 1 : 0,
                $proc['is_locked']   ? 1 : 0,
                $proc['is_subkon']   ? 1 : 0,
                $proc['subkon_vendor_id'],
                $proc['batch_group_id'],
            ]);
        }

        // Enrich wo_no dari prd_wo
        $pdo->prepare("
            UPDATE " . DB_TMPRD . ".ga_schedule gs
            JOIN " . DB_TMPRD . ".prd_wo pw ON gs.wo_id = pw.wo_id
            SET gs.wo_no = pw.wo_no
            WHERE gs.ga_batch_id = ?
        ")->execute([$batchId]);

        $pdo->commit();

        return $batchId;

    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}