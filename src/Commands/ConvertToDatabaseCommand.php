<?php

namespace Jericdei\PsgcDatabase\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Jericdei\PsgcDatabase\Models\Barangay;
use Jericdei\PsgcDatabase\Models\City;
use Jericdei\PsgcDatabase\Models\Province;
use Jericdei\PsgcDatabase\Models\Region;
use Spatie\SimpleExcel\SimpleExcelReader;

use function Laravel\Prompts\confirm;

class ConvertToDatabaseCommand extends Command
{
    protected $signature = 'psgc-db:convert';

    protected $description = 'Convert PSGC Excel data to database efficiently for Spatie v3.6';

    public function handle()
    {
        $confirm = confirm('Do you want to remove all data first?');

        if (! $confirm) {
            $this->error('Action cancelled.');

            return;
        }

        // Truncate tables first
        DB::table('regions')->truncate();
        DB::table('provinces')->truncate();
        DB::table('cities')->truncate();
        DB::table('barangays')->truncate();

        $this->info('All data has been removed.');

        $file = config('psgc-database.source', storage_path('app/public/psgc/latest.xlsx'));

        if (! File::exists($file)) {
            $this->info('Downloading latest PSGC file...');
            $this->call('psgc-db:download');
        }

        $this->info('Reading PSGC Excel and inserting in batches...');

        $batchSize = 1000; // rows per insert
        $batches = [
            'regions' => [],
            'provinces' => [],
            'cities' => [],
            'barangays' => [],
        ];

        $totalInserted = 0;
        $bar = null;

        DB::transaction(function () use ($file, $batchSize, &$batches, &$totalInserted, &$bar) {

            $reader = SimpleExcelReader::create($file)->fromSheetName('PSGC');

            foreach ($reader->getRows() as $row) {
                $code = $row['10-digit PSGC'] ?? null;
                if (! $code) {
                    continue;
                }

                $type = strtolower($row['Geographic Level'] ?? '');

                $regionCode   = mb_substr($code, 0, 2);
                $provinceCode = ($regionCode === '13') ? '000' : mb_substr($code, 2, 3);
                $cityCode     = mb_substr($code, 2, 5); // PPP + CC (or 000 + CC for NCR)
                $barangayCode = mb_substr($code, 2, 8); // PPP + CC + BBB

                $data = [
                    'code' => $code,
                    'old_code' => $row['Correspondence Code'] ?? null,
                    'name' => trim($row['Name'] ?? ''),
                    'old_name' => isset($row['Old names']) ? trim($row['Old names']) : null,
                    'region_code' => $regionCode,
                ];

                switch ($type) {
                    case 'reg':
                        $batches['regions'][] = $data;
                        break;

                    case 'prov':
                        $data['province_code'] = $provinceCode;
                        $batches['provinces'][] = $data;
                        break;

                    case 'mun':
                    case 'city':
                    case 'submun':
                        $data['province_code'] = $provinceCode;
                        $data['city_code'] = $cityCode;
                        $batches['cities'][] = $data;
                        break;

                    case 'bgy':
                        $data['province_code'] = $provinceCode;
                        $data['city_code'] = $cityCode;
                        $data['barangay_code'] = $barangayCode;
                        $batches['barangays'][] = $data;
                        break;

                    default:
                        break;
                }

                // Insert in batches
                foreach ($batches as $table => $rows) {
                    if (count($rows) >= $batchSize) {
                        $this->insertBatch($table, $rows);
                        $totalInserted += count($rows);
                        $batches[$table] = [];
                    }
                }

                // Initialize progress bar
                if (! $bar) {
                    $bar = $this->output->createProgressBar();
                    $bar->start();
                }
                $bar->advance();
            }

            // Insert any remaining rows
            foreach ($batches as $table => $rows) {
                if (! empty($rows)) {
                    $this->insertBatch($table, $rows);
                    $totalInserted += count($rows);
                }
            }
        });

        if ($bar) {
            $bar->finish();
            $this->newLine(2);
        }

        $this->info("PSGC import completed! Total records inserted: $totalInserted");
    }

    /**
     * Insert a batch of rows into the specified table.
     */
    private function insertBatch(string $table, array $rows)
    {
        match ($table) {
            'regions' => Region::insert($rows),
            'provinces' => Province::insert($rows),
            'cities' => City::insert($rows),
            'barangays' => Barangay::insert($rows),
            default => null,
        };
    }
}
