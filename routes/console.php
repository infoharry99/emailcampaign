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

Artisan::command('seed:webdev', function () {
    $this->info('Importing UK Web Development & Research leads with all column data...');
    $imported = (new \Database\Seeders\WebDevUkLeadsSeeder())->run();
    $list = \App\Models\MarketingContactList::where('name', \Database\Seeders\WebDevUkLeadsSeeder::LIST_NAME)->first();
    $listCount = $list ? $list->contacts()->count() : 0;
    $count = \App\Models\MarketingContact::count();
    $this->info("Imported {$imported} leads ({$listCount} in list '" . \Database\Seeders\WebDevUkLeadsSeeder::LIST_NAME . "'). Total contacts: {$count}");
})->purpose('Import UK Web Development & Research leads into Contacts Master and Contact List');

Artisan::command('marketing:process-followups', function () {
    $aiService = app(\App\Services\OpenAIService::class);
    $sesService = app(\App\Services\AwsSesService::class);

    $campaigns = \App\Models\MarketingCampaign::where('campaign_type', 'ai_personalized')
        ->where(function ($q) {
            $q->where('followup_day3_enabled', true)
              ->orWhere('followup_day7_enabled', true);
        })
        ->get();

    $totalSent = 0;

    foreach ($campaigns as $campaign) {
        foreach ([3, 7] as $step) {
            if ($step === 3 && !$campaign->followup_day3_enabled) continue;
            if ($step === 7 && !$campaign->followup_day7_enabled) continue;

            $alreadyIds = $campaign->emails()->where('sequence_step', $step)->pluck('contact_id')->toArray();

            $dueDay0 = $campaign->emails()
                ->with('contact')
                ->where('sequence_step', 0)
                ->whereIn('status', ['sent', 'delivered', 'opened', 'clicked'])
                ->where('sent_at', '<=', now()->subDays($step))
                ->whereNotIn('contact_id', $alreadyIds)
                ->limit(100)
                ->get();

            foreach ($dueDay0 as $day0) {
                $contact = $day0->contact;
                if (!$contact || $contact->subscription_status !== 'subscribed' || $contact->consent_status !== 'granted') {
                    continue;
                }
                if (\App\Models\MarketingSuppression::isSuppressed($contact->email)) {
                    continue;
                }

                $draft = $aiService->generateFollowUpEmail($contact, $campaign, $step, $day0->subject);

                $followup = \App\Models\MarketingEmail::create([
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'sequence_step' => $step,
                    'recipient_email' => $contact->email,
                    'recipient_name' => $contact->name,
                    'subject' => $draft['subject'],
                    'body_html' => $draft['body_html'],
                    'body_text' => $draft['body_text'],
                    'ai_rationale' => $draft['ai_rationale'] ?? null,
                    'is_ai_generated' => true,
                    'is_approved' => true,
                    'status' => 'queued',
                    'generated_at' => now(),
                    'queued_at' => now(),
                    'ai_metadata' => $draft['metadata'] ?? null,
                ]);

                $res = $sesService->sendMarketingEmail($followup);
                if (!empty($res['success'])) {
                    $totalSent++;
                }
                usleep(80_000);
            }
        }

        $campaign->recalculateStats();
    }

    $this->info("Processed follow-ups successfully. Total sent: {$totalSent}");
})->purpose('Automatically generate and dispatch due Day 3 and Day 7 follow-up emails');
