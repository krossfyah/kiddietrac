<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* What a discount line on a proposal comes off (2026-12-02, App\Support\QuoteDiscounts): all / recurring /
   one-time / lines, and for "lines" the positions of the lines it covers. NULL = the catalogue discount's applies_to. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_quote_items', function (Blueprint $t) {
            if (! Schema::hasColumn('sales_quote_items', 'discount_applies')) $t->string('discount_applies', 12)->nullable()->after('discount_value');
            if (! Schema::hasColumn('sales_quote_items', 'discount_lines')) $t->string('discount_lines', 255)->nullable()->after('discount_applies');
        });
    }

    public function down(): void
    {
        Schema::table('sales_quote_items', fn (Blueprint $t) => $t->dropColumn(['discount_applies', 'discount_lines']));
    }
};
