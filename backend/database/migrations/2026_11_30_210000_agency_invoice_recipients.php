<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* WHO GETS KIDDIETRAC'S INVOICE + ACCOUNTING EMAILS, per agency (2026-11-30, Anthony: "invoices email should only go to
   the admin and not directors - make this configurable ... for each agency"). NULL = 'admins' (the default);
   'admins_directors' adds the agency's centre directors. Read by App\Support\PlatformAccounts::recipients(). */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $t) {
            if (! Schema::hasColumn('agencies', 'invoice_recipients')) $t->string('invoice_recipients', 20)->nullable();
        });
    }

    public function down(): void {}
};
