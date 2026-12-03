<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local copy of the Naqi Incentives API data (integration guide, section 1:
 * "the server keeps a local copy via periodic sync and shows each technician
 * only their own rows"). The app never calls Naqi directly.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per Naqi record (one row of one incentives page table).
        Schema::create('naqi_incentive_records', function (Blueprint $table) {
            $table->id();
            // "month:report:identity" — Naqi's stable upsert key.
            $table->string('record_id', 191)->unique();
            $table->char('month', 7)->index();
            $table->string('program', 32)->nullable()->index();   // sales | maintenance
            $table->string('section', 64)->nullable();
            $table->string('report_key', 64)->nullable();
            $table->string('report_title')->nullable();
            $table->string('track')->nullable();
            $table->string('subject_kind', 32)->nullable();        // personnel_number | login | group | name
            $table->string('subject_name')->nullable();
            // Unrounded — Naqi returns page precision; rounding is the app's job.
            $table->decimal('incentive_sar', 18, 4)->nullable();
            $table->decimal('revenue_sar', 18, 4)->nullable();
            $table->string('approval_status', 16)->nullable()->index();
            $table->string('waiting_for', 16)->nullable();
            $table->decimal('approved_sar', 18, 4)->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->json('payload');                                // the full record as Naqi sent it
            $table->timestamps();
        });

        // A record can belong to several personnel numbers of the same person.
        Schema::create('naqi_incentive_record_personnel', function (Blueprint $table) {
            $table->id();
            $table->string('record_id', 191)->index();
            $table->string('personnel_number', 64)->index();        // stored upper-cased
            $table->unique(['record_id', 'personnel_number']);
        });

        // Measured daily / weekly / monthly inputs (section 7).
        Schema::create('naqi_incentive_activities', function (Blueprint $table) {
            $table->id();
            $table->string('activity_id', 191)->unique();
            $table->string('grain', 8)->index();                    // day | week | month
            $table->string('personnel_number', 64)->nullable()->index();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('covered_from')->nullable()->index();
            $table->date('covered_to')->nullable();
            $table->decimal('work_days', 12, 4)->nullable();
            $table->decimal('revenue_sar', 18, 4)->nullable();
            $table->decimal('completed_units', 12, 4)->nullable();
            $table->json('payload');
            $table->timestamps();
        });

        // ETag + snapshot identity per synced unit (e.g. "records:2026-11").
        Schema::create('naqi_incentive_sync_states', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('etag')->nullable();
            $table->string('data_version')->nullable();
            $table->string('data_as_of')->nullable();
            $table->string('approvals_as_of')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->string('last_status', 32)->nullable();          // updated | unchanged | failed
            $table->text('last_error')->nullable();
            $table->string('last_request_id')->nullable();
            $table->json('payload')->nullable();                    // used for the cached schema document
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('naqi_incentive_sync_states');
        Schema::dropIfExists('naqi_incentive_activities');
        Schema::dropIfExists('naqi_incentive_record_personnel');
        Schema::dropIfExists('naqi_incentive_records');
    }
};
