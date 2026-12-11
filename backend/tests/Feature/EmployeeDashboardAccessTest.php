<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The employee dashboard must not expose the company's cash position nor
 * let an employee create purchase orders: treasury, banking and purchasing
 * writes are manager-level in the rights matrix, as in the sidebar.
 */
class EmployeeDashboardAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
    }

    public function test_employee_still_gets_the_sales_dashboard(): void
    {
        $this->actingAs($this->employee, 'api')->getJson('/api/v1/dashboard/stats')->assertOk();
    }

    public function test_employee_cannot_read_treasury_figures(): void
    {
        foreach ([
            '/api/v1/dashboard/treasury',
            '/api/v1/instruments',
            '/api/v1/instruments/summary',
            '/api/v1/installment-plans',
            '/api/v1/installments/overdue',
            '/api/v1/payments',
            '/api/v1/payments/summary',
            '/api/v1/bank-accounts',
            '/api/v1/bank-transactions',
            '/api/v1/reconciliation/pending',
        ] as $url) {
            $this->actingAs($this->employee, 'api')->getJson($url)->assertStatus(403);
        }
    }

    public function test_manager_reads_the_treasury_dashboard(): void
    {
        $this->actingAs($this->manager, 'api')
            ->getJson('/api/v1/dashboard/treasury')
            ->assertOk()
            ->assertJsonStructure(['instruments', 'reconciliation', 'collections', 'installments']);
    }

    public function test_employee_cannot_create_a_purchase_order(): void
    {
        $this->actingAs($this->employee, 'api')
            ->postJson('/api/v1/purchases', ['supplier' => 1, 'lines' => []])
            ->assertStatus(403);
    }
}
