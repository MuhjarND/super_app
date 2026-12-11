<?php

namespace Tests\Feature;

use App\Http\Controllers\TodoTaskController;
use App\TodoRhk;
use App\TodoTask;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class TodoTaskTest extends TestCase
{
    public function test_personal_tasks_feed_the_matrix_and_monthly_pkp(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        require_once database_path('migrations/2026_12_07_000001_create_todo_tasks_table.php');
        (new \CreateTodoTasksTable())->up();
        require_once database_path('migrations/2026_12_10_000001_add_rhk_and_priority_to_todo_tasks.php');
        (new \AddRhkAndPriorityToTodoTasks())->up();

        $owner = User::create(['name' => 'Pegawai Uji']);
        $other = User::create(['name' => 'Pegawai Lain']);
        foreach ([$owner, $other] as $user) {
            foreach (['roles', 'activeJabatanDelegations'] as $relation) {
                $user->setRelation($relation, collect());
            }
            foreach (['jabatan', 'unit', 'atasanLangsung'] as $relation) {
                $user->setRelation($relation, null);
            }
        }

        $payload = [
            'month' => '2026-12', 'rhk_id' => 'new', 'rhk_name' => 'Administrasi tertata',
            'title' => 'Rekap surat', 'priority' => 'high', 'unit' => 'Dokumen',
            'target_quantity' => '2', 'target_quality' => '100', 'status' => 'planned',
        ];
        $this->actingAs($owner)->post(route('todo-list.store'), $payload + ['user_id' => $other->id])
            ->assertRedirect(route('todo-list.index', ['month' => '2026-12']));
        $december = TodoTask::firstOrFail();
        $this->assertEquals($owner->id, $december->user_id);
        $this->assertSame('high', $december->priority);
        $this->assertEquals(2026, $december->rhk->year);
        $this->post(route('todo-list.store'), array_replace($payload, ['month' => '2027-01', 'rhk_id' => $december->todo_rhk_id]))
            ->assertSessionHasErrors('rhk_id');
        $this->post(route('todo-list.store'), array_replace($payload, ['month' => '2027-01']))
            ->assertSessionHasNoErrors();
        $this->put(route('todo-list.update', $december->id), array_replace($payload, ['rhk_id' => $december->todo_rhk_id, 'status' => 'done']))
            ->assertSessionHasErrors('actual_quantity');
        $this->put(route('todo-list.update', $december->id), array_replace($payload, [
            'rhk_id' => $december->todo_rhk_id, 'status' => 'in_progress', 'actual_quantity' => '1', 'actual_quality' => '90',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(2, TodoRhk::count());
        $this->post(route('todo-list.store'), array_replace($payload, [
            'title' => 'Tugas umum tanpa RHK', 'rhk_id' => null, 'actual_quantity' => '1',
        ]))->assertSessionHasNoErrors();
        $this->post(route('todo-list.store'), array_replace($payload, [
            'title' => 'Rencana tanpa realisasi',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(2, TodoRhk::count());

        $this->actingAs($other)->put(route('todo-list.update', $december->id), $payload)->assertNotFound();
        $this->delete(route('todo-list.destroy', $december->id))->assertNotFound();
        $this->post(route('todo-list.store'), array_replace($payload, ['rhk_id' => $december->todo_rhk_id]))
            ->assertSessionHasErrors('rhk_id');
        $this->get(route('todo-list.pkp', ['month' => '2026-12']))
            ->assertRedirect(route('todo-list.index', ['month' => '2026-12', 'months' => 6]));
        $this->post(route('todo-list.store'), array_replace($payload, ['title' => 'Tugas milik pegawai lain']))
            ->assertSessionHasNoErrors();

        $this->actingAs($owner);
        $matrix = app(TodoTaskController::class)
            ->matrix(Request::create('/todo-list/matriks', 'GET', ['month' => '2026-12', 'months' => 3]))->getData();
        $this->assertSame(['2026-12', '2027-01', '2027-02'], $matrix['columns']->map->format('Y-m')->all());
        $this->assertSame(['2026-12', '2027-01'], $matrix['rows']['Administrasi tertata']['Rekap surat']->keys()->all());
        $this->assertCount(2, $matrix['rows']['Administrasi tertata']);

        $response = $this->get(route('todo-list.pkp', ['month' => '2026-12']));
        $response->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file));
        try {
            $worksheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('Administrasi tertata', $worksheet);
            $this->assertStringContainsString('Rekap surat', $worksheet);
            $xml = simplexml_load_string($worksheet);
            $xml->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('95', (string) $xml->xpath('//s:c[@r="N16"]/s:v')[0]);
            $this->assertStringContainsString('orientation="landscape"', $worksheet);
            $this->assertStringNotContainsString('milik pegawai lain', $worksheet);
            $this->assertStringNotContainsString('Tugas umum tanpa RHK', $worksheet);
            $this->assertStringNotContainsString('Rencana tanpa realisasi', $worksheet);
        } finally {
            $zip->close();
            unlink($file);
        }
    }
}
