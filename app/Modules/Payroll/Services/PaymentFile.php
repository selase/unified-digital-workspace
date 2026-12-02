<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\RunLine;

/**
 * The files payroll hands outside: a payment list for the bank or mobile money, and a register of every line.
 * Cells that a spreadsheet would run as a formula are neutralised, because names come from user input.
 */
final class PaymentFile
{
    /**
     * Staff owed money by transfer, and those who cannot be paid yet because details are missing.
     *
     * @return array{rows: list<list<string>>, missing: list<string>, total: int}
     */
    public function payments(PayrollRun $run): array
    {
        $profiles = PayProfile::query()->where('tenant_id', $run->tenant_id)->where('pay_group_id', $run->pay_group_id)->get()->keyBy('employee_id');
        $rows = [];
        $missing = [];
        $total = 0;

        foreach (RunLine::query()->where('run_id', $run->id)->where('net', '>', 0)->orderBy('employee_name')->get() as $line) {
            $profile = $profiles->get($line->employee_id);
            if ($profile === null || $profile->payment_method === 'cash') {
                continue;
            }
            if (! $profile->hasPaymentDetails()) {
                $missing[] = $line->employee_name;

                continue;
            }
            $total += $line->net;
            $rows[] = [
                $line->employee_name, (string) $line->employee_staff_id, $profile->payment_method === 'momo' ? 'Mobile money' : 'Bank transfer',
                (string) $profile->bank_name, (string) ($profile->account_name ?: $line->employee_name), (string) $profile->account_number,
                number_format($line->net / 100, 2, '.', ''), $run->currency, 'Payroll '.$run->period_start->format('M Y').' '.$line->employee_name,
            ];
        }

        return ['rows' => $rows, 'missing' => $missing, 'total' => $total];
    }

    /** @return list<string> */
    public function paymentHeader(): array
    {
        return ['Employee', 'Staff ID', 'Method', 'Bank or network', 'Account name', 'Account or mobile number', 'Amount', 'Currency', 'Reference'];
    }

    /** @return list<list<string>> */
    public function register(PayrollRun $run): array
    {
        $rows = [];
        foreach (RunLine::query()->where('run_id', $run->id)->with('items')->orderBy('employee_name')->get() as $line) {
            $rows[] = [
                $line->employee_name, (string) $line->employee_staff_id,
                number_format($line->gross / 100, 2, '.', ''), number_format($line->deductions / 100, 2, '.', ''),
                number_format($line->net / 100, 2, '.', ''), number_format($line->employer / 100, 2, '.', ''), $run->currency,
            ];
        }

        return $rows;
    }

    /**
     * What an outside payroll provider needs: who, which period, hours worked and each earning, with gross pay. Tax and
     * deductions are left to the provider. Earnings become a column each, named by their pay item.
     *
     * @return array{header: list<string>, rows: list<list<string>>}
     */
    public function provider(PayrollRun $run): array
    {
        $run->loadMissing('group');
        $lines = RunLine::query()->where('run_id', $run->id)->with('items')->orderBy('employee_name')->get();
        $earnings = $lines->flatMap(fn (RunLine $line) => $line->items->where('kind', 'earning'))->unique('code')->sortBy('code')->mapWithKeys(fn ($item): array => [$item->code => $item->code])->all();
        $names = $lines->flatMap(fn (RunLine $line) => $line->items->where('kind', 'earning'))->unique('code')->pluck('name', 'code');
        $label = fn (string $code): string => preg_replace('/\s*\(.*\)$/', '', (string) $names[$code]).' ('.$code.')';

        $header = ['Staff ID', 'Employee', 'Pay group', 'Period start', 'Period end', 'Pay date', 'Regular hours', 'Overtime hours', ...array_map($label, array_keys($earnings)), 'Gross pay', 'Currency'];
        $rows = [];
        foreach ($lines as $line) {
            $earned = $line->items->where('kind', 'earning');
            $hours = fn (string $code): string => number_format((int) $earned->where('code', $code)->sum('minutes') / 60, 2, '.', '');
            $rows[] = [
                (string) $line->employee_staff_id, $line->employee_name, $run->group->name, $run->period_start->toDateString(), $run->period_end->toDateString(), $run->pay_date->toDateString(),
                $hours('HRS'), $hours('OT'),
                ...array_map(fn (string $code): string => number_format((int) $earned->where('code', $code)->sum('amount') / 100, 2, '.', ''), array_keys($earnings)),
                number_format($line->gross / 100, 2, '.', ''), $run->currency,
            ];
        }

        return ['header' => $header, 'rows' => $rows];
    }

    /** @return list<string> */
    public function registerHeader(): array
    {
        return ['Employee', 'Staff ID', 'Gross pay', 'Deductions', 'Net pay', 'Employer cost', 'Currency'];
    }

    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    public function csv(array $header, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        foreach ([$header, ...$rows] as $row) {
            fputcsv($handle, array_map($this->safe(...), $row), ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function safe(string $cell): string
    {
        return $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($cell) ? "'".$cell : $cell;
    }
}
