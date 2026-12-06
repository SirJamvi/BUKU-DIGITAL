<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\DriverTripConfirmation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Admin\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AcsTripConfirmationSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('services.sync.secret', 'sync-secret-123');
    }

    public function test_sync_endpoint_rejects_unauthorized_request(): void
    {
        $response = $this->postJson('/api/v1/sync/acs/trip-confirmation', [
            'delivery_trip_code'    => 'TRIP-WB-261206-01',
            'trip_date'             => '2026-12-06',
            'confirmed_at'          => '2026-12-06T10:05:00+07:00',
            'prep_duration_minutes' => 5,
            'sla_status'            => 'on_time',
            'is_tarpaulin_required' => true,
            'tarpaulin_checked'     => true,
        ]);

        $response->assertStatus(401);
    }

    public function test_sync_endpoint_upserts_confirmation_idempotently(): void
    {
        $payload = [
            'business_id'           => 10,
            'branch_id'             => 2,
            'driver_id'             => 99,
            'delivery_trip_code'    => 'TRIP-WB-261206-01',
            'trip_date'             => '2026-12-06',
            'pos_created_at'        => '2026-12-06T10:00:00+07:00',
            'confirmed_at'          => '2026-12-06T10:07:00+07:00',
            'prep_duration_minutes' => 7,
            'sla_status'            => 'on_time',
            'is_tarpaulin_required' => true,
            'tarpaulin_checked'     => true,
            'photo_url'             => 'https://attendance.test/storage/checksheets/tarp_photo/demo.jpg',
            'order_count'           => 3,
            'total_balls'           => 18,
            'notes'                 => 'Terpal rapi',
        ];

        $this->withHeaders(['X-Sync-Secret' => 'sync-secret-123'])
            ->postJson('/api/v1/sync/acs/trip-confirmation', $payload)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $payload['notes'] = 'Terpal rapi diperbarui';

        $this->withHeaders(['X-Sync-Secret' => 'sync-secret-123'])
            ->postJson('/api/v1/sync/acs/trip-confirmation', $payload)
            ->assertStatus(200);

        $this->assertDatabaseCount('driver_trip_confirmations', 1);
        $this->assertDatabaseHas('driver_trip_confirmations', [
            'delivery_trip_code'    => 'TRIP-WB-261206-01',
            'prep_duration_minutes' => 7,
            'tarpaulin_checked'     => 1,
            'notes'                 => 'Terpal rapi diperbarui',
        ]);
    }

    public function test_user_service_driver_recap_attaches_trip_confirmation_metrics(): void
    {
        $business = Business::create(['name' => 'ES Kristal Test']);
        $driver = User::create([
            'business_id' => $business->id,
            'name'        => 'Driver Test',
            'email'       => 'driver@test.local',
            'password'    => Hash::make('secret'),
            'role'        => 'driver',
            'is_active'   => true,
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name'        => 'Es Kristal 20kg',
            'category_id' => 1,
            'unit'        => 'Ball',
            'base_price'  => 15000,
            'cost_price'  => 10000,
            'is_active'   => true,
        ]);

        $trx = Transaction::create([
            'business_id'        => $business->id,
            'driver_id'          => $driver->id,
            'delivery_trip_code' => 'TRIP-WB-261206-10',
            'type'               => 'sale',
            'payment_method'     => 'cash',
            'payment_status'     => 'paid',
            'status'             => 'completed',
            'total_amount'       => 150000,
            'transaction_date'   => '2026-12-06 11:00:00',
        ]);

        $trx->details()->create([
            'product_id' => $product->id,
            'quantity'   => 10,
            'price'      => 15000,
            'subtotal'   => 150000,
        ]);

        DriverTripConfirmation::create([
            'business_id'           => $business->id,
            'driver_id'             => $driver->id,
            'delivery_trip_code'    => 'TRIP-WB-261206-10',
            'trip_date'             => '2026-12-06',
            'pos_created_at'        => '2026-12-06 11:00:00',
            'confirmed_at'          => '2026-12-06 11:09:00',
            'prep_duration_minutes' => 9,
            'sla_status'            => 'on_time',
            'is_tarpaulin_required' => true,
            'tarpaulin_checked'     => true,
            'photo_url'             => 'https://attendance.test/storage/demo.jpg',
        ]);

        $recap = app(UserService::class)->getDriverDeliveryRecap(
            $business->id,
            '2026-12-06',
            '2026-12-06',
            (string) $driver->id
        );

        $this->assertCount(1, $recap);
        $this->assertEquals(1, $recap[0]['confirmed_trips']);
        $this->assertEquals(100.0, $recap[0]['departure_compliance_pct']);
        $this->assertEquals(9.0, $recap[0]['avg_prep_minutes']);
        $this->assertNotNull($recap[0]['trips'][0]['confirmation']);
        $this->assertTrue($recap[0]['trips'][0]['confirmation']['tarpaulin_checked']);
    }
}
