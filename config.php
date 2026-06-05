<?php
/**
 * config.php
 * Konfigurasi utama GA Scheduler
 * Sistem Penjadwalan Produksi Cerdas - Offset Printing & Packaging
 * PHP 7.4 | MySQL 8.0
 */
// use PDO;
// use InvalidArgumentException;
// use RuntimeException;
// ============================================================
// DATABASE
// ============================================================
define('DB_HOST',    '103.79.247.146');
define('DB_PORT',    '23306');
define('DB_USER',    'erptmo');      // ← Ganti
define('DB_PASS',    'erptmo');  // ← Ganti
define('DB_CHARSET', 'utf8mb4');

define('DB_TMSDI', 'tmsdi');
define('DB_TMPRD', 'tmprd');
define('DB_TMMST', 'tmmst');

// ============================================================
// SHIFT IDs PRODUKSI (emp_type_id=2, tmmst.m_shifts)
// Data dari m_shifts_details:
//   shift_id=1 : 05:00-13:15, break 09:30-10:00 (Shift 1 reguler lama)
//   shift_id=2 : 13:15-21:15, break 17:30-18:00 (Shift 2 / Lembur 1)
//   shift_id=3 : 21:15-05:00(+1), break 01:30-02:00 (Shift 3 / Lembur 2)
//   shift_id=4 : 07:30-16:30, break 12:00-13:00 (Shift Reguler utama)
// ============================================================
define('SHIFT_REGULER_ID', 4);   // Wajib - Shift Reguler 07:30-16:30
define('SHIFT_LEMBUR1_ID', 2);   // Opsional - Lembur 13:15-21:15
define('SHIFT_LEMBUR2_ID', 3);   // Opsional - Lembur berat 21:15-05:00

// Hari Minggu tidak ada data di m_shifts_details → default tidak bekerja
define('ALLOW_SUNDAY_DEFAULT', false);

// H-1 buffer: proses terakhir harus selesai 1 hari sebelum duedate
define('DUEDATE_BUFFER_HOURS', 24);

// Batas mundur pencarian slot kosong (hari)
define('GA_MAX_LOOKBACK_DAYS', 90);

// ============================================================
// GA PARAMETERS
// ============================================================
define('GA_POPULATION_SIZE', 60);
define('GA_MAX_GENERATIONS', 500);
define('GA_ELITISM_RATE',    0.10);   // 10% kromosom terbaik langsung lolos
define('GA_MUTATION_RATE',   0.10);   // Probabilitas swap mutation
define('GA_CROSSOVER_RATE',  0.80);   // Probabilitas OX crossover
define('GA_TOURNAMENT_SIZE', 3);      // Ukuran tournament selection

// ============================================================
// FITNESS PENALTIES
// ============================================================
define('FITNESS_BASE_SCORE',       10000);
define('PENALTY_LATE_PER_HOUR',     -100);  // Per jam terlambat dari duedate
define('PENALTY_SHIFT2_PER_WO',      -50);  // Per WO yang pakai Shift 2
define('PENALTY_SHIFT3_PER_WO',     -100);  // Per WO yang pakai Shift 3
define('PENALTY_SUNDAY_PER_WO',     -500);  // Per WO yang kerja hari Minggu
define('PENALTY_OVERLAP_HARD',     -5000);  // Per kejadian overlap mesin
define('VVIP_PENALTY_MULTIPLIER',      5);  // Penalti VVIP = 5x lebih besar

// ============================================================
// SCENARIO CODES
// ============================================================
define('SCN_1',  'SCN-1');   // Efisiensi: hanya Shift Reguler, no Sunday
define('SCN_2A', 'SCN-2A');  // Lembur + Minggu: Shift 1+2+3, boleh Minggu
define('SCN_2B', 'SCN-2B');  // Lembur biasa: Shift 1+2+3, no Minggu
define('SCN_3',  'SCN-3');   // Subkon: proses tertentu ke vendor, Shift Reguler

define('ALL_SCENARIOS', [SCN_1, SCN_2A, SCN_2B, SCN_3]);

// ============================================================
// LOGGING
// ============================================================
define('LOG_FILE', __DIR__ . '/Logs/ga_scheduler.log');
define('LOG_ENABLED', true);

// ============================================================
// DB CONNECTION (singleton)
// ============================================================
function getDB(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dsn = sprintf(
        'mysql:host=%s;port=%s;charset=%s',
        DB_HOST, DB_PORT, DB_CHARSET
    );

    try {
        // Tambahkan backslash sebelum PDO
        $pdo = new \PDO($dsn, DB_USER, DB_PASS, [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        return $pdo;
    // Tambahkan backslash sebelum PDOException dan RuntimeException
        } catch (\PDOException $e) {
            gaLog('FATAL DB connection failed: ' . $e->getMessage(), 'FATAL');
            throw new \RuntimeException('FATAL DB connection failed: ' . $e->getMessage());
        }
}

// ============================================================
// LOGGING HELPER
// ============================================================
function gaLog(string $msg, string $level = 'INFO'): void
{
    if (!LOG_ENABLED) return;

    $line = sprintf("[%s] [%s] %s\n", date('Y-m-d H:i:s'), $level, $msg);

    if (LOG_FILE) {
        file_put_contents(LOG_FILE, $line, FILE_APPEND | LOCK_EX);
    }

    if (php_sapi_name() === 'cli') {
        echo $line;
    }
}

// ============================================================
// SCENARIO CONFIG FACTORY
// Menentukan shift yang boleh dipakai dan aturan per skenario
// ============================================================
function getScenarioConfig(string $scenario): array
{
    $base = [
        'scenario'        => $scenario,
        'allowed_shifts'  => [SHIFT_REGULER_ID],
        'allow_sunday'    => false,
        'allow_lembur'    => false,
        'allow_subkon'    => false,
    ];

    switch ($scenario) {
        case SCN_1:
            // Efisiensi murni: hanya Shift Reguler, tidak ada lembur, tidak ada Minggu
            return $base;

        case SCN_2A:
            // Kecepatan maksimal: semua shift + boleh Minggu
            return array_merge($base, [
                'allowed_shifts' => [SHIFT_REGULER_ID, SHIFT_LEMBUR1_ID, SHIFT_LEMBUR2_ID],
                'allow_sunday'   => true,
                'allow_lembur'   => true,
            ]);

        case SCN_2B:
            // Lembur hari biasa: semua shift tapi TIDAK boleh Minggu
            return array_merge($base, [
                'allowed_shifts' => [SHIFT_REGULER_ID, SHIFT_LEMBUR1_ID, SHIFT_LEMBUR2_ID],
                'allow_lembur'   => true,
            ]);

        case SCN_3:
            // Subkon: Shift Reguler saja, proses subkon diabaikan dari slot mesin
            return array_merge($base, [
                'allow_subkon' => true,
            ]);

        default:
            throw new InvalidArgumentException("Unknown scenario: {$scenario}");
    }
}

// ============================================================
// BATCH CODE GENERATOR
// Format: SIM-YYYYMMDD-NNN (NNN = counter per hari)
// ============================================================
function generateBatchCode(PDO $pdo, string $scenario): string
{
    $date  = date('Ymd');
    $prefix = "SIM-{$date}";

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM " . DB_TMPRD . ".ga_run_batch
         WHERE batch_code LIKE :prefix"
    );
    $stmt->execute([':prefix' => $prefix . '%']);
    $count = (int) $stmt->fetchColumn();

    return sprintf('%s-%03d-%s', $prefix, $count + 1, $scenario);
}