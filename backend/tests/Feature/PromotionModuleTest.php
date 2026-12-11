<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 5 (promotions). Needs the seeded data (php artisan db:seed).
 * DatabaseTransactions rolls back everything a test writes.
 */
class PromotionModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function as(string $email): static
    {
        $this->flushHeaders();
        $token = $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'demo1234'])->assertOk()->json('token');

        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$token);
    }

    private function body(array $over = []): array
    {
        return array_merge([
            'promo_code' => 'Test25', 'description' => 'Test offer', 'discount_type' => 'PERCENT', 'discount_value' => 25,
            'max_discount' => 400, 'min_order_amount' => 500,
            'valid_from' => Carbon::now()->subDay()->format('Y-m-d H:i:s'), 'valid_to' => Carbon::now()->addDays(10)->format('Y-m-d H:i:s'),
            'usage_limit_total' => 50, 'is_active' => true,
        ], $over);
    }

    public function test_public_list_has_only_codes_usable_now(): void
    {
        $codes = array_column($this->getJson('/api/promotions')->assertOk()->json('promotions'), 'promo_code');
        $this->assertContains('WELCOME10', $codes);
        $this->assertNotContains('EIDSPECIAL', $codes); // expired
        $this->assertNotContains('WEEKEND15', $codes);  // paused
    }

    public function test_staff_see_every_code_but_box_office_and_visitors_do_not(): void
    {
        $all = $this->as('manager.lahore@qissa.pk')->getJson('/api/promotions/all')->assertOk()->json('promotions');
        $codes = array_column($all, 'promo_code');
        $this->assertContains('EIDSPECIAL', $codes);
        $this->assertContains('WEEKEND15', $codes);
        $this->assertArrayHasKey('used_count', $all[0]);

        $this->as('boxoffice.lahore@qissa.pk')->getJson('/api/promotions/all')->assertStatus(403);
        $this->flushHeaders()->getJson('/api/promotions/all')->assertStatus(401);
    }

    public function test_create_update_pause_and_delete_with_audit(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');
        $res = $admin()->postJson('/api/promotions', $this->body())->assertCreated();
        $id = $res->json('promotion.promotion_id');
        $this->assertSame('TEST25', $res->json('promotion.promo_code')); // stored in upper case
        $this->assertSame(0, (int) $res->json('promotion.used_count'));

        $admin()->putJson("/api/promotions/$id", $this->body(['is_active' => false, 'description' => 'Paused now']))
            ->assertOk()->assertJsonPath('promotion.is_active', 0);
        $codes = array_column($this->getJson('/api/promotions')->json('promotions'), 'promo_code');
        $this->assertNotContains('TEST25', $codes);

        $this->assertSame(2, (int) DB::selectOne("SELECT COUNT(*) n FROM audit_log WHERE entity_name = 'promotion' AND entity_id = ?", [(string) $id])->n);
        $admin()->deleteJson("/api/promotions/$id")->assertOk();
        $admin()->deleteJson("/api/promotions/$id")->assertStatus(404);
    }

    public function test_validation_rules(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');
        $admin()->postJson('/api/promotions', $this->body(['promo_code' => 'WELCOME10']))->assertStatus(422)->assertJsonPath('errors.promo_code.0', 'This code already exists.');
        $admin()->postJson('/api/promotions', $this->body(['promo_code' => 'welcome10']))->assertStatus(422); // case-insensitive
        $admin()->postJson('/api/promotions', $this->body(['promo_code' => 'no spaces!']))->assertStatus(422)->assertJsonValidationErrors('promo_code');
        $admin()->postJson('/api/promotions', $this->body(['discount_value' => 150]))->assertStatus(422)->assertJsonPath('errors.discount_value.0', 'A percentage cannot exceed 100.');
        $admin()->postJson('/api/promotions', $this->body(['discount_value' => 0]))->assertStatus(422)->assertJsonValidationErrors('discount_value');
        $admin()->postJson('/api/promotions', $this->body(['valid_to' => Carbon::now()->subDays(3)->format('Y-m-d H:i:s')]))->assertStatus(422)->assertJsonValidationErrors('valid_to');
    }

    public function test_a_flat_discount_never_keeps_a_cap(): void
    {
        $res = $this->as('admin@qissa.pk')->postJson('/api/promotions', $this->body(['promo_code' => 'FLAT100', 'discount_type' => 'FLAT', 'discount_value' => 100, 'max_discount' => 50]))->assertCreated();
        $this->assertNull($res->json('promotion.max_discount'));
    }
}
