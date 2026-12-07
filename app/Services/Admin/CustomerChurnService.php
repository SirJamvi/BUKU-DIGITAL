<?php

namespace App\Services\Admin;

use App\Models\Customer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CustomerChurnService
{
    public const MIN_WARNING_DAYS_REPEAT = 7;
    public const MIN_HIGH_RISK_DAYS_REPEAT = 14;
    public const SINGLE_TX_WARNING_DAYS = 7;
    public const SINGLE_TX_HIGH_RISK_DAYS = 14;

    protected ?string $apiKey;
    protected string $model;

    public function __construct()
    {
        $this->apiKey = config('services.gemini.key', env('GEMINI_API_KEY'));
        $this->model = config('services.gemini.model', env('GEMINI_MODEL', 'gemini-flash-latest'));
    }

    /**
     * Menganalisis pelanggan yang jarang bertransaksi atau mulai berhenti
     * secara terkonsolidasi per bisnis dengan keterangan asal cabang.
     */
    public function analyzeBusinessChurn(int $businessId, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? Carbon::now())->copy();
        $asOfDay = $asOf->copy()->startOfDay();

        $rows = DB::table('transactions')
            ->join('customers', 'transactions.customer_id', '=', 'customers.id')
            ->leftJoin('branches', 'transactions.branch_id', '=', 'branches.id')
            ->where('transactions.business_id', $businessId)
            ->where('customers.business_id', $businessId)
            ->where('customers.status', 'active')
            ->where('customers.customer_type', Customer::TYPE_LOYAL)
            ->where('transactions.type', 'sale')
            ->where('transactions.status', '!=', 'cancelled')
            ->whereNull('transactions.voided_at')
            ->whereNotNull('transactions.customer_id')
            ->groupBy(
                'customers.id',
                'customers.name',
                'customers.phone',
                'customers.email',
                'branches.id',
                'branches.name'
            )
            ->select([
                'customers.id as customer_id',
                'customers.name as customer_name',
                'customers.phone as customer_phone',
                'customers.email as customer_email',
                DB::raw("COALESCE(branches.name, 'Pusat') as branch_name"),
                DB::raw('COUNT(transactions.id) as tx_count'),
                DB::raw('MIN(transactions.transaction_date) as first_tx_at'),
                DB::raw('MAX(transactions.transaction_date) as last_tx_at'),
                DB::raw('SUM(transactions.total_amount) as total_spent'),
            ])
            ->get();

        $grouped = $rows->groupBy('customer_id');
        $atRisk = [];

        foreach ($grouped as $customerId => $branchRows) {
            $firstRow = $branchRows->first();
            $totalTx = (int) $branchRows->sum('tx_count');
            $totalSpent = (float) $branchRows->sum('total_spent');

            $firstTxAt = Carbon::parse($branchRows->min('first_tx_at'));
            $lastTxAt = Carbon::parse($branchRows->max('last_tx_at'));
            $daysSinceLast = (int) $lastTxAt->copy()->startOfDay()->diffInDays($asOfDay, false);

            if ($daysSinceLast < 0) {
                $daysSinceLast = 0;
            }

            if ($totalTx >= 2) {
                $spanDays = max(1, (int) $firstTxAt->copy()->startOfDay()->diffInDays($lastTxAt->copy()->startOfDay()));
                $avgIntervalDays = round($spanDays / ($totalTx - 1), 1);
                $warningThreshold = max(self::MIN_WARNING_DAYS_REPEAT, (int) ceil($avgIntervalDays * 2.0));
                $highRiskThreshold = max(self::MIN_HIGH_RISK_DAYS_REPEAT, (int) ceil($avgIntervalDays * 2.5));
            } else {
                $avgIntervalDays = null;
                $warningThreshold = self::SINGLE_TX_WARNING_DAYS;
                $highRiskThreshold = self::SINGLE_TX_HIGH_RISK_DAYS;
            }

            if ($daysSinceLast >= $highRiskThreshold) {
                $riskLevel = 'mulai_berhenti';
                $riskLabel = 'Mulai Berhenti';
            } elseif ($daysSinceLast >= $warningThreshold) {
                $riskLevel = 'jarang_transaksi';
                $riskLabel = 'Jarang Transaksi';
            } else {
                continue;
            }

            $branches = $branchRows
                ->sortByDesc('tx_count')
                ->pluck('branch_name')
                ->unique()
                ->values()
                ->all();

            $atRisk[] = [
                'customer_id' => (int) $customerId,
                'name' => $firstRow->customer_name,
                'phone' => $firstRow->customer_phone,
                'email' => $firstRow->customer_email,
                'branches' => $branches,
                'primary_branch' => $branches[0] ?? 'Pusat',
                'total_tx' => $totalTx,
                'total_spent' => $totalSpent,
                'avg_order_value' => $totalTx > 0 ? round($totalSpent / $totalTx, 2) : 0.0,
                'avg_interval_days' => $avgIntervalDays,
                'last_tx_at' => $lastTxAt->format('Y-m-d H:i:s'),
                'last_tx_date' => $lastTxAt->format('d M Y'),
                'days_since_last' => $daysSinceLast,
                'warning_threshold_days' => $warningThreshold,
                'high_risk_threshold_days' => $highRiskThreshold,
                'risk_level' => $riskLevel,
                'risk_label' => $riskLabel,
            ];
        }

        usort($atRisk, function (array $a, array $b) {
            if ($a['risk_level'] !== $b['risk_level']) {
                return $a['risk_level'] === 'mulai_berhenti' ? -1 : 1;
            }

            return $b['total_spent'] <=> $a['total_spent'];
        });

        $mulaiBerhentiCount = count(array_filter($atRisk, fn (array $c) => $c['risk_level'] === 'mulai_berhenti'));
        $jarangCount = count($atRisk) - $mulaiBerhentiCount;
        $potentialAtRisk = array_sum(array_column($atRisk, 'avg_order_value'));

        return [
            'generated_at' => $asOf->toIso8601String(),
            'summary' => [
                'total_active_customers_analyzed' => $grouped->count(),
                'total_at_risk' => count($atRisk),
                'mulai_berhenti_count' => $mulaiBerhentiCount,
                'jarang_transaksi_count' => $jarangCount,
                'potential_revenue_at_risk' => round($potentialAtRisk, 2),
            ],
            'customers' => $atRisk,
        ];
    }

    /**
     * Menghasilkan data tren siklus hidup pelanggan untuk grafik & daftar ringkas (basis mingguan):
     * 1. Pelanggan baru (<= 30 hari) yang sudah mulai rajin beli (>= 2 transaksi).
     * 2. Pelanggan lama (> 14 hari) yang pembeliannya mulai menurun dalam 7 hari terakhir.
     * 3. Tren mingguan 8 minggu terakhir untuk grafik perbandingan.
     */
    public function getCustomerLifecycleTrends(int $businessId, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? Carbon::now())->copy();
        $asOfEnd = $asOf->copy()->endOfDay();
        $newCustomerCutoff = $asOf->copy()->subDays(30)->startOfDay();
        $oldCustomerCutoff = $asOf->copy()->subDays(14)->startOfDay();
        $recent7Start = $asOf->copy()->subDays(6)->startOfDay();
        $prev7Start = $recent7Start->copy()->subDays(7)->startOfDay();
        $nineWeeksStart = $recent7Start->copy()->subWeeks(8)->startOfDay();

        $customerFirstTx = DB::table('transactions')
            ->join('customers', 'transactions.customer_id', '=', 'customers.id')
            ->where('transactions.business_id', $businessId)
            ->where('customers.business_id', $businessId)
            ->where('customers.status', 'active')
            ->where('customers.customer_type', Customer::TYPE_LOYAL)
            ->where('transactions.type', 'sale')
            ->where('transactions.status', '!=', 'cancelled')
            ->whereNull('transactions.voided_at')
            ->whereNotNull('transactions.customer_id')
            ->groupBy('customers.id', 'customers.name', 'customers.phone', 'customers.email')
            ->select([
                'customers.id as customer_id',
                'customers.name as customer_name',
                'customers.phone as customer_phone',
                'customers.email as customer_email',
                DB::raw('MIN(transactions.transaction_date) as first_tx_at'),
                DB::raw('MAX(transactions.transaction_date) as last_tx_at'),
                DB::raw('COUNT(transactions.id) as total_tx'),
                DB::raw('SUM(transactions.total_amount) as total_spent'),
            ])
            ->get()
            ->keyBy('customer_id');

        $recentTransactions = DB::table('transactions')
            ->leftJoin('branches', 'transactions.branch_id', '=', 'branches.id')
            ->where('transactions.business_id', $businessId)
            ->where('transactions.type', 'sale')
            ->where('transactions.status', '!=', 'cancelled')
            ->whereNull('transactions.voided_at')
            ->whereNotNull('transactions.customer_id')
            ->where('transactions.transaction_date', '>=', $nineWeeksStart->format('Y-m-d H:i:s'))
            ->select([
                'transactions.customer_id',
                'transactions.transaction_date',
                'transactions.total_amount',
                DB::raw("COALESCE(branches.name, 'Pusat') as branch_name"),
            ])
            ->get();

        $txByCustomer = $recentTransactions->groupBy('customer_id');
        $parsedDatesByCustomer = [];
        foreach ($txByCustomer as $cid => $txs) {
            $parsedDatesByCustomer[(int) $cid] = $txs->map(fn ($tx) => [
                'date' => Carbon::parse($tx->transaction_date),
                'amount' => (float) $tx->total_amount,
            ])->all();
        }

        $risingNew = [];
        $decliningOld = [];

        foreach ($customerFirstTx as $customerId => $meta) {
            $firstTx = Carbon::parse($meta->first_tx_at);
            $lastTx = Carbon::parse($meta->last_tx_at);
            $custTxs = $txByCustomer->get($customerId, collect());
            $branches = $custTxs->pluck('branch_name')->unique()->values()->all();
            if (empty($branches)) {
                $branches = ['Pusat'];
            }

            // 1. Pelanggan baru (<= 30 hari sejak transaksi pertama) yang mulai rajin beli (>= 2 transaksi)
            if ($firstTx->gte($newCustomerCutoff) && (int) $meta->total_tx >= 2) {
                $risingNew[] = [
                    'customer_id' => (int) $customerId,
                    'name' => $meta->customer_name,
                    'phone' => $meta->customer_phone,
                    'branches' => $branches,
                    'tx_count' => (int) $meta->total_tx,
                    'total_spent' => (float) $meta->total_spent,
                    'first_tx_date' => $firstTx->format('d M Y'),
                    'last_tx_date' => $lastTx->format('d M Y'),
                ];
            }

            // 2. Pelanggan lama (> 14 hari) yang frekuensi pembelian 7 hari terakhir menurun vs 7 hari sebelumnya
            if ($firstTx->lt($oldCustomerCutoff)) {
                $recent7Count = 0;
                $recent7Spent = 0.0;
                $prev7Count = 0;
                $prev7Spent = 0.0;

                foreach ($parsedDatesByCustomer[(int) $customerId] ?? [] as $tx) {
                    $txDate = $tx['date'];
                    if ($txDate->gte($recent7Start) && $txDate->lte($asOfEnd)) {
                        $recent7Count++;
                        $recent7Spent += $tx['amount'];
                    } elseif ($txDate->gte($prev7Start) && $txDate->lt($recent7Start)) {
                        $prev7Count++;
                        $prev7Spent += $tx['amount'];
                    }
                }

                $daysSinceLast = max(0, (int) $lastTx->copy()->startOfDay()->diffInDays($asOf->copy()->startOfDay(), false));
                $isDropping = ($prev7Count >= 2 && $recent7Count < $prev7Count) || ($prev7Count >= 1 && $recent7Count === 0);

                if ($isDropping) {
                    $decliningOld[] = [
                        'customer_id' => (int) $customerId,
                        'name' => $meta->customer_name,
                        'phone' => $meta->customer_phone,
                        'branches' => $branches,
                        'prev_7d_tx' => $prev7Count,
                        'recent_7d_tx' => $recent7Count,
                        'prev_7d_spent' => $prev7Spent,
                        'recent_7d_spent' => $recent7Spent,
                        'days_since_last' => $daysSinceLast,
                        'last_tx_date' => $lastTx->format('d M Y'),
                    ];
                }
            }
        }

        usort($risingNew, fn (array $a, array $b) => [$b['tx_count'], $b['total_spent']] <=> [$a['tx_count'], $a['total_spent']]);
        usort($decliningOld, fn (array $a, array $b) => ($b['prev_7d_spent'] - $b['recent_7d_spent']) <=> ($a['prev_7d_spent'] - $a['recent_7d_spent']));

        // 3. Bangun series 8 minggu terakhir untuk Chart.js
        $weeklyTrends = [];
        for ($i = 7; $i >= 0; $i--) {
            $weekEnd = $asOf->copy()->subWeeks($i)->endOfDay();
            $weekStart = $weekEnd->copy()->subDays(6)->startOfDay();
            $prevWeekStart = $weekStart->copy()->subDays(7)->startOfDay();
            $prevWeekEnd = $weekStart->copy()->subSecond();
            $weekNewCutoff = $weekEnd->copy()->subDays(30)->startOfDay();
            $weekOldCutoff = $weekEnd->copy()->subDays(14)->startOfDay();

            $risingCount = 0;
            $decliningCount = 0;

            foreach ($customerFirstTx as $customerId => $meta) {
                $firstTx = Carbon::parse($meta->first_tx_at);
                $currCount = 0;
                $prevCount = 0;

                foreach ($parsedDatesByCustomer[(int) $customerId] ?? [] as $tx) {
                    $txDate = $tx['date'];
                    if ($txDate->gte($weekStart) && $txDate->lte($weekEnd)) {
                        $currCount++;
                    } elseif ($txDate->gte($prevWeekStart) && $txDate->lte($prevWeekEnd)) {
                        $prevCount++;
                    }
                }

                if ($firstTx->lte($weekEnd) && $firstTx->gte($weekNewCutoff) && $currCount >= 2) {
                    $risingCount++;
                } elseif (
                    $firstTx->lt($weekOldCutoff)
                    && (($prevCount >= 2 && $currCount < $prevCount) || ($prevCount >= 1 && $currCount === 0))
                ) {
                    $decliningCount++;
                }
            }

            $weeklyTrends[] = [
                'label' => $weekStart->format('d M') . ' - ' . $weekEnd->format('d M'),
                'rising_new' => $risingCount,
                'declining_old' => $decliningCount,
            ];
        }

        return [
            'summary' => [
                'rising_new_count' => count($risingNew),
                'declining_old_count' => count($decliningOld),
            ],
            'rising_new' => $risingNew,
            'declining_old' => $decliningOld,
            'weekly_trends' => $weeklyTrends,
        ];
    }

    /**
     * Menghasilkan ringkasan eksekutif & rekomendasi strategi menggunakan Gemini LLM
     * berdasarkan hasil kalkulasi churn yang akurat dari database.
     */
    public function generateAiInsights(array $analysis, string $businessName): array
    {
        $summary = $analysis['summary'] ?? [];
        $customers = $analysis['customers'] ?? [];

        if (empty($customers)) {
            return [
                'source' => 'system',
                'ringkasan_eksekutif' => "Seluruh pelanggan aktif di {$businessName} saat ini masih bertransaksi sesuai siklus kebiasaan masing-masing.",
                'pola_terdeteksi' => ['Belum ada pelanggan yang melewati batas siklus transaksi normal.'],
                'rekomendasi_strategi' => ['Pertahankan kualitas layanan dan kecepatan pengiriman saat ini.'],
            ];
        }

        if (empty($this->apiKey)) {
            return $this->buildFallbackInsights($analysis, $businessName);
        }

        $topSample = array_slice($customers, 0, 20);
        $payloadForLlm = [
            'nama_bisnis' => $businessName,
            'ringkasan_angka' => $summary,
            'sampel_pelanggan_berisiko' => array_map(fn (array $c) => [
                'nama' => $c['name'],
                'cabang' => implode(', ', $c['branches']),
                'status' => $c['risk_label'],
                'tidak_transaksi_hari' => $c['days_since_last'],
                'siklus_biasa_hari' => $c['avg_interval_days'] ?? 'Baru 1x transaksi',
                'total_transaksi' => $c['total_tx'],
                'total_belanja_rp' => (int) round($c['total_spent']),
            ], $topSample),
        ];

        $systemPrompt = <<<'PROMPT'
Anda adalah analis retensi pelanggan untuk pemilik bisnis distribusi/retail di Indonesia.
Tugas Anda adalah membaca data pelanggan yang mulai jarang bertransaksi atau mulai berhenti (hasil hitungan sistem) dan menyusun ringkasan eksekutif yang singkat, tajam, dan praktis untuk owner.
Jawab HANYA dalam format JSON valid dengan struktur persis berikut:
{
  "ringkasan_eksekutif": "2-3 kalimat ringkasan kondisi retensi dan dampak omzet.",
  "pola_terdeteksi": ["pola 1", "pola 2"],
  "rekomendasi_strategi": ["langkah konkret 1", "langkah konkret 2", "langkah konkret 3"]
}
Jangan mengarang angka di luar data yang diberikan. Gunakan bahasa Indonesia yang profesional dan mudah dipahami owner.
PROMPT;

        $userPrompt = 'Data retensi pelanggan minggu ini: ' . json_encode($payloadForLlm, JSON_UNESCAPED_UNICODE);

        try {
            $raw = $this->callGeminiApi($systemPrompt, $userPrompt);
            $clean = trim($raw);
            if (str_starts_with($clean, '```json')) {
                $clean = substr($clean, 7);
            }
            if (str_starts_with($clean, '```')) {
                $clean = substr($clean, 3);
            }
            if (str_ends_with($clean, '```')) {
                $clean = substr($clean, 0, -3);
            }
            $decoded = json_decode(trim($clean), true);

            if (
                is_array($decoded)
                && !empty($decoded['ringkasan_eksekutif'])
                && is_array($decoded['pola_terdeteksi'] ?? null)
                && is_array($decoded['rekomendasi_strategi'] ?? null)
            ) {
                return [
                    'source' => 'gemini',
                    'ringkasan_eksekutif' => (string) $decoded['ringkasan_eksekutif'],
                    'pola_terdeteksi' => array_values(array_map('strval', $decoded['pola_terdeteksi'])),
                    'rekomendasi_strategi' => array_values(array_map('strval', $decoded['rekomendasi_strategi'])),
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('CustomerChurnService Gemini insight fallback: ' . $e->getMessage());
        }

        return $this->buildFallbackInsights($analysis, $businessName);
    }

    protected function callGeminiApi(string $systemPrompt, string $userPrompt): string
    {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$this->apiKey}";

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $systemPrompt . "\n\n" . $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.3,
                'maxOutputTokens' => 800,
                'responseMimeType' => 'application/json',
                'thinkingConfig' => [
                    'thinkingBudget' => 0,
                ],
            ],
        ];

        $response = Http::timeout(15)
            ->retry(1, 500)
            ->post($url, $payload);

        $response->throw();

        $text = $response->json('candidates.0.content.parts.0.text');
        if (!is_string($text) || trim($text) === '') {
            throw new \RuntimeException('Respons Gemini kosong.');
        }

        return trim($text);
    }

    protected function buildFallbackInsights(array $analysis, string $businessName): array
    {
        $summary = $analysis['summary'];
        $customers = $analysis['customers'];

        $topBranches = collect($customers)
            ->pluck('primary_branch')
            ->countBy()
            ->sortDesc()
            ->take(2)
            ->map(fn ($count, $branch) => "{$branch} ({$count} pelanggan)")
            ->values()
            ->all();

        $branchNote = !empty($topBranches)
            ? 'Konsentrasi tertinggi berada di cabang: ' . implode(', ', $topBranches) . '.'
            : 'Tersebar di seluruh cabang aktif.';

        return [
            'source' => 'fallback',
            'ringkasan_eksekutif' => sprintf(
                'Terdapat %d pelanggan aktif di %s yang terdeteksi melambat (%d Mulai Berhenti, %d Jarang Transaksi) dari total %d pelanggan yang dianalisis.',
                $summary['total_at_risk'],
                $businessName,
                $summary['mulai_berhenti_count'],
                $summary['jarang_transaksi_count'],
                $summary['total_active_customers_analyzed']
            ),
            'pola_terdeteksi' => [
                $branchNote,
                'Pelanggan di bagian atas daftar memiliki nilai total belanja tertinggi sehingga prioritas untuk segera dihubungi.',
            ],
            'rekomendasi_strategi' => [
                'Hubungi 5 pelanggan teratas berstatus Mulai Berhenti melalui WhatsApp untuk menanyakan kendala stok atau pengiriman.',
                'Tawarkan promo repeat order atau pengingat stok khusus bagi pelanggan yang melewati 2x siklus order biasanya.',
                'Koordinasikan dengan admin/kasir cabang terkait untuk memantau pelanggan yang belum melakukan transaksi ulang.',
            ],
        ];
    }
}
