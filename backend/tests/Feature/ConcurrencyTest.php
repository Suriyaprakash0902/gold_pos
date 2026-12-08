<?php

namespace Tests\Feature;

use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Real commits + a second database connection to prove row-level locking and that
 * two counters can never sell the same tagged item.
 */
class ConcurrencyTest extends TestCase
{
    protected bool $transactional = false;

    public function test_locked_tag_cannot_be_billed_by_second_counter_and_sold_tag_is_rejected(): void
    {
        $w = $this->world();
        $this->openRegister($w, $w['admin'], $w['main']->id);
        $tag = $w['tags'][1];

        config(['database.connections.pgsql_b' => config('database.connections.pgsql')]);
        $b = DB::connection('pgsql_b');
        $b->statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $w['tenant']->id]);

        // Counter B is mid-checkout holding the row lock.
        $b->beginTransaction();
        $this->assertCount(1, $b->select('SELECT id FROM product_tags WHERE id = ? FOR UPDATE', [$tag->id]));
        DB::statement("SET lock_timeout = '1s'");
        $cart = ['customer_id' => $w['customer']->id, 'items' => [['product_tag_id' => $tag->id]], 'payments' => [['method' => 'cash', 'amount' => '1']]];
        $this->as($w['admin'], $w['main']->id, 'conc-1')->postJson('/api/v1/sales', $cart)
            ->assertStatus(409)->assertJsonPath('code', 'conflict');

        // Counter B completes the sale and commits.
        $b->update("UPDATE product_tags SET status = 'sold' WHERE id = ?", [$tag->id]);
        $b->commit();
        DB::statement("SET lock_timeout = '0'");

        // Counter A retries – the tag is no longer available.
        $this->as($w['admin'], $w['main']->id, 'conc-2')->postJson('/api/v1/sales', $cart)->assertStatus(422);
        $this->assertSame(0, Sale::where('status', 'finalized')->count());
    }
}
