<?php

namespace Tests\Support\Imports;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Made-up spreadsheets from two made-up clinics that keep their records very differently,
 * for testing the import end to end (M14-10). Every name, phone and amount is invented.
 * While writing the files, each generator works out what a correct import must produce
 * (the "manifest"), so a test can compare the app's result with it.
 *
 *  - Smile Care keeps one Excel workbook: a title above the patient list, mobiles that
 *    Excel turned into numbers, real date cells, a daily register with the fee and a lab
 *    bill side by side, "NO PATIENT" lines on quiet days, repeated patients, a few bad rows.
 *  - Bright Dental keeps semicolon CSV files with Bangla headings, month/day/year dates,
 *    Bangla digits, no patient IDs (patients are told apart by mobile + name), families
 *    sharing a phone, and exact repeated lines.
 */
final class DemoClinics
{
    private const FEES = ['300', '500', '800', '1200', '1500', '3000', '8000'];

    /**
     * @return array{
     *   file: string,
     *   sheets: array<string, int>,
     *   doctors: array{created: int, skipped: int},
     *   procedures: array{created: int},
     *   patients: array{rows: int, created: int, skipped: int, failed: int},
     *   dues: array{created: int, skipped: int, failed: int, total: string},
     *   income: array<string, int>,
     *   expense: array<string, int>
     * } money in paisa by month (Y-m)
     */
    public static function smileCare(string $dir, int $patients = 80, int $days = 45, int $seed = 7): array
    {
        mt_srand($seed);
        $path = $dir.'/smile-care-records.xlsx';
        $date = new Style()->withFormat('d-mmm-yyyy');
        $writer = new Writer;
        $writer->openToFile($path);
        $sheet = fn (string $name) => $writer->getSheets() === [] || count($writer->getSheets()) === 1 && $writer->getCurrentSheet()->getName() === 'Sheet1'
            ? $writer->getCurrentSheet()->setName($name)
            : $writer->addNewSheetAndMakeItCurrent()->setName($name);
        $row = fn (array $cells, array $styles = []) => $writer->addRow($styles === [] ? Row::fromValues($cells) : Row::fromValuesWithStyles($cells, $styles));

        // Doctors (one written twice, in capitals).
        $doctors = ['Dr. Tanvir Ahmed', 'Dr. Nusrat Jahan', 'Dr. Farhan Kabir'];
        $sheet('Doctors');
        $row(['Doctor Name', 'BMDC No', 'Speciality', 'Mobile']);
        $row(['Dr. Tanvir Ahmed', 'A-1001', 'Orthodontics', '01711100001']);
        $row(['Dr. Nusrat Jahan', 'A-1002', 'Endodontics', '01811100002']);
        $row(['Dr. Farhan Kabir', 'A-1003', 'Oral surgery', '']);
        $row(['DR. TANVIR AHMED', '', '', '']);

        $sheet('Procedures');
        $row(['Treatment', 'Fee', 'Type']);
        foreach ([['Consultation', '300', 'Consultation'], ['Scaling & polishing', '1500', 'Preventive'], ['Composite filling', '1200', 'Restorative'],
            ['Root canal (molar)', '8000', 'Endodontic'], ['Extraction', '800', 'Surgery'], ['OPG X-ray', '500', 'Diagnostic']] as $p) {
            $row($p);
        }

        // Patients, under a title; every 20th patient appears twice; two bad rows.
        $sheet('Patient List');
        $row(['Smile Care Dental — Patient Register']);
        $row(['']);
        $row(['SL', 'Reg. No', 'Patient Name', 'Sex', 'Age', 'Mobile', 'Address', 'Reg. Date']);
        $list = [];
        for ($i = 1; $i <= $patients; $i++) {
            $female = $i % 2 === 0;
            $mobile = sprintf('017%08d', 11000000 + $i);
            $list[$i] = [
                'reg' => sprintf('SC-%04d', $i),
                'name' => fake_bd()->name($female ? 'female' : 'male'),
                'sex' => $female ? 'F' : 'M',
                'age' => $i % 10 === 0 ? '' : (string) mt_rand(5, 75),
                // Excel drops the leading 0 of some numbers; some patients gave none.
                'mobile' => match (true) {
                    $i % 10 === 3 => '', $i % 5 === 0 => (int) substr($mobile, 1), default => $mobile
                },
                'address' => fake_bd()->area(),
                'registered' => new DateTimeImmutable('2024-01-01')->modify('+'.mt_rand(0, 500).' days'),
            ];
        }
        $sl = 0;
        $write = function (array $p) use (&$sl, $row, $date) {
            $row([++$sl, $p['reg'], $p['name'], $p['sex'], $p['age'], $p['mobile'], $p['address'], $p['registered']], [7 => $date]);
        };
        foreach ($list as $p) {
            $write($p);
        }
        $repeats = 0;
        for ($i = 20; $i <= $patients; $i += 20) {
            $write($list[$i]);
            $repeats++;
        }
        $write(['reg' => 'SC-9001', 'name' => 'Q', 'sex' => 'M', 'age' => '30', 'mobile' => '01711999001', 'address' => '', 'registered' => new DateTimeImmutable('2024-05-01')]);
        $write(['reg' => 'SC-9002', 'name' => 'Phone Wrong', 'sex' => 'F', 'age' => '30', 'mobile' => '12345', 'address' => '', 'registered' => new DateTimeImmutable('2024-05-01')]);

        // Daily register: fee and a lab bill can share a row; quiet days have "NO PATIENT".
        $sheet('Daily Register');
        $row(['Date', 'Dr.', 'Reg. No', 'Patient', 'Fee', 'Exp. Head', 'Exp. Amount', 'Remarks']);
        $income = [];
        $expense = [];
        $add = function (array &$by, DateTimeImmutable $d, string $amount) {
            $by[$d->format('Y-m')] = ($by[$d->format('Y-m')] ?? 0) + (int) round((float) $amount * 100);
        };
        $line = 0;
        for ($d = 0; $d < $days; $d++) {
            $day = new DateTimeImmutable('2025-01-01')->modify("+$d days");
            if ($d % 7 === 4) {
                $row([$day, 'CLINIC', '', 'NO PATIENT', '0', '', '', 'Clinic closed'], [0 => $date]);

                continue;
            }
            for ($k = 0; $k <= $d % 3; $k++) {
                $p = $list[mt_rand(1, $patients)];
                $doctor = ++$line % 10 === 0 ? 'Clinic' : mb_strtoupper($doctors[mt_rand(0, 2)]);
                $fee = self::FEES[mt_rand(0, count(self::FEES) - 1)];
                $lab = $line % 6 === 0 ? (string) (mt_rand(0, 1) ? 700 : 1500) : '';
                $row([$day, $doctor, $p['reg'], $p['name'], $fee, $lab !== '' ? 'Lab Bill' : '', $lab, ''], [0 => $date]);
                $add($income, $day, $fee);
                if ($lab !== '') {
                    $add($expense, $day, $lab);
                }
            }
        }

        // Running costs, by head.
        $sheet('Expenses');
        $row(['Date', 'Head', 'Paid To', 'Amount', 'Vr. No']);
        $vr = 0;
        for ($d = 0; $d < $days; $d++) {
            $day = new DateTimeImmutable('2025-01-01')->modify("+$d days");
            $costs = [];
            if ($day->format('j') === '1') {
                $costs[] = ['Rent', 'Landlord', '25000'];
            }
            if ($day->format('j') === '10') {
                $costs[] = ['Electricity', 'DESCO', (string) (3000 + mt_rand(0, 900))];
            }
            if ($d % 9 === 2) {
                $costs[] = ['bKash Charge', 'bKash', (string) (mt_rand(10, 60))];
            }
            foreach ($costs as [$head, $to, $amount]) {
                $row([$day, $head, $to, $amount, 'V-'.(++$vr)], [0 => $date]);
                $add($expense, $day, $amount);
            }
        }

        // Dues carried over, written with the taka sign; one zero, one unknown patient.
        $sheet('Dues');
        $row(['Reg. No', 'Patient', 'Due', 'As On']);
        $dues = 0;
        $duesTotal = 0;
        for ($i = 10; $i <= $patients; $i += 10) {
            $amount = 200 * mt_rand(1, 20);
            $row([$list[$i]['reg'], $list[$i]['name'], '৳ '.number_format($amount), new DateTimeImmutable('2025-02-14')], [3 => $date]);
            $dues++;
            $duesTotal += $amount;
        }
        $row([$list[1]['reg'], $list[1]['name'], '0', new DateTimeImmutable('2025-02-14')], [3 => $date]);
        $row(['SC-9999', 'Unknown Person', '৳ 500', new DateTimeImmutable('2025-02-14')], [3 => $date]);

        $writer->close();

        return [
            'file' => $path,
            'sheets' => ['Doctors' => 0, 'Procedures' => 1, 'Patient List' => 2, 'Daily Register' => 3, 'Expenses' => 4, 'Dues' => 5],
            'doctors' => ['created' => 3, 'skipped' => 1],
            'procedures' => ['created' => 6],
            'patients' => ['rows' => $patients + $repeats + 2, 'created' => $patients, 'skipped' => $repeats, 'failed' => 2],
            'dues' => ['created' => $dues, 'skipped' => 1, 'failed' => 1, 'total' => number_format($duesTotal, 2, '.', '')],
            'income' => $income,
            'expense' => $expense,
        ];
    }

    /**
     * @return array{
     *   files: array{doctors: string, patients: string, income: string, expenses: string},
     *   patients: array{rows: int, created: int, skipped: int},
     *   income: array<string, int>,
     *   expense: array<string, int>,
     *   linked: int
     * }
     */
    public static function brightDental(string $dir, int $patients = 60, int $days = 40, int $seed = 11): array
    {
        mt_srand($seed);
        $bn = fn (string $s) => strtr($s, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
        $csv = function (string $name, array $rows) use ($dir) {
            $path = $dir.'/'.$name;
            $out = fopen($path, 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $r) {
                fputcsv($out, $r, ';', '"', '');
            }
            fclose($out);

            return $path;
        };

        $doctors = ['ডা. সাবরিনা হক', 'ডা. মাহমুদুল হাসান'];
        $doctorsFile = $csv('doctors.csv', [['নাম', 'বিএমডিসি', 'বিভাগ'], [$doctors[0], 'B-2001', 'অর্থোডন্টিক্স'], [$doctors[1], 'B-2002', 'ওরাল সার্জারি']]);

        // Patients: no IDs; every 15th has a family member on the same phone; every 12th line repeated.
        $people = [];
        for ($i = 1; $i <= $patients; $i++) {
            $female = $i % 3 === 0;
            $people[] = ['name' => fake_bd()->name($female ? 'female' : 'male'), 'phone' => sprintf('018%08d', 22000000 + $i), 'female' => $female];
            if ($i % 15 === 0) {
                $people[] = ['name' => fake_bd()->name('female'), 'phone' => sprintf('018%08d', 22000000 + $i), 'female' => true];
            }
        }
        $rows = [['রোগীর নাম', 'মোবাইল', 'লিঙ্গ', 'বয়স', 'ঠিকানা', 'ভর্তির তারিখ']];
        $repeats = 0;
        foreach ($people as $n => $p) {
            $line = [$p['name'], $n % 4 === 0 ? $bn($p['phone']) : $p['phone'], $p['female'] ? 'মহিলা' : 'পুরুষ', $bn((string) mt_rand(6, 70)), fake_bd()->area(),
                sprintf('%02d/%02d/2024', mt_rand(1, 12), mt_rand(1, 28))];
            $rows[] = $line;
            if ($n % 12 === 11) {
                $rows[] = $line;
                $repeats++;
            }
        }
        $patientsFile = $csv('patients.csv', $rows);

        // Income with Bangla digits and the taka sign; a few payers are not on the list.
        $income = [];
        $linked = 0;
        $rows = [['তারিখ', 'ডাক্তার', 'রোগীর নাম', 'মোবাইল', 'টাকা', 'মাধ্যম']];
        for ($d = 0; $d < $days; $d++) {
            $day = new DateTimeImmutable('2025-03-01')->modify("+$d days");
            for ($k = 0; $k < 2; $k++) {
                $known = mt_rand(0, 9) > 0;
                $p = $known ? $people[mt_rand(0, count($people) - 1)] : ['name' => 'Walk-in '.($d * 2 + $k), 'phone' => sprintf('019%08d', 33000000 + $d * 2 + $k)];
                $linked += $known ? 1 : 0;
                $fee = self::FEES[mt_rand(0, count(self::FEES) - 1)];
                $rows[] = [$day->format('m/d/Y'), $doctors[mt_rand(0, 1)], $p['name'], $p['phone'], ($k === 0 ? '৳'.$bn($fee) : $fee), mt_rand(0, 1) ? 'নগদ' : 'বিকাশ'];
                $income[$day->format('Y-m')] = ($income[$day->format('Y-m')] ?? 0) + (int) $fee * 100;
            }
        }
        $incomeFile = $csv('income.csv', $rows);

        $expense = [];
        $rows = [['তারিখ', 'খাত', 'কাকে', 'টাকা', 'ভাউচার নং']];
        $vr = 0;
        for ($d = 0; $d < $days; $d++) {
            $day = new DateTimeImmutable('2025-03-01')->modify("+$d days");
            $costs = [];
            if ($day->format('j') === '1') {
                $costs[] = ['বাড়ি ভাড়া', 'বাড়িওয়ালা', '18000'];
            }
            if ($d % 5 === 0) {
                $costs[] = ['ল্যাব বিল', 'স্মাইল ল্যাব', (string) (500 * mt_rand(1, 4))];
            }
            if ($day->format('j') === '12') {
                $costs[] = ['বিদ্যুৎ বিল', 'ডেসকো', '2750'];
            }
            foreach ($costs as [$head, $to, $amount]) {
                $rows[] = [$day->format('m/d/Y'), $head, $to, $bn($amount), (string) (++$vr)];
                $expense[$day->format('Y-m')] = ($expense[$day->format('Y-m')] ?? 0) + (int) $amount * 100;
            }
        }
        $expensesFile = $csv('expenses.csv', $rows);

        return [
            'files' => ['doctors' => $doctorsFile, 'patients' => $patientsFile, 'income' => $incomeFile, 'expenses' => $expensesFile],
            'patients' => ['rows' => count($people) + $repeats, 'created' => count($people), 'skipped' => $repeats],
            'income' => $income,
            'expense' => $expense,
            'linked' => $linked,
        ];
    }
}
