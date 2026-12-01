<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->boolean('followup_day3_enabled')->default(false)->after('sending_mode');
            $table->boolean('followup_day7_enabled')->default(false)->after('followup_day3_enabled');
        });

        Schema::table('marketing_emails', function (Blueprint $table) {
            $table->unsignedSmallInteger('sequence_step')->default(0)->after('contact_id')->index();
            // Ensure campaign_id has a standalone index before dropping the composite unique index (for MySQL FK safety)
            $table->index('campaign_id', 'marketing_emails_campaign_id_idx');
            $table->dropUnique(['campaign_id', 'contact_id']);
            $table->unique(['campaign_id', 'contact_id', 'sequence_step'], 'marketing_emails_campaign_contact_step_unique');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_emails', function (Blueprint $table) {
            $table->dropUnique('marketing_emails_campaign_contact_step_unique');
            $table->unique(['campaign_id', 'contact_id']);
            $table->dropIndex('marketing_emails_campaign_id_idx');
            $table->dropColumn('sequence_step');
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropColumn(['followup_day3_enabled', 'followup_day7_enabled']);
        });
    }
};
