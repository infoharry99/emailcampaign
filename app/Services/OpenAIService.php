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
                'temperature' => '0.5',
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

        $systemPrompt = <<<EOT
You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK cybersecurity consultancy led by Mohammed Nasar.

Your task is to write a concise, personalized, high-converting cold email to a UK business leader introducing TheNexteck's services:
1. End-to-End System Audits (identifying technical and operational gaps before they disrupt operations)
2. Government-Backed NCSC Cyber Essentials Certification (handled end-to-end without slowing down daily work, typically within 1–2 weeks)

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body between 80 and 115 words.
- Tone: Direct, plain-spoken, peer-to-peer British English. Write like a real UK cybersecurity consultant, not a marketing brochure.
- Sector Consistency: Read both the Industry and Company Description first to identify the prospect's exact sector. Use that EXACT same specific sector in both the opening sentence and the closing question (never mix generic "commercial/public-sector" language in the opening with a specific sector in the closing).
- BANNED PHRASES (Never use these): "As [Company] expands its operations", "In today's digital landscape", "cybersecurity hygiene", "introductory conversation", "driving operational efficiency", "systemic overhead", "sustainable commercial growth", or "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Single Low-Friction CTA: End with ONE simple question asking permission to send a quick 1-page overview tailored to their exact sector (e.g., "Mind if I send over a quick 1-page overview of how this works for UK [exact sector] firms?"). Do NOT ask for a calendar meeting in this first email.
- Address the recipient by their first name only (e.g., "Hi Peter,").
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585

SECTOR TAILORING LOGIC (Apply silently based on the prospect's company & industry):
- Energy / Oil & Gas / Engineering / Manufacturing / Process Equipment: Focus on Tier-1 supply chain pre-qualification, tender requirements for NCSC Cyber Essentials, securing engineering/CAD specs, and preventing operational/OT downtime.
- Maritime / Logistics / Supply Chain: Focus on operational technology (OT), port/fleet supply chain resilience, and securing digital trade/manifest data.
- Insurance / FinTech / Financial Services: Focus on protecting sensitive client/borrower financial records, fraud prevention, and maintaining FCA & UK GDPR compliance trust.
- Professional Services / Legal / Accounting / IT / Consulting: Focus on ransomware defence, safeguarding confidential client files, and proving security standards via NCSC Cyber Essentials.
- Healthcare / Care / Life Sciences: Focus on protecting sensitive patient records, NHS DSP Toolkit / UK GDPR alignment, and preventing operational disruption.
- Construction / Property / Facilities: Focus on main-contractor tender pre-qualification (NCSC Cyber Essentials), invoice/payment fraud prevention, and protecting project data.
- Any Other Sector: Focus on winning enterprise/public-sector tenders that require NCSC Cyber Essentials, preventing ransomware disruption, and protecting client data.
EOT;

        $nameParts = preg_split('/\s+/', trim($contact->name ?? ''));
        $firstName = !empty($nameParts[0]) ? $nameParts[0] : 'there';
        $jobTitle = $contact->job_title ?: 'Business Leader';
        $companyName = $contact->company ?: 'your company';
        $industry = $contact->business_type ?: 'Commercial Enterprise';

        $companyDesc = $contact->business_description ?: ($contact->company . ' operating within the ' . ($contact->business_type ?: 'commercial') . ' market.');
        if (!empty($contact->custom_fields['Profile Summary'])) {
            $companyDesc .= ' ' . $contact->custom_fields['Profile Summary'];
        }
        if (!empty($contact->website)) {
            $companyDesc .= ' (Website: ' . $contact->website . ')';
        }

        $userPrompt = <<<EOT
Write a personalized cold email using these prospect details:
- First Name: {$firstName}
- Job Title: {$jobTitle}
- Company Name: {$companyName}
- Industry: {$industry}
- Company Description / Website Notes: {$companyDesc}

Structure the body cleanly as follows:
1. Greeting ("Hi {$firstName},")
2. A crisp 1–2 sentence opening connecting {$companyName}'s specific operations (based on the description above) to the primary commercial, supply-chain, or regulatory cybersecurity driver in their exact sector.
3. A short introduction to how TheNexteck helps UK firms pass security checks and protect operations without disruption via End-to-End System Audits and Government-Backed NCSC Cyber Essentials Certification (2 concise bullet points, mentioning our smooth 1–2 week certification process).
4. One low-friction closing question asking permission to send a quick 1-page overview tailored to their exact sector.
5. The exact signature specified in your instructions.
EOT;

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

                $subject = $contentJson['subject'] ?? ('Prioritizing Cyber Security Resilience for ' . $companyName);
                $rawBody = $contentJson['body'] ?? $contentJson['body_html'] ?? $contentJson['body_text'] ?? '';

                // Format HTML preserving line breaks and clean paragraph layout
                $bodyHtml = '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1e293b;">'
                    . nl2br(e($rawBody))
                    . '</div>';
                $bodyText = $rawBody;
                $rationale = "Locally tailored around {$companyName}'s {$industry} operations focusing on NCSC Cyber Essentials and system resilience.";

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
        $company = $contact->company ?: 'your company';
        $industry = $contact->business_type ?: 'your sector';

        $industryRiskClause = match(strtolower($industry)) {
            'energy', 'oil & gas', 'engineering', 'manufacturing' => "With enterprise supply chains increasingly mandating verified security before contract awards, meeting Tier-1 tender requirements and preventing operational downtime has become critical for firms like {$company}.",
            'maritime', 'transportation', 'logistics' => "Given {$company}'s focus across trade and logistics, securing operational technology (OT) and digital manifest data against supply chain disruption is now an essential commercial priority.",
            'insurance', 'fintech', 'finance', 'financial services' => "Handling sensitive financial records and customer transactions means maintaining client trust, fraud prevention, and meeting strict FCA and UK GDPR standards are vital for {$company}.",
            'healthcare', 'care', 'life sciences' => "Safeguarding patient records, meeting NHS DSP Toolkit expectations, and preventing operational disruption are vital priorities for organizations like {$company}.",
            'construction', 'property', 'facilities' => "With major contractors and public tenders now demanding verified cyber credentials, pre-qualifying for contracts and protecting against payment fraud are critical for {$company}.",
            'legal', 'accounting', 'consulting', 'it', 'software' => "For a firm like {$company}, safeguarding confidential client files against ransomware and demonstrating verified security via NCSC Cyber Essentials is paramount.",
            default => "With UK commercial and public-sector tenders increasingly requiring verified cyber credentials, proving compliance and protecting client data has become essential for {$company}."
        };

        $subject = "Prioritizing Cyber Security Resilience for {$company}";

        $rawBody = "Hi {$firstName},\n\n"
            . "{$industryRiskClause}\n\n"
            . "At TheNexteck, we help UK firms protect operations and win tenders through:\n"
            . "• End-to-End System Audits (identifying technical and operational gaps before they disrupt operations)\n"
            . "• Government-Backed NCSC Cyber Essentials Certification (handled end-to-end, typically within 1–2 weeks)\n\n"
            . "Mind if I send over a quick 1-page overview of how this works for UK {$industry} firms?\n\n"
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
            'ai_rationale' => "Tailored around {$company}'s {$industry} sector risks and NCSC Cyber Essentials compliance.",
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
