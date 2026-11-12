<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Statement reconciliation was removed from the module — drop its tables
 * where the create migration already ran. dropIfExists makes this a no-op
 * on installs that never had them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('acc_recon_lines');
        Schema::dropIfExists('acc_recon_statements');
    }

    public function down(): void
    {
        // Feature removed — no recreate path.
    }
};
