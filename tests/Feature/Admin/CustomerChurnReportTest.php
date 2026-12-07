<?php

namespace Tests\Feature\Admin;

use App\Mail\CustomerChurnReportMail;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Admin\CustomerChurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CustomerChurnReportTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Branch $branchA;
    protected Branch $branchB;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Owner Admin',
            'email' => 'owner-churn@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Toko Berkah Jaya',
            'owner_id' => $this->admin->id,
        ]);

        $this->admin->update(['business_id' => $this->business->id]);

        $this->branchA = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'PST',
            'name' => 'Cabang Pusat',
            'is_main' => true,
            'is_active' => true,
        ]);

        $this->branchB = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'CB2',
            'name' => 'Cabang Selatan',
            'is_main' => false,
            'is_active' => true,
        ]);
    }

    public function test_detects_dynamic_churn_and_consolidates_branches(): void
    {
        $asOf = Carbon::parse('2026-12-06 10:00:00');

        // Pelanggan 1: biasa beli tiap ~2 hari, terakhir 15 hari lalu lintas 2 cabang -> Mulai Berhenti (>= 14 hari)
        $churningCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Toko Maju',
            'phone' => '081234567890',
            'status' => 'active',
        ]);
        $this->createSale($churningCustomer->id, $this->branchA->id, $asOf->copy()->subDays(19), 500000);
        $this->createSale($churningCustomer->id, $this->branchA->id, $asOf->copy()->subDays(17), 500000);
        $this->createSale($churningCustomer->id, $this->branchB->id, $asOf->copy()->subDays(15), 750000);

        // Pelanggan 2: biasa beli tiap ~2 hari, terakhir 8 hari lalu -> Jarang Transaksi (>= 7 hari, < 14 hari)
        $slowingCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Warung Sederhana',
            'phone' => '081298765432',
            'status' => 'active',
        ]);
        $this->createSale($slowingCustomer->id, $this->branchA->id, $asOf->copy()->subDays(12), 300000);
        $this->createSale($slowingCustomer->id, $this->branchA->id, $asOf->copy()->subDays(10), 300000);
        $this->createSale($slowingCustomer->id, $this->branchA->id, $asOf->copy()->subDays(8), 300000);

        // Pelanggan 3: masih aktif normal (3 hari lalu) -> tidak masuk daftar berisiko
        $healthyCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Toko Lancar',
            'phone' => '081311112222',
            'status' => 'active',
        ]);
        $this->createSale($healthyCustomer->id, $this->branchA->id, $asOf->copy()->subDays(5), 400000);
        $this->createSale($healthyCustomer->id, $this->branchA->id, $asOf->copy()->subDays(3), 450000);

        $service = app(CustomerChurnService::class);
        $analysis = $service->analyzeBusinessChurn($this->business->id, $asOf);

        $this->assertSame(3, $analysis['summary']['total_active_customers_analyzed']);
        $this->assertSame(2, $analysis['summary']['total_at_risk']);
        $this->assertSame(1, $analysis['summary']['mulai_berhenti_count']);
        $this->assertSame(1, $analysis['summary']['jarang_transaksi_count']);

        $first = $analysis['customers'][0];
        $this->assertSame('Toko Maju', $first['name']);
        $this->assertSame('mulai_berhenti', $first['risk_level']);
        $this->assertEqualsCanonicalizing(['Cabang Pusat', 'Cabang Selatan'], $first['branches']);
        $this->assertSame(15, $first['days_since_last']);

        $second = $analysis['customers'][1];
        $this->assertSame('Warung Sederhana', $second['name']);
        $this->assertSame('jarang_transaksi', $second['risk_level']);
    }

    public function test_gemini_ai_insights_and_fallback(): void
    {
        config(['services.gemini.key' => 'test-gemini-key', 'services.gemini.model' => 'gemini-flash-latest']);

        $analysis = [
            'summary' => [
                'total_active_customers_analyzed' => 10,
                'total_at_risk' => 1,
                'mulai_berhenti_count' => 1,
                'jarang_transaksi_count' => 0,
                'potential_revenue_at_risk' => 500000,
            ],
            'customers' => [
                [
                    'customer_id' => 1,
                    'name' => 'Toko Maju',
                    'phone' => '081234567890',
                    'email' => null,
                    'branches' => ['Cabang Pusat'],
                    'primary_branch' => 'Cabang Pusat',
                    'total_tx' => 3,
                    'total_spent' => 1750000,
                    'avg_order_value' => 583333.33,
                    'avg_interval_days' => 7.0,
                    'last_tx_date' => '01 Nov 2026',
                    'days_since_last' => 35,
                    'risk_level' => 'mulai_berhenti',
                    'risk_label' => 'Mulai Berhenti',
                ],
            ],
        ];

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'ringkasan_eksekutif' => 'Ada 1 pelanggan utama di Cabang Pusat yang mulai berhenti.',
                                        'pola_terdeteksi' => ['Pelanggan siklus mingguan melewati 35 hari tanpa order.'],
                                        'rekomendasi_strategi' => ['Hubungi Toko Maju via WhatsApp hari ini.'],
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(CustomerChurnService::class);
        $insights = $service->generateAiInsights($analysis, $this->business->name);

        $this->assertSame('gemini', $insights['source']);
        $this->assertSame('Ada 1 pelanggan utama di Cabang Pusat yang mulai berhenti.', $insights['ringkasan_eksekutif']);

        // Uji fallback saat API gagal
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'quota exceeded'], 500),
        ]);

        $fallback = $service->generateAiInsights($analysis, $this->business->name);
        $this->assertSame('fallback', $fallback['source']);
        $this->assertNotEmpty($fallback['rekomendasi_strategi']);
    }

    public function test_command_sends_churn_report_email_to_active_admins(): void
    {
        Mail::fake();
        config(['services.gemini.key' => null]);

        $kasir = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Satu',
            'email' => 'kasir-churn@test.com',
            'password' => bcrypt('password'),
            'role' => 'kasir',
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Dormant',
            'phone' => '081200001111',
            'status' => 'active',
        ]);

        $this->createSale($customer->id, $this->branchA->id, Carbon::now()->subDays(45), 900000);
        $this->createSale($customer->id, $this->branchA->id, Carbon::now()->subDays(38), 900000);

        $this->artisan('reports:customer-churn', ['--business_id' => $this->business->id])
            ->assertExitCode(0);

        Mail::assertQueued(CustomerChurnReportMail::class, function (CustomerChurnReportMail $mail) {
            $rendered = $mail->render();

            return $mail->hasTo($this->admin->email)
                && str_contains($rendered, 'Pelanggan Dormant')
                && str_contains($rendered, 'Cabang Pusat');
        });

        Mail::assertNotQueued(CustomerChurnReportMail::class, fn ($mail) => $mail->hasTo($kasir->email));
    }

    public function test_admin_customers_page_displays_churn_monitoring_section(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Perlu Followup',
            'phone' => '081233334444',
            'status' => 'active',
        ]);
        $this->createSale($customer->id, $this->branchA->id, Carbon::now()->subDays(20), 600000);
        $this->createSale($customer->id, $this->branchA->id, Carbon::now()->subDays(16), 600000);

        $risingCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Baru Rajin',
            'phone' => '081255556666',
            'status' => 'active',
        ]);
        $this->createSale($risingCustomer->id, $this->branchA->id, Carbon::now()->subDays(10), 350000);
        $this->createSale($risingCustomer->id, $this->branchA->id, Carbon::now()->subDays(2), 450000);

        $decliningCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Lama Menurun',
            'phone' => '081277778888',
            'status' => 'active',
        ]);
        $this->createSale($decliningCustomer->id, $this->branchA->id, Carbon::now()->subDays(25), 500000);
        $this->createSale($decliningCustomer->id, $this->branchA->id, Carbon::now()->subDays(10), 500000);
        $this->createSale($decliningCustomer->id, $this->branchA->id, Carbon::now()->subDays(8), 500000);

        $response = $this->actingAs($this->admin)->get(route('admin.customers.index'));

        $response->assertOk();
        $response->assertSee('Pemantauan Pelanggan Berisiko Berhenti');
        $response->assertSee('Pelanggan Perlu Followup');
        $response->assertSee('Mulai Berhenti');
        $response->assertSee('Tren Pelanggan: Baru Rajin Beli vs Lama Menurun (8 Minggu Terakhir)');
        $response->assertSee('7 Hari Lalu');
        $response->assertSee('Pelanggan Baru Rajin');
        $response->assertSee('Pelanggan Lama Menurun');
        $response->assertSee('customerLifecycleChart');
    }

    public function test_weekly_lifecycle_trends_uses_7_day_windows(): void
    {
        $asOf = Carbon::parse('2026-12-06 10:00:00');

        $risingCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Baru Rajin Mingguan',
            'phone' => '081211110000',
            'status' => 'active',
        ]);
        $this->createSale($risingCustomer->id, $this->branchA->id, $asOf->copy()->subDays(10), 200000);
        $this->createSale($risingCustomer->id, $this->branchA->id, $asOf->copy()->subDays(2), 250000);

        $decliningCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Lama Menurun Mingguan',
            'phone' => '081222220000',
            'status' => 'active',
        ]);
        $this->createSale($decliningCustomer->id, $this->branchA->id, $asOf->copy()->subDays(25), 300000);
        $this->createSale($decliningCustomer->id, $this->branchA->id, $asOf->copy()->subDays(10), 300000);
        $this->createSale($decliningCustomer->id, $this->branchA->id, $asOf->copy()->subDays(8), 300000);

        $service = app(CustomerChurnService::class);
        $trends = $service->getCustomerLifecycleTrends($this->business->id, $asOf);

        $this->assertCount(8, $trends['weekly_trends']);
        $this->assertSame(1, $trends['summary']['rising_new_count']);
        $this->assertSame(1, $trends['summary']['declining_old_count']);
        $this->assertSame(2, $trends['declining_old'][0]['prev_7d_tx']);
        $this->assertSame(0, $trends['declining_old'][0]['recent_7d_tx']);
    }

    public function test_butterfly_customers_are_excluded_from_churn_and_lifecycle_trends(): void
    {
        $asOf = Carbon::parse('2026-12-06 10:00:00');

        $butterfly = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pembeli Butterfly Lepas',
            'phone' => '081200009999',
            'status' => 'active',
            'customer_type' => Customer::TYPE_BUTTERFLY,
        ]);
        $this->createSale($butterfly->id, $this->branchA->id, $asOf->copy()->subDays(50), 250000);
        $this->createSale($butterfly->id, $this->branchA->id, $asOf->copy()->subDays(40), 250000);

        $service = app(CustomerChurnService::class);
        $churn = $service->analyzeBusinessChurn($this->business->id, $asOf);
        $trends = $service->getCustomerLifecycleTrends($this->business->id, $asOf);

        $this->assertSame(0, $churn['summary']['total_at_risk']);
        $this->assertSame(0, $trends['summary']['rising_new_count']);
        $this->assertSame(0, $trends['summary']['declining_old_count']);
    }

    protected function createSale(int $customerId, int $branchId, Carbon $date, float $amount): Transaction
    {
        return Transaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $branchId,
            'type' => 'sale',
            'customer_id' => $customerId,
            'total_amount' => $amount,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'completed',
            'transaction_date' => $date,
            'created_by' => $this->admin->id,
        ]);
    }
}
