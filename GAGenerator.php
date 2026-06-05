<?php
/**
 * GAGenerator.php
 * Pembuat Populasi & Backward Scheduler
 *
 * Tugas utama:
 * 1. Load semua WO (stat_confirm=0) dari DB
 * 2. Load slot terkunci (proses yang sedang/sudah berjalan) sebagai blocker mesin
 * 3. Load definisi shift dari m_shifts_details
 * 4. Dari sebuah kromosom (urutan wo_id[]), hitung start_plan & end_plan
 * setiap proses dengan metode Backward Scheduling dari duedate
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/GAScheduler.php'; // --- PERBAIKAN: Import class GAScheduler secara eksplisit ---

class GAGenerator
{
    /** @var PDO */
    private $pdo;

    /** @var array [wo_id => {wo_id, wo_no, qty_order, duedate_ts, is_vvip}] */
    private $wos = [];

    /** @var array [wo_id => [{wopc_id, process_seq, machine_id, qty_plan, ...}]] */
    private $woProcesses = [];

    /** @var array [machine_id => [{start, end, wopc_id, locked}]] */
    private $lockedSlots = [];

    /**
     * Definisi shift yang sudah diparsing:
     * [shift_id => ['rows' => [{shift_day_num, start_time, break_out, break_in, end_time, is_overnight}]]]
     * @var array
     */
    private $shiftDefs = [];

    /** @var array Cache windows per tanggal per scenario agar tidak dihitung ulang */
    private $windowCache = [];

    /**
     * Slot yang dikunci PPIC secara manual via Gantt (is_locked=1 di ga_schedule)
     * Format: [wopc_id => {start, end, machine_id, shift_id}]
     * @var array
     */
    private $ppicLockedSlots = [];

    /**
     * @param PDO $pdo
     * @param int $baseBatchId  ga_batch_id yang sudah dikunci PPIC (0 = tidak ada base)
     */
    public function __construct(PDO $pdo, int $baseBatchId = 0)
    {
        $this->pdo = $pdo;

        // PPIC locks harus diload PERTAMA agar loadProcessesForWO() bisa baca
        if ($baseBatchId > 0) {
            $this->loadPpicLockedSlots($baseBatchId);
        }

        $this->loadWOs();
        $this->loadLockedSlots();
        $this->loadShiftDefinitions();
    }

    /** Berapa proses yang dikunci PPIC (untuk logging) */
    public function getPpicLockedCount(): int
    {
        return count($this->ppicLockedSlots);
    }

    // ================================================================
    // PUBLIC INTERFACE
    // ================================================================

    /** Semua wo_id yang perlu dijadwalkan */
    public function getWoIds(): array
    {
        return array_keys($this->wos);
    }

    /** wo_id yang is_vvip=1 (diletakkan di depan kromosom) */
    public function getVvipWoIds(): array
    {
        return array_keys(array_filter(
            $this->wos,
            static function (array $w): bool { return (bool) $w['is_vvip']; }
        ));
    }

    /**
     * Bangun jadwal lengkap dari satu kromosom + konfigurasi skenario
     *
     * @param  int[]  $chromosome  Urutan wo_id, VVIP sudah di depan
     * @param  array  $config      Hasil getScenarioConfig()
     * @return array {processes, wo_summary, overlaps, machine_timeline}
     */
    public function buildSchedule(array $chromosome, array $config): array
    {
        // Salin locked slots sebagai dasar machine timeline
        $machineTimeline = $this->lockedSlots;
        $processes       = [];
        $woSummary       = [];

        foreach ($chromosome as $woId) {
            if (!isset($this->wos[$woId])) continue;

            $wo    = $this->wos[$woId];
            $procs = $this->woProcesses[$woId] ?? [];

            // Anchor end: duedate dikurangi buffer H-1
            $anchorEnd = $wo['duedate_ts'] - (DUEDATE_BUFFER_HOURS * 3600);

            $woSummary[$woId] = [
                'duedate_ts'  => $wo['duedate_ts'],
                'finish_ts'   => 0,       // diisi setelah proses pertama (seq terbesar)
                'uses_shift2' => false,
                'uses_shift3' => false,
                'uses_sunday' => false,
                'is_vvip'     => $wo['is_vvip'],
            ];

            // Proses dibalik untuk backward scheduling (seq besar dulu)
            $reversedProcs = array_reverse($procs);
            $firstInReverse = true;

            foreach ($reversedProcs as $proc) {
                $wopcId = $proc['wopc_id'];

                // ── Proses TERKUNCI (sedang berjalan / sudah selesai) ──
                if ($proc['is_locked']) {
                    $processes[$wopcId] = $this->buildLockedEntry($woId, $proc);
                    $anchorEnd          = $proc['locked_start'];

                    if ($firstInReverse) {
                        $woSummary[$woId]['finish_ts'] = $proc['locked_end'];
                        $firstInReverse = false;
                    }
                    continue;
                }

                // Hitung durasi dalam detik
                $durationSec = $this->calcDurationSec($proc);

                // ── Proses SUBKON (tidak butuh slot mesin) ──
                if ($proc['is_subkon'] && $config['allow_subkon']) {
                    $slotEnd   = $anchorEnd;
                    $slotStart = $slotEnd - $durationSec;

                    $processes[$wopcId] = [
                        'wo_id'       => $woId,
                        'wopc_id'     => $wopcId,
                        'process_seq' => $proc['process_seq'],
                        'process_id'  => $proc['process_id'],
                        'machine_id'  => null,
                        'qty_plan'    => $proc['qty_plan'],
                        'qty_per_hour' => $proc['qty_per_hour'],
                        'duration_min' => (int) ceil($durationSec / 60),
                        'start_plan'  => $slotStart,
                        'end_plan'    => $slotEnd,
                        'shift_id'    => null,
                        'is_overtime' => false,
                        'is_sunday'   => false,
                        'is_locked'   => false,
                        'is_subkon'   => true,
                        'subkon_vendor_id' => $proc['subkon_vendor_id'],
                        'batch_group_id'   => null,
                        'diecut_id'        => $proc['diecut_id'],
                    ];

                    if ($firstInReverse) {
                        $woSummary[$woId]['finish_ts'] = $slotEnd;
                        $firstInReverse = false;
                    }

                    $anchorEnd = $slotStart;
                    continue;
                }

                // ── Proses NORMAL: cari slot mundur di mesin ──
                $slot = $this->findSlotBackward(
                    (int) $proc['machine_id'],
                    $anchorEnd,
                    $durationSec,
                    $machineTimeline,
                    $config
                );

                $processes[$wopcId] = [
                    'wo_id'        => $woId,
                    'wopc_id'      => $wopcId,
                    'process_seq'  => $proc['process_seq'],
                    'process_id'   => $proc['process_id'],
                    'machine_id'   => $proc['machine_id'],
                    'qty_plan'     => $proc['qty_plan'],
                    'qty_per_hour' => $proc['qty_per_hour'],
                    'duration_min' => (int) ceil($durationSec / 60),
                    'start_plan'   => $slot['start'],
                    'end_plan'     => $slot['end'],
                    'shift_id'     => $slot['shift_id'],
                    'is_overtime'  => $slot['is_overtime'],
                    'is_sunday'    => $slot['is_sunday'],
                    'is_locked'    => false,
                    'is_subkon'    => false,
                    'subkon_vendor_id' => null,
                    'batch_group_id'   => null,
                    'diecut_id'        => $proc['diecut_id'],
                ];

                // Tambahkan ke timeline mesin
                if (!isset($machineTimeline[$proc['machine_id']])) {
                    $machineTimeline[$proc['machine_id']] = [];
                }
                $machineTimeline[$proc['machine_id']][] = [
                    'start'   => $slot['start'],
                    'end'     => $slot['end'],
                    'wopc_id' => $wopcId,
                    'locked'  => false,
                ];

                // Update WO summary flags
                if ($slot['shift_id'] == SHIFT_LEMBUR1_ID) {
                    $woSummary[$woId]['uses_shift2'] = true;
                }
                if ($slot['shift_id'] == SHIFT_LEMBUR2_ID) {
                    $woSummary[$woId]['uses_shift3'] = true;
                }
                if ($slot['is_sunday']) {
                    $woSummary[$woId]['uses_sunday'] = true;
                }

                if ($firstInReverse) {
                    // Proses terakhir (seq terbesar) = finish time WO
                    $woSummary[$woId]['finish_ts'] = $slot['end'];
                    $firstInReverse = false;
                }

                $anchorEnd = $slot['start']; // proses sebelumnya harus selesai sebelum ini mulai
            }
        }

        // Hitung overlap pada timeline akhir
        $overlaps = (new \GAScheduler())->countOverlaps($machineTimeline);
        
        // Virtual Batching: gabung slot Die Cut yang diecut_id-nya sama
        $this->applyVirtualBatching($processes, $machineTimeline);

        return [
            'chromosome'       => $chromosome,
            'processes'        => $processes,
            'wo_summary'       => $woSummary,
            'overlaps'         => $overlaps,
            'machine_timeline' => $machineTimeline,
        ];
    }

    // ================================================================
    // PRIVATE: SLOT FINDER (INTI BACKWARD SCHEDULING)
    // ================================================================

    /**
     * Cari slot kosong untuk durationSec detik pada mesin $machineId,
     * yang paling akhir dimulai dan selesai sebelum $latestEnd.
     *
     * @param  int   $machineId
     * @param  int   $latestEnd    Unix timestamp batas selesai (anchorEnd)
     * @param  int   $durationSec  Durasi yang dibutuhkan (detik)
     * @param  array $timeline     Machine timeline yang sudah ada
     * @param  array $config       Scenario config
     * @return array {start, end, shift_id, is_overtime, is_sunday}
     */
    private function findSlotBackward(
        int $machineId,
        int $latestEnd,
        int $durationSec,
        array &$timeline,
        array $config
    ): array {
        $cursor  = $latestEnd;
        $minDate = $latestEnd - (GA_MAX_LOOKBACK_DAYS * 86400);

        while ($cursor > $minDate) {
            $windows = $this->getWindowsForDay($cursor, $config);

            // Proses window dari yang paling akhir (descending)
            foreach (array_reverse($windows) as $win) {
                $winEnd   = min($win['end_ts'], $cursor);
                $winStart = $win['start_ts'];

                if ($winEnd <= $winStart) continue;
                if ($winEnd - $winStart < $durationSec) continue;

                // Slot bebas dalam window ini setelah dikurangi blocker mesin
                $blocked   = $timeline[$machineId] ?? [];
                $freeSlots = $this->getFreeSlots($winStart, $winEnd, $blocked);

                // Coba dari slot paling akhir (kanan ke kiri)
                foreach (array_reverse($freeSlots) as $free) {
                    $available = $free['end'] - $free['start'];
                    if ($available >= $durationSec) {
                        $slotEnd   = $free['end'];
                        $slotStart = $slotEnd - $durationSec;

                        return [
                            'start'       => $slotStart,
                            'end'         => $slotEnd,
                            'shift_id'    => $win['shift_id'],
                            'is_overtime' => $win['is_overtime'],
                            'is_sunday'   => ((int) date('N', $slotStart) === 7),
                        ];
                    }
                }
            }

            // Geser cursor ke akhir hari sebelumnya
            $cursor = mktime(23, 59, 59, (int)date('n',$cursor), (int)date('j',$cursor)-1, (int)date('Y',$cursor));
        }

        // Fallback terakhir (sangat jarang terjadi)
        gaLog("WARNING: Slot fallback untuk machine_id={$machineId}, durasi=" . ceil($durationSec/60) . " menit", 'WARN');
        return [
            'start'       => $latestEnd - $durationSec,
            'end'         => $latestEnd,
            'shift_id'    => SHIFT_REGULER_ID,
            'is_overtime' => false,
            'is_sunday'   => false,
        ];
    }

    /**
     * Dapatkan sub-slot bebas dalam rentang [start, end]
     * setelah dikurangi semua blocked slot pada mesin
     *
     * @param  int   $start
     * @param  int   $end
     * @param  array $blocked  [{start, end}, ...]
     * @return array [{start, end}, ...]
     */
    private function getFreeSlots(int $start, int $end, array $blocked): array
    {
        $freeSlots = [['start' => $start, 'end' => $end]];

        foreach ($blocked as $block) {
            $newFree = [];
            foreach ($freeSlots as $free) {
                // Tidak ada tumpang tindih
                if ($block['end'] <= $free['start'] || $block['start'] >= $free['end']) {
                    $newFree[] = $free;
                    continue;
                }
                // Sisi kaki yang masih bebas
                if ($block['start'] > $free['start']) {
                    $newFree[] = ['start' => $free['start'], 'end' => $block['start']];
                }
                // Sisi kanan yang masih bebas
                if ($block['end'] < $free['end']) {
                    $newFree[] = ['start' => $block['end'], 'end' => $free['end']];
                }
            }
            $freeSlots = $newFree;
        }

        return $freeSlots;
    }

    /**
     * Dapatkan semua window waktu kerja untuk tanggal yang mengandung $ts
     * berdasarkan konfigurasi skenario.
     *
     * @param  int   $ts     Unix timestamp di dalam hari yang dimaksud
     * @param  array $config Scenario config
     * @return array [{start_ts, end_ts, shift_id, is_overtime}]
     */
    private function getWindowsForDay(int $ts, array $config): array
    {
        $dateStr = date('Y-m-d', $ts);
        $dayNum  = (int) date('N', $ts);   // 1=Senin ... 7=Minggu
        $isSun   = ($dayNum === 7);

        // Skip Minggu jika tidak diizinkan
        if ($isSun && !$config['allow_sunday']) return [];

        // Cache key
        $cacheKey = $dateStr . '|' . $config['scenario'];
        if (isset($this->windowCache[$cacheKey])) {
            return $this->windowCache[$cacheKey];
        }

        $windows = [];

        foreach ($config['allowed_shifts'] as $shiftId) {
            if (!isset($this->shiftDefs[$shiftId])) continue;

            $def = $this->shiftDefs[$shiftId];

            // Cari row yang cocok dengan hari ini
            $row = null;
            foreach ($def['rows'] as $r) {
                if ($r['shift_day_num'] === $dayNum) {
                    $row = $r;
                    break;
                }
            }
            if ($row === null) continue; // Shift ini tidak jalan hari ini

            $startTs = strtotime($dateStr . ' ' . $row['start_time']);
            $endTs   = strtotime($dateStr . ' ' . $row['end_time']);

            // Overnight shift: end_time < start_time → tambah 1 hari
            if ($row['is_overnight']) {
                $endTs += 86400;
            }

            // --- PERBAIKAN REFAKTORING ANTI-ELSE PHPMD ---
            // Pisahkan proses penambahan window tanpa menggunakan else expression
            $hasBreak = ($row['break_out'] !== null && $row['break_in'] !== null);

            if ($hasBreak) {
                $breakOutTs = strtotime($dateStr . ' ' . $row['break_out']);
                $breakInTs  = strtotime($dateStr . ' ' . $row['break_in']);

                // Overnight shift: break bisa lewat tengah malam
                if ($row['is_overnight'] && $breakOutTs < $startTs) {
                    $breakOutTs += 86400;
                    $breakInTs  += 86400;
                }

                $windows[] = [
                    'start_ts'    => $startTs,
                    'end_ts'      => $breakOutTs,
                    'shift_id'    => $shiftId,
                    'is_overtime' => ($shiftId !== SHIFT_REGULER_ID),
                ];
                $windows[] = [
                    'start_ts'    => $breakInTs,
                    'end_ts'      => $endTs,
                    'shift_id'    => $shiftId,
                    'is_overtime' => ($shiftId !== SHIFT_REGULER_ID),
                ];
            }

            if (!$hasBreak) {
                $windows[] = [
                    'start_ts'    => $startTs,
                    'end_ts'      => $endTs,
                    'shift_id'    => $shiftId,
                    'is_overtime' => ($shiftId !== SHIFT_REGULER_ID),
                ];
            }
            // ---------------------------------------------
        }

        // Sort ascending by start
        usort($windows, static function (array $a, array $b): int {
            return $a['start_ts'] <=> $b['start_ts'];
        });

        $this->windowCache[$cacheKey] = $windows;
        return $windows;
    }

    // ================================================================
    // PRIVATE: VIRTUAL BATCHING (Die Cut dengan diecut_id sama)
    // ================================================================

    /**
     * Gabungkan proses Die Cut yang memiliki diecut_id identik dan machine_id sama
     * ke dalam satu slot waktu bersama. Setelah proses cetak selesai, rute masing-masing
     * WO kembali dipisah (tidak dilakukan di sini, sudah terpisah secara natural).
     */
    private function applyVirtualBatching(array &$processes, array &$machineTimeline): void
    {
        // Kelompokkan berdasarkan (machine_id, diecut_id)
        $groups = [];
        foreach ($processes as $wopcId => $proc) {
            if (empty($proc['diecut_id']) || $proc['is_subkon'] || $proc['is_locked']) {
                continue;
            }
            $key = $proc['machine_id'] . '_' . $proc['diecut_id'];
            $groups[$key][] = $wopcId;
        }

        foreach ($groups as $key => $wopcIds) {
            if (count($wopcIds) < 2) continue;

            // Hitung slot gabungan: ambil end_plan terbesar, kalkulasi ulang durasi gabungan
            $maxEnd   = 0;
            $totalQty = 0.0;
            $qph      = 1.0;
            $shiftId  = null;
            $isOT     = false;
            $isSun    = false;

            foreach ($wopcIds as $wopcId) {
                $p = $processes[$wopcId];
                if ($p['end_plan'] > $maxEnd) {
                    $maxEnd  = $p['end_plan'];
                    $shiftId = $p['shift_id'];
                    $isOT    = $p['is_overtime'];
                    $isSun   = $p['is_sunday'];
                }
                $totalQty += (float) $p['qty_plan'];
                $qph       = (float) $p['qty_per_hour'];  // asumsi qph sama (mesin sama)
            }

            // Durasi gabungan (detik)
            $combinedDurSec = (int) ceil(($totalQty / max($qph, 1)) * 3600);
            $batchStart     = $maxEnd - $combinedDurSec;
            $batchGroupId   = 'VBATCH-' . $key;

            foreach ($wopcIds as $wopcId) {
                $processes[$wopcId]['start_plan']     = $batchStart;
                $processes[$wopcId]['end_plan']       = $maxEnd;
                $processes[$wopcId]['batch_group_id'] = $batchGroupId;
                $processes[$wopcId]['duration_min']   = (int) ceil($combinedDurSec / 60);
                $processes[$wopcId]['shift_id']       = $shiftId;
                $processes[$wopcId]['is_overtime']    = $isOT;
                $processes[$wopcId]['is_sunday']      = $isSun;
            }

            // Update machine timeline untuk slot ini (hapus lama, tambah baru)
            $machineId = $processes[$wopcIds[0]]['machine_id'];
            if (isset($machineTimeline[$machineId])) {
                // Hapus slot lama yang terkait dengan wopcIds ini
                $machineTimeline[$machineId] = array_filter(
                    $machineTimeline[$machineId],
                    static function (array $slot) use ($wopcIds): bool {
                        return !in_array($slot['wopc_id'] ?? null, $wopcIds, true);
                    }
                );
                $machineTimeline[$machineId] = array_values($machineTimeline[$machineId]);
            }
            // Tambahkan satu slot gabungan
            $machineTimeline[$machineId][] = [
                'start'           => $batchStart,
                'end'             => $maxEnd,
                'wopc_id'         => $wopcIds[0], // representasi
                'locked'          => false,
                'batch_group_id'  => $batchGroupId,
            ];
        }
    }

    // ================================================================
    // PRIVATE: DB LOADERS
    // ================================================================

    /** Load semua WO yang stat_confirm=0 */
    private function loadWOs(): void
    {
        $sql = "
            SELECT
                pw.wo_id,
                pw.wo_no,
                pw.qty_order,
                pw.is_vvip,
                COALESCE(ss.schedule_date, pw.duedate, DATE_ADD(NOW(), INTERVAL 7 DAY)) AS target_date
            FROM " . DB_TMPRD . ".prd_wo pw
            LEFT JOIN " . DB_TMSDI . ".s_ship_sch ss
                   ON pw.shipsch_id = ss.shipsch_id
            WHERE pw.stat_confirm = 0
            ORDER BY pw.is_vvip DESC, pw.duedate ASC, pw.wo_id ASC
        ";

        $rows = $this->pdo->query($sql)->fetchAll();

        if (empty($rows)) {
            gaLog('Tidak ada WO dengan stat_confirm=0. GA tidak dijalankan.', 'WARN');
        }

        foreach ($rows as $row) {
            $woId = (int) $row['wo_id'];
            $this->wos[$woId] = [
                'wo_id'      => $woId,
                'wo_no'      => $row['wo_no'],
                'qty_order'  => (float) $row['qty_order'],
                'is_vvip'    => (bool) $row['is_vvip'],
                // Anchor: hari duedate jam 16:30 (akhir shift reguler)
                'duedate_ts' => strtotime(date('Y-m-d', strtotime($row['target_date'])) . ' 16:30:00'),
            ];

            $this->woProcesses[$woId] = $this->loadProcessesForWO($woId);
        }

        gaLog('WO dimuat: ' . count($this->wos) . ' WO');
    }

    /** Load proses satu WO dari prd_wo_process */
    private function loadProcessesForWO(int $woId): array
    {
        $sql = "
            SELECT
                wpc.wopc_id,
                wpc.wo_id,
                wpc.process_seq,
                wpc.process_id,
                wpc.machine_id,
                wpc.diecut_id,
                COALESCE(wpc.qty_plan, pw.qty_order, 1) AS qty_plan,
                COALESCE(wpc.qty_per_hour, 100)          AS qty_per_hour,
                wpc.is_completed,
                wpc.start_actual,
                wpc.end_actual,
                wpc.start_plan,
                wpc.end_plan,
                COALESCE(wpc.is_subkon, 0)               AS is_subkon,
                wpc.subkon_vendor_id,
                COALESCE(wpc.subkon_lead_days, 3)        AS subkon_lead_days
            FROM " . DB_TMPRD . ".prd_wo_process wpc
            JOIN " . DB_TMPRD . ".prd_wo pw ON pw.wo_id = wpc.wo_id
            WHERE wpc.wo_id = :wo_id
            ORDER BY wpc.process_seq ASC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':wo_id' => $woId]);
        $rows = $stmt->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            // Proses terkunci: sudah completed ATAU sudah ada start_actual
            $isLocked = ((int) $row['is_completed'] === 1)
                     || ($row['start_actual'] !== null);

            // Tentukan locked start/end
            $lockedStart = null;
            $lockedEnd   = null;
            if ($isLocked) {
                $lockedStart = $row['start_actual']
                    ? strtotime($row['start_actual'])
                    : ($row['start_plan'] ? strtotime($row['start_plan']) : null);
                $lockedEnd = $row['end_actual']
                    ? strtotime($row['end_actual'])
                    : ($row['end_plan'] ? strtotime($row['end_plan']) : null);

                // Jika data locked tidak lengkap, jangan kunci
                if ($lockedStart === null || $lockedEnd === null) {
                    $isLocked = false;
                }
            }

            // ── Cek PPIC manual lock dari ga_schedule ─────────────
            // Prioritas lebih tinggi dari data aktual (override posisi ke yg dipilih PPIC)
            $wopcId = (int) $row['wopc_id'];
            if (isset($this->ppicLockedSlots[$wopcId])) {
                $isLocked    = true;
                $lockedStart = $this->ppicLockedSlots[$wopcId]['start'];
                $lockedEnd   = $this->ppicLockedSlots[$wopcId]['end'];
            }

            $result[] = [
                'wopc_id'           => $wopcId,
                'wo_id'             => (int)    $row['wo_id'],
                'process_seq'       => (int)    $row['process_seq'],
                'process_id'        => (int)    $row['process_id'],
                'machine_id'        => (int)    $row['machine_id'],
                'diecut_id'         =>          $row['diecut_id'],
                'qty_plan'          => (float)  $row['qty_plan'],
                'qty_per_hour'      => (float)  $row['qty_per_hour'],
                'is_locked'         => $isLocked,
                'locked_start'      => $lockedStart,
                'locked_end'        => $lockedEnd,
                'is_subkon'         => (bool)   $row['is_subkon'],
                'subkon_vendor_id'  =>          $row['subkon_vendor_id'],
                'subkon_lead_days'  => (int)    $row['subkon_lead_days'],
            ];
        }

        return $result;
    }

    /**
     * Load proses yang sudah berjalan / sudah selesai di lantai produksi
     * sebagai blocked slot permanen pada machine timeline
     */
    private function loadLockedSlots(): void
    {
        $sql = "
            SELECT
                wpc.machine_id,
                wpc.wopc_id,
                COALESCE(wpc.start_actual, wpc.start_plan) AS start_ts,
                COALESCE(wpc.end_actual,   wpc.end_plan)   AS end_ts
            FROM " . DB_TMPRD . ".prd_wo_process wpc
            JOIN " . DB_TMPRD . ".prd_wo pw ON pw.wo_id = wpc.wo_id
            WHERE (wpc.is_completed = 1 OR wpc.start_actual IS NOT NULL)
              AND wpc.machine_id IS NOT NULL
              AND COALESCE(wpc.start_actual, wpc.start_plan) IS NOT NULL
              AND COALESCE(wpc.end_actual,   wpc.end_plan)   IS NOT NULL
        ";

        $rows = $this->pdo->query($sql)->fetchAll();

        foreach ($rows as $row) {
            $mid = (int) $row['machine_id'];
            if (!isset($this->lockedSlots[$mid])) {
                $this->lockedSlots[$mid] = [];
            }
            $this->lockedSlots[$mid][] = [
                'start'   => strtotime($row['start_ts']),
                'end'     => strtotime($row['end_ts']),
                'wopc_id' => (int) $row['wopc_id'],
                'locked'  => true,
            ];
        }

        gaLog('Locked slots dimuat untuk ' . count($this->lockedSlots) . ' mesin');
    }

    /**
     * Load proses yang dikunci PPIC secara manual via Gantt Chart
     * (is_locked=1 di ga_schedule, bukan dari lapangan produksi)
     *
     * Dua efek:
     * 1. Slot ini menjadi BLOCKER di machine timeline → WO lain tidak bisa pakai slot yang sama
     * 2. WO yang punya proses ini akan menggunakan slot PERSIS posisi yang dipilih PPIC,
     * GA tidak perlu mencari slot baru untuk proses tersebut
     */
    private function loadPpicLockedSlots(int $batchId): void
    {
        $sql = "
            SELECT
                gs.wopc_id,
                gs.machine_id,
                gs.start_plan,
                gs.end_plan,
                gs.shift_id,
                gs.is_overtime,
                gs.is_sunday
            FROM " . DB_TMPRD . ".ga_schedule gs
            WHERE gs.ga_batch_id = :batch_id
              AND gs.is_locked = 1
              AND gs.machine_id IS NOT NULL
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':batch_id' => $batchId]);
        $rows = $stmt->fetchAll();

        foreach ($rows as $row) {
            $wopcId = (int) $row['wopc_id'];
            $mid    = (int) $row['machine_id'];
            $start  = strtotime($row['start_plan']);
            $end    = strtotime($row['end_plan']);

            // Simpan ke map PPIC locks (untuk loadProcessesForWO)
            $this->ppicLockedSlots[$wopcId] = [
                'start'       => $start,
                'end'         => $end,
                'machine_id'  => $mid,
                'shift_id'    => $row['shift_id'],
                'is_overtime' => (bool) $row['is_overtime'],
                'is_sunday'   => (bool) $row['is_sunday'],
            ];

            // Tambahkan ke machine timeline blocker
            if (!isset($this->lockedSlots[$mid])) {
                $this->lockedSlots[$mid] = [];
            }
            // Hindari duplikasi jika wopc_id sudah ada (production lock)
            $alreadyBlocked = false;
            foreach ($this->lockedSlots[$mid] as $existing) {
                if ($existing['wopc_id'] === $wopcId) {
                    $alreadyBlocked = true;
                    break;
                }
            }
            if (!$alreadyBlocked) {
                $this->lockedSlots[$mid][] = [
                    'start'   => $start,
                    'end'     => $end,
                    'wopc_id' => $wopcId,
                    'locked'  => true,
                    'source'  => 'ppic',
                ];
            }
        }

        gaLog(sprintf(
            'PPIC locked slots dari batch #%d: %d proses terkunci pada %d mesin',
            $batchId,
            count($this->ppicLockedSlots),
            count(array_unique(array_column(array_values($this->ppicLockedSlots), 'machine_id')))
        ));
    }

    /**
     * Load definisi shift dari tmmst.m_shifts_details
     * Hanya untuk shift_id yang relevan (1, 2, 3, 4)
     */
    private function loadShiftDefinitions(): void
    {
        // Map nama hari ke nomor PHP date('N') — 1=Senin, 7=Minggu
        $dayMap = [
            'monday'    => 1, 'tuesday' => 2, 'wednesday' => 3,
            'thursday'  => 4, 'friday'  => 5, 'saturday'  => 6,
            'sunday'    => 7,
        ];

        $sql = "
            SELECT shift_id, shift_day, start_time, break_out, break_in, end_time
            FROM " . DB_TMMST . ".m_shifts_details
            WHERE shift_id IN (?, ?, ?, ?)
            ORDER BY shift_id ASC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            SHIFT_REGULER_ID,
            SHIFT_LEMBUR1_ID,
            SHIFT_LEMBUR2_ID,
            1,  // Shift 1 lama (05:00-13:15), bisa dipakai SCN-1 kalau dibutuhkan
        ]);
        $rows = $stmt->fetchAll();

        foreach ($rows as $row) {
            $shiftId = (int) $row['shift_id'];
            $dayNum  = $dayMap[strtolower(trim($row['shift_day']))] ?? null;

            if ($dayNum === null) continue;

            if (!isset($this->shiftDefs[$shiftId])) {
                $this->shiftDefs[$shiftId] = ['rows' => []];
            }

            // Deteksi overnight: end_time < start_time
            $startSec = $this->timeToSeconds($row['start_time']);
            $endSec   = $this->timeToSeconds($row['end_time']);
            $isOvernight = ($endSec < $startSec);

            $this->shiftDefs[$shiftId]['rows'][] = [
                'shift_day_num' => $dayNum,
                'start_time'    => $row['start_time'],
                'break_out'     => $row['break_out'],
                'break_in'      => $row['break_in'],
                'end_time'      => $row['end_time'],
                'is_overnight'  => $isOvernight,
            ];
        }

        gaLog('Shift definitions dimuat: ' . implode(',', array_keys($this->shiftDefs)));
    }

    // ================================================================
    // PRIVATE: HELPERS
    // ================================================================

    /** Hitung durasi proses dalam detik */
    private function calcDurationSec(array $proc): int
    {
    $qty = max((float) $proc['qty_plan'], 1);

    // Mencegah QPH terlalu kecil atau bernilai 0 yang memicu durasi jutaan menit
    $qph = (float) $proc['qty_per_hour'];
    if ($qph < 1.0) { 
        $qph = 100.0; // Berikan fallback default standar, misal 100 qty/jam
    }

    if ($proc['is_subkon']) {
        $leadDays = max((int) $proc['subkon_lead_days'], 1);
        return $leadDays * 8 * 3600;
    }

        return (int) ceil(($qty / $qph) * 3600);
    }

    /** Bangun entry untuk proses yang dikunci */
    private function buildLockedEntry(int $woId, array $proc): array
    {
        return [
            'wo_id'            => $woId,
            'wopc_id'          => $proc['wopc_id'],
            'process_seq'      => $proc['process_seq'],
            'process_id'       => $proc['process_id'],
            'machine_id'       => $proc['machine_id'],
            'qty_plan'         => $proc['qty_plan'],
            'qty_per_hour'     => $proc['qty_per_hour'],
            'duration_min'     => (int) ceil(($proc['locked_end'] - $proc['locked_start']) / 60),
            'start_plan'       => $proc['locked_start'],
            'end_plan'         => $proc['locked_end'],
            'shift_id'         => null,
            'is_overtime'      => false,
            'is_sunday'        => false,
            'is_locked'        => true,
            'is_subkon'        => false,
            'subkon_vendor_id' => null,
            'batch_group_id'   => null,
            'diecut_id'        => $proc['diecut_id'],
        ];
    }

    /** Konversi HH:MM:SS string ke detik */
    private function timeToSeconds(string $time): int
    {
        $parts = explode(':', $time);
        return ((int)($parts[0] ?? 0) * 3600)
             + ((int)($parts[1] ?? 0) * 60)
             + (int)($parts[2] ?? 0);
    }
}