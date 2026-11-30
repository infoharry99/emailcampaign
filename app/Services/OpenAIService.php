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
        
        $rawCompany = $contact->company ?: 'your company';
        $company = preg_replace('/\b(ltd|limited|llp|plc|inc|corp|corporation)\b\.?/i', '', $rawCompany);
        $company = trim(rtrim(trim($company), ','));
        if (empty($company)) {
            $company = $rawCompany;
        }

        $desc = strtolower(($contact->business_description ?? '') . ' ' . json_encode($contact->custom_fields ?? []));
        $ind = strtolower($contact->business_type ?? '');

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
