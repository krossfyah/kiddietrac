<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* ADP, PHASE B (2026-12-04, Anthony: "go ahead with phase b with adp"): the direct ADP API connection for ADP Workforce Now
   (US and Canada). HR add-on, agency admins. App\Support\HrAdpApi (connection, workers) + App\Support\HrAdpSend (sending hours).
   - agency_adp_api: one row per agency. Client ID, client secret, the private key and the certificate are ENCRYPTED
     (Crypt, like agency_xero); the CSR is public. OFF until a connection test passes (status 'connected').
   - hr_adp_workers: a short-lived cache of ADP workers (only what matching needs: ids, File #, company code, name,
     SHA-256 of their e-mail addresses, status). Replaced on every pull, never shown outside the agency.
   - hr_adp_numbers.associate_oid: the ADP worker an admin confirmed for a person.
   - hr_adp_sends / hr_adp_send_rows: every API send, one row per person per company code, with our request IDs, ADP's
     answer, attempts and the payload hash (idempotency: a row is posted at most once unless an admin says otherwise).
   - hr_adp_exports.channel: 'file' (Phase A) or 'api' (the JSON that was sent, kept like a file).
   - hr_adp_auto_log: one line per period the automatic send looked at (sent, or held back with a reason). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agency_adp_api')) {
            Schema::create('agency_adp_api', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->unique();
                $t->string('environment', 12)->default('production');
                $t->string('region', 4)->default('ca');
                $t->text('client_id')->nullable();
                $t->text('client_secret')->nullable();
                $t->text('private_key')->nullable();
                $t->text('csr')->nullable();
                $t->text('certificate')->nullable();
                $t->string('cert_source', 8)->nullable();          // csr | upload
                $t->string('cert_subject', 190)->nullable();
                $t->string('cert_serial', 80)->nullable();
                $t->char('cert_fingerprint', 64)->nullable();
                $t->dateTime('cert_not_after')->nullable();
                $t->string('reg_code', 12)->default('R');
                $t->string('ot_code', 12)->default('O');
                $t->string('status', 12)->default('off');          // off | setup | connected | failed
                $t->dateTime('last_test_at')->nullable();
                $t->boolean('last_test_ok')->default(false);
                $t->string('last_test_message', 300)->nullable();
                $t->char('tested_fingerprint', 64)->nullable();    // credentials + certificate the passing test used
                $t->dateTime('connected_at')->nullable();
                $t->unsignedBigInteger('connected_by_id')->nullable();
                $t->boolean('auto_send')->default(false);
                $t->string('test_base', 120)->nullable();          // TEST AGENCIES ONLY: the local mock ADP server
                $t->dateTime('expiry_warned_30_at')->nullable();
                $t->dateTime('expiry_warned_7_at')->nullable();
                $t->unsignedBigInteger('updated_by_id')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('hr_adp_workers')) {
            Schema::create('hr_adp_workers', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->string('associate_oid', 40);
                $t->string('worker_id', 40)->nullable();
                $t->string('file_number', 20)->nullable();
                $t->string('company_code', 10)->nullable();
                $t->string('given_name', 80)->nullable();
                $t->string('family_name', 80)->nullable();
                $t->json('email_hashes')->nullable();
                $t->string('worker_status', 20)->nullable();       // ADP workerStatus (Active / Inactive / Terminated …)
                $t->string('assignment_status', 20)->nullable();   // ADP assignmentStatus code of this work assignment
                $t->boolean('primary_assignment')->default(false);
                $t->dateTime('fetched_at');
                $t->index(['agency_id', 'file_number']);
                $t->index(['agency_id', 'associate_oid']);
            });
        }
        if (! Schema::hasTable('hr_adp_worker_pulls')) {
            Schema::create('hr_adp_worker_pulls', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->unique();
                $t->string('status', 12)->default('idle');          // queued | running | done | failed
                $t->unsignedInteger('workers')->default(0);
                $t->string('message', 300)->nullable();
                $t->unsignedBigInteger('requested_by_id')->nullable();
                $t->dateTime('requested_at')->nullable();
                $t->dateTime('finished_at')->nullable();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('hr_adp_numbers') && ! Schema::hasColumn('hr_adp_numbers', 'associate_oid')) {
            Schema::table('hr_adp_numbers', function (Blueprint $t) {
                $t->string('associate_oid', 40)->nullable()->after('company_code');
                $t->unsignedBigInteger('linked_by_id')->nullable()->after('associate_oid');
                $t->dateTime('linked_at')->nullable()->after('linked_by_id');
            });
        }
        if (Schema::hasTable('hr_adp_exports') && ! Schema::hasColumn('hr_adp_exports', 'channel')) {
            Schema::table('hr_adp_exports', function (Blueprint $t) {
                $t->string('channel', 8)->default('file')->after('product');
                $t->unsignedBigInteger('api_send_id')->nullable()->after('channel');
            });
        }
        if (! Schema::hasTable('hr_adp_sends')) {
            Schema::create('hr_adp_sends', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('export_id')->nullable();
                $t->date('period_from');
                $t->date('period_to');
                $t->string('batch_id', 16)->nullable();
                $t->string('kind', 10)->default('full');            // full | resend
                $t->unsignedBigInteger('parent_send_id')->nullable();
                $t->string('send_key', 40)->nullable();             // the browser's one-time key: a double click is one send
                $t->string('status', 12)->default('queued');        // queued | running | done | partial | failed
                $t->unsignedInteger('total_rows')->default(0);
                $t->unsignedInteger('accepted')->default(0);
                $t->unsignedInteger('rejected')->default(0);
                $t->unsignedInteger('unknown')->default(0);
                $t->unsignedInteger('held')->default(0);
                $t->json('totals')->nullable();
                $t->string('message', 300)->nullable();
                $t->boolean('auto')->default(false);
                $t->unsignedBigInteger('repeat_of_id')->nullable();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->dateTime('started_at')->nullable();
                $t->dateTime('finished_at')->nullable();
                $t->timestamps();
                $t->unique(['agency_id', 'send_key']);
                $t->index(['agency_id', 'period_from', 'period_to']);
            });
        }
        if (! Schema::hasTable('hr_adp_send_rows')) {
            Schema::create('hr_adp_send_rows', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('send_id')->index();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('user_id');
                $t->string('name', 160);
                $t->string('company_code', 10);
                $t->string('batch_id', 16);
                $t->string('associate_oid', 40)->nullable();
                $t->string('file_number', 20)->nullable();
                $t->json('lines');                                  // what this row sends: hours / amounts per code
                $t->char('payload_hash', 64);
                $t->char('request_id', 36)->nullable();             // our ID for the latest attempt
                $t->string('modification', 8)->nullable();          // Add | Append (ADP _modificationTypeCode)
                $t->string('status', 10)->default('pending');       // pending | sending | accepted | rejected | unknown | held
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->dateTime('next_try_at')->nullable();
                $t->unsignedSmallInteger('http_status')->nullable();
                $t->string('adp_message', 600)->nullable();
                $t->json('attempt_log')->nullable();
                $t->dateTime('sent_at')->nullable();
                $t->unsignedBigInteger('resolved_by_id')->nullable();
                $t->timestamps();
                $t->unique(['send_id', 'user_id', 'company_code']);
                $t->index(['agency_id', 'company_code', 'batch_id', 'status']);
            });
        }
        if (! Schema::hasTable('hr_adp_auto_log')) {
            Schema::create('hr_adp_auto_log', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->date('period_from');
                $t->date('period_to');
                $t->string('outcome', 10);                          // sent | held
                $t->unsignedBigInteger('send_id')->nullable();
                $t->string('message', 300)->nullable();
                $t->timestamps();
                $t->unique(['agency_id', 'period_from', 'period_to']);
            });
        }
    }

    public function down(): void
    {
        // Send records are kept (they prove what was sent to ADP).
    }
};
