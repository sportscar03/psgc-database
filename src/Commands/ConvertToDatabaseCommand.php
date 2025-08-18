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

    protected $description = 'Convert PSGC Excel data to database efficiently with chunked reading.';

    public function handle()
    {
        $confirm = confirm('Do you want to remove all data first?');

        if (! $confirm) {
            $this->error('Action cancelled.');

            return;
        }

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

        $this->info('Reading and inserting PSGC Excel in chunks...');

        $bar = null;
        $totalInserted = 0;

        DB::transaction(function () use ($file, &$bar, &$totalInserted) {

            SimpleExcelReader::create($file)
                ->fromSheetName('PSGC')
                ->chunk(function ($rows) use (&$bar, &$totalInserted) {

                    $regions = [];
                    $provinces = [];
                    $cities = [];
                    $barangays = [];

                    foreach ($rows as $row) {
                        $code = $row['10-digit PSGC'] ?? null;
                        if (! $code) {
                            continue;
                        }

                        $type = strtolower($row['Geographic Level'] ?? '');

                        $data = [
                            'code' => $code,
                            'old_code' => $row['Correspondence Code'] ?? null,
                            'region_code' => mb_substr($code, 0, 2),
                            'province_code' => mb_substr($code, 2, 3),
                            'city_code' => mb_substr($code, 5, 2),
                            'barangay_code' => mb_substr($code, 7, 3),
                            'name' => trim($row['Name'] ?? ''),
                            'old_name' => isset($row['Old names']) ? trim($row['Old names']) : null,
                        ];

                        match ($type) {
                            'reg' => $regions[] = $data,
                            'prov' => $provinces[] = $data,
                            'mun', 'city', 'submun' => $cities[] = $data,
                            'bgy' => $barangays[] = $data,
                            default => null,
                        };
                    }

                    // Bulk insert per chunk
                    if (! empty($regions)) {
                        Region::insert($regions);
                    }
                    if (! empty($provinces)) {
                        Province::insert($provinces);
                    }
                    if (! empty($cities)) {
                        City::insert($cities);
                    }
                    if (! empty($barangays)) {
                        Barangay::insert($barangays);
                    }

                    // Update progress
                    $insertedCount = count($regions) + count($provinces) + count($cities) + count($barangays);
                    $totalInserted += $insertedCount;

                    if (! $bar) {
                        $bar = $this->output->createProgressBar($totalInserted);
                        $bar->start();
                    } else {
                        $bar->advance($insertedCount);
                    }
                });
        });

        if ($bar) {
            $bar->finish();
            $this->newLine(2);
        }

        $this->info("PSGC import completed! Total records inserted: $totalInserted");
    }
}
