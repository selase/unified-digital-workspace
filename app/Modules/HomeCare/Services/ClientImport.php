<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\Beneficiaries\Models\BenBeneficiary;
use App\Modules\HomeCare\Models\HcClient;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Reads a spreadsheet of existing clients, checks every row, and creates the good ones. Nothing is created until the
 * checked rows are confirmed. Consent is never set by an import: it has to be recorded for each person.
 */
final class ClientImport
{
    public const MAX_ROWS = 500;

    public const TEMPLATE_HEADER = [
        'full_name', 'date_of_birth', 'gender', 'phone', 'address_line1', 'address_line2', 'area', 'city', 'directions', 'language', 'care_needs', 'hazards', 'status',
        'contact_name', 'contact_relationship', 'contact_phone', 'contact_email', 'contact_is_emergency', 'contact_may_receive_updates',
    ];

    private const ALIASES = [
        'name' => 'full_name', 'client' => 'full_name', 'client_name' => 'full_name', 'dob' => 'date_of_birth', 'birth_date' => 'date_of_birth', 'telephone' => 'phone', 'mobile' => 'phone',
        'address' => 'address_line1', 'address_1' => 'address_line1', 'address_2' => 'address_line2', 'town' => 'city', 'neighbourhood' => 'area', 'needs' => 'care_needs',
        'emergency_contact' => 'contact_name', 'emergency_contact_name' => 'contact_name', 'emergency_contact_phone' => 'contact_phone',
    ];

    public function __construct(private readonly ClientService $clients) {}

    /** @return list<string> */
    public static function template(): array
    {
        return [implode(',', self::TEMPLATE_HEADER), 'Esi Boateng,1942-03-02,female,0244000000,12 Palm Road,,Osu,Accra,Blue gate on the left,Twi,Help with washing and meals,pets;stairs,active,Akua Boateng,Daughter,0244111222,akua@example.com,yes,yes'];
    }

    /**
     * @return array{rows: list<array{line: int, data: array<string, string>, errors: list<string>, duplicate: string|null}>, problem: string|null}
     */
    public function parse(string $csv, string $tenantId, bool $mayImportAccessCodes): array
    {
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);

        $header = fgetcsv($handle, 0, ',', '"', '');
        if ($header === false || $header === [null]) {
            return ['rows' => [], 'problem' => 'The file is empty.'];
        }
        $columns = array_map(fn (?string $name): string => $this->column((string) $name), $header);
        if (! in_array('full_name', $columns, true)) {
            return ['rows' => [], 'problem' => 'The first row must be column names and include "full_name".'];
        }

        $existing = BenBeneficiary::query()->where('tenant_id', $tenantId)->whereNull('anonymised_at')->get(['full_name', 'date_of_birth', 'phone']);
        $seen = [];
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($cell): bool => mb_trim((string) $cell) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                return ['rows' => [], 'problem' => 'Import at most '.self::MAX_ROWS.' clients at a time. Split the file and import it in parts.'];
            }

            $data = [];
            foreach ($columns as $index => $name) {
                if ($name !== '' && ! array_key_exists($name, $data)) {
                    $data[$name] = mb_trim((string) ($cells[$index] ?? ''));
                }
            }
            if (! $mayImportAccessCodes) {
                unset($data['access_instructions']);
            }

            [$data, $errors] = $this->check($data);
            $duplicate = $errors === [] ? $this->duplicate($data, $existing, $seen) : null;
            $seen[] = $data;
            $rows[] = ['line' => $line, 'data' => $data, 'errors' => $errors, 'duplicate' => $duplicate];
        }
        fclose($handle);

        return ['rows' => $rows, 'problem' => $rows === [] ? 'The file has column names but no clients.' : null];
    }

    /**
     * Creates every row that has no errors and is not a duplicate.
     *
     * @param  list<array{line: int, data: array<string, string>, errors: list<string>, duplicate: string|null}>  $rows
     * @return array{created: int, skipped: int, failed: list<string>}
     */
    public function commit(string $tenantId, array $rows, ?string $actor): array
    {
        $created = 0;
        $skipped = 0;
        $failed = [];

        foreach ($rows as $row) {
            if ($row['errors'] !== [] || $row['duplicate'] !== null) {
                $skipped++;

                continue;
            }

            try {
                $d = $row['data'];
                $client = $this->clients->create(
                    $tenantId, $d['full_name'],
                    ['date_of_birth' => $d['date_of_birth'] ?? null ?: null, 'gender' => $d['gender'] ?? null ?: null, 'phone' => $d['phone'] ?? null ?: null],
                    [
                        'address_line1' => $d['address_line1'] ?? null ?: null, 'address_line2' => $d['address_line2'] ?? null ?: null, 'area' => $d['area'] ?? null ?: null, 'city' => $d['city'] ?? null ?: null,
                        'directions' => $d['directions'] ?? null ?: null, 'access_instructions' => $d['access_instructions'] ?? null ?: null, 'language' => $d['language'] ?? null ?: null,
                        'care_needs' => $d['care_needs'] ?? null ?: null, 'hazards' => $this->hazards($d['hazards'] ?? ''),
                    ],
                    $actor,
                );
                if (($d['status'] ?? '') !== '' && $d['status'] !== 'enquiry') {
                    $client->update(['status' => $d['status']]);
                }
                if (($d['contact_name'] ?? '') !== '') {
                    $this->clients->addContact($client, [
                        'name' => $d['contact_name'], 'relationship' => $d['contact_relationship'] ?? null ?: null, 'phone' => $d['contact_phone'] ?? null ?: null, 'email' => $d['contact_email'] ?? null ?: null,
                        'is_emergency' => $this->yes($d['contact_is_emergency'] ?? ''), 'may_receive_updates' => $this->yes($d['contact_may_receive_updates'] ?? ''),
                    ]);
                }
                $created++;
            } catch (Throwable $error) {
                report($error);
                $failed[] = 'Line '.$row['line'].': '.$d['full_name'].' could not be created.';
            }
        }

        return ['created' => $created, 'skipped' => $skipped, 'failed' => $failed];
    }

    private function column(string $name): string
    {
        $key = mb_strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', mb_trim($name)));
        $key = mb_trim($key, '_');

        return self::ALIASES[$key] ?? $key;
    }

    /**
     * @param  array<string, string>  $data
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function check(array $data): array
    {
        $errors = [];
        if (($data['full_name'] ?? '') === '') {
            $errors[] = 'The name is missing.';
        } elseif (mb_strlen($data['full_name']) > 255) {
            $errors[] = 'The name is too long.';
        }

        if (($data['date_of_birth'] ?? '') !== '') {
            try {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $data['date_of_birth']);
                if ($date === false || $date->format('Y-m-d') !== $data['date_of_birth']) {
                    throw new InvalidArgumentException('format');
                }
                if ($date->isFuture()) {
                    $errors[] = 'The date of birth is in the future.';
                }
            } catch (Throwable) {
                $errors[] = 'The date of birth must look like 1942-03-02 (year-month-day).';
            }
        }

        $status = mb_strtolower($data['status'] ?? '');
        if ($status !== '' && ! array_key_exists($status, HcClient::STATUSES)) {
            $errors[] = 'The status must be one of: '.implode(', ', array_keys(HcClient::STATUSES)).'.';
        }
        $data['status'] = $status;

        foreach (['phone' => 64, 'gender' => 16, 'language' => 64, 'area' => 255, 'city' => 255, 'address_line1' => 255, 'address_line2' => 255, 'directions' => 2000, 'care_needs' => 4000, 'access_instructions' => 2000] as $field => $max) {
            if (mb_strlen($data[$field] ?? '') > $max) {
                $errors[] = 'The '.str_replace('_', ' ', $field).' is too long.';
            }
        }

        $unknown = $this->unknownHazards($data['hazards'] ?? '');
        if ($unknown !== []) {
            $errors[] = 'Unknown hazard: '.implode(', ', $unknown).'. Use: '.implode(', ', array_keys(HcClient::HAZARDS)).'.';
        }

        if (($data['contact_name'] ?? '') === '' && collect(['contact_phone', 'contact_email', 'contact_relationship'])->contains(fn (string $field): bool => ($data[$field] ?? '') !== '')) {
            $errors[] = 'Contact details were given without a contact name.';
        }
        if (($data['contact_email'] ?? '') !== '' && filter_var($data['contact_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'The contact email is not valid.';
        }

        return [$data, $errors];
    }

    /**
     * @param  array<string, string>  $data
     * @param  iterable<BenBeneficiary>  $existing
     * @param  list<array<string, string>>  $seen
     */
    private function duplicate(array $data, iterable $existing, array $seen): ?string
    {
        $name = mb_strtolower($data['full_name']);
        $dob = $data['date_of_birth'] ?? '';
        $phone = preg_replace('/\D+/', '', $data['phone'] ?? '');

        foreach ($existing as $person) {
            if (mb_strtolower((string) $person->full_name) !== $name) {
                continue;
            }
            if ($dob !== '' && $person->date_of_birth?->toDateString() === $dob) {
                return 'Already registered (same name and date of birth).';
            }
            if ($phone !== '' && preg_replace('/\D+/', '', (string) $person->phone) === $phone) {
                return 'Already registered (same name and phone).';
            }
        }
        foreach ($seen as $earlier) {
            if (mb_strtolower($earlier['full_name']) === $name && (($dob !== '' && ($earlier['date_of_birth'] ?? '') === $dob) || ($phone !== '' && preg_replace('/\D+/', '', $earlier['phone'] ?? '') === $phone))) {
                return 'Appears twice in this file.';
            }
        }

        return null;
    }

    /** @return list<string> */
    private function hazards(string $value): array
    {
        return collect(preg_split('/[;|,]/', $value) ?: [])->map(fn (string $item): string => $this->hazardKey($item))->filter()->unique()->values()->all();
    }

    /** @return list<string> */
    private function unknownHazards(string $value): array
    {
        return collect(preg_split('/[;|,]/', $value) ?: [])->map(fn (string $item): string => mb_trim($item))->filter()->reject(fn (string $item): bool => $this->hazardKey($item) !== '')->values()->all();
    }

    private function hazardKey(string $item): string
    {
        $item = mb_strtolower(mb_trim($item));
        foreach (HcClient::HAZARDS as $key => $label) {
            if ($item === $key || $item === mb_strtolower($label)) {
                return $key;
            }
        }

        return '';
    }

    private function yes(string $value): bool
    {
        return in_array(mb_strtolower(mb_trim($value)), ['yes', 'y', 'true', '1'], true);
    }
}
