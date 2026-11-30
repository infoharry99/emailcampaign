<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_contacts', function (Blueprint $table) {
            $table->string('job_title', 150)->nullable()->after('name');
            $table->string('country', 100)->nullable()->after('phone');
            $table->string('city', 100)->nullable()->after('country');
            $table->string('state', 100)->nullable()->after('city');
            $table->string('linkedin_url', 255)->nullable()->after('website');
            $table->string('company_linkedin', 255)->nullable()->after('linkedin_url');
            $table->string('employees_count', 100)->nullable()->after('company_linkedin');
            $table->string('annual_revenue', 100)->nullable()->after('employees_count');
            $table->json('custom_fields')->nullable()->after('business_description');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_contacts', function (Blueprint $table) {
            $table->dropColumn([
                'job_title',
                'country',
                'city',
                'state',
                'linkedin_url',
                'company_linkedin',
                'employees_count',
                'annual_revenue',
                'custom_fields',
            ]);
        });
    }
};
