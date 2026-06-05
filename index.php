<?php
/**
 * index.php
 * File utama eksekusi GA Scheduler via PHP CLI
 */

// 1. Impor semua file logika yang dibutuhkan
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/GAScheduler.php';
require_once __DIR__ . '/GAGenerator.php';

// Pastikan skrip ini dijalankan hanya lewat CLI (Terminal)
if (php_sapi_name() !== 'cli') {
    die("Maaf, skrip ini hanya dapat dijalankan melalui Terminal / CLI.\n");
}

gaLog("=== MEMULAI SISTEM PENJADWALAN GA ===");

// 2. Inisialisasi Koneksi Database & Komponen GA
try {
    $pdo       = getDB();
    $scheduler = new GAScheduler();
    $generator = new GAGenerator($pdo);
} catch (Exception $e) {
    gaLog("Inisialisasi gagal: " . $e->getMessage(), "FATAL");
    exit(1);
}

// 3. Ambil Skenario Berdasarkan Argumen CLI atau Default (SCN_1)
// Kita bisa memilih skenario saat mengetik perintah nanti
$chosenScenario = $argv[1] ?? SCN_1; 

if (!in_array($chosenScenario, ALL_SCENARIOS)) {
    gaLog("Skenario '{$chosenScenario}' tidak valid. Pilih: SCN_1, SCN_2A, SCN_2B, atau SCN_3", "ERROR");
    exit(1);
}

$config    = getScenarioConfig($chosenScenario);
$batchCode = generateBatchCode($pdo, $chosenScenario);

gaLog("Batch Code Terbuat: {$batchCode}");
gaLog("Menjalankan Skenario: {$chosenScenario}");

// 4. Ambil Antrean Work Order dari Database
$woIds = $generator->getWoIds();
if (empty($woIds)) {
    gaLog("Tidak ada Work Order (stat_confirm=0) yang perlu dijadwalkan.", "WARN");
    exit(0);
}

gaLog("Ditemukan " . count($woIds) . " WO yang akan dijadwalkan.");

// 5. Inisialisasi Populasi Awal (Kromosom Acak)
$population = [];
gaLog("Membentuk populasi awal sebesar " . GA_POPULATION_SIZE . " kromosom...");

for ($i = 0; $i < GA_POPULATION_SIZE; $i++) {
    $chromosome = $woIds;
    shuffle($chromosome); // Acak urutan pengerjaan WO
    
    // Hitung linimasa jadwal & simpan ke populasi
    $schedule = $generator->buildSchedule($chromosome, $config);
    $population[] = $schedule;
}

// 6. Evaluasi Populasi (Mencari Jadwal Terbaik di Generasi Pertama)
usort($population, static function($a, $b) use ($scheduler) {
    return $scheduler->evaluate($b) <=> $scheduler->evaluate($a);
});

$bestSchedule = $population[0];
gaLog("Hasil Awal: " . $scheduler->summarize($bestSchedule));

// =================================================================
// KELANJUTAN LOGIKA GA (Crossover & Mutation) AKAN BERPROSES DI SINI
// =================================================================

gaLog("=== SIMULASI GA SELESAI ===");