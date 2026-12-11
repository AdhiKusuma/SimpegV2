<?php

namespace Tests\Unit;

use App\Services\ListSummaryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ListSummaryServiceTest extends TestCase
{
    public function test_summary_counts_all_filtered_records_without_join_duplicates_or_blank_categories(): void
    {
        config(['database.connections.summary_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $connection = DB::connection('summary_test');
        $connection->getSchemaBuilder()->create('summary_people', function (Blueprint $table): void {
            $table->integer('id');
            $table->string('office');
            $table->string('category')->nullable();
        });
        $connection->getSchemaBuilder()->create('summary_links', function (Blueprint $table): void {
            $table->integer('person_id');
        });
        foreach (range(1, 15) as $id) {
            $connection->table('summary_people')->insert(['id' => $id, 'office' => $id <= 12 ? 'A' : 'B', 'category' => $id <= 10 ? 'Tetap' : ($id === 11 ? '' : null)]);
            $connection->table('summary_links')->insert([['person_id' => $id], ['person_id' => $id]]);
        }
        $model = new class extends Model {
            protected $table = 'summary_people';
        };
        $model->setConnection('summary_test');
        $query = $model->newQuery()->from('summary_people as p')
            ->leftJoin('summary_links as j', 'j.person_id', '=', 'p.id')
            ->where('p.office', 'A')->orderByDesc('p.id');
        $metrics = [
            ['column' => 'p.id', 'label' => 'Pegawai', 'unit' => 'pegawai'],
            ['column' => 'p.office', 'label' => 'Kantor', 'unit' => 'kantor'],
            ['column' => 'p.category', 'label' => 'Status', 'unit' => 'status'],
        ];
        $sql = $query->toSql();
        $service = app(ListSummaryService::class);
        $cards = $service->cards($query, $metrics);
        $this->assertSame([12, 1, 1], array_column($cards, 'value'));
        $this->assertSame($sql, $query->toSql());
        $this->assertSame(5, $query->limit(5)->get()->count());
        $this->assertSame('Pegawai', $cards[0]['label']);
        $empty = $model->newQuery()->from('summary_people as p')->where('office', 'NONE');
        $this->assertSame([0, 0, 0], array_column($service->cards($empty, $metrics), 'value'));
        DB::purge('summary_test');
    }
}
