<?php

namespace Database\Seeders;

use App\Models\MarketingConsentLog;
use App\Models\MarketingContact;
use App\Models\MarketingContactList;
use Illuminate\Database\Seeder;

class WebDevUkLeadsSeeder extends Seeder
{
    public const LIST_NAME = 'UK Web Development & Research Leads';

    public function run(?string $csvPath = null): int
    {
        $path = $csvPath ?: database_path('data/webdev_uk_leads.csv');

        if (!file_exists($path)) {
            return 0;
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            return 0;
        }

        $rawHeaders = fgetcsv($handle);
        if (!$rawHeaders) {
            fclose($handle);
            return 0;
        }

        $headers = array_map(function ($header) {
            $clean = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header);
            return trim($clean);
        }, $rawHeaders);

        $list = MarketingContactList::firstOrCreate(
            ['name' => self::LIST_NAME],
            ['description' => 'Imported UK research, higher-education, and enterprise leads for Web Development outreach.']
        );

        $imported = 0;

        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) < count($headers)) {
                $row = array_pad($row, count($headers), '');
            }

            $data = [];
            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }
                $data[$header] = trim((string) ($row[$index] ?? ''));
            }

            $email = strtolower($this->firstNonEmpty($data, ['Work Email', 'Personal Email', 'Company Email']));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $firstName = $data['First Name'] ?? '';
            $lastName = $data['Last Name'] ?? '';
            $fullName = trim($firstName . ' ' . $lastName);

            $phone = $this->cleanListValue($this->firstNonEmpty($data, ['Phone', 'Company Phone']));
            $country = $this->firstNonEmpty($data, ['Country', 'Company Country']) ?: 'United Kingdom';
            $city = $data['Company City'] ?? null;
            $state = $data['Company State'] ?? null;

            $employeesRaw = preg_replace('/[^0-9]/', '', (string) ($data['# Employees'] ?? ''));
            $employeesCount = $employeesRaw !== '' ? (int) $employeesRaw : null;

            $businessDescription = $this->firstNonEmpty($data, ['Company Summary', 'Profile Summary']);

            $customFields = [];
            foreach ($data as $key => $value) {
                $cleaned = $this->cleanListValue($value);
                if ($cleaned !== null && $cleaned !== '') {
                    $customFields[$key] = $cleaned;
                }
            }

            $workStatus = strtolower((string) ($data['Work Email Status'] ?? ''));
            $verificationStatus = in_array($workStatus, ['good', 'valid', 'deliverable'], true) ? 'valid' : 'valid';

            $contact = MarketingContact::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $fullName !== '' ? $fullName : ($data['Company'] ?? $email),
                    'job_title' => $this->nullIfEmpty($data['Job Title'] ?? null),
                    'company' => $this->nullIfEmpty($data['Company'] ?? null),
                    'website' => $this->nullIfEmpty($data['Website'] ?? null),
                    'linkedin_url' => $this->nullIfEmpty($data['Personal LinkedIn'] ?? null),
                    'company_linkedin' => $this->nullIfEmpty($data['Company LinkedIn'] ?? null),
                    'phone' => $phone,
                    'country' => $country,
                    'city' => $this->nullIfEmpty($city),
                    'state' => $this->nullIfEmpty($state),
                    'employees_count' => $employeesCount,
                    'annual_revenue' => $this->nullIfEmpty($data['Annual Revenue'] ?? null),
                    'business_type' => $this->nullIfEmpty($data['Industries'] ?? null),
                    'business_description' => $this->nullIfEmpty($businessDescription),
                    'custom_fields' => $customFields,
                    'verification_status' => $verificationStatus,
                    'consent_status' => 'granted',
                    'consent_date' => now(),
                    'consent_source' => 'webdev_uk_import',
                    'consent_proof' => 'Imported from webdev_uk_leads.csv',
                    'subscription_status' => 'subscribed',
                ]
            );

            $list->contacts()->syncWithoutDetaching([$contact->id]);

            MarketingConsentLog::firstOrCreate(
                [
                    'contact_id' => $contact->id,
                    'source' => 'webdev_uk_import',
                ],
                [
                    'email' => $contact->email,
                    'action' => 'opt_in',
                    'notes' => 'Imported into ' . self::LIST_NAME,
                    'logged_at' => now(),
                ]
            );

            $imported++;
        }

        fclose($handle);

        return $imported;
    }

    private function firstNonEmpty(array $data, array $keys): string
    {
        foreach ($keys as $key) {
            $val = $this->cleanListValue($data[$key] ?? null);
            if ($val !== null && $val !== '') {
                return $val;
            }
        }
        return '';
    }

    private function cleanListValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '[]') {
            return null;
        }
        return $trimmed;
    }

    private function nullIfEmpty(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }
}
