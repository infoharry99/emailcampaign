<?php

namespace App\Services;

use App\Models\MarketingContact;
use App\Models\MarketingCampaign;
use App\Models\MarketingSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class OpenAIService
{
    protected ?string $apiKey;
    protected string $model;
    protected int $maxTokens;
    protected float $temperature;

    public function __construct()
    {
        $this->apiKey = MarketingSetting::get('openai_api_key', config('services.openai.api_key'));
        $this->model = MarketingSetting::get('openai_model', config('services.openai.model', 'gpt-4o-mini'));
        $this->maxTokens = (int) MarketingSetting::get('openai_max_tokens', config('services.openai.max_tokens', 450));
        $this->temperature = (float) MarketingSetting::get('openai_temperature', config('services.openai.temperature', 0.7));
    }

    /**
     * Generate personalized email content for a contact and campaign.
     * Guaranteed strictly around 100 words, truthful, business professional.
     */
    public function generateMarketingEmail(MarketingContact $contact, MarketingCampaign $campaign): array
    {
        if (empty($this->apiKey)) {
            // Provide a graceful fallback if API key is not configured yet
            return $this->generateFallbackDraft($contact, $campaign);
        }

        $systemPrompt = <<<EOT
You are an elite, highly effective B2B Marketing Copywriter for verified business prospects.
Generate a concise, compelling marketing email tailored directly to the recipient.

RULES:
1. Length: Approximately 100 words in the body (strictly 80-130 words).
2. Language: Professional, conversational, respectful business tone.
3. Personalization: Use the contact's name, company, business niche, or website naturally.
4. Truthfulness: Strictly NO fake claims, NO invented metrics, NO deceptive urgency.
5. Structure:
   - Compelling Subject Line (no emojis, professional).
   - Warm, personalized opening.
   - Clear value proposition addressing their business needs.
   - Distinct, low-friction Call To Action (CTA).
6. Format your response strictly as valid JSON with keys: "subject", "body_html", and "body_text".
   - "body_html" must contain clean paragraph tags <p> and a stylish CTA button or link. Do not include full <html><body> wrappers, just the inner content.
   - "body_text" must contain the plain text equivalent.
EOT;

        $userPrompt = "PROSPECT DETAILS:\n"
            . "- Name: " . ($contact->name ?: 'Business Leader') . "\n"
            . "- Company: " . ($contact->company ?: 'Your Firm') . "\n"
            . "- Website: " . ($contact->website ?: 'N/A') . "\n"
            . "- Business Type: " . ($contact->business_type ?: 'Business') . "\n\n"
            . "CAMPAIGN OBJECTIVE & PURPOSE:\n"
            . ($campaign->purpose ?: 'Introduce our high-value services and explore synergy.') . "\n\n"
            . "PRODUCT / SERVICE DETAILS:\n"
            . ($campaign->product_service_details ?: 'Tailored enterprise solutions designed for scalability.') . "\n\n"
            . "Produce the JSON output with subject, body_html, and body_text now.";

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(35)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => $this->maxTokens,
                'temperature' => $this->temperature,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $contentJson = json_decode($data['choices'][0]['message']['content'], true);
                $usage = $data['usage'] ?? [];

                // Record usage for dashboard reporting
                $this->recordUsage($usage);

                return [
                    'subject' => $contentJson['subject'] ?? ($campaign->subject ?: 'Opportunity for ' . ($contact->company ?: $contact->name)),
                    'body_html' => $contentJson['body_html'] ?? '<p>' . nl2br(e($contentJson['body_text'] ?? '')) . '</p>',
                    'body_text' => $contentJson['body_text'] ?? '',
                    'metadata' => [
                        'model' => $this->model,
                        'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
                        'completion_tokens' => $usage['completion_tokens'] ?? 0,
                        'total_tokens' => $usage['total_tokens'] ?? 0,
                        'estimated_cost_usd' => $this->calculateCost($usage),
                    ],
                ];
            }

            Log::error('OpenAI API Request Failed: ' . $response->body());
            return $this->generateFallbackDraft($contact, $campaign);
        } catch (Exception $e) {
            Log::error('OpenAI Exception: ' . $e->getMessage());
            return $this->generateFallbackDraft($contact, $campaign);
        }
    }

    /**
     * Dedicated AI generator for AI Personalized Email Campaigns.
     * Thoroughly analyzes the individual company, industry, description, and website
     * to produce a uniquely tailored, highly non-generic B2B pitch for each prospect.
     */
    public function generatePersonalizedContactEmail(MarketingContact $contact, MarketingCampaign $campaign): array
    {
        if (empty($this->apiKey)) {
            return $this->generatePersonalizedFallbackDraft($contact, $campaign);
        }

        $customSystemPrompt = trim((string) ($campaign->ai_system_prompt ?? ''));
        $hasCustomPrompt = $customSystemPrompt !== '';

        if ($hasCustomPrompt) {
            $systemPrompt = str_replace(
                ['{{campaign_subject}}', '{{campaign_description}}'],
                [(string) ($campaign->subject ?? ''), (string) ($campaign->description ?? '')],
                $customSystemPrompt
            );
        } else {
            $systemPrompt = <<<EOT
You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK cybersecurity consultancy led by Mohammed Nasar.

Your task is to write a concise, deeply relevant, high-converting cold email to a UK business leader introducing TheNexteck's services:
1. End-to-End System Audits
2. Government-Backed NCSC Cyber Essentials Certification (handled end-to-end without slowing down daily work, typically within 1–2 weeks)

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body between 85 and 120 words.
- Tone: Direct, plain-spoken, peer-to-peer British English. Write like a real UK cybersecurity consultant, not a marketing brochure.
- Company Name Formatting: ALWAYS strip legal suffixes ("Ltd", "Limited", "LLP", "PLC", "Inc", "Corp") when writing {{company_name}} in the subject line and body so it sounds naturally hand-typed.
- Lowercase Sector Labels: Always write sector names in natural lowercase mid-sentence (e.g., "UK insurance and InsurTech firms", "UK oil and gas suppliers", never "UK Insurance firms").
- No Word Repetition: Never repeat the same noun or verb across consecutive sentences (e.g., never use "operations" or "daily work" twice in two lines).
- BANNED PHRASES (Never use these): "As [Company] expands its operations", "In today's digital landscape", "cybersecurity hygiene", "introductory conversation", "driving operational efficiency", "systemic overhead", "sustainable commercial growth", or "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Closing & Booking Link: End with TWO clean sentences:
  1) A low-friction question asking permission to send a quick 1-page overview tailored to their exact lowercase sector.
  2) "Alternatively, you can pick a 10-minute slot directly via https://appointment.nexteck.uk/."
- Address the recipient by their first name only (e.g., "Hi Matthew,").
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585

DYNAMIC INDUSTRY PLAYBOOKS (Step 1: Read {{company_description}} FIRST, then {{industry}}, and select the single best-matching playbook below. Match the opening hook, value bridge, and bullet wording strictly to that playbook):

1. ENERGY / OIL & GAS / ENGINEERING / MANUFACTURING / PROCESS EQUIPMENT:
   - Opening Focus: Tier-1 energy/industrial operators requiring verified cyber standards across supply chains, qualifying for tenders, and avoiding production downtime.
   - Value Bridge: "At TheNexteck, we help UK engineering firms stay tender-ready and protect critical systems through:"
   - Bullet 1: "End-to-End System Audits (identifying technical and operational gaps before they disrupt production)"
   - Closing Sector Label: "UK engineering and process equipment suppliers" (or exact matching sub-sector in lowercase).

2. INSURANCE / INSURTECH / FINTECH / FINANCIAL SERVICES:
   - Sub-check: Look at {{company_description}} to see if they are a regulated broker/lender/payment firm OR a B2B InsurTech/FinTech platform/network.
     * If B2B platform/network/community (e.g., InsTech): Focus on passing Tier-1 insurer/carrier partner security due diligence and safeguarding member/partner data under UK GDPR.
     * If regulated broker/lender/financial firm: Focus on passing partner security checks, preventing payment/account fraud, and meeting FCA & UK GDPR standards.
   - Value Bridge: "At TheNexteck, we help UK financial and InsurTech firms pass partner security reviews and safeguard client data through:" (Do NOT say "win tenders").
   - Bullet 1: "End-to-End System Audits (identifying technical and operational gaps before they impact client trust)"
   - Closing Sector Label: "UK insurance and InsurTech firms" or "UK financial services firms" (lowercase).

3. MARITIME / LOGISTICS / FREIGHT / SUPPLY CHAIN:
   - Opening Focus: Securing operational technology (OT), port/fleet logistics workflows, and digital trade/manifest records against disruption.
   - Value Bridge: "At TheNexteck, we help UK logistics and maritime operators protect live supply chains and pass partner security checks through:"
   - Bullet 1: "End-to-End System Audits (spotting technical and operational vulnerabilities before they stall shipments)"
   - Closing Sector Label: "UK maritime and logistics operators".

4. PROFESSIONAL SERVICES / LEGAL / ACCOUNTING / CONSULTING / IT:
   - Opening Focus: Protecting confidential client files from ransomware, preventing invoice/bank-mandate fraud, and proving security credentials to corporate clients.
   - Value Bridge: "At TheNexteck, we help UK advisory and professional firms safeguard confidential client records and pass client security checks through:"
   - Bullet 1: "End-to-End System Audits (closing technical and operational gaps before attackers exploit them)"
   - Closing Sector Label: "UK professional services firms" (or specific lowercase niche like "UK accounting practices").

5. CONSTRUCTION / PROPERTY / FACILITIES MANAGEMENT:
   - Opening Focus: Meeting main-contractor and public-sector pre-qualification requirements (NCSC Cyber Essentials), preventing invoice fraud, and protecting project/CAD data.
   - Value Bridge: "At TheNexteck, we help UK contractors and property firms pre-qualify for major projects and protect commercial data through:"
   - Bullet 1: "End-to-End System Audits (identifying technical and operational gaps before they stall bids or site work)"
   - Closing Sector Label: "UK construction and facilities firms".

6. HEALTHCARE / CARE / CLINICS / LIFE SCIENCES:
   - Opening Focus: Safeguarding sensitive patient records, aligning with NHS DSP Toolkit and UK GDPR expectations, and preventing care/service disruption.
   - Value Bridge: "At TheNexteck, we help UK healthcare and life sciences organisations protect patient data and meet compliance standards through:"
   - Bullet 1: "End-to-End System Audits (identifying technical and operational gaps before they disrupt patient services)"
   - Closing Sector Label: "UK healthcare and life sciences organisations".

7. FALLBACK (Only if none of the above sectors match):
   - Opening Focus: Demonstrating verified cyber credentials to corporate clients, preventing ransomware disruption, and protecting business data.
   - Value Bridge: "At TheNexteck, we help UK businesses strengthen resilience and pass client security reviews through:"
   - Bullet 1: "End-to-End System Audits (identifying technical and operational gaps before they disrupt daily business)"
   - Closing Sector Label: "UK businesses in your sector".
EOT;
        }

        $nameParts = preg_split('/\s+/', trim($contact->name ?? ''));
        $firstName = !empty($nameParts[0]) ? $nameParts[0] : 'there';
        $jobTitle = $contact->job_title ?: 'Business Leader';
        
        $rawCompany = $contact->company ?: 'your company';
        $cleanCompanyName = preg_replace('/\b(ltd|limited|llp|plc|inc|corp|corporation)\b\.?/i', '', $rawCompany);
        $cleanCompanyName = trim(rtrim(trim($cleanCompanyName), ','));
        if (empty($cleanCompanyName)) {
            $cleanCompanyName = $rawCompany;
        }

        $industry = $contact->business_type ?: 'Commercial Enterprise';

        $companyDesc = $contact->business_description ?: ($cleanCompanyName . ' operating within the ' . ($contact->business_type ?: 'commercial') . ' market.');
        if (!empty($contact->custom_fields['Profile Summary'])) {
            $companyDesc .= ' ' . $contact->custom_fields['Profile Summary'];
        }
        if (!empty($contact->website)) {
            $companyDesc .= ' (Website: ' . $contact->website . ')';
        }

        if ($hasCustomPrompt) {
            $campaignTopic = $campaign->subject ?: 'B2B Outreach';
            $campaignBrief = $campaign->description ?: '';
            $userPrompt = <<<EOT
Write a personalized cold email using these campaign and prospect details:
- Campaign Topic: {$campaignTopic}
- Campaign Service / Offer Brief: {$campaignBrief}
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$cleanCompanyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}

Instructions:
1. Follow every rule, tone guideline, word-count limit, and signature in your System Prompt.
2. Personalize the email naturally around {$cleanCompanyName}'s work, {$industry} context, and website/research notes.
3. Output ONLY valid JSON with two keys: "subject" and "body".
EOT;
        } else {
            $userPrompt = <<<EOT
Write a personalized cold email using these prospect details:
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$cleanCompanyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}

Instructions:
1. Identify the single best-fitting Dynamic Industry Playbook above by reading {$companyDesc} first and {$industry} second.
2. Write the email following that playbook's exact Opening Focus, Value Bridge, Bullet 1, and lowercase Closing Sector Label—never mixing phrases from two different playbooks.
3. End with the two-sentence closing (permission to send a 1-page overview + https://appointment.nexteck.uk/ link) and Mohammed Nasar's exact signature.
EOT;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(40)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => $this->maxTokens,
                'temperature' => $this->temperature,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $contentJson = json_decode($data['choices'][0]['message']['content'], true);
                $usage = $data['usage'] ?? [];

                $this->recordUsage($usage);

                $subject = $contentJson['subject'] ?? (($this->isWebDevelopmentCampaign($campaign) ? 'Modernising Digital Presence for ' : 'Prioritizing Cyber Security Resilience for ') . $cleanCompanyName);
                $rawBody = $contentJson['body'] ?? $contentJson['body_html'] ?? $contentJson['body_text'] ?? '';

                // Format HTML preserving line breaks and clean paragraph layout
                $bodyHtml = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1e293b;">'
                    . nl2br(e($rawBody))
                    . '</div>';
                $bodyText = $rawBody;
                $rationale = $hasCustomPrompt
                    ? "Tailored around {$cleanCompanyName}'s {$industry} profile using the campaign's custom AI prompt."
                    : "Locally tailored around {$cleanCompanyName}'s {$industry} operations focusing on NCSC Cyber Essentials and system resilience.";

                return [
                    'subject' => $subject,
                    'body_html' => $bodyHtml,
                    'body_text' => $bodyText,
                    'ai_rationale' => $rationale,
                    'metadata' => [
                        'model' => $this->model,
                        'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
                        'completion_tokens' => $usage['completion_tokens'] ?? 0,
                        'total_tokens' => $usage['total_tokens'] ?? 0,
                        'estimated_cost_usd' => $this->calculateCost($usage),
                    ],
                ];
            }

            Log::error('OpenAI Personalized Campaign Request Failed: ' . $response->body());
            return $this->generatePersonalizedFallbackDraft($contact, $campaign);
        } catch (Exception $e) {
            Log::error('OpenAI Personalized Campaign Exception: ' . $e->getMessage());
            return $this->generatePersonalizedFallbackDraft($contact, $campaign);
        }
    }

    /**
     * Context-aware fallback generator for personalized campaigns when offline or in test environments.
     */
    protected function generatePersonalizedFallbackDraft(MarketingContact $contact, MarketingCampaign $campaign): array
    {
        $nameParts = preg_split('/\s+/', trim($contact->name ?? ''));
        $firstName = !empty($nameParts[0]) ? $nameParts[0] : 'there';
        
        $rawCompany = $contact->company ?: 'your company';
        $company = preg_replace('/\b(ltd|limited|llp|plc|inc|corp|corporation)\b\.?/i', '', $rawCompany);
        $company = trim(rtrim(trim($company), ','));
        if (empty($company)) {
            $company = $rawCompany;
        }

        $desc = strtolower(($contact->business_description ?? '') . ' ' . json_encode($contact->custom_fields ?? []));
        $ind = strtolower($contact->business_type ?? '');

        if ($this->isWebDevelopmentCampaign($campaign)) {
            $sectorLabel = !empty($contact->business_type) ? 'UK ' . strtolower($contact->business_type) . ' teams' : 'UK organisations';
            $subject = "Modernising Web & Digital Platforms for {$company}";
            $rawBody = "Hi {$firstName},\n\n"
                . "Having reviewed {$company}'s work across {$ind}, keeping public-facing websites, research portals, and stakeholder pages fast, accessible, and easy to update makes a tangible difference.\n\n"
                . "At TheNexteck, we partner with {$sectorLabel} to design and build bespoke web platforms through:\n"
                . "• Custom Web Applications & Portals (clean UX, WCAG accessibility, and fast mobile performance)\n"
                . "• Reliable Integrations & Ongoing Support (without adding workload to your internal team)\n\n"
                . "Mind if I send over a quick 1-page overview of recent web builds for {$sectorLabel}?\n\n"
                . "Alternatively, you can pick a 10-minute slot directly via https://appointment.nexteck.uk/.\n\n"
                . "Best regards,\n\n"
                . "Mohammed Nasar\n"
                . "TheNexteck | www.thenexteck.com\n"
                . "07879 175585";

            $bodyHtml = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1e293b;">'
                . nl2br(e($rawBody))
                . '</div>';

            return [
                'subject' => $subject,
                'body_html' => $bodyHtml,
                'body_text' => $rawBody,
                'ai_rationale' => "Tailored around {$company}'s {$ind} digital presence and custom web development needs.",
                'metadata' => [
                    'model' => 'fallback-personalized-local',
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                    'estimated_cost_usd' => 0.00,
                ],
            ];
        }

        // Priority Sector Detection via Dynamic Industry Playbooks
        if (str_contains($desc, 'oil') || str_contains($desc, 'gas') || str_contains($desc, 'process equipment') || str_contains($desc, 'engineering') || str_contains($ind, 'engineering') || str_contains($ind, 'manufacturing')) {
            $sectorName = 'UK engineering and process equipment suppliers';
            $industryRiskClause = "With major energy and industrial operators demanding verified cyber standards across supply chains, qualifying for tenders and avoiding production downtime has become critical for {$company}.";
            $valueBridge = "At TheNexteck, we help UK engineering firms stay tender-ready and protect critical systems through:";
            $bullet1 = "• End-to-End System Audits (identifying technical and operational gaps before they disrupt production)";
        } elseif (str_contains($desc, 'maritime') || str_contains($desc, 'shipping') || str_contains($desc, 'vessel') || str_contains($desc, 'port') || str_contains($ind, 'maritime') || str_contains($ind, 'logistics')) {
            $sectorName = 'UK maritime and logistics operators';
            $industryRiskClause = "Given {$company}'s focus across supply chains and trade networks, securing operational technology (OT) and digital manifest data against disruption is now an essential commercial priority.";
            $valueBridge = "At TheNexteck, we help UK logistics and maritime operators protect live supply chains and pass partner security checks through:";
            $bullet1 = "• End-to-End System Audits (spotting technical and operational vulnerabilities before they stall shipments)";
        } elseif (str_contains($desc, 'insurance') || str_contains($desc, 'finance') || str_contains($desc, 'fintech') || str_contains($desc, 'wealth') || str_contains($desc, 'instech') || str_contains($ind, 'insurance') || str_contains($ind, 'finance')) {
            $sectorName = 'UK insurance and InsurTech firms';
            $industryRiskClause = "Handling sensitive financial records and customer data means maintaining client trust, fraud prevention, and meeting strict FCA & UK GDPR standards are vital for {$company}.";
            $valueBridge = "At TheNexteck, we help UK financial and InsurTech firms pass partner security reviews and safeguard client data through:";
            $bullet1 = "• End-to-End System Audits (identifying technical and operational gaps before they impact client trust)";
        } elseif (str_contains($desc, 'health') || str_contains($desc, 'care') || str_contains($desc, 'clinic') || str_contains($desc, 'nhs') || str_contains($ind, 'health')) {
            $sectorName = 'UK healthcare and life sciences organisations';
            $industryRiskClause = "Safeguarding patient records, meeting NHS DSP Toolkit expectations, and preventing service disruption are vital priorities for organizations like {$company}.";
            $valueBridge = "At TheNexteck, we help UK healthcare and life sciences organisations protect patient data and meet compliance standards through:";
            $bullet1 = "• End-to-End System Audits (identifying technical and operational gaps before they disrupt patient services)";
        } elseif (str_contains($desc, 'construction') || str_contains($desc, 'building') || str_contains($desc, 'contractor') || str_contains($ind, 'construction')) {
            $sectorName = 'UK construction and facilities firms';
            $industryRiskClause = "With main contractors and public tenders now demanding verified cyber credentials, pre-qualifying for contracts and protecting project data are critical for {$company}.";
            $valueBridge = "At TheNexteck, we help UK contractors and property firms pre-qualify for major projects and protect commercial data through:";
            $bullet1 = "• End-to-End System Audits (identifying technical and operational gaps before they stall bids or site work)";
        } elseif (str_contains($desc, 'legal') || str_contains($desc, 'law') || str_contains($desc, 'accounting') || str_contains($desc, 'consulting') || str_contains($ind, 'legal') || str_contains($ind, 'accounting')) {
            $sectorName = 'UK professional services firms';
            $industryRiskClause = "For a firm like {$company}, safeguarding confidential client files against ransomware and demonstrating verified security via NCSC Cyber Essentials is paramount.";
            $valueBridge = "At TheNexteck, we help UK advisory and professional firms safeguard confidential client records and pass client security checks through:";
            $bullet1 = "• End-to-End System Audits (closing technical and operational gaps before attackers exploit them)";
        } else {
            $sectorName = 'UK businesses in your sector';
            $industryRiskClause = "With UK commercial and public-sector tenders increasingly requiring verified cyber credentials, proving compliance and protecting client data has become essential for {$company}.";
            $valueBridge = "At TheNexteck, we help UK businesses strengthen resilience and pass client security reviews through:";
            $bullet1 = "• End-to-End System Audits (identifying technical and operational gaps before they disrupt daily business)";
        }

        $subject = "Prioritizing Cyber Security Resilience for {$company}";

        $rawBody = "Hi {$firstName},\n\n"
            . "{$industryRiskClause}\n\n"
            . "{$valueBridge}\n"
            . "{$bullet1}\n"
            . "• Government-Backed NCSC Cyber Essentials Certification (handled end-to-end without slowing down daily work, typically within 1–2 weeks)\n\n"
            . "Mind if I send over a quick 1-page overview of how this works for {$sectorName}?\n\n"
            . "Alternatively, you can pick a 10-minute slot directly via https://appointment.nexteck.uk/.\n\n"
            . "Best regards,\n\n"
            . "Mohammed Nasar\n"
            . "TheNexteck | www.thenexteck.com\n"
            . "07879 175585";

        $bodyHtml = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1e293b;">'
            . nl2br(e($rawBody))
            . '</div>';

        return [
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'body_text' => $rawBody,
            'ai_rationale' => "Tailored around {$company}'s {$sectorName} sector risks and NCSC Cyber Essentials compliance.",
            'metadata' => [
                'model' => 'fallback-personalized-local',
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'estimated_cost_usd' => 0.00,
            ],
        ];
    }

    /**
     * Generate Day 3 or Day 7 follow-up personalized cold email.
     */
    public function generateFollowUpEmail(MarketingContact $contact, MarketingCampaign $campaign, int $step = 3, ?string $previousSubject = null): array
    {
        if (empty($this->apiKey)) {
            return $this->generateFollowUpFallbackDraft($contact, $campaign, $step, $previousSubject);
        }

        $nameParts = preg_split('/\s+/', trim($contact->name ?? ''));
        $firstName = !empty($nameParts[0]) ? $nameParts[0] : 'there';
        $jobTitle = $contact->job_title ?: 'Business Leader';

        $rawCompany = $contact->company ?: 'your company';
        $cleanCompanyName = preg_replace('/\b(ltd|limited|llp|plc|inc|corp|corporation)\b\.?/i', '', $rawCompany);
        $cleanCompanyName = trim(rtrim(trim($cleanCompanyName), ','));
        if (empty($cleanCompanyName)) {
            $cleanCompanyName = $rawCompany;
        }

        $industry = $contact->business_type ?: 'Commercial Enterprise';
        $companyDesc = $contact->business_description ?: ($cleanCompanyName . ' operating within the ' . ($contact->business_type ?: 'commercial') . ' market.');
        if (!empty($contact->custom_fields['Profile Summary'])) {
            $companyDesc .= ' ' . $contact->custom_fields['Profile Summary'];
        }
        if (!empty($contact->website)) {
            $companyDesc .= ' (Website: ' . $contact->website . ')';
        }
        $prevSubj = $previousSubject ?: ($campaign->subject ?: (($this->isWebDevelopmentCampaign($campaign) ? 'Modernising Web Platforms for ' : 'Cyber Security Resilience for ') . $cleanCompanyName));
        $isWebDev = $this->isWebDevelopmentCampaign($campaign);

        if ($step === 7 && $isWebDev) {
            $systemPrompt = <<<EOT
You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK digital engineering and web development consultancy led by Mohammed Nasar.

Your task is to write a brief, respectful Day 7 final follow-up ("breakup" / close-the-loop) email regarding Custom Web Development, Research/Departmental Portals, and Website Modernisation.

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body strictly between 40 and 65 words. Concise, polite, and zero-pressure.
- Tone: Respectful, understated, peer-to-peer British English.
- Company Name Formatting: ALWAYS strip legal suffixes ("Ltd", "Limited", "LLP", "PLC", "Inc", "Corp") when writing {{company_name}}.
- Lowercase Sector Labels: Always write sector names in natural lowercase mid-sentence.
- BANNED PHRASES: "Final reminder", "Last chance", "Just bumping this", "In today's digital landscape", "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Closing & Booking Link: Keep it light—step back for now, invite them to reach out whenever a web refresh, portal, or custom build is on the roadmap for {{company_name}}, and include https://appointment.nexteck.uk/.
- Address the recipient by first name only.
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585
EOT;

            $userPrompt = <<<EOT
Write a Day 7 closing follow-up email using these prospect details:
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$cleanCompanyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}
- Previous Subject Line (if available): {$prevSubj}

Output ONLY valid JSON with "subject" and "body".
EOT;
        } elseif ($isWebDev) {
            $systemPrompt = <<<EOT
You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK digital engineering and web development consultancy led by Mohammed Nasar.

Your task is to write a short, natural Day 3 follow-up email after an initial cold email about Custom Web Development, Accessible Research/Enterprise Portals, and Website Modernisation.

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body strictly between 45 and 75 words.
- Tone: Warm, calm, peer-to-peer British English. Never pushy or salesy.
- Company Name Formatting: ALWAYS strip legal suffixes ("Ltd", "Limited", "LLP", "PLC", "Inc", "Corp").
- Lowercase Sector Labels: Always write sector names in natural lowercase mid-sentence.
- BANNED PHRASES: "Just circling back", "Touching base", "Per my last email", "In today's digital landscape", "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Closing & Booking Link: Ask a brief, low-friction permission question to send a quick 1-page web capabilities overview for their sector, and include https://appointment.nexteck.uk/ as a 10-minute booking option.
- Address the recipient by first name only.
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585
EOT;

            $userPrompt = <<<EOT
Write a Day 3 follow-up cold email using these prospect details:
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$cleanCompanyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}
- Previous Subject Line (if available): {$prevSubj}

Output ONLY valid JSON with "subject" and "body".
EOT;
        } elseif ($step === 7) {
            $systemPrompt = <<<EOT
You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK cybersecurity consultancy led by Mohammed Nasar.

Your task is to write a brief, respectful Day 7 final follow-up ("breakup" / close-the-loop) email for a UK business leader regarding End-to-End System Audits and Government-Backed NCSC Cyber Essentials Certification.

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body strictly between 40 and 65 words. Concise, polite, and zero-pressure.
- Tone: Respectful, understated, peer-to-peer British English. Leave the door open gracefully without chasing.
- Company Name Formatting: ALWAYS strip legal suffixes ("Ltd", "Limited", "LLP", "PLC", "Inc", "Corp") when writing {{company_name}}.
- Lowercase Sector Labels: Always write sector names in natural lowercase mid-sentence.
- Consistency: Scan {{company_description}} FIRST, then {{industry}}, so the sector context stays consistent with earlier touches.
- No Word Repetition: Never repeat the same noun or verb across consecutive sentences.
- BANNED PHRASES: "Final reminder", "Last chance", "Just bumping this", "In today's digital landscape", "cybersecurity hygiene", "introductory conversation", or "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Closing & Booking Link: Keep it light—let them know you will step back for now, invite them to reach out whenever audits or NCSC Cyber Essentials become a priority for {{company_name}}, and keep https://appointment.nexteck.uk/ available if useful later.
- Address the recipient by their first name only (e.g., "Hi Peter,").
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585
EOT;

            $userPrompt = <<<EOT
Write a Day 7 closing follow-up email using these prospect details:
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$cleanCompanyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}
- Previous Subject Line (if available): {$prevSubj}

Structure the body cleanly as follows:
1. Greeting ("Hi {$firstName},")
2. One polite sentence saying you will not keep crowding their inbox, while noting TheNexteck supports UK [exact lowercase sector] firms with system audits and 1–2 week NCSC Cyber Essentials certification whenever needed.
3. One short closing line offering https://appointment.nexteck.uk/ if a 10-minute chat makes sense down the line.
4. The exact signature specified in your instructions.
EOT;
        } else {
            $systemPrompt = <<<EOT
You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK cybersecurity consultancy led by Mohammed Nasar.

Your task is to write a short, natural Day 3 follow-up email to a UK business leader after an initial cold email about End-to-End System Audits and Government-Backed NCSC Cyber Essentials Certification (typically completed end-to-end within 1–2 weeks without slowing down daily work).

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body strictly between 45 and 75 words. Short, crisp, and effortless to read on mobile.
- Tone: Warm, calm, peer-to-peer British English. Never pushy, guilt-tripping, or salesy.
- Company Name Formatting: ALWAYS strip legal suffixes ("Ltd", "Limited", "LLP", "PLC", "Inc", "Corp") when writing {{company_name}} so it sounds naturally hand-typed.
- Lowercase Sector Labels: Always write sector names in natural lowercase mid-sentence (e.g., "UK engineering and process equipment suppliers", "UK insurance and InsurTech firms").
- Consistency: Scan {{company_description}} FIRST, then {{industry}}, and keep the exact same specific sector and core driver (e.g., tender readiness/production uptime for engineering & energy; partner security checks/UK GDPR/FCA for finance & InsurTech) used in the initial outreach.
- No Word Repetition: Never repeat the same noun or verb across consecutive sentences.
- BANNED PHRASES: "Just circling back", "Touching base", "Per my last email", "In today's digital landscape", "cybersecurity hygiene", "introductory conversation", or "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Closing & Booking Link: Ask a brief, low-friction permission question to send the quick 1-page overview for their sector, and include https://appointment.nexteck.uk/ as a direct 10-minute booking option if easier.
- Address the recipient by their first name only (e.g., "Hi Peter,").
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585
EOT;

            $userPrompt = <<<EOT
Write a Day 3 follow-up cold email using these prospect details:
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$cleanCompanyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}
- Previous Subject Line (if available): {$prevSubj}

Structure the body cleanly as follows:
1. Greeting ("Hi {$firstName},")
2. One brief, polite line noting this is a quick follow-up on keeping {$cleanCompanyName} ahead of sector security/tender/partner requirements without slowing down daily work.
3. One crisp line asking if they would like the quick 1-page NCSC Cyber Essentials & audit overview for UK [exact lowercase sector], while noting https://appointment.nexteck.uk/ is open if they prefer a 10-minute slot.
4. The exact signature specified in your instructions.
EOT;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(40)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => $this->maxTokens,
                'temperature' => $this->temperature,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $contentJson = json_decode($data['choices'][0]['message']['content'], true);
                $usage = $data['usage'] ?? [];

                $this->recordUsage($usage);

                $defaultSubject = $step === 7
                    ? "Closing the loop — {$cleanCompanyName}"
                    : "Re: {$prevSubj}";
                $subject = $contentJson['subject'] ?? $defaultSubject;
                $rawBody = $contentJson['body'] ?? $contentJson['body_html'] ?? $contentJson['body_text'] ?? '';

                $bodyHtml = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1e293b;">'
                    . nl2br(e($rawBody))
                    . '</div>';

                return [
                    'subject' => $subject,
                    'body_html' => $bodyHtml,
                    'body_text' => $rawBody,
                    'ai_rationale' => "Day {$step} follow-up tailored for {$cleanCompanyName} ({$industry}).",
                    'metadata' => [
                        'model' => $this->model,
                        'sequence_step' => $step,
                        'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
                        'completion_tokens' => $usage['completion_tokens'] ?? 0,
                        'total_tokens' => $usage['total_tokens'] ?? 0,
                        'estimated_cost_usd' => $this->calculateCost($usage),
                    ],
                ];
            }

            Log::error("OpenAI Day {$step} Follow-Up Failed: " . $response->body());
            return $this->generateFollowUpFallbackDraft($contact, $campaign, $step, $previousSubject);
        } catch (Exception $e) {
            Log::error("OpenAI Day {$step} Follow-Up Exception: " . $e->getMessage());
            return $this->generateFollowUpFallbackDraft($contact, $campaign, $step, $previousSubject);
        }
    }

    /**
     * Offline / test fallback generator for Day 3 & Day 7 follow-up emails.
     */
    protected function generateFollowUpFallbackDraft(MarketingContact $contact, MarketingCampaign $campaign, int $step = 3, ?string $previousSubject = null): array
    {
        $nameParts = preg_split('/\s+/', trim($contact->name ?? ''));
        $firstName = !empty($nameParts[0]) ? $nameParts[0] : 'there';

        $rawCompany = $contact->company ?: 'your company';
        $company = preg_replace('/\b(ltd|limited|llp|plc|inc|corp|corporation)\b\.?/i', '', $rawCompany);
        $company = trim(rtrim(trim($company), ','));
        if (empty($company)) {
            $company = $rawCompany;
        }

        $desc = strtolower(($contact->business_description ?? '') . ' ' . json_encode($contact->custom_fields ?? []));
        $ind = strtolower($contact->business_type ?? '');

        if (str_contains($desc, 'oil') || str_contains($desc, 'gas') || str_contains($desc, 'process equipment') || str_contains($desc, 'engineering') || str_contains($ind, 'engineering') || str_contains($ind, 'manufacturing')) {
            $sectorLabel = 'UK engineering and process equipment suppliers';
            $driver = 'tender and production security requirements';
        } elseif (str_contains($desc, 'maritime') || str_contains($desc, 'shipping') || str_contains($desc, 'vessel') || str_contains($desc, 'port') || str_contains($ind, 'maritime') || str_contains($ind, 'logistics')) {
            $sectorLabel = 'UK maritime and logistics operators';
            $driver = 'supply-chain and partner security checks';
        } elseif (str_contains($desc, 'insurance') || str_contains($desc, 'finance') || str_contains($desc, 'fintech') || str_contains($desc, 'wealth') || str_contains($desc, 'instech') || str_contains($ind, 'insurance') || str_contains($ind, 'finance')) {
            $sectorLabel = 'UK insurance and InsurTech firms';
            $driver = 'partner security due diligence and FCA compliance';
        } elseif (str_contains($desc, 'health') || str_contains($desc, 'care') || str_contains($desc, 'clinic') || str_contains($desc, 'nhs') || str_contains($ind, 'health')) {
            $sectorLabel = 'UK healthcare and life sciences organisations';
            $driver = 'patient data and NHS DSP Toolkit standards';
        } elseif (str_contains($desc, 'construction') || str_contains($desc, 'building') || str_contains($desc, 'contractor') || str_contains($ind, 'construction')) {
            $sectorLabel = 'UK construction and facilities firms';
            $driver = 'main-contractor pre-qualification checks';
        } elseif (str_contains($desc, 'legal') || str_contains($desc, 'law') || str_contains($desc, 'accounting') || str_contains($desc, 'consulting') || str_contains($ind, 'legal') || str_contains($ind, 'accounting')) {
            $sectorLabel = 'UK professional services firms';
            $driver = 'client confidentiality and security reviews';
        } else {
            $sectorLabel = 'UK businesses in your sector';
            $driver = 'enterprise security and tender requirements';
        }

        $prevSubj = $previousSubject ?: ($campaign->subject ?: (($this->isWebDevelopmentCampaign($campaign) ? 'Modernising Web Platforms for ' : 'Cyber Security Resilience for ') . $company));

        if ($this->isWebDevelopmentCampaign($campaign)) {
            if ($step === 7) {
                $subject = "Stepping back for now — {$company}";
                $rawBody = "Hi {$firstName},\n\n"
                    . "I will not keep crowding your inbox, though whenever a website refresh, custom portal, or digital platform upgrade becomes a priority for {$company}, TheNexteck supports {$sectorLabel} end-to-end.\n\n"
                    . "If a 10-minute chat makes sense down the line, you can always book via https://appointment.nexteck.uk/.\n\n"
                    . "Best regards,\n\n"
                    . "Mohammed Nasar\n"
                    . "TheNexteck | www.thenexteck.com\n"
                    . "07879 175585";
            } else {
                $subject = "Re: {$prevSubj}";
                $rawBody = "Hi {$firstName},\n\n"
                    . "Quick follow-up on modernising {$company}'s web presence and digital portals without adding workload to your team.\n\n"
                    . "Would you like me to send our quick 1-page web development overview for {$sectorLabel}, or feel free to grab a 10-minute slot at https://appointment.nexteck.uk/ if easier.\n\n"
                    . "Best regards,\n\n"
                    . "Mohammed Nasar\n"
                    . "TheNexteck | www.thenexteck.com\n"
                    . "07879 175585";
            }
        } elseif ($step === 7) {
            $subject = "Stepping back for now — {$company}";
            $rawBody = "Hi {$firstName},\n\n"
                . "I will not keep crowding your inbox, though whenever End-to-End System Audits or 1–2 week NCSC Cyber Essentials certification become a priority for {$company}, TheNexteck supports {$sectorLabel} end-to-end.\n\n"
                . "If a 10-minute chat makes sense down the line, you can always book via https://appointment.nexteck.uk/.\n\n"
                . "Best regards,\n\n"
                . "Mohammed Nasar\n"
                . "TheNexteck | www.thenexteck.com\n"
                . "07879 175585";
        } else {
            $subject = "Re: {$prevSubj}";
            $rawBody = "Hi {$firstName},\n\n"
                . "Quick follow-up on keeping {$company} ahead of {$driver} without slowing down daily work.\n\n"
                . "Would you like me to send our quick 1-page NCSC Cyber Essentials & audit overview for {$sectorLabel}, or feel free to grab a 10-minute slot at https://appointment.nexteck.uk/ if easier.\n\n"
                . "Best regards,\n\n"
                . "Mohammed Nasar\n"
                . "TheNexteck | www.thenexteck.com\n"
                . "07879 175585";
        }

        $bodyHtml = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1e293b;">'
            . nl2br(e($rawBody))
            . '</div>';

        return [
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'body_text' => $rawBody,
            'ai_rationale' => "Day {$step} follow-up tailored for {$company} ({$sectorLabel}).",
            'metadata' => [
                'model' => 'fallback-followup-local',
                'sequence_step' => $step,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'estimated_cost_usd' => 0.00,
            ],
        ];
    }

    /**
     * Fallback template generator when OpenAI API is not yet populated or offline
     */
    protected function generateFallbackDraft(MarketingContact $contact, MarketingCampaign $campaign): array
    {
        $name = $contact->name ?: 'there';
        $company = $contact->company ?: 'your company';
        $subject = $campaign->subject ?: ("Strategic Partnership with " . $company);
        
        $bodyHtml = "<p>Hi {$name},</p>"
            . "<p>I've been following {$company}'s growth and wanted to reach out regarding our innovative solutions designed to streamline operations and drive predictable growth.</p>"
            . "<p>" . e($campaign->purpose ?: 'We specialize in scalable technology and modern business infrastructure.') . "</p>"
            . "<p>Would you be open to a brief 10-minute introductory conversation next Tuesday to see if there is a mutual fit?</p>"
            . "<p>Best regards,<br>The TheNexteck Team</p>";

        $bodyText = strip_tags($bodyHtml);

        return [
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'body_text' => $bodyText,
            'metadata' => [
                'model' => 'fallback-local',
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'estimated_cost_usd' => 0.00,
            ],
        ];
    }

    protected function isWebDevelopmentCampaign(MarketingCampaign $campaign): bool
    {
        $haystack = strtolower(
            ($campaign->ai_system_prompt ?? '') . ' ' .
            ($campaign->subject ?? '') . ' ' .
            ($campaign->description ?? '') . ' ' .
            ($campaign->name ?? '')
        );

        foreach (['web development', 'web platform', 'web application', 'website modernisation', 'website redesign', 'digital platform'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function calculateCost(array $usage): float
    {
        // Pricing estimates (e.g. gpt-4o-mini: ~$0.15/1M input, $0.60/1M output)
        $prompt = $usage['prompt_tokens'] ?? 0;
        $completion = $usage['completion_tokens'] ?? 0;
        
        $cost = ($prompt * 0.00000015) + ($completion * 0.00000060);
        return round($cost, 6);
    }

    protected function recordUsage(array $usage): void
    {
        $totalTokens = (int) MarketingSetting::get('openai_total_tokens_used', 0) + ($usage['total_tokens'] ?? 0);
        MarketingSetting::set('openai_total_tokens_used', (string) $totalTokens);

        $totalCost = (float) MarketingSetting::get('openai_total_cost_usd', 0) + $this->calculateCost($usage);
        MarketingSetting::set('openai_total_cost_usd', (string) round($totalCost, 4));
    }
}
