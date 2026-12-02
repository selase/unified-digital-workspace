<?php

declare(strict_types=1);

use App\Modules\Beneficiaries\Models\BenAccessLog;
use App\Modules\Beneficiaries\Models\BenBeneficiary;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcContact;
use App\Modules\HomeCare\Services\ClientImport;
use Illuminate\Http\UploadedFile;

require_once __DIR__.'/HomeCareTestHelpers.php';

function importFile(string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent('clients.csv', $content);
}

function importCsv(array $rows, array $header = ['full_name', 'date_of_birth', 'phone', 'area', 'hazards', 'status', 'contact_name', 'contact_phone', 'contact_may_receive_updates']): string
{
    return implode("\n", [implode(',', $header), ...array_map(fn (array $row): string => implode(',', array_map(fn ($cell): string => str_contains((string) $cell, ',') ? '"'.$cell.'"' : (string) $cell, $row)), $rows)])."\n";
}

describe('Reading the file', function (): void {
    test('column names are forgiving, bad rows are explained, and nothing is created while checking', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $csv = importCsv([
            ['Esi Boateng', '1942-03-02', '0244000000', 'Osu', 'pets;Stairs or steps', 'active', 'Akua Boateng', '0244111222', 'yes'],
            ['', '1950-01-01', '', '', '', '', '', '', ''],
            ['Kofi Mensah', '02/03/1950', '', '', '', '', '', '', ''],
            ['Ama Serwaa', '', '', '', 'dragons', 'dormant', '', '', ''],
            ['Yaw Darko', '', '', '', '', '', '', '0244555666', ''],
        ], ['Client Name', 'DOB', 'Telephone', 'Neighbourhood', 'Hazards', 'Status', 'Emergency Contact', 'Contact Phone', 'Contact May Receive Updates']);

        $page = $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile($csv)])->assertOk();

        $page->assertSee('1 of 5 row(s) are ready to import')->assertSee('The name is missing.')->assertSee('year-month-day')->assertSee('Unknown hazard: dragons')->assertSee('The status must be one of')
            ->assertSee('Contact details were given without a contact name.');
        expect(HcClient::query()->count())->toBe(0);
    });

    test('a file with no name column, an empty file and an oversized file are refused with a reason', function (): void {
        [$user] = createHomeCareContext();

        $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile("phone,area\n0244,Osu\n")])->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'full_name'));
        $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile('')])->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile("full_name\n")])->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'no clients'));

        $many = importCsv(array_map(fn (int $i): array => ['Person '.$i, '', '', '', '', '', '', '', ''], range(1, ClientImport::MAX_ROWS + 1)));
        $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile($many)])->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'at most'));
    });

    test('people already registered, and repeats inside the file, are flagged as duplicates', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $existing = homeCareClient($tenant, 'Esi Boateng');
        $existing->beneficiary->forceFill(['date_of_birth' => '1942-03-02'])->save();
        $csv = importCsv([
            ['esi boateng', '1942-03-02', '', '', '', '', '', '', ''],
            ['Kofi Mensah', '1950-05-05', '', '', '', '', '', '', ''],
            ['Kofi Mensah', '1950-05-05', '', '', '', '', '', '', ''],
            ['Kofi Mensah', '1961-01-01', '', '', '', '', '', '', ''],
        ]);

        $page = $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile($csv)])->assertOk();

        $page->assertSee('2 of 4 row(s) are ready to import')->assertSee('Already registered (same name and date of birth).')->assertSee('Appears twice in this file.');
    });

    test('door codes are read only for people who may see them', function (): void {
        [$user] = createHomeCareContext(['homecare.manage']);
        $csv = importCsv([['Esi Boateng', 'Gate code 1234']], ['full_name', 'access_instructions']);

        $token = $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile($csv)])->viewData('token');
        $this->actingAs($user)->post(route('home-care.clients.import.commit'), ['token' => $token]);

        expect(HcClient::query()->firstOrFail()->access_instructions)->toBeNull();

        [$sensitive] = createHomeCareContext(['homecare.manage', 'homecare.sensitive']);
        $token = $this->actingAs($sensitive)->post(route('home-care.clients.import.preview'), ['file' => importFile(importCsv([['Kofi Mensah', 'Gate code 5678']], ['full_name', 'access_instructions']))])->viewData('token');
        $this->actingAs($sensitive)->post(route('home-care.clients.import.commit'), ['token' => $token]);
        expect(HcClient::query()->where('area', null)->get()->contains(fn (HcClient $client): bool => $client->access_instructions === 'Gate code 5678'))->toBeTrue();
    });
});

describe('Importing', function (): void {
    test('confirming creates the good rows with their contacts, hazards and status, and never records consent', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $csv = importCsv([
            ['Esi Boateng', '1942-03-02', '0244000000', 'Osu', 'pets;stairs', 'active', 'Akua Boateng', '0244111222', 'yes'],
            ['Kofi Mensah', '', '', 'Tema', '', '', '', '', ''],
            ['', '', '', '', '', '', '', '', ''],
            ['Bad Date', 'soon', '', '', '', '', '', '', ''],
        ]);
        $token = $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile($csv)])->viewData('token');

        $this->actingAs($user)->post(route('home-care.clients.import.commit'), ['token' => $token])->assertRedirect(route('home-care.clients.import'));

        $esi = HcClient::query()->whereHas('beneficiary', fn ($query) => $query->where('full_name', 'Esi Boateng'))->firstOrFail();
        expect(HcClient::query()->count())->toBe(2)->and($esi->status)->toBe('active')->and($esi->hazards)->toBe(['pets', 'stairs'])->and($esi->area)->toBe('Osu')
            ->and($esi->beneficiary->date_of_birth->toDateString())->toBe('1942-03-02')->and($esi->beneficiary->consent_given)->toBeFalse()
            ->and(HcContact::query()->where('client_id', $esi->id)->first()->may_receive_updates)->toBeTrue()
            ->and(HcClient::query()->whereHas('beneficiary', fn ($query) => $query->where('full_name', 'Kofi Mensah'))->value('status'))->toBe('enquiry')
            ->and(BenAccessLog::query()->where('action', 'registered')->count())->toBe(2);
        $this->actingAs($user)->get(route('home-care.clients.import'))->assertSee('2 client(s) added. 1 row(s) skipped');
    });

    test('a check can be confirmed once, only by the person who made it', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $token = $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile(importCsv([['Esi Boateng', '', '', '', '', '', '', '', '']]))])->viewData('token');

        $this->actingAs($user)->post(route('home-care.clients.import.commit'), ['token' => 'not-a-real-token'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.clients.import.commit'), ['token' => $token])->assertSessionHas('import_result');
        $this->actingAs($user)->post(route('home-care.clients.import.commit'), ['token' => $token])->assertSessionHas('error');
        expect(HcClient::query()->count())->toBe(1)->and(BenBeneficiary::query()->count())->toBe(1);
    });

    test('importing needs the manage permission and the template is a usable file', function (): void {
        [$user] = createHomeCareContext(['homecare.manage']);

        $template = $this->actingAs($user)->get(route('home-care.clients.import.template'))->assertOk();
        expect($template->headers->get('Content-Type'))->toContain('text/csv');
        $token = $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile($template->getContent())])->assertSee('1 of 1 row(s) are ready to import')->viewData('token');
        expect($token)->not->toBeNull();

        $user->revokePermissionTo('homecare.manage');
        foreach ([route('home-care.clients.import'), route('home-care.clients.import.template')] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
        $this->actingAs($user)->post(route('home-care.clients.import.preview'), ['file' => importFile('full_name')])->assertForbidden();
        $this->actingAs($user)->post(route('home-care.clients.import.commit'), ['token' => $token])->assertForbidden();
    });
});
