<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('seed:leads', function () {
    $this->info('Seeding initial 20 B2B leads...');
    (new \Database\Seeders\LeadsCsvSeeder())->run();
    $count = \App\Models\MarketingContact::count();
    $this->info("Seeded leads successfully! Total contacts: {$count}");
})->purpose('Seed 20 verified B2B leads into Contacts Master');

Artisan::command('seed:ipluk', function () {
    $this->info('Seeding 187 IPLUK UK Business Directory leads...');
    (new \Database\Seeders\IplukDirectorySeeder())->run();
    $list = \App\Models\MarketingContactList::where('name', 'IPLUK UK Business Directory')->first();
    $listCount = $list ? $list->contacts()->count() : 0;
    $count = \App\Models\MarketingContact::count();
    $this->info("Imported {$listCount} IPLUK UK Business Leads into list 'IPLUK UK Business Directory'! Total contacts: {$count}");
})->purpose('Seed 187 IPLUK UK Business Directory leads into Contacts Master and Contact List');

Artisan::command('seed:insurance', function () {
    $this->info('Importing 540+ Insurance & FinTech executive leads with all column data...');
    $imported = (new \Database\Seeders\InsuranceLeadsSeeder())->run();
    $list = \App\Models\MarketingContactList::where('name', 'Insurance & FinTech Executives (UK)')->first();
    $listCount = $list ? $list->contacts()->count() : 0;
    $count = \App\Models\MarketingContact::count();
    $this->info("Imported {$imported} leads ({$listCount} in list 'Insurance & FinTech Executives (UK)'). Total contacts: {$count}");
})->purpose('Import Insurance-806 leads with full column retention into Contacts Master and Contact List');
