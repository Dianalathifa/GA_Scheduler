<?php
/**
 * GAEvolusi.php
 * Mesin Evolusi Genetic Algorithm
 *
 * Teknik:
 * - Representasi: Permutasi wo_id[] (VVIP selalu di depan)
 * - Seleksi    : Tournament (ukuran 3)
 * - Crossover  : Order Crossover / OX (80%)
 * - Mutasi     : Swap Mutation (10%)
 * - Elitisme   : 10% terbaik langsung lolos ke generasi berikutnya
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/GAGenerator.php';
require_once __DIR__ . '/GAScheduler.php';

class GAEvolusi
{
    /** @var GAGenerator */
    private $generator;

    /** @var GAScheduler */
    private $scheduler;

    public function __construct(GAGenerator $generator, GAScheduler $scheduler)
    {
        $this->generator = $generator;
        $this->scheduler = $scheduler;
    }

    /**
     * Jalankan GA dan kembalikan jadwal terbaik untuk skenario tertentu
     *
     * @param  array $config Hasil getScenarioConfig()
     * @return array {best_schedule, best_fitness, generations_run, stats}
     */
    public function run(array $config): array
    {
        $woIds    = $this->generator->getWoIds();
        $vvipIds  = $this->generator->getVvipWoIds();

        if (empty($woIds)) {
            return [
                'best_schedule'   => ['processes' => [], 'wo_summary' => [], 'overlaps' => 0],
                'best_fitness'    => 0,
                'generations_run' => 0,
                'stats'           => 'Tidak ada WO untuk dijadwalkan',
            ];
        }

        gaLog(sprintf(
            '[%s] Mulai GA: %d WO (%d VVIP), populasi=%d, generasi=%d',
            $config['scenario'],
            count($woIds),
            count($vvipIds),
            GA_POPULATION_SIZE,
            GA_MAX_GENERATIONS
        ));

        // ── 1. Inisialisasi Populasi ────────────────────────────
        $population = $this->initPopulation($woIds, $vvipIds);

        // ── 2. Evaluasi Awal ────────────────────────────────────
        $evaluated = $this->evaluateAll($population, $config);

        // Sort descending by fitness
        usort($evaluated, static function (array $a, array $b): int {
            return $b['fitness'] <=> $a['fitness'];
        });

        $bestEntry    = $evaluated[0];
        $bestFitness  = $bestEntry['fitness'];
        $noImproveCnt = 0;  // Early stopping counter

        // ── 3. Loop Evolusi ─────────────────────────────────────
        for ($gen = 1; $gen <= GA_MAX_GENERATIONS; $gen++) {
            $eliteCount = max(1, (int) (GA_POPULATION_SIZE * GA_ELITISM_RATE));
            $newPop     = array_slice($evaluated, 0, $eliteCount);

            // Isi sisa populasi via seleksi → crossover → mutasi
            while (count($newPop) < GA_POPULATION_SIZE) {
                $p1    = $this->tournamentSelect($evaluated);
                $p2    = $this->tournamentSelect($evaluated);
                $child = $this->getChildChromosome($p1['chromosome'], $p2['chromosome'], $vvipIds);
                $sched = $this->generator->buildSchedule($child, $config);

                $newPop[] = [
                    'chromosome' => $child,
                    'schedule'   => $sched,
                    'fitness'    => $this->scheduler->evaluate($sched),
                ];
            }

            // Sort dan update best
            usort($newPop, static function (array $a, array $b): int {
                return $b['fitness'] <=> $a['fitness'];
            });

            $evaluated = $newPop;

            // --- REFAKTORING ANTI-ELSE PHPMD ---
            $hasImprovement = false;

            if ($evaluated[0]['fitness'] > $bestFitness) {
                $bestFitness    = $evaluated[0]['fitness'];
                $bestEntry      = $evaluated[0];
                $noImproveCnt   = 0;
                $hasImprovement = true;
            }

            if (!$hasImprovement) {
                $noImproveCnt++;
            }
            // -----------------------------------

            // Log setiap 100 generasi
            if ($gen % 100 === 0) {
                gaLog(sprintf(
                    '[%s] Gen %d/%d | Best=%.2f | %s',
                    $config['scenario'],
                    $gen,
                    GA_MAX_GENERATIONS,
                    $bestFitness,
                    $this->scheduler->summarize($bestEntry['schedule'])
                ));
            }

            // Early stopping: tidak ada perbaikan selama 100 generasi terakhir
            if ($noImproveCnt >= 100) {
                gaLog(sprintf('[%s] Early stop di gen %d (no improvement 100 gen)', $config['scenario'], $gen));
                break;
            }
        }

        gaLog(sprintf(
            '[%s] Selesai. Best fitness=%.2f | %s',
            $config['scenario'],
            $bestFitness,
            $this->scheduler->summarize($bestEntry['schedule'])
        ));

        return [
            'best_schedule'   => $bestEntry['schedule'],
            'best_fitness'    => $bestFitness,
            'generations_run' => $gen ?? GA_MAX_GENERATIONS,
            'stats'           => $this->scheduler->summarize($bestEntry['schedule']),
        ];
    }

    // ================================================================
    // INISIALISASI POPULASI
    // ================================================================

    /**
     * Buat populasi awal secara acak
     * VVIP selalu di posisi 0...(n_vvip-1)
     */
    private function initPopulation(array $woIds, array $vvipIds): array
    {
        $nonVvip    = array_values(array_diff($woIds, $vvipIds));
        $population = [];

        for ($i = 0; $i < GA_POPULATION_SIZE; $i++) {
            $population[] = $this->makeRandomChromosome($vvipIds, $nonVvip);
        }

        return $population;
    }

    /** Buat 1 kromosom acak (VVIP di depan, nonVVIP diacak) */
    private function makeRandomChromosome(array $vvipIds, array $nonVvip): array
    {
        $shuffled = $nonVvip;
        shuffle($shuffled);
        return array_merge($vvipIds, $shuffled);
    }

    // ================================================================
    // EVALUASI
    // ================================================================

    /** Evaluasi seluruh populasi */
    private function evaluateAll(array $chromosomes, array $config): array
    {
        $result = [];
        foreach ($chromosomes as $chrom) {
            $sched    = $this->generator->buildSchedule($chrom, $config);
            $fitness  = $this->scheduler->evaluate($sched);
            $result[] = [
                'chromosome' => $chrom,
                'schedule'   => $sched,
                'fitness'    => $fitness,
            ];
        }
        return $result;
    }

    // ================================================================
    // SELEKSI — Tournament
    // ================================================================

    /**
     * Tournament selection: pilih GA_TOURNAMENT_SIZE individu acak,
     * kembalikan yang fitness-nya tertinggi.
     */
    private function tournamentSelect(array $evaluated): array
    {
        $size = min(GA_TOURNAMENT_SIZE, count($evaluated));
        $keys = array_rand($evaluated, $size);

        if (!is_array($keys)) {
            $keys = [$keys];
        }

        $best = null;
        foreach ($keys as $k) {
            if ($best === null || $evaluated[$k]['fitness'] > $best['fitness']) {
                $best = $evaluated[$k];
            }
        }

        return $best;
    }

    // ================================================================
    // CROSSOVER + MUTASI
    // ================================================================

    /** Hasilkan satu kromosom anak dari dua orang tua */
    private function getChildChromosome(array $p1, array $p2, array $vvipIds): array
    {
        $nVvip   = count($vvipIds);
        $p1Tail  = array_slice($p1, $nVvip);  // bagian non-VVIP parent 1
        $p2Tail  = array_slice($p2, $nVvip);  // bagian non-VVIP parent 2

        $childTail = $p1Tail;

        // OX Crossover (hanya pada bagian non-VVIP)
        if (mt_rand(0, 100) / 100.0 <= GA_CROSSOVER_RATE && count($p1Tail) > 1) {
            $childTail = $this->oxCrossover($p1Tail, $p2Tail);
        }

        // Swap Mutation
        if (mt_rand(0, 100) / 100.0 <= GA_MUTATION_RATE && count($childTail) > 1) {
            $childTail = $this->swapMutate($childTail);
        }

        return array_merge($vvipIds, $childTail);
    }

    /**
     * Order Crossover (OX):
     * 1. Pilih segment acak [cut1, cut2] dari parent1
     * 2. Salin segment ke child
     * 3. Isi sisa posisi dari parent2 secara berurutan (skip yang sudah ada)
     */
    private function oxCrossover(array $p1, array $p2): array
    {
        $n    = count($p1);
        $cut1 = mt_rand(0, $n - 2);
        $cut2 = mt_rand($cut1 + 1, $n - 1);

        // Inisialisasi child dengan null
        $child   = array_fill(0, $n, null);
        $segment = [];

        // Salin segment dari p1 ke child
        for ($i = $cut1; $i <= $cut2; $i++) {
            $child[$i] = $p1[$i];
            $segment[] = $p1[$i];
        }

        // Isi dari p2 secara berurutan, mulai dari cut2+1
        $p2Ordered = [];
        for ($i = $cut2 + 1; $i < $n; $i++) {
            $p2Ordered[] = $p2[$i];
        }
        for ($i = 0; $i <= $cut2; $i++) {
            $p2Ordered[] = $p2[$i];
        }

        $fillPos = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($child[$i] !== null) {
                continue;
            }

            // Cari elemen p2 berikutnya yang belum ada di segment
            while ($fillPos < count($p2Ordered) && in_array($p2Ordered[$fillPos], $segment, true)) {
                $fillPos++;
            }

            if ($fillPos < count($p2Ordered)) {
                $child[$i] = $p2Ordered[$fillPos];
                $fillPos++;
            }
        }

        return $child;
    }

    /**
     * Swap Mutation: tukar dua posisi acak dalam kromosom
     */
    private function swapMutate(array $chromosome): array
    {
        $n  = count($chromosome);
        $i1 = mt_rand(0, $n - 1);
        $i2 = mt_rand(0, $n - 1);

        // Pastikan berbeda
        while ($i2 === $i1) {
            $i2 = mt_rand(0, $n - 1);
        }

        [$chromosome[$i1], $chromosome[$i2]] = [$chromosome[$i2], $chromosome[$i1]];

        return $chromosome;
    }
}