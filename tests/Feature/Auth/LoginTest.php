<?php

namespace Tests\Feature\Auth;

use App\Models\Branch;
use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_with_secondary_kasir_role_can_login_and_record_user_session(): void
    {
        $admin = User::create([
            'name' => 'Admin Owner',
            'email' => 'admin-login@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $business = Business::create([
            'name' => 'Test Business',
            'owner_id' => $admin->id,
        ]);
        $admin->update(['business_id' => $business->id]);

        $branch = Branch::create([
            'business_id' => $business->id,
            'name' => 'Cabang Pusat',
            'code' => 'CB-01',
            'is_main' => true,
            'is_active' => true,
            'manager_id' => $admin->id,
        ]);

        $driver = User::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'name' => 'Driver Kasir',
            'email' => 'driver-kasir@test.com',
            'password' => bcrypt('password'),
            'role' => 'driver',
            'secondary_roles' => ['kasir'],
            'is_active' => true,
        ]);
        $driver->syncBranches([$branch->id], $branch->id);

        $response = $this->post('/login', [
            'email' => 'driver-kasir@test.com',
            'password' => 'password',
        ]);

        $response->assertRedirect('/kasir/dashboard');
        $this->assertAuthenticatedAs($driver);
        $this->assertDatabaseHas('user_sessions', [
            'user_id' => $driver->id,
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'role' => 'driver',
        ]);
    }

    public function test_ko_with_secondary_admin_role_can_login_and_record_user_session(): void
    {
        $admin = User::create([
            'name' => 'Admin Owner',
            'email' => 'admin-ko-login@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $business = Business::create([
            'name' => 'Test Business KO',
            'owner_id' => $admin->id,
        ]);
        $admin->update(['business_id' => $business->id]);

        $koAdmin = User::create([
            'business_id' => $business->id,
            'name' => 'KO Admin',
            'email' => 'ko-admin@test.com',
            'password' => bcrypt('password'),
            'role' => 'ko',
            'secondary_roles' => ['admin'],
            'is_active' => true,
        ]);

        $response = $this->post('/login', [
            'email' => 'ko-admin@test.com',
            'password' => 'password',
        ]);

        $response->assertRedirect('/admin/dashboard');
        $this->assertAuthenticatedAs($koAdmin);
        $this->assertDatabaseHas('user_sessions', [
            'user_id' => $koAdmin->id,
            'business_id' => $business->id,
            'role' => 'ko',
        ]);
    }
}
