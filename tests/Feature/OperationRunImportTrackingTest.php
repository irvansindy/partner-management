<?php

namespace Tests\Feature;

use App\Models\Provinces;
use App\Models\Regencies;
use App\Models\OperationRun;
use App\Services\PostalCodeImportService;
use App\Services\ValteraRegionImportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OperationRunImportTrackingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('operation_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_type', 20)->default('system');
            $table->string('operation');
            $table->string('status', 30)->default('running');
            $table->json('stats')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->timestamps();
        });
        Schema::create('provinces', function (Blueprint $table) {
            $table->id();
            $table->string('code', 2)->nullable()->unique();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('regencies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 4)->nullable()->unique();
            $table->foreignId('province_id');
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('postal_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id');
            $table->foreignId('regency_id');
            $table->string('district');
            $table->string('village');
            $table->string('postal_code', 5);
            $table->timestamps();
            $table->unique(['province_id', 'regency_id', 'district', 'village', 'postal_code']);
        });
    }

    /** @test */
    public function it_records_postal_import_counts_without_source_row_values(): void
    {
        $province = Provinces::create(['code' => '36', 'name' => 'Banten']);
        $regency = Regencies::create(['code' => '3671', 'province_id' => $province->id, 'name' => 'Kota Tangerang']);
        $path = $this->csv("province,regency,district,village,postal_code\nBanten,Kota Tangerang,Cibodas,Sukasari,15118\nSECRET-PERSONAL-VALUE,Kota Tangerang,Cibodas,Sukasari,invalid\n");

        $result = app(PostalCodeImportService::class)->import($path);

        $run = DB::table('operation_runs')->sole();
        $this->assertSame('postal_codes.import', $run->operation);
        $this->assertSame('completed', $run->status);
        $this->assertSame(['inserted' => 1, 'existing' => 0, 'rejected' => 1], json_decode($run->stats, true));
        $this->assertSame(1, $result['inserted']);
        $this->assertStringNotContainsString('SECRET-PERSONAL-VALUE', json_encode($run));
        $this->assertStringNotContainsString($path, json_encode($run));
    }

    /** @test */
    public function it_records_valtera_dry_run_counts_without_writing_imported_rows(): void
    {
        $directory = $this->valteraDataset();

        $result = app(ValteraRegionImportService::class)->import($directory, true);

        $run = DB::table('operation_runs')->sole();
        $this->assertSame('regions.valtera_import', $run->operation);
        $this->assertSame('completed', $run->status);
        $this->assertSame([
            'dry_run' => true,
            'provinces_processed' => 2,
            'regencies_processed' => 1,
            'districts_processed' => 1,
            'postal_codes_would_insert' => 1,
            'postal_codes_existing' => 0,
            'postal_codes_without_postal_code' => 0,
        ], json_decode($run->stats, true));
        $this->assertSame(0, Provinces::count());
        $this->assertSame(0, DB::table('postal_codes')->count());
        $this->assertTrue($result['dry_run']);
    }

    /** @test */
    public function it_records_a_failed_postal_import_and_preserves_the_import_exception(): void
    {
        $path = $this->csv("wrong,header\nsecret-value,secret-value\n");

        try {
            app(PostalCodeImportService::class)->import($path);
            $this->fail('Expected the import validation exception.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(__('data_tools.Header CSV tidak sesuai.'), $exception->getMessage());
        }

        $run = DB::table('operation_runs')->sole();
        $this->assertSame('failed', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertStringNotContainsString('secret-value', json_encode($run));
    }

    /** @test */
    public function operation_run_write_failure_does_not_change_import_result_or_original_exception(): void
    {
        $province = Provinces::create(['code' => '36', 'name' => 'Banten']);
        Regencies::create(['code' => '3671', 'province_id' => $province->id, 'name' => 'Kota Tangerang']);
        $validCsv = $this->csv("province,regency,district,village,postal_code\nBanten,Kota Tangerang,Cibodas,Sukasari,15118\n");

        OperationRun::updating(function () {
            throw new \RuntimeException('operation recorder database failure');
        });

        $result = app(PostalCodeImportService::class)->import($validCsv);

        $this->assertSame(1, $result['inserted']);
        $this->assertSame(1, DB::table('postal_codes')->count());

        config([
            'database.default' => 'unavailable',
            'database.connections.unavailable' => [
                'driver' => 'mysql', 'host' => 'invalid.invalid', 'database' => 'none',
                'username' => 'none', 'password' => 'none',
            ],
        ]);
        DB::purge('unavailable');
        $invalidCsv = $this->csv("wrong,header\nsecret-value,secret-value\n");

        try {
            app(PostalCodeImportService::class)->import($invalidCsv);
            $this->fail('Expected the import validation exception.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(__('data_tools.Header CSV tidak sesuai.'), $exception->getMessage());
        }
    }

    /** @test */
    public function artisan_region_import_creates_one_operation_run(): void
    {
        $directory = $this->valteraDataset();

        $this->artisan('regions:import-valtera', ['directory' => $directory, '--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('operation_runs')->count());
    }

    private function csv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'postal-import-');
        file_put_contents($path, $contents);
        return $path;
    }

    private function valteraDataset(): string
    {
        $directory = sys_get_temp_dir().'/operation-run-valtera-'.bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory.'/provinces.csv', "code,name\n36,Banten\n");
        file_put_contents($directory.'/regencies.csv', "code,province_code,name\n3671,36,Kota Tangerang\n");
        file_put_contents($directory.'/districts.csv', "code,regency_code,name\n367101,3671,Tangerang\n");
        file_put_contents($directory.'/villages.csv', "code,district_code,name,postal_code\n3671011001,367101,Sukasari,15118\n");
        return $directory;
    }
}
