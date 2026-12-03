@extends('layouts.marketing')

@section('title', 'New AI Personalized Campaign')
@section('breadcrumb', 'Campaigns / AI Personalized / Create')
@section('page_title', 'Create AI Personalized Email Campaign')

@section('content')
<div class="row justify-content-center">
    <div class="col-md-8">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="fw-bold mb-1" style="color: #0f172a;">New AI Personalized Campaign</h4>
                <p class="text-muted small mb-0">Configure your campaign parameters. AI will research every prospect's business and craft individual emails.</p>
            </div>
            <a href="{{ route('admin.marketing.ai-campaigns.index') }}" class="btn btn-sm btn-outline-secondary" style="border-radius: 8px;">
                <i class="fa-solid fa-arrow-left me-1"></i> Back
            </a>
        </div>

        <div class="flat-card p-4">
            <!-- How AI Works Banner -->
            <div class="p-3 mb-4 rounded-3 d-flex align-items-start gap-3" style="background-color: #f0fdf4; border: 1px solid #bbf7d0;">
                <i class="fa-solid fa-wand-magic-sparkles text-success fs-4 mt-1"></i>
                <div class="small text-dark">
                    <strong>100% Unique Email per Prospect:</strong>
                    AI will inspect each prospect's <strong>Company Name, Website, Industry, and Business Description</strong> from Contacts Master. Each customer will receive a bespoke, consultative email addressing their exact market domain—not a generic template.
                </div>
            </div>

            <form method="POST" action="{{ route('admin.marketing.ai-campaigns.store') }}" enctype="multipart/form-data" onsubmit="const btn = this.querySelector('button[type=submit]'); if(btn) { btn.disabled = true; btn.innerHTML = '<i class=\'fa-solid fa-spinner fa-spin me-1\'></i> Creating Campaign...'; }">
                @csrf

                <!-- 1. Campaign Name -->
                <div class="mb-4">
                    <label class="form-label fw-bold text-dark">
                        1. Campaign Name <span class="text-danger">*</span>
                    </label>
                    <input type="text" name="name" class="form-control @error('name') is-invalid @enderror" value="{{ old('name') }}" required placeholder="e.g. Q4 Maritime & Supply Chain Growth Campaign" style="border-radius: 8px;">
                    <div class="form-text">Internal identifier for this marketing campaign.</div>
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <!-- 2. Select Contact List(s) -->
                <div class="mb-4">
                    <label class="form-label fw-bold text-dark d-flex justify-content-between align-items-center">
                        <span>2. Select Target Contact List(s) <span class="text-danger">*</span></span>
                        <span class="text-muted small fw-normal">Select one or multiple lists</span>
                    </label>

                    @if(isset($lists) && $lists->isNotEmpty())
                        <div class="p-3 bg-light rounded-3 border">
                            <div class="row g-2">
                                @foreach($lists as $list)
                                    <div class="col-md-6">
                                        <div class="form-check p-2 bg-white rounded border d-flex align-items-center justify-content-between gap-2 shadow-sm">
                                            <div class="d-flex align-items-center gap-2">
                                                <input class="form-check-input ms-1" type="checkbox" name="contact_list_ids[]" value="{{ $list->id }}" id="list_{{ $list->id }}" {{ in_array($list->id, old('contact_list_ids', [])) ? 'checked' : '' }}>
                                                <label class="form-check-label fw-semibold text-dark small" for="list_{{ $list->id }}">
                                                    📁 {{ $list->name }}
                                                </label>
                                            </div>
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle me-1" style="font-size: 0.72rem;">
                                                {{ number_format($list->contacts_count) }} leads
                                            </span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <div class="alert alert-warning mb-0 small">
                            <i class="fa-solid fa-triangle-exclamation me-1"></i> No contact lists found.
                            <a href="{{ route('admin.marketing.lists.create') }}" class="fw-bold text-dark">Create a Contact List first</a>.
                        </div>
                    @endif
                    @error('contact_list_ids') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                </div>

                <!-- 3. Campaign Subject / Topic -->
                <div class="mb-4">
                    <label class="form-label fw-bold text-dark">
                        3. Campaign Subject / Main Topic <span class="text-danger">*</span>
                    </label>
                    <input type="text" name="subject" class="form-control @error('subject') is-invalid @enderror" value="{{ old('subject') }}" required placeholder="e.g. Introduce our high-deliverability cloud infrastructure & consulting services" style="border-radius: 8px;">
                    <div class="form-text">The core subject or message intent. AI will craft an engaging, personalized email subject for each individual prospect based on this.</div>
                    @error('subject') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <!-- 4. Short Description -->
                <div class="mb-4">
                    <label class="form-label fw-bold text-dark">
                        4. Short Description & Offer Details <span class="text-danger">*</span>
                    </label>
                    <textarea name="description" class="form-control @error('description') is-invalid @enderror" rows="4" required placeholder="Explain what type of email or offer we want to communicate. Example: Introduce our managed cloud and high-volume email deliverability services. Explain how we help companies reduce infrastructure costs and optimize operations, and invite them for a 15-minute introductory call." style="border-radius: 8px;">{{ old('description') }}</textarea>
                    <div class="form-text">AI will read this description and adapt the value proposition specifically to the prospect's industry.</div>
                    @error('description') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <!-- 5. Campaign Attachments -->
                <div class="mb-4">
                    <label class="form-label fw-bold text-dark d-flex justify-content-between align-items-center">
                        <span>5. Campaign Attachments (Flyer / Brochure / PDF / Image)</span>
                        <span class="badge bg-light text-muted border">Optional</span>
                    </label>
                    <input type="file" name="attachments[]" class="form-control @error('attachments.*') is-invalid @enderror" multiple accept=".pdf,.doc,.docx,.png,.jpg,.jpeg" style="border-radius: 8px;">
                    <div class="form-text">Upload your brochure, cyber security audit flyer, or presentation deck. These files will be delivered as attachments to every recipient via AWS SES.</div>
                    @error('attachments.*') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <!-- 6. Automated Follow-Up Sequence -->
                <div class="mb-4 p-3 rounded border bg-light">
                    <label class="form-label fw-bold text-dark d-flex justify-content-between align-items-center mb-2">
                        <span>6. Follow-Up Email Sequence (Day 3 &amp; Day 7)</span>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle">AI Follow-Up</span>
                    </label>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="followup_day3_enabled" name="followup_day3_enabled" value="1" {{ old('followup_day3_enabled', true) ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold text-dark" for="followup_day3_enabled">
                            Enable Day 3 Follow-Up Email
                        </label>
                        <div class="form-text mt-0">Short 45–75 word peer-to-peer follow-up 3 days after initial outreach with 1-page overview &amp; booking link.</div>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="followup_day7_enabled" name="followup_day7_enabled" value="1" {{ old('followup_day7_enabled', true) ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold text-dark" for="followup_day7_enabled">
                            Enable Day 7 Final Follow-Up ("Close-the-Loop")
                        </label>
                        <div class="form-text mt-0">Polite 40–65 word closing note 7 days after initial outreach leaving the door open.</div>
                    </div>
                </div>

                <!-- 7. Custom AI System Prompt (Per-Campaign Persona) -->
                <div class="mb-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <label for="ai_system_prompt" class="form-label fw-bold text-dark mb-0">
                            7. Custom AI System Prompt <span class="badge bg-light text-secondary border ms-1 fw-normal">Optional — Per-Campaign Override</span>
                        </label>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" onclick="applyWebDevPromptPreset()">
                                <i class="bi bi-code-slash me-1"></i> Load Web Development Prompt
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill" onclick="resetCyberSecurityPrompt()">
                                Reset to Cyber Security Default
                            </button>
                        </div>
                    </div>
                    <textarea name="ai_system_prompt" id="ai_system_prompt" rows="7"
                              class="form-control font-monospace small @error('ai_system_prompt') is-invalid @enderror"
                              placeholder="Leave blank to use TheNexteck's default Cyber Security & NCSC Cyber Essentials prompt, or paste a custom System Prompt for this campaign (e.g. Web Development Services).">{{ old('ai_system_prompt') }}</textarea>
                    @error('ai_system_prompt')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                    <div class="form-text text-muted small mt-1">
                        Leave blank for default Cyber Security campaigns. Click <strong>Load Web Development Prompt</strong> to auto-fill the Web Development Services System Prompt, Subject, and Offer Details.
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 pt-3 border-top">
                    <a href="{{ route('admin.marketing.ai-campaigns.index') }}" class="btn btn-outline-secondary">Cancel</a>
                    <button type="submit" class="btn btn-brand">
                        <i class="fa-solid fa-arrow-right me-1"></i> Create Campaign & Proceed to AI Generation
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const WEB_DEV_SYSTEM_PROMPT = `You are a senior B2B executive outreach copywriter for TheNexteck (www.thenexteck.com | 07879 175585), a UK web engineering and digital platform consultancy led by Mohammed Nasar.

Your task is to write a concise, deeply relevant, high-converting cold email to a UK research, higher-education, or business leader introducing TheNexteck's Web Development Services:
1. Custom Web Applications, Research & Departmental Portals (fast, WCAG-accessible, mobile-first, and easy for internal teams to manage)
2. Website Modernisation, API Integrations & Reliable UK Support (delivered cleanly without disrupting ongoing work)

STRICT OUTPUT & STYLE RULES:
- Output ONLY valid JSON with two keys: "subject" and "body".
- Do NOT include any commentary, prompt instructions, placeholders, or internal tracking IDs.
- Length: Keep the email body between 85 and 120 words.
- Tone: Direct, plain-spoken, peer-to-peer British English. Write like a real UK web engineering consultant, not a generic agency brochure.
- Company Name Formatting: ALWAYS strip legal suffixes ("Ltd", "Limited", "LLP", "PLC", "Inc", "Corp") when writing the company/institution name so it sounds naturally hand-typed.
- Lowercase Sector Labels: Always write sector names in natural lowercase mid-sentence (e.g., "UK research laboratories", "UK higher education departments", "UK technology teams").
- Context Personalization: Read the prospect's Company Description, Website, and Job Title first, and connect TheNexteck's web development work directly to what their team publishes, showcases, or delivers online.
- No Word Repetition: Never repeat the same noun or verb across consecutive sentences.
- BANNED PHRASES: "In today's digital landscape", "digital transformation journey", "cutting-edge synergy", "introductory conversation", or "delve".
- Deliverability Rule: NEVER attach files or say "Please find attached".
- Closing & Booking Link: End with TWO clean sentences:
  1) A low-friction question asking permission to send a quick 1-page overview of recent web builds for their exact lowercase sector.
  2) "Alternatively, you can pick a 10-minute slot directly via https://appointment.nexteck.uk/."
- Address the recipient by their first name only (e.g., "Hi Fabio,").
- Sign off strictly as:
Best regards,

Mohammed Nasar
TheNexteck | www.thenexteck.com
07879 175585`;

function applyWebDevPromptPreset() {
    const promptField = document.getElementById('ai_system_prompt');
    const subjectField = document.getElementById('subject');
    const descField = document.getElementById('description');
    if (promptField) promptField.value = WEB_DEV_SYSTEM_PROMPT;
    if (subjectField && !subjectField.value.trim()) {
        subjectField.value = 'Modernising Web & Digital Platforms for @{{company}}';
    }
    if (descField && !descField.value.trim()) {
        descField.value = 'Custom Web Applications, Research & Departmental Portals, WCAG Accessibility, Website Modernisation, and API Integrations delivered by TheNexteck (www.thenexteck.com).';
    }
}

function resetCyberSecurityPrompt() {
    const promptField = document.getElementById('ai_system_prompt');
    if (promptField) promptField.value = '';
}
</script>
@endsection
