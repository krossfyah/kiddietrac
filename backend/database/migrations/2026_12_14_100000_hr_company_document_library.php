<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KiddieTrac HR (2026-11-29, Anthony: "documents and letters section should be a full controlled file repository for
 * company documents"): the COMPANY DOCUMENT LIBRARY. App\Support\HrLibrary holds every rule.
 *
 * - hr_library_folders: folders and subfolders (parent_id). centre_id = the centre that owns it (directors of that centre
 *   manage it); NULL = agency-wide (agency admins). access_mode inherit|all|managers|custom (+ roles / centres / people).
 * - hr_library_docs: one controlled document: title, description, category, tags, owner (a staff member), next review
 *   date, status (draft|submitted|returned|published|archived, the latest version's), the published version staff see.
 *   doc_no = the agency's running number (RefCode type D: ILH-D-0007). Access as folders, "inherit" = the folder's.
 * - hr_library_versions: every version ever uploaded, never deleted: file (ProtectedMedia hr-documents/<agency>/),
 *   who, when, change note, lifecycle, the approval stamp (who / when / IP / approximate place).
 * - hr_library_acks: "read and acknowledge" requests, one per person per version; read_at = opened it,
 *   acknowledged_at + stamp = ticked "I have read and understood".
 * - hr_library_alerts: review reminders already sent (one per step per review date).
 *
 * The old company folders (hr_doc_folders + hr_documents with folder_id) move in here as version 1, published, in a
 * root folder with the same audience; their "read and accept" receipts become acknowledgements. HrLibrary::migrateLegacy,
 * idempotent (legacy_* columns). The files are not copied: the version points at the same protected file.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hr_library_folders')) {
            Schema::create('hr_library_folders', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('parent_id')->nullable()->index();
                $t->unsignedBigInteger('centre_id')->nullable();
                $t->string('name', 120);
                $t->string('access_mode', 10)->default('inherit');
                $t->json('access_roles')->nullable();
                $t->json('access_centres')->nullable();
                $t->json('access_people')->nullable();
                $t->unsignedBigInteger('legacy_folder_id')->nullable()->index();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamp('deleted_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('hr_library_docs')) {
            Schema::create('hr_library_docs', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedInteger('doc_no')->nullable();
                $t->unsignedBigInteger('folder_id')->index();
                $t->unsignedBigInteger('centre_id')->nullable();
                $t->string('title', 200);
                $t->text('description')->nullable();
                $t->string('category', 60)->nullable();
                $t->string('tags', 255)->nullable();
                $t->unsignedBigInteger('owner_user_id')->nullable()->index();
                $t->date('review_on')->nullable();
                $t->unsignedSmallInteger('review_every_months')->nullable();
                $t->timestamp('last_reviewed_at')->nullable();
                $t->unsignedBigInteger('last_reviewed_by_id')->nullable();
                $t->string('status', 12)->default('draft');
                $t->unsignedBigInteger('published_version_id')->nullable();
                $t->unsignedBigInteger('latest_version_id')->nullable();
                $t->string('access_mode', 10)->default('inherit');
                $t->json('access_roles')->nullable();
                $t->json('access_centres')->nullable();
                $t->json('access_people')->nullable();
                $t->unsignedBigInteger('legacy_document_id')->nullable()->index();
                $t->unsignedBigInteger('created_by_id')->nullable();
                $t->timestamp('archived_at')->nullable();
                $t->unsignedBigInteger('archived_by_id')->nullable();
                $t->timestamps();
                $t->unique(['agency_id', 'doc_no'], 'hr_library_docs_no_unique');
            });
        }
        if (! Schema::hasTable('hr_library_versions')) {
            Schema::create('hr_library_versions', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('document_id')->index();
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedInteger('version_no');
                $t->string('file_path', 255);
                $t->string('file_name', 180)->nullable();
                $t->string('file_mime', 100)->nullable();
                $t->unsignedInteger('file_size')->default(0);
                $t->string('change_note', 500)->nullable();
                $t->unsignedBigInteger('restored_from_id')->nullable();
                $t->string('status', 12)->default('draft');   // draft | submitted | returned | published | superseded
                $t->unsignedBigInteger('uploaded_by_id')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->unsignedBigInteger('submitted_by_id')->nullable();
                $t->timestamp('returned_at')->nullable();
                $t->unsignedBigInteger('returned_by_id')->nullable();
                $t->string('return_reason', 500)->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->unsignedBigInteger('approved_by_id')->nullable();
                $t->string('approved_ip', 45)->nullable();
                $t->string('approved_location', 160)->nullable();
                $t->timestamp('published_at')->nullable();
                $t->boolean('reack_required')->default(false);
                $t->timestamps();
                $t->unique(['document_id', 'version_no'], 'hr_library_versions_no_unique');
            });
        }
        if (! Schema::hasTable('hr_library_acks')) {
            Schema::create('hr_library_acks', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('agency_id')->index();
                $t->unsignedBigInteger('document_id')->index();
                $t->unsignedBigInteger('version_id');
                $t->unsignedBigInteger('user_id')->index();
                $t->unsignedBigInteger('requested_by_id')->nullable();
                $t->timestamp('requested_at')->nullable();
                $t->date('due_on')->nullable();
                $t->timestamp('read_at')->nullable();
                $t->timestamp('acknowledged_at')->nullable();
                $t->string('ack_ip', 45)->nullable();
                $t->string('ack_location', 160)->nullable();
                $t->timestamp('reminded_at')->nullable();
                $t->unsignedSmallInteger('remind_count')->default(0);
                $t->unique(['version_id', 'user_id'], 'hr_library_acks_unique');
            });
        }
        if (! Schema::hasTable('hr_library_alerts')) {
            Schema::create('hr_library_alerts', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('document_id');
                $t->string('step_key', 40);
                $t->timestamp('sent_at')->nullable();
                $t->unique(['document_id', 'step_key'], 'hr_library_alerts_unique');
            });
        }

        \App\Support\HrLibrary::migrateLegacy();
    }

    public function down(): void
    {
        // Additive: the library keeps its records (the old rows are only archived, never deleted).
    }
};
