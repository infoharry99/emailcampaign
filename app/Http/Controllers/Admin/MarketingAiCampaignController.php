<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateAiCampaignEmailsJob;
use App\Jobs\ProcessCampaignEmailsJob;
use App\Models\MarketingCampaign;
use App\Models\MarketingContact;
use App\Models\MarketingContactList;
use App\Models\MarketingEmail;
use App\Services\AwsSesService;
use App\Services\OpenAIService;
use Illuminate\Http\Request;

class MarketingAiCampaignController extends Controller
{
    public function index()
    {
        $campaigns = MarketingCampaign::where('campaign_type', 'ai_personalized')
            ->latest()
            ->paginate(15);

        foreach ($campaigns as $camp) {
            $camp->recalculateStats();
        }

        return view('marketing.ai_campaigns.index', compact('campaigns'));
    }

    public function create()
    {
        $lists = MarketingContactList::withCount('contacts')->orderBy('name')->get();
        $totalContacts = MarketingContact::where('subscription_status', 'subscribed')
            ->where('consent_status', 'granted')
            ->count();

        return view('marketing.ai_campaigns.create', compact('lists', 'totalContacts'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_list_ids' => 'required|array|min:1',
            'contact_list_ids.*' => 'exists:marketing_contact_lists,id',
            'subject' => 'required|string|max:255',
            'description' => 'required|string',
            'ai_system_prompt' => 'nullable|string',
            'attachments' => 'nullable|array',
            'attachments.*' => 'file|max:20480',
        ]);

        $listIds = array_map('intval', $validated['contact_list_ids']);

        $attachments = [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                if ($file->isValid()) {
                    $storedPath = $file->store('marketing/attachments', 'public');
                    $attachments[] = [
                        'name' => $file->getClientOriginalName(),
                        'path' => $storedPath,
                        'size' => $file->getSize(),
                        'mime' => $file->getMimeType(),
                    ];
                }
            }
        }

        $campaign = MarketingCampaign::create([
            'name' => $validated['name'],
            'campaign_type' => 'ai_personalized',
            'subject' => $validated['subject'],
            'description' => $validated['description'],
            'purpose' => $validated['subject'],
            'product_service_details' => $validated['description'],
            'contact_list_ids' => $listIds,
            'target_criteria' => 'lists:' . implode(',', $listIds),
            'sending_mode' => 'ai',
            'followup_day3_enabled' => $request->boolean('followup_day3_enabled'),
            'followup_day7_enabled' => $request->boolean('followup_day7_enabled'),
            'ai_system_prompt' => filled($validated['ai_system_prompt'] ?? null) ? trim($validated['ai_system_prompt']) : null,
            'status' => 'draft',
            'attachments' => !empty($attachments) ? $attachments : null,
        ]);

        $campaign->recalculateStats();

        return redirect()->route('admin.marketing.ai-campaigns.show', $campaign)
            ->with('success', 'AI Personalized Campaign created! Now generate customized emails for each prospect.');
    }

    public function show(MarketingCampaign $campaign, Request $request)
    {
        $campaign->recalculateStats();

        $statusFilter = $request->query('status');
        $stepFilter = $request->query('step');
        $search = $request->query('search');

        // Target contacts query
        $targetContacts = $campaign->targetContactsQuery()->get();

        // Emails query
        $emailsQuery = $campaign->emails()->with('contact');

        if ($stepFilter !== null && $stepFilter !== '') {
            $emailsQuery->where('sequence_step', (int) $stepFilter);
        }

        if ($search) {
            $emailsQuery->whereHas('contact', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('company', 'like', "%{$search}%");
            });
        }

        if ($statusFilter === 'approved') {
            $emailsQuery->where('is_approved', true);
        } elseif ($statusFilter === 'pending_approval') {
            $emailsQuery->where('is_approved', false)->where('status', 'generated');
        } elseif ($statusFilter === 'sent') {
            $emailsQuery->whereIn('status', ['sent', 'delivered', 'opened', 'clicked']);
        } elseif ($statusFilter === 'failed') {
            $emailsQuery->whereIn('status', ['failed', 'bounced']);
        }

        $emails = $emailsQuery->latest()->paginate(20)->withQueryString();

        $lists = MarketingContactList::whereIn('id', $campaign->contact_list_ids ?? [])->get();
        $realBaseQuery = $campaign->emails()->where(function ($q) {
            $q->whereNull('subject')->orWhere('subject', 'not like', '[TEST%');
        });
        $approvedCount = (clone $realBaseQuery)->where('is_approved', true)->count();
        $generatedCount = (clone $realBaseQuery)->where('sequence_step', 0)->whereNotNull('generated_at')->count();
        $remainingCount = (clone $realBaseQuery)->where('sequence_step', 0)->where(function ($q) {
            $q->whereIn('status', ['generated', 'pending'])
              ->orWhere(function ($sq) {
                  $sq->where('status', 'queued')->whereNull('ses_message_id');
              });
        })->count();
        $failedCount = (clone $realBaseQuery)->where('status', 'failed')->count();
        $targetCount = $targetContacts->count();

        // Day 3 & Day 7 Follow-up Stats
        $sentDay0Base = (clone $realBaseQuery)->where('sequence_step', 0)->whereIn('status', ['sent', 'delivered', 'opened', 'clicked']);
        $day0SentCount = (clone $sentDay0Base)->count();
        $day3ContactIds = (clone $realBaseQuery)->where('sequence_step', 3)->pluck('contact_id')->toArray();
        $day7ContactIds = (clone $realBaseQuery)->where('sequence_step', 7)->pluck('contact_id')->toArray();

        $day3DueCount = (clone $sentDay0Base)
            ->where('sent_at', '<=', now()->subDays(3))
            ->whereNotIn('contact_id', $day3ContactIds)
            ->count();
        $day3EligibleTotal = (clone $sentDay0Base)
            ->whereNotIn('contact_id', $day3ContactIds)
            ->count();
        $day3GeneratedCount = (clone $realBaseQuery)->where('sequence_step', 3)->count();
        $day3SentCount = (clone $realBaseQuery)->where('sequence_step', 3)->whereIn('status', ['sent', 'delivered', 'opened', 'clicked'])->count();
        $day3RemainingCount = (clone $realBaseQuery)->where('sequence_step', 3)->whereIn('status', ['generated', 'pending', 'queued'])->count();

        $day7DueCount = (clone $sentDay0Base)
            ->where('sent_at', '<=', now()->subDays(7))
            ->whereNotIn('contact_id', $day7ContactIds)
            ->count();
        $day7EligibleTotal = (clone $sentDay0Base)
            ->whereNotIn('contact_id', $day7ContactIds)
            ->count();
        $day7GeneratedCount = (clone $realBaseQuery)->where('sequence_step', 7)->count();
        $day7SentCount = (clone $realBaseQuery)->where('sequence_step', 7)->whereIn('status', ['sent', 'delivered', 'opened', 'clicked'])->count();
        $day7RemainingCount = (clone $realBaseQuery)->where('sequence_step', 7)->whereIn('status', ['generated', 'pending', 'queued'])->count();

        if ($campaign->status === 'running' && $remainingCount === 0 && $day3RemainingCount === 0 && $day7RemainingCount === 0 && (clone $realBaseQuery)->count() > 0) {
            $campaign->update([
                'status' => 'completed',
                'completed_at' => $campaign->completed_at ?? now(),
            ]);
        }

        return view('marketing.ai_campaigns.show', compact(
            'campaign',
            'emails',
            'targetContacts',
            'lists',
            'approvedCount',
            'generatedCount',
            'remainingCount',
            'failedCount',
            'targetCount',
            'statusFilter',
            'stepFilter',
            'search',
            'day0SentCount',
            'day3DueCount',
            'day3EligibleTotal',
            'day3GeneratedCount',
            'day3SentCount',
            'day3RemainingCount',
            'day7DueCount',
            'day7EligibleTotal',
            'day7GeneratedCount',
            'day7SentCount',
            'day7RemainingCount'
        ));
    }

    public function edit(MarketingCampaign $campaign)
    {
        $lists = MarketingContactList::withCount('contacts')->orderBy('name')->get();
        return view('marketing.ai_campaigns.edit', compact('campaign', 'lists'));
    }

    public function update(Request $request, MarketingCampaign $campaign)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_list_ids' => 'required|array|min:1',
            'contact_list_ids.*' => 'exists:marketing_contact_lists,id',
            'subject' => 'required|string|max:255',
            'description' => 'required|string',
            'ai_system_prompt' => 'nullable|string',
            'attachments' => 'nullable|array',
            'attachments.*' => 'file|max:20480',
            'remove_attachments' => 'nullable|array',
        ]);

        $listIds = array_map('intval', $validated['contact_list_ids']);

        $existingAttachments = $campaign->attachments ?? [];
        if ($request->has('remove_attachments')) {
            $removeIndices = array_map('intval', (array) $request->input('remove_attachments'));
            $kept = [];
            foreach ($existingAttachments as $idx => $att) {
                if (in_array($idx, $removeIndices, true)) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($att['path'] ?? '');
                } else {
                    $kept[] = $att;
                }
            }
            $existingAttachments = $kept;
        }

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                if ($file->isValid()) {
                    $storedPath = $file->store('marketing/attachments', 'public');
                    $existingAttachments[] = [
                        'name' => $file->getClientOriginalName(),
                        'path' => $storedPath,
                        'size' => $file->getSize(),
                        'mime' => $file->getMimeType(),
                    ];
                }
            }
        }

        $campaign->update([
            'name' => $validated['name'],
            'subject' => $validated['subject'],
            'description' => $validated['description'],
            'purpose' => $validated['subject'],
            'product_service_details' => $validated['description'],
            'contact_list_ids' => $listIds,
            'target_criteria' => 'lists:' . implode(',', $listIds),
            'followup_day3_enabled' => $request->boolean('followup_day3_enabled'),
            'followup_day7_enabled' => $request->boolean('followup_day7_enabled'),
            'ai_system_prompt' => filled($validated['ai_system_prompt'] ?? null) ? trim($validated['ai_system_prompt']) : null,
            'attachments' => !empty($existingAttachments) ? $existingAttachments : null,
        ]);

        $campaign->recalculateStats();

        return redirect()->route('admin.marketing.ai-campaigns.show', $campaign)
            ->with('success', 'Campaign details updated successfully.');
    }

    /**
     * Generate or regenerate AI personalized emails for all or ungenerated contacts.
     */
    public function generate(MarketingCampaign $campaign, Request $request, OpenAIService $aiService)
    {
        $force = $request->boolean('force');
        $contactId = $request->input('contact_id');

        if ($contactId) {
            $contact = MarketingContact::findOrFail($contactId);
            $draft = $aiService->generatePersonalizedContactEmail($contact, $campaign);

            MarketingEmail::updateOrCreate(
                [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'sequence_step' => 0,
                ],
                [
                    'recipient_email' => $contact->email,
                    'recipient_name' => $contact->name,
                    'subject' => $draft['subject'],
                    'body_html' => $draft['body_html'],
                    'body_text' => $draft['body_text'],
                    'ai_rationale' => $draft['ai_rationale'] ?? null,
                    'is_ai_generated' => true,
                    'status' => 'generated',
                    'generated_at' => now(),
                    'ai_metadata' => $draft['metadata'] ?? null,
                    'is_approved' => false,
                ]
            );

            $campaign->recalculateStats();

            return back()->with('success', "Personalized email regenerated successfully for {$contact->name} ({$contact->company}).");
        }

        // Process in batch synchronously (or async if large)
        $contacts = $campaign->targetContactsQuery()->get();

        $processed = 0;
        foreach ($contacts as $contact) {
            $existing = MarketingEmail::where('campaign_id', $campaign->id)
                ->where('contact_id', $contact->id)
                ->where('sequence_step', 0)
                ->first();

            // If already sent or delivered, don't overwrite
            if ($existing && in_array($existing->status, ['sent', 'delivered', 'opened', 'clicked', 'queued', 'bounced', 'complained', 'suppressed'])) {
                continue;
            }

            // If already generated and not forcing, skip
            if ($existing && $existing->status === 'generated' && !$force) {
                continue;
            }

            $draft = $aiService->generatePersonalizedContactEmail($contact, $campaign);

            MarketingEmail::updateOrCreate(
                [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'sequence_step' => 0,
                ],
                [
                    'recipient_email' => $contact->email,
                    'recipient_name' => $contact->name,
                    'subject' => $draft['subject'],
                    'body_html' => $draft['body_html'],
                    'body_text' => $draft['body_text'],
                    'ai_rationale' => $draft['ai_rationale'] ?? null,
                    'is_ai_generated' => true,
                    'status' => 'generated',
                    'generated_at' => now(),
                    'ai_metadata' => $draft['metadata'] ?? null,
                    'is_approved' => false,
                ]
            );

            $processed++;
        }

        $campaign->recalculateStats();

        return back()->with('success', "AI successfully processed {$processed} contacts! Each prospect now has a tailored email ready for review.");
    }

    /**
     * Toggle approval state or approve all.
     */
    public function approve(MarketingCampaign $campaign, Request $request)
    {
        if ($request->has('email_id')) {
            $email = MarketingEmail::where('campaign_id', $campaign->id)
                ->where('id', $request->input('email_id'))
                ->firstOrFail();

            $email->update(['is_approved' => !$email->is_approved]);

            return back()->with('success', "Approval status updated for {$email->recipient_email}.");
        }

        if ($request->boolean('approve_all')) {
            $campaign->emails()->where('status', 'generated')->update(['is_approved' => true]);
            return back()->with('success', 'All generated emails have been approved and are ready for dispatch.');
        }

        return back();
    }

    /**
     * Edit generated subject and body before sending.
     */
    public function updateEmail(MarketingCampaign $campaign, MarketingEmail $email, Request $request)
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'body_html' => 'required|string',
        ]);

        $email->update([
            'subject' => $validated['subject'],
            'body_html' => $validated['body_html'],
            'body_text' => strip_tags($validated['body_html']),
            'is_approved' => true, // Editing marks it approved
        ]);

        return back()->with('success', "Email draft for {$email->recipient_email} updated and approved.");
    }

    /**
     * Start/dispatch campaign (Approved only or all).
     */
    public function start(Request $request, MarketingCampaign $campaign)
    {
        $onlyApproved = $request->boolean('only_approved', true);

        // If only sending approved, ensure there are approved emails
        $approvedEmailsCount = $campaign->emails()->where('is_approved', true)->count();
        if ($onlyApproved && $approvedEmailsCount === 0) {
            // If none explicitly approved, check if admin wants to send all generated
            if ($campaign->emails()->where('status', 'generated')->count() === 0) {
                return back()->with('error', 'No emails have been generated yet. Click "Generate AI Emails" first.');
            }
            // Auto-approve generated if user confirmed send
            $campaign->emails()->where('status', 'generated')->update(['is_approved' => true]);
        }

        $campaign->update([
            'status' => 'running',
            'started_at' => $campaign->started_at ?? now(),
        ]);

        $instant = $request->has('instant') || $request->input('mode') === 'instant' || config('queue.default') === 'sync';

        if ($instant) {
            ProcessCampaignEmailsJob::dispatchSync($campaign, true);
            return back()->with('success', 'AI Personalized Campaign started! All emails processed and dispatched immediately.');
        }

        ProcessCampaignEmailsJob::dispatch($campaign);
        return back()->with('success', 'Campaign dispatched to queue workers successfully.');
    }

    /**
     * Dispatch the next chunk of unsent (or optionally failed) emails via live SES without HTTP timeouts.
     */
    public function dispatchBatch(Request $request, MarketingCampaign $campaign, AwsSesService $sesService)
    {
        $batchSize = max(1, min(25, (int) $request->input('batch_size', 15)));
        $includeFailed = $request->boolean('include_failed', false);
        $sequenceStep = $request->has('sequence_step') && $request->input('sequence_step') !== '' && $request->input('sequence_step') !== null
            ? (int) $request->input('sequence_step')
            : null;

        // Auto-approve generated drafts if admin hasn't explicitly approved individual ones yet
        $approvedQuery = $campaign->emails()->where('is_approved', true);
        if ($sequenceStep !== null) {
            $approvedQuery->where('sequence_step', $sequenceStep);
        }
        if ($approvedQuery->count() === 0) {
            $toApprove = $campaign->emails()->where('status', 'generated');
            if ($sequenceStep !== null) {
                $toApprove->where('sequence_step', $sequenceStep);
            }
            $toApprove->update(['is_approved' => true]);
        }

        $campaign->update([
            'status' => 'running',
            'started_at' => $campaign->started_at ?? now(),
        ]);

        $eligibleQuery = $campaign->emails()
            ->with('contact')
            ->where(function ($q) {
                $q->whereNull('subject')->orWhere('subject', 'not like', '[TEST%');
            })
            ->when($sequenceStep !== null, fn ($q) => $q->where('sequence_step', $sequenceStep))
            ->where('is_approved', true)
            ->whereNotIn('status', ['sent', 'delivered', 'opened', 'clicked', 'bounced', 'complained', 'suppressed'])
            ->where(function ($q) use ($includeFailed) {
                $q->whereIn('status', ['generated', 'pending'])
                  ->orWhere(function ($sq) {
                      $sq->where('status', 'queued')->whereNull('ses_message_id');
                  });
                if ($includeFailed) {
                    $q->orWhere('status', 'failed');
                }
            })
            ->orderBy('id');

        $batch = $eligibleQuery->limit($batchSize)->get();

        $batchSent = 0;
        $batchFailed = 0;
        $lastError = null;
        $fatalAuthError = false;

        foreach ($batch as $idx => $emailRecord) {
            // Double-check fresh status to guarantee zero duplicate dispatches
            $freshEmail = $emailRecord->fresh();
            if (!$freshEmail || in_array($freshEmail->status, ['sent', 'delivered', 'opened', 'clicked', 'bounced', 'complained', 'suppressed'])) {
                continue;
            }

            $freshEmail->update([
                'status' => 'queued',
                'queued_at' => $freshEmail->queued_at ?? now(),
            ]);

            $result = $sesService->sendMarketingEmail($freshEmail);

            if (!empty($result['success'])) {
                $batchSent++;
            } else {
                $batchFailed++;
                $lastError = $result['error'] ?? $result['reason'] ?? 'Dispatch failed';

                $lowerErr = strtolower((string) $lastError);
                if (
                    str_contains($lowerErr, 'signature we calculated does not match')
                    || str_contains($lowerErr, 'signaturedoesnotmatch')
                    || str_contains($lowerErr, 'invalidclienttokenid')
                    || str_contains($lowerErr, 'security token included in the request is invalid')
                    || str_contains($lowerErr, 'accessdenied')
                ) {
                    $fatalAuthError = true;
                    break;
                }
            }

            if ($idx < $batch->count() - 1) {
                usleep(60_000); // 60ms throttle (~15 emails/sec max, safe for SES & fast for HTTP)
            }
        }

        $campaign->recalculateStats();
        $campaign->refresh();

        $remainingQuery = $campaign->emails()
            ->where(function ($q) {
                $q->whereNull('subject')->orWhere('subject', 'not like', '[TEST%');
            })
            ->when($sequenceStep !== null, fn ($q) => $q->where('sequence_step', $sequenceStep))
            ->where('is_approved', true)
            ->where(function ($q) use ($includeFailed) {
                $q->whereIn('status', ['generated', 'pending'])
                  ->orWhere(function ($sq) {
                      $sq->where('status', 'queued')->whereNull('ses_message_id');
                  });
                if ($includeFailed) {
                    $q->orWhere('status', 'failed');
                }
            });

        $remainingCount = $remainingQuery->count();

        $totalPendingOrUnsent = $campaign->emails()
            ->where(function ($q) {
                $q->whereNull('subject')->orWhere('subject', 'not like', '[TEST%');
            })
            ->where(function ($q) {
                $q->whereIn('status', ['generated', 'pending'])
                  ->orWhere(function ($sq) {
                      $sq->where('status', 'queued')->whereNull('ses_message_id');
                  });
            })
            ->count();

        if ($totalPendingOrUnsent === 0 && $campaign->emails()->count() > 0) {
            $campaign->update([
                'status' => 'completed',
                'completed_at' => $campaign->completed_at ?? now(),
            ]);
            $campaign->refresh();
        }

        return response()->json([
            'success' => true,
            'batch_processed' => $batch->count(),
            'batch_sent' => $batchSent,
            'batch_failed' => $batchFailed,
            'remaining_count' => $remainingCount,
            'sent_count' => $campaign->sent_count,
            'delivered_count' => $campaign->delivered_count,
            'opened_count' => $campaign->opened_count,
            'failed_count' => $campaign->failed_count,
            'bounced_count' => $campaign->bounced_count,
            'campaign_status' => $campaign->status,
            'last_error' => $lastError,
            'fatal_auth_error' => $fatalAuthError,
        ]);
    }

    /**
     * Enable or disable Day 3 / Day 7 follow-up sequences on any running or completed campaign.
     */
    public function updateFollowupSettings(Request $request, MarketingCampaign $campaign)
    {
        $campaign->update([
            'followup_day3_enabled' => $request->boolean('followup_day3_enabled'),
            'followup_day7_enabled' => $request->boolean('followup_day7_enabled'),
        ]);

        return back()->with('success', 'Follow-up sequence settings updated for this campaign.');
    }

    /**
     * Generate Day 3 or Day 7 personalized follow-up emails for eligible sent contacts.
     */
    public function generateFollowups(Request $request, MarketingCampaign $campaign, OpenAIService $aiService)
    {
        $step = (int) $request->input('step', 3);
        if (!in_array($step, [3, 7], true)) {
            $step = 3;
        }
        $ignoreDelay = $request->boolean('ignore_delay', false);

        // Automatically enable the corresponding follow-up toggle
        if ($step === 3 && !$campaign->followup_day3_enabled) {
            $campaign->update(['followup_day3_enabled' => true]);
        }
        if ($step === 7 && !$campaign->followup_day7_enabled) {
            $campaign->update(['followup_day7_enabled' => true]);
        }

        $alreadyGeneratedContactIds = $campaign->emails()
            ->where('sequence_step', $step)
            ->pluck('contact_id')
            ->toArray();

        $day0Query = $campaign->emails()
            ->with('contact')
            ->where('sequence_step', 0)
            ->whereIn('status', ['sent', 'delivered', 'opened', 'clicked'])
            ->where(function ($q) {
                $q->whereNull('subject')->orWhere('subject', 'not like', '[TEST%');
            })
            ->whereNotIn('contact_id', $alreadyGeneratedContactIds);

        if (!$ignoreDelay) {
            $day0Query->where('sent_at', '<=', now()->subDays($step));
        }

        $day0Emails = $day0Query->get();

        $generated = 0;
        foreach ($day0Emails as $day0) {
            $contact = $day0->contact;
            if (!$contact) {
                continue;
            }
            if ($contact->subscription_status !== 'subscribed' || $contact->consent_status !== 'granted') {
                continue;
            }
            if (\App\Models\MarketingSuppression::isSuppressed($contact->email)) {
                continue;
            }

            $draft = $aiService->generateFollowUpEmail($contact, $campaign, $step, $day0->subject);

            MarketingEmail::updateOrCreate(
                [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $contact->id,
                    'sequence_step' => $step,
                ],
                [
                    'recipient_email' => $contact->email,
                    'recipient_name' => $contact->name,
                    'subject' => $draft['subject'],
                    'body_html' => $draft['body_html'],
                    'body_text' => $draft['body_text'],
                    'ai_rationale' => $draft['ai_rationale'] ?? null,
                    'is_ai_generated' => true,
                    'status' => 'generated',
                    'generated_at' => now(),
                    'ai_metadata' => $draft['metadata'] ?? null,
                    'is_approved' => true,
                ]
            );

            $generated++;
        }

        $campaign->recalculateStats();

        if ($generated === 0) {
            $hint = $ignoreDelay
                ? 'All eligible sent contacts already have this follow-up generated (or are unsubscribed/suppressed).'
                : "No contacts have reached the {$step}-day mark since their initial email yet. Use 'Generate Now for All Sent Leads' if you want to prepare them early.";
            return back()->with('warning', $hint);
        }

        return back()->with('success', "Generated {$generated} Day {$step} personalized follow-up emails! Ready to review and dispatch.");
    }

    public function testSend(Request $request, MarketingCampaign $campaign, AwsSesService $sesService, OpenAIService $aiService)
    {
        $request->validate([
            'test_email' => 'required|email',
            'contact_id' => 'nullable|exists:marketing_contacts,id',
        ]);

        $testEmail = strtolower(trim($request->input('test_email')));

        $testContact = null;
        if ($request->filled('contact_id')) {
            $testContact = MarketingContact::withTrashed()->find($request->input('contact_id'));
        }

        if (!$testContact) {
            $testContact = MarketingContact::withTrashed()->where('email', $testEmail)->first();
        }

        if ($testContact) {
            if ($testContact->trashed()) {
                $testContact->restore();
            }
            if ($testContact->consent_status !== 'granted' || $testContact->subscription_status !== 'subscribed') {
                $testContact->update([
                    'consent_status' => 'granted',
                    'subscription_status' => 'subscribed',
                    'verification_status' => 'valid',
                ]);
            }
        } else {
            $testContact = MarketingContact::create([
                'email' => $testEmail,
                'name' => 'Sample Partner',
                'company' => 'Smart Maritime Network',
                'website' => 'https://smartmaritimenetwork.com',
                'business_type' => 'Maritime Transport',
                'business_description' => 'Leading platform for shipping, maritime logistics, vessel digitalization, and port operations.',
                'consent_status' => 'granted',
                'subscription_status' => 'subscribed',
                'verification_status' => 'valid',
                'unsubscribe_token' => 'test-preview-' . uniqid(),
            ]);
        }

        $draft = $aiService->generatePersonalizedContactEmail($testContact, $campaign);

        $testEmailRecord = MarketingEmail::updateOrCreate(
            [
                'campaign_id' => $campaign->id,
                'contact_id' => $testContact->id,
            ],
            [
                'recipient_email' => $request->input('test_email'),
                'recipient_name' => $testContact->name,
                'subject' => '[TEST AI] ' . $draft['subject'],
                'body_html' => $draft['body_html'],
                'body_text' => $draft['body_text'],
                'ai_rationale' => $draft['ai_rationale'] ?? null,
                'status' => 'pending',
                'error_message' => null,
                'is_ai_generated' => true,
            ]
        );

        $result = $sesService->sendMarketingEmail($testEmailRecord);

        if ($result['success']) {
            return back()->with('success', "Personalized test email successfully dispatched to {$request->input('test_email')}.");
        } else {
            $msg = $result['error'] ?? $result['reason'] ?? 'Unknown error';
            return back()->with('error', "Failed sending test email: {$msg}");
        }
    }

    public function destroy(MarketingCampaign $campaign)
    {
        $campaign->delete();
        return redirect()->route('admin.marketing.ai-campaigns.index')
            ->with('success', 'AI Personalized Campaign deleted successfully.');
    }
}
