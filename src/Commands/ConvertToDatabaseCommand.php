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

                match ($type) {
                    'reg' => $batches['regions'][] = [
                        'code' => $code,
                        'old_code' => $row['Correspondence Code'] ?? null,
                        'region_code' => mb_substr($code, 0, 2),
                        'name' => trim($row['Name'] ?? ''),
                        'old_name' => isset($row['Old names']) ? trim($row['Old names']) : null,
                    ],
                    'prov' => $batches['provinces'][] = [
                        'code' => $code,
                        'old_code' => $row['Correspondence Code'] ?? null,
                        'region_code' => mb_substr($code, 0, 2),
                        'province_code' => mb_substr($code, 2, 3),
                        'name' => trim($row['Name'] ?? ''),
                        'old_name' => isset($row['Old names']) ? trim($row['Old names']) : null,
                    ],
                    'mun', 'city', 'submun' => $batches['cities'][] = [
                        'code' => $code,
                        'old_code' => $row['Correspondence Code'] ?? null,
                        'region_code' => mb_substr($code, 0, 2),
                        'province_code' => mb_substr($code, 2, 3),
                        'city_code' => mb_substr($code, 5, 2),
                        'name' => trim($row['Name'] ?? ''),
                        'old_name' => isset($row['Old names']) ? trim($row['Old names']) : null,
                    ],
                    'bgy' => $batches['barangays'][] = [
                        'code' => $code,
                        'old_code' => $row['Correspondence Code'] ?? null,
                        'region_code' => mb_substr($code, 0, 2),
                        'province_code' => mb_substr($code, 2, 3),
                        'city_code' => mb_substr($code, 5, 2),
                        'barangay_code' => mb_substr($code, 7, 3),
                        'name' => trim($row['Name'] ?? ''),
                        'old_name' => isset($row['Old names']) ? trim($row['Old names']) : null,
                    ],
                    default => null,
                };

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
