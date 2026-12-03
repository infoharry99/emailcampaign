<?php

namespace Tests\Feature;

use App\Models\MarketingCampaign;
use App\Models\MarketingContact;
use App\Models\MarketingContactList;
use App\Models\MarketingEmail;
use App\Models\MarketingSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiPersonalizedCampaignTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create([
            'email' => 'admin@thenexteck.com',
        ]);
    }

    public function test_can_create_ai_personalized_campaign_with_4_required_fields()
    {
        $list = MarketingContactList::create(['name' => 'Transport Partners']);

        $response = $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.store'), [
            'name' => 'Maritime Tech Outreach',
            'contact_list_ids' => [$list->id],
            'subject' => 'Optimizing Vessel Logistics with NextGen AI',
            'description' => 'Introduce our autonomous supply chain algorithms to maritime shipping and port logistics companies.',
        ]);

        $campaign = MarketingCampaign::where('name', 'Maritime Tech Outreach')->first();
        $this->assertNotNull($campaign);
        $this->assertEquals('ai_personalized', $campaign->campaign_type);
        $this->assertEquals([$list->id], $campaign->contact_list_ids);
        $this->assertEquals('Optimizing Vessel Logistics with NextGen AI', $campaign->subject);
        $this->assertEquals('Introduce our autonomous supply chain algorithms to maritime shipping and port logistics companies.', $campaign->description);
        $this->assertEquals('draft', $campaign->status);

        $response->assertRedirect(route('admin.marketing.ai-campaigns.show', $campaign));

        // Verify GET show page renders cleanly without UrlGenerationException
        $showResponse = $this->actingAs($this->user)->get(route('admin.marketing.ai-campaigns.show', $campaign));
        $showResponse->assertStatus(200);
        $showResponse->assertSee('Maritime Tech Outreach');
        $showResponse->assertSee('Transport Partners');
    }

    public function test_ai_email_generation_creates_unique_personalized_emails_for_contacts()
    {
        $list = MarketingContactList::create(['name' => 'B2B Enterprise Leads']);

        $contact1 = MarketingContact::create([
            'name' => 'Cathy Hodge',
            'email' => 'cathy.hodge@smartmaritimenetwork.com',
            'company' => 'Smart Maritime Network',
            'website' => 'https://smartmaritimenetwork.com',
            'business_type' => 'Maritime Transport',
            'business_description' => 'Global forum and intelligence platform for vessel digitalization and green shipping technology.',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);

        $contact2 = MarketingContact::create([
            'name' => 'William Dawes',
            'email' => 'will@mkango.ca',
            'company' => 'Mkango Resources Ltd.',
            'website' => 'https://www.mkango.ca',
            'business_type' => 'Mineral Resources & Mining',
            'business_description' => 'Rare earth exploration and sustainable mining enterprise developing clean energy minerals.',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);

        $list->contacts()->attach([$contact1->id, $contact2->id]);

        $campaign = MarketingCampaign::create([
            'name' => 'Enterprise Services Intro',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Strategic AI Partnerships',
            'description' => 'Introduce our AI analytics services and show how we help enterprise operations scale.',
            'contact_list_ids' => [$list->id],
            'status' => 'draft',
        ]);

        // Trigger AI Generation
        $generateResponse = $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.generate', $campaign));
        $generateResponse->assertSessionHas('success');

        $email1 = MarketingEmail::where('campaign_id', $campaign->id)
            ->where('contact_id', $contact1->id)
            ->first();

        $email2 = MarketingEmail::where('campaign_id', $campaign->id)
            ->where('contact_id', $contact2->id)
            ->first();

        $this->assertNotNull($email1, 'Contact 1 should have a generated marketing email');
        $this->assertNotNull($email2, 'Contact 2 should have a generated marketing email');

        // Verify uniqueness
        $this->assertNotEquals($email1->subject, $email2->subject, 'Subjects must be unique per prospect industry');
        $this->assertNotEquals($email1->body_html, $email2->body_html, 'Body content must be personalized per company');

        // Check company name inclusion (with legal suffix 'Ltd.' stripped per outreach rules)
        $this->assertStringContainsString('Smart Maritime Network', $email1->body_html);
        $this->assertStringContainsString('Mkango Resources', $email2->body_html);

        // Verify initial approval state is false (requires Admin review)
        $this->assertFalse($email1->is_approved);
        $this->assertFalse($email2->is_approved);
    }

    public function test_approve_individual_and_approve_all_emails()
    {
        $list = MarketingContactList::create(['name' => 'Approval Test List']);

        $contact1 = MarketingContact::create([
            'name' => 'Lead One',
            'email' => 'one@test.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);

        $contact2 = MarketingContact::create([
            'name' => 'Lead Two',
            'email' => 'two@test.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);

        $list->contacts()->attach([$contact1->id, $contact2->id]);

        $campaign = MarketingCampaign::create([
            'name' => 'Approval Campaign',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Testing Approval',
            'description' => 'Brief description',
            'contact_list_ids' => [$list->id],
            'status' => 'draft',
        ]);

        $email1 = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact1->id,
            'recipient_email' => $contact1->email,
            'subject' => 'Draft 1',
            'body_html' => '<p>Content 1</p>',
            'status' => 'generated',
            'is_approved' => false,
        ]);

        $email2 = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact2->id,
            'recipient_email' => $contact2->email,
            'subject' => 'Draft 2',
            'body_html' => '<p>Content 2</p>',
            'status' => 'generated',
            'is_approved' => false,
        ]);

        // Toggle approve email 1
        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.approve', $campaign), [
            'email_id' => $email1->id,
        ]);

        $email1->refresh();
        $this->assertTrue($email1->is_approved);
        $this->assertFalse($email2->fresh()->is_approved);

        // Approve all
        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.approve', $campaign), [
            'approve_all' => 1,
        ]);

        $this->assertTrue($email1->fresh()->is_approved);
        $this->assertTrue($email2->fresh()->is_approved);
    }

    public function test_edit_and_update_ai_email_draft()
    {
        $contact = MarketingContact::create([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);

        $campaign = MarketingCampaign::create([
            'name' => 'Edit Draft Campaign',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Initial Subject',
            'description' => 'Initial Description',
            'status' => 'draft',
        ]);

        $email = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'recipient_email' => $contact->email,
            'subject' => 'AI Generated Subject',
            'body_html' => '<p>Original AI draft text</p>',
            'status' => 'generated',
            'is_approved' => false,
        ]);

        $response = $this->actingAs($this->user)->put(
            route('admin.marketing.ai-campaigns.update-email', [$campaign, $email]),
            [
                'subject' => 'Admin Polished Custom Subject for Jane',
                'body_html' => '<p>Hello Jane, this is a refined custom pitch.</p>',
            ]
        );

        $response->assertSessionHas('success');

        $email->refresh();
        $this->assertEquals('Admin Polished Custom Subject for Jane', $email->subject);
        $this->assertEquals('<p>Hello Jane, this is a refined custom pitch.</p>', $email->body_html);
        $this->assertTrue($email->is_approved, 'Updating an email draft should automatically mark it approved');
    }

    public function test_dispatch_ai_personalized_campaign_instant()
    {
        MarketingSetting::set('aws_ses_region', 'ap-south-1');
        MarketingSetting::set('sender_email', 'noreply@thenexteck.com');

        $list = MarketingContactList::create(['name' => 'Dispatch List']);

        $contact = MarketingContact::create([
            'name' => 'Sam Contact',
            'email' => 'sam@dispatch-test.com',
            'company' => 'Apex Logistics',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
            'unsubscribe_token' => 'token-sam-123',
        ]);

        $list->contacts()->attach($contact->id);

        $campaign = MarketingCampaign::create([
            'name' => 'Live Instant AI Campaign',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Next-Day Freight Operations',
            'description' => 'Freight logistics scaling proposal',
            'contact_list_ids' => [$list->id],
            'status' => 'draft',
        ]);

        $email = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'recipient_email' => $contact->email,
            'recipient_name' => $contact->name,
            'subject' => 'Customized Logistics AI for Apex Logistics',
            'body_html' => '<p>Hi Sam, scaling freight for Apex Logistics.</p>',
            'body_text' => 'Hi Sam, scaling freight for Apex Logistics.',
            'status' => 'generated',
            'is_approved' => true,
        ]);

        // Start campaign in instant mode
        $response = $this->actingAs($this->user)->post(
            route('admin.marketing.ai-campaigns.start', $campaign),
            ['mode' => 'instant']
        );

        $response->assertSessionHas('success');

        $campaign->refresh();
        $this->assertContains($campaign->status, ['running', 'completed']);

        $email->refresh();
        // Since AWS credentials aren't set in testing, SES mock will mark as sent or failed depending on mock config
        $this->assertContains($email->status, ['sent', 'delivered', 'failed']);
    }

    public function test_chunked_batch_dispatch_skips_opened_and_completes_remaining()
    {
        $list = MarketingContactList::create(['name' => 'Batch List']);

        $alreadyOpened = MarketingContact::create([
            'name' => 'Already Opened',
            'email' => 'opened@example.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
            'unsubscribe_token' => 'tok-1',
        ]);

        $pending1 = MarketingContact::create([
            'name' => 'Pending One',
            'email' => 'pending1@example.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
            'unsubscribe_token' => 'tok-2',
        ]);

        $pending2 = MarketingContact::create([
            'name' => 'Pending Two',
            'email' => 'pending2@example.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
            'unsubscribe_token' => 'tok-3',
        ]);

        $list->contacts()->attach([$alreadyOpened->id, $pending1->id, $pending2->id]);

        $campaign = MarketingCampaign::create([
            'name' => 'Resumable Batch Campaign',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Batch Test',
            'description' => 'Batch Test Description',
            'contact_list_ids' => [$list->id],
            'status' => 'running',
        ]);

        $openedEmail = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $alreadyOpened->id,
            'recipient_email' => $alreadyOpened->email,
            'subject' => 'Already Sent',
            'body_html' => '<p>Opened</p>',
            'status' => 'opened',
            'ses_message_id' => 'orig-ses-1',
            'is_approved' => true,
            'generated_at' => now(),
        ]);

        $email1 = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $pending1->id,
            'recipient_email' => $pending1->email,
            'subject' => 'Pending 1',
            'body_html' => '<p>Body 1</p>',
            'status' => 'generated',
            'is_approved' => true,
            'generated_at' => now(),
        ]);

        $email2 = MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $pending2->id,
            'recipient_email' => $pending2->email,
            'subject' => 'Pending 2',
            'body_html' => '<p>Body 2</p>',
            'status' => 'queued', // stale queued without ses_message_id
            'is_approved' => true,
            'generated_at' => now(),
        ]);

        // First batch of 1
        $res1 = $this->actingAs($this->user)->postJson(
            route('admin.marketing.ai-campaigns.dispatch-batch', $campaign),
            ['batch_size' => 1]
        );
        $res1->assertOk()->assertJson([
            'success' => true,
            'batch_processed' => 1,
            'batch_sent' => 1,
            'remaining_count' => 1,
            'campaign_status' => 'running',
        ]);

        // Second batch finishes remaining
        $res2 = $this->actingAs($this->user)->postJson(
            route('admin.marketing.ai-campaigns.dispatch-batch', $campaign),
            ['batch_size' => 15]
        );
        $res2->assertOk()->assertJson([
            'success' => true,
            'batch_processed' => 1,
            'batch_sent' => 1,
            'remaining_count' => 0,
            'campaign_status' => 'completed',
        ]);

        // Ensure already-opened email was never touched or re-dispatched
        $this->assertEquals('opened', $openedEmail->fresh()->status);
        $this->assertEquals('orig-ses-1', $openedEmail->fresh()->ses_message_id);
        $this->assertEquals('sent', $email1->fresh()->status);
        $this->assertEquals('sent', $email2->fresh()->status);
    }

    public function test_day3_and_day7_followups_can_be_configured_generated_and_dispatched_on_completed_campaign()
    {
        $list = MarketingContactList::create(['name' => 'Followup List']);

        $contact = MarketingContact::create([
            'name' => 'Peter Grant',
            'email' => 'peter@pooleprocess.co.uk',
            'company' => 'Poole Process Equipment Ltd',
            'business_type' => 'Engineering',
            'business_description' => 'Precision process equipment supplier for UK oil and gas operators.',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
            'unsubscribe_token' => 'tok-peter-1',
        ]);

        $list->contacts()->attach($contact->id);

        // Existing completed campaign without followups enabled yet
        $campaign = MarketingCampaign::create([
            'name' => 'Completed Outreach',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Cyber Security Resilience',
            'description' => 'NCSC Cyber Essentials & Audits',
            'contact_list_ids' => [$list->id],
            'status' => 'completed',
            'followup_day3_enabled' => false,
            'followup_day7_enabled' => false,
        ]);

        MarketingEmail::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'sequence_step' => 0,
            'recipient_email' => $contact->email,
            'recipient_name' => $contact->name,
            'subject' => 'Prioritizing Cyber Security Resilience for Poole Process Equipment',
            'body_html' => '<p>Initial email</p>',
            'status' => 'sent',
            'sent_at' => now()->subDays(4),
            'is_approved' => true,
            'generated_at' => now()->subDays(4),
        ]);

        // 1. Enable Day 3 & Day 7 on completed campaign
        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.followup-settings', $campaign), [
            'followup_day3_enabled' => 1,
            'followup_day7_enabled' => 1,
        ])->assertSessionHas('success');

        $campaign->refresh();
        $this->assertTrue($campaign->followup_day3_enabled);
        $this->assertTrue($campaign->followup_day7_enabled);

        // 2. Generate Day 3 due emails (4 days have passed >= 3)
        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.followup-generate', $campaign), [
            'step' => 3,
        ])->assertSessionHas('success');

        $day3Email = MarketingEmail::where('campaign_id', $campaign->id)
            ->where('contact_id', $contact->id)
            ->where('sequence_step', 3)
            ->first();

        $this->assertNotNull($day3Email);
        $this->assertStringContainsString('Poole Process Equipment', $day3Email->body_text);
        $this->assertStringNotContainsString('Poole Process Equipment Ltd', $day3Email->body_text);
        $this->assertStringContainsString('https://appointment.nexteck.uk/', $day3Email->body_text);

        // 3. Dispatch Day 3 batch
        $this->actingAs($this->user)->postJson(route('admin.marketing.ai-campaigns.dispatch-batch', $campaign), [
            'sequence_step' => 3,
        ])->assertOk()->assertJson([
            'success' => true,
            'batch_sent' => 1,
            'remaining_count' => 0,
        ]);

        $this->assertEquals('sent', $day3Email->fresh()->status);

        // 4. Generate Day 7 early with ignore_delay = 1
        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.followup-generate', $campaign), [
            'step' => 7,
            'ignore_delay' => 1,
        ])->assertSessionHas('success');

        $day7Email = MarketingEmail::where('campaign_id', $campaign->id)
            ->where('contact_id', $contact->id)
            ->where('sequence_step', 7)
            ->first();

        $this->assertNotNull($day7Email);
        $this->assertStringContainsString('https://appointment.nexteck.uk/', $day7Email->body_text);
    }

    public function test_webdev_uk_leads_seeder_and_import_route_import_contacts(): void
    {
        $response = $this->actingAs($this->user)->get('/admin/marketing/system/import-webdev');
        $response->assertOk();

        $list = MarketingContactList::where('name', \Database\Seeders\WebDevUkLeadsSeeder::LIST_NAME)->first();
        $this->assertNotNull($list);
        $this->assertGreaterThan(50, $list->contacts()->count());

        $contact = MarketingContact::where('email', 'fabio.cuzzolin@brookes.ac.uk')->first();
        $this->assertNotNull($contact);
        $this->assertEquals('Fabio Cuzzolin', $contact->name);
        $this->assertEquals('Research Services', $contact->business_type);
        $this->assertEquals('webdev_uk_import', $contact->consent_source);
    }

    public function test_custom_ai_system_prompt_generates_web_development_initial_and_followup_emails(): void
    {
        $list = MarketingContactList::create(['name' => 'Web Dev UK Test List']);
        $contact = MarketingContact::create([
            'name' => 'Fabio Cuzzolin',
            'job_title' => 'Research Lead',
            'email' => 'fabio.test@brookes.ac.uk',
            'company' => 'Visual Artificial Intelligence Laboratory',
            'business_type' => 'Research Services',
            'business_description' => 'AI and computer vision research lab at Oxford Brookes.',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);
        $list->contacts()->attach($contact->id);

        $customPrompt = 'You are a UK Web Development outreach copywriter for TheNexteck.';

        $this->actingAs($this->user)->get(route('admin.marketing.ai-campaigns.create'))->assertOk();

        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.store'), [
            'name' => 'UK Web Development Outreach',
            'contact_list_ids' => [$list->id],
            'subject' => 'Modernising Web & Digital Platforms',
            'description' => 'Custom Web Applications and Research Portals.',
            'ai_system_prompt' => $customPrompt,
            'followup_day3_enabled' => '1',
            'followup_day7_enabled' => '1',
        ])->assertRedirect();

        $campaign = MarketingCampaign::where('name', 'UK Web Development Outreach')->firstOrFail();
        $this->assertEquals($customPrompt, $campaign->ai_system_prompt);
        $this->actingAs($this->user)->get(route('admin.marketing.ai-campaigns.edit', $campaign))->assertOk();

        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.generate', $campaign))
            ->assertSessionHas('success');

        $initialEmail = MarketingEmail::where('campaign_id', $campaign->id)
            ->where('contact_id', $contact->id)
            ->first();

        $this->assertNotNull($initialEmail);
        $this->assertStringContainsString('Custom Web Applications', $initialEmail->body_text);
        $this->assertStringNotContainsString('NCSC Cyber Essentials', $initialEmail->body_text);

        $initialEmail->update([
            'status' => 'sent',
            'sent_at' => now()->subDays(4),
        ]);

        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.followup-generate', $campaign), [
            'step' => 3,
        ])->assertSessionHas('success');

        $day3Email = MarketingEmail::where('campaign_id', $campaign->id)
            ->where('contact_id', $contact->id)
            ->where('sequence_step', 3)
            ->first();

        $this->assertNotNull($day3Email);
        $this->assertStringContainsString('web development overview', $day3Email->body_text);
        $this->assertStringNotContainsString('NCSC Cyber Essentials', $day3Email->body_text);
    }

    public function test_ai_campaign_test_send_restores_soft_deleted_contact_without_unique_violation(): void
    {
        $trashed = MarketingContact::create([
            'name' => 'Deleted Test User',
            'email' => 'softdeleted@example.com',
            'consent_status' => 'granted',
            'subscription_status' => 'subscribed',
            'verification_status' => 'valid',
        ]);
        $trashed->delete();

        $campaign = MarketingCampaign::create([
            'name' => 'Test Send Soft Deleted Check',
            'campaign_type' => 'ai_personalized',
            'subject' => 'Test Subject',
            'description' => 'Test Description',
            'contact_list_ids' => [],
            'status' => 'draft',
        ]);

        $this->actingAs($this->user)->post(route('admin.marketing.ai-campaigns.test-send', $campaign), [
            'test_email' => 'SoftDeleted@Example.com',
        ])->assertRedirect();

        $restored = MarketingContact::where('email', 'softdeleted@example.com')->first();
        $this->assertNotNull($restored);
        $this->assertNull($restored->deleted_at);
    }
}
