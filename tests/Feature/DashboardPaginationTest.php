<?php

namespace Tests\Feature;

use Tests\TestCase;

class DashboardPaginationTest extends TestCase
{
    public function test_tenure_details_default_to_ten_employees_per_page(): void
    {
        $response = $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->get('/dashboard/tenure/under-10');

        $response->assertOk()->assertJsonPath('per_page', 10);
        $this->assertLessThanOrEqual(10, count($response->json('data')));
    }
}
