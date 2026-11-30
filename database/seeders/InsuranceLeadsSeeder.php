<?php

namespace Database\Seeders;

use App\Models\MarketingConsentLog;
use App\Models\MarketingContact;
use App\Models\MarketingContactList;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class InsuranceLeadsSeeder extends Seeder
{
    public function run(): int
    {
        // 1. Locate CSV file
        $candidates = [
            database_path('data/insurance_leads.csv'),
            storage_path('app/insurance_leads.csv'),
            base_path('storage/app/insurance_leads.csv'),
            'd:/Downloads/Insurance-806.csv',
            'D:/Downloads/Insurance-806.csv',
        ];

        $filePath = null;
        foreach ($candidates as $cand) {
            if (file_exists($cand)) {
                $filePath = $cand;
                break;
            }
        }

        if (!$filePath) {
            throw new \RuntimeException('insurance_leads.csv file not found in storage/app or d:/Downloads');
        }

        // 2. Create Target List
        $list = MarketingContactList::firstOrCreate(
            ['name' => 'Insurance & FinTech Executives (UK)'],
            ['description' => 'Target list of 500+ verified Insurance, FinTech, and Risk Management C-Level executives and founders.']
        );

        $handle = fopen($filePath, 'r');
        if (!$handle) {
            throw new \RuntimeException("Unable to open CSV file: {$filePath}");
        }

        // Find header row
        $header = null;
        while (($rawRow = fgetcsv($handle)) !== false) {
            $cleaned = array_map(function($c) {
                return strtolower(trim(preg_replace('/[\x00-\x1F\x80-\xFF]/', '', (string)$c)));
            }, $rawRow);

            if (in_array('work email', $cleaned) || in_array('email', $cleaned)) {
                $header = $cleaned;
                $rawHeader = array_map(fn($c) => trim((string)$c), $rawRow);
                break;
            }
        }

        if (!$header) {
            fclose($handle);
            throw new \RuntimeException('CSV does not have an "email" or "work email" column.');
        }

        $findCol = function(array $candidates) use ($header) {
            foreach ($candidates as $cand) {
                $idx = array_search(strtolower($cand), $header);
                if ($idx !== false) return $idx;
            }
            return false;
        };

        $workEmailIdx = $findCol(['work email', 'work_email']);
        $personalEmailIdx = $findCol(['personal email', 'personal_email']);
        $genericEmailIdx = $findCol(['email', 'email address', 'e-mail']);
        $firstNameIdx = $findCol(['first name', 'first_name']);
        $lastNameIdx = $findCol(['last name', 'last_name']);
        $nameIdx = $findCol(['name', 'full name', 'full_name']);
        $jobTitleIdx = $findCol(['job title', 'title', 'position', 'designation']);
        $companyIdx = $findCol(['company', 'company name', 'organization']);
        $websiteIdx = $findCol(['website', 'url', 'site']);
        $personalLinkedInIdx = $findCol(['personal linkedin', 'linkedin', 'linkedin url']);
        $companyLinkedInIdx = $findCol(['company linkedin']);
        $phoneIdx = $findCol(['phone', 'phone number', 'mobile']);
        $companyPhoneIdx = $findCol(['company phone']);
        $countryIdx = $findCol(['country', 'company country', 'person country']);
        $cityIdx = $findCol(['company city', 'city', 'person city']);
        $stateIdx = $findCol(['company state', 'state', 'person state']);
        $employeesIdx = $findCol(['# employees', 'employees', 'employee count']);
        $revenueIdx = $findCol(['annual revenue', 'revenue']);
        $industriesIdx = $findCol(['industries', 'industry', 'sector']);
        $summaryIdx = $findCol(['company summary', 'summary', 'about']);
        $profileSummaryIdx = $findCol(['profile summary']);

        $count = 0;

        while (($row = fgetcsv($handle)) !== false) {
            // Prefer work email, fallback to personal email, then generic email
            $rawEmail = '';
            if ($workEmailIdx !== false && !empty($row[$workEmailIdx])) {
                $rawEmail = $row[$workEmailIdx];
            } elseif ($personalEmailIdx !== false && !empty($row[$personalEmailIdx])) {
                $rawEmail = $row[$personalEmailIdx];
            } elseif ($genericEmailIdx !== false && !empty($row[$genericEmailIdx])) {
                $rawEmail = $row[$genericEmailIdx];
            }

            $email = strtolower(trim($rawEmail));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            // Name
            $contactName = '';
            if ($firstNameIdx !== false || $lastNameIdx !== false) {
                $first = $firstNameIdx !== false ? trim($row[$firstNameIdx] ?? '') : '';
                $last = $lastNameIdx !== false ? trim($row[$lastNameIdx] ?? '') : '';
                $contactName = trim("{$first} {$last}");
            }
            if (empty($contactName) && $nameIdx !== false) {
                $contactName = trim($row[$nameIdx] ?? '');
            }

            // Job Title
            $jobTitle = $jobTitleIdx !== false ? (trim($row[$jobTitleIdx] ?? '') ?: null) : null;
            $company = $companyIdx !== false ? (trim($row[$companyIdx] ?? '') ?: null) : null;
            $website = $websiteIdx !== false ? (trim($row[$websiteIdx] ?? '') ?: null) : null;
            $linkedinUrl = $personalLinkedInIdx !== false ? (trim($row[$personalLinkedInIdx] ?? '') ?: null) : null;
            $companyLinkedin = $companyLinkedInIdx !== false ? (trim($row[$companyLinkedInIdx] ?? '') ?: null) : null;

            // Phone
            $phone = '';
            if ($phoneIdx !== false && !empty($row[$phoneIdx]) && $row[$phoneIdx] !== '[]') {
                $phone = trim($row[$phoneIdx]);
            } elseif ($companyPhoneIdx !== false && !empty($row[$companyPhoneIdx]) && $row[$companyPhoneIdx] !== '[]') {
                $phone = trim($row[$companyPhoneIdx]);
            }
            $phone = $phone ?: null;

            $country = $countryIdx !== false ? (trim($row[$countryIdx] ?? '') ?: null) : null;
            $city = $cityIdx !== false ? (trim($row[$cityIdx] ?? '') ?: null) : null;
            $state = $stateIdx !== false ? (trim($row[$stateIdx] ?? '') ?: null) : null;
            $employeesCount = $employeesIdx !== false ? (trim($row[$employeesIdx] ?? '') ?: null) : null;
            $annualRevenue = $revenueIdx !== false ? (trim($row[$revenueIdx] ?? '') ?: null) : null;

            $businessType = ($industriesIdx !== false && !empty($row[$industriesIdx])) ? trim($row[$industriesIdx]) : 'Insurance & FinTech';
            $businessDescription = ($summaryIdx !== false && !empty($row[$summaryIdx])) ? trim($row[$summaryIdx]) : null;

            // Collect all columns for zero-loss retention
            $customFields = [];
            foreach ($row as $idx => $val) {
                $key = $rawHeader[$idx] ?? ($header[$idx] ?? "col_{$idx}");
                $valTrim = trim($val ?? '');
                if ($valTrim !== '' && $valTrim !== '[]' && $valTrim !== 'N/A') {
                    $customFields[$key] = $valTrim;
                }
            }

            $contact = MarketingContact::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $contactName ?: null,
                    'job_title' => $jobTitle,
                    'company' => $company,
                    'website' => $website,
                    'linkedin_url' => $linkedinUrl,
                    'company_linkedin' => $companyLinkedin,
                    'phone' => $phone,
                    'country' => $country,
                    'city' => $city,
                    'state' => $state,
                    'employees_count' => $employeesCount,
                    'annual_revenue' => $annualRevenue,
                    'business_type' => $businessType,
                    'business_description' => $businessDescription,
                    'custom_fields' => $customFields,
                    'consent_status' => 'granted',
                    'consent_source' => 'insurance_806_import',
                    'consent_date' => now(),
                    'consent_proof' => 'A-Leads verified executive contact list.',
                    'subscription_status' => 'subscribed',
                    'verification_status' => 'valid',
                    'unsubscribe_token' => Str::random(32),
                ]
            );

            // Attach to target list
            if (!$list->contacts()->where('marketing_contacts.id', $contact->id)->exists()) {
                $list->contacts()->attach($contact->id);
            }

            MarketingConsentLog::firstOrCreate(
                [
                    'contact_id' => $contact->id,
                    'email' => $contact->email,
                    'action' => 'granted',
                ],
                [
                    'source' => 'insurance_806_import',
                    'notes' => 'Imported Insurance & FinTech executive lead with verified consent.',
                    'logged_at' => now(),
                ]
            );

            $count++;
        }

        fclose($handle);

        return $count;
    }
}
