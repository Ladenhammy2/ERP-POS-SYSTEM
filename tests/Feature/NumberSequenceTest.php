<?php

namespace Tests\Feature;

use App\Models\POSbot\Sale;
use App\Support\NumberSequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

class NumberSequenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_next_allocates_increasing_unique_numbers(): void
    {
        $allocated = [];
        for ($i = 0; $i < 5; $i++) {
            $allocated[] = NumberSequence::next('test.seq', fn () => 0);
        }

        $this->assertSame([1, 2, 3, 4, 5], $allocated);
        $this->assertSame(1, DB::table('number_sequences')->where('name', 'test.seq')->count());
        $this->assertSame(5, (int) DB::table('number_sequences')->where('name', 'test.seq')->value('value'));
    }

    public function test_keys_are_independent(): void
    {
        $this->assertSame(1, NumberSequence::next('seq.a', fn () => 0));
        $this->assertSame(1, NumberSequence::next('seq.b', fn () => 0));
        $this->assertSame(2, NumberSequence::next('seq.a', fn () => 0));
    }

    public function test_next_for_column_seeds_from_existing_max(): void
    {
        Schema::create('seq_probe', function (Blueprint $table) {
            $table->id();
            $table->string('doc_no');
        });

        DB::table('seq_probe')->insert([
            ['doc_no' => 'TST-7'],
            ['doc_no' => 'TST-42'],
            ['doc_no' => 'OTHER-99'],
        ]);

        $this->assertSame(43, NumberSequence::nextForColumn('probe', 'seq_probe', 'doc_no', 'TST-'));
        $this->assertSame(44, NumberSequence::nextForColumn('probe', 'seq_probe', 'doc_no', 'TST-'));
    }

    public function test_next_for_column_constraints_scope_the_seed(): void
    {
        Schema::create('seq_probe_scoped', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('doc_no');
        });

        DB::table('seq_probe_scoped')->insert([
            ['company_id' => 1, 'doc_no' => 'TST-7'],
            ['company_id' => 2, 'doc_no' => 'TST-42'],
        ]);

        $this->assertSame(8, NumberSequence::nextForColumn('probe.c1', 'seq_probe_scoped', 'doc_no', 'TST-', ['company_id' => 1]));
        $this->assertSame(43, NumberSequence::nextForColumn('probe.c2', 'seq_probe_scoped', 'doc_no', 'TST-', ['company_id' => 2]));
        $this->assertSame(9, NumberSequence::nextForColumn('probe.c1', 'seq_probe_scoped', 'doc_no', 'TST-', ['company_id' => 1]));
    }

    public function test_peek_reads_but_does_not_consume(): void
    {
        $first = NumberSequence::peek('test.peek', fn () => 0);
        $second = NumberSequence::peek('test.peek', fn () => 0);

        $this->assertSame(1, $first);
        $this->assertSame($first, $second);
        $this->assertSame(0, DB::table('number_sequences')->where('name', 'test.peek')->count());

        // The mint that follows returns exactly what the preview showed.
        $this->assertSame($first, NumberSequence::next('test.peek', fn () => 0));
        $this->assertSame(2, NumberSequence::peek('test.peek', fn () => 0));
    }

    public function test_peek_for_column_seeds_without_consuming(): void
    {
        Schema::create('seq_peek_probe', function (Blueprint $table) {
            $table->id();
            $table->string('doc_no');
        });

        DB::table('seq_peek_probe')->insert([['doc_no' => 'TST-7']]);

        $this->assertSame(8, NumberSequence::peekForColumn('peek.probe', 'seq_peek_probe', 'doc_no', 'TST-'));
        $this->assertSame(0, DB::table('number_sequences')->where('name', 'peek.probe')->count());
        $this->assertSame(8, NumberSequence::nextForColumn('peek.probe', 'seq_peek_probe', 'doc_no', 'TST-'));
    }

    public function test_sale_invoice_peek_matches_next_mint(): void
    {
        $peeked = Sale::peekInvoiceNo();

        $this->assertSame($peeked, Sale::peekInvoiceNo());
        $this->assertSame($peeked, Sale::generateInvoiceNo());
    }

    public function test_generated_invoice_numbers_are_unique_and_sequential(): void
    {
        $first = Sale::generateInvoiceNo();
        $second = Sale::generateInvoiceNo();

        $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{5}$/', $first);
        $this->assertNotSame($first, $second);
        $this->assertSame(
            (int) substr($first, -5) + 1,
            (int) substr($second, -5)
        );
    }

    public function test_invoice_sequence_continues_above_existing_rows(): void
    {
        $company = \App\Models\Company::create([
            'name' => 'Seq Co',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);

        DB::table('sales')->insert([
            'company_id' => $company->id,
            'invoice_no' => 'INV-' . now()->year . '-99900',
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'price_type' => 'retail',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $next = Sale::generateInvoiceNo();

        $this->assertSame('INV-' . now()->year . '-99901', $next);
    }
}
