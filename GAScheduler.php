<?php
/**
 * GAScheduler.php
 * Fitness Function — memberikan skor pada draf jadwal
 *
 * Semakin tinggi skor → jadwal semakin baik
 * Hard constraint (overlap) → penalti sangat besar
 * Soft constraint (lembur, Minggu, terlambat) → penalti sedang
 */

require_once __DIR__ . '/config.php';

class GAScheduler
{
    /**
     * Hitung fitness score dari satu jadwal hasil buildSchedule()
     *
     * @param  array $schedule Hasil dari GAGenerator::buildSchedule()
     * @return float
     */
    public function evaluate(array $schedule): float
    {
        $score = FITNESS_BASE_SCORE;

        // ── HARD CONSTRAINT: Overlap Mesin ──────────────────────
        // Penalti sangat besar agar GA sangat menghindari konflik
        if (isset($schedule['overlaps']) && $schedule['overlaps'] > 0) {
            $score += $schedule['overlaps'] * PENALTY_OVERLAP_HARD;
        }

        // ── SOFT CONSTRAINTS per WO ──────────────────────────────
        if (empty($schedule['wo_summary'])) {
            return $score;
        }

        foreach ($schedule['wo_summary'] as $woId => $s) {
            // VVIP multiplier: 5x lebih sensitif terhadap keterlambatan
            $mult = !empty($s['is_vvip']) ? VVIP_PENALTY_MULTIPLIER : 1;

            // Penalti keterlambatan (per jam)
            if (!empty($s['finish_ts']) && !empty($s['duedate_ts'])
                && $s['finish_ts'] > $s['duedate_ts']
            ) {
                $lateHours = ($s['finish_ts'] - $s['duedate_ts']) / 3600;
                $score += $lateHours * PENALTY_LATE_PER_HOUR * $mult;
            }

            // Penalti pemakaian Shift 2 (lembur pertama)
            if (!empty($s['uses_shift2'])) {
                $score += PENALTY_SHIFT2_PER_WO;
            }

            // Penalti pemakaian Shift 3 (lembur berat)
            if (!empty($s['uses_shift3'])) {
                $score += PENALTY_SHIFT3_PER_WO;
            }

            // Penalti kerja hari Minggu
            if (!empty($s['uses_sunday'])) {
                $score += PENALTY_SUNDAY_PER_WO;
            }
        }

        return $score;
    }

    /**
     * Deteksi dan hitung jumlah overlap pada machine timeline
     *
     * @param  array $machineTimeline [machine_id => [[start, end], ...]]
     * @return int Jumlah kejadian overlap
     */
    public function countOverlaps(array $machineTimeline): int
    {
        $count = 0;

        foreach ($machineTimeline as $machineId => $slots) {
            if (count($slots) < 2) continue;

            // Sort by start time ascending
            usort($slots, static function (array $a, array $b): int {
                return $a['start'] <=> $b['start'];
            });

            for ($i = 0, $len = count($slots) - 1; $i < $len; $i++) {
                // Overlap jika end[i] > start[i+1]
                if ($slots[$i]['end'] > $slots[$i + 1]['start']) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Bandingkan dua jadwal, kembalikan yang fitness-nya lebih tinggi
     */
    public function getBetter(array $scheduleA, array $scheduleB): array
    {
        return ($this->evaluate($scheduleA) >= $this->evaluate($scheduleB))
            ? $scheduleA
            : $scheduleB;
    }

    /**
     * Ringkasan singkat fitness untuk logging
     */
    public function summarize(array $schedule): string
    {
        $score    = $this->evaluate($schedule);
        $overlaps = $schedule['overlaps'] ?? 0;
        $late     = 0;
        $total    = 0;

        foreach ($schedule['wo_summary'] ?? [] as $s) {
            $total++;
            if (!empty($s['finish_ts']) && !empty($s['duedate_ts'])
                && $s['finish_ts'] > $s['duedate_ts']
            ) {
                $late++;
            }
        }

        return sprintf(
            'fitness=%.2f | overlaps=%d | late=%d/%d WO',
            $score, $overlaps, $late, $total
        );
    }
}