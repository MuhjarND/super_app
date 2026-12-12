<?php

namespace Tests\Feature;

use App\Http\Controllers\TodoTaskController;
use App\TodoRhk;
use App\TodoTask;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class TodoTaskTest extends TestCase
{
    public function test_personal_tasks_feed_the_matrix_and_monthly_pkp(): void
    {
        $this->get(route('todo-list.desktop'))->assertRedirect(route('login'));
        $this->get(route('todo-list.desktop-shortcut'))->assertRedirect(route('login'));
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        require_once database_path('migrations/2026_12_07_000001_create_todo_tasks_table.php');
        (new \CreateTodoTasksTable())->up();
        require_once database_path('migrations/2026_12_10_000001_add_rhk_and_priority_to_todo_tasks.php');
        (new \AddRhkAndPriorityToTodoTasks())->up();
        require_once database_path('migrations/2026_12_11_000001_add_drive_url_to_todo_tasks.php');
        (new \AddDriveUrlToTodoTasks())->up();
        require_once database_path('migrations/2026_12_11_000002_add_drive_folder_url_to_todo_rhks.php');
        (new \AddDriveFolderUrlToTodoRhks())->up();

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
        $evidenceUrl = 'https://drive.google.com/drive/folders/qa_eviden';
        $this->actingAs($owner)->post(route('todo-list.store'), $payload + [
            'user_id' => $other->id, 'rhk_drive_folder_url' => $evidenceUrl,
        ])
            ->assertRedirect(route('todo-list.index', ['month' => '2026-12']));
        $december = TodoTask::firstOrFail();
        $this->assertEquals($owner->id, $december->user_id);
        $this->assertSame('high', $december->priority);
        $this->assertEquals(2026, $december->rhk->year);
        $this->assertSame($evidenceUrl, $december->rhk->drive_folder_url);
        $this->assertNull($december->drive_url);
        $legacyUrl = 'https://drive.google.com/file/d/qa_legacy/view';
        DB::table('todo_tasks')->where('id', $december->id)->update(['drive_url' => $legacyUrl]);
        config(['services.todo_drive' => ['client_id' => 'test-client', 'api_key' => 'test-key', 'project_number' => '12345']]);
        $this->get(route('todo-list.edit', $december->id), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('name="rhk_drive_folder_url"', false)
            ->assertSee('href="' . $evidenceUrl . '"', false)
            ->assertSee('href="' . $legacyUrl . '"', false)
            ->assertSee('type="file"', false)
            ->assertDontSee('name="drive_url"', false);

        $taskUpdate = array_replace($payload, ['rhk_id' => $december->todo_rhk_id]);
        $this->put(route('todo-list.update', $december->id), $taskUpdate + [
            'rhk_drive_folder_url' => 'https://drive.google.com.example.com/drive/folders/qa_eviden',
        ])->assertSessionHasErrors('rhk_drive_folder_url');
        $this->put(route('todo-list.update', $december->id), $taskUpdate + [
            'rhk_drive_folder_url' => 'https://drive.google.com/file/d/qa_file/view',
        ])->assertSessionHasErrors('rhk_drive_folder_url');
        $this->post(route('todo-list.store'), array_replace($payload, ['month' => '2027-01', 'rhk_id' => $december->todo_rhk_id]))
            ->assertSessionHasErrors('rhk_id');
        $this->post(route('todo-list.store'), array_replace($payload, ['month' => '2027-01']))
            ->assertSessionHasNoErrors();
        $this->put(route('todo-list.update', $december->id), array_replace($payload, ['rhk_id' => $december->todo_rhk_id, 'status' => 'done']))
            ->assertSessionHasErrors('actual_quantity');
        $this->put(route('todo-list.update', $december->id), array_replace($payload, [
            'rhk_id' => $december->todo_rhk_id, 'status' => 'in_progress', 'actual_quantity' => '1', 'actual_quality' => '90',
        ]))->assertSessionHasNoErrors();
        $this->assertSame($evidenceUrl, $december->rhk->fresh()->drive_folder_url);
        $this->assertSame(2, TodoRhk::count());
        $this->post(route('todo-list.store'), array_replace($payload, [
            'title' => 'Tugas umum tanpa RHK', 'rhk_id' => null, 'actual_quantity' => '1',
        ]))->assertSessionHasNoErrors();
        $this->post(route('todo-list.store'), array_replace($payload, [
            'title' => 'Rencana tanpa realisasi',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(2, TodoRhk::count());

        $this->actingAs($other)->put(route('todo-list.update', $december->id), $payload)->assertNotFound();
        $this->get(route('todo-list.edit', $december->id), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        $this->delete(route('todo-list.destroy', $december->id))->assertNotFound();
        $this->post(route('todo-list.store'), $taskUpdate + ['rhk_drive_folder_url' => 'https://drive.google.com/drive/folders/qa_other'])
            ->assertSessionHasErrors('rhk_id');
        $this->assertSame($evidenceUrl, $december->rhk->fresh()->drive_folder_url);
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

        $desktop = $this->get(route('todo-list.desktop', ['month' => '2026-12', 'months' => 3]));
        $desktop->assertOk()->assertSee('Matriks Pengerjaan Tugas')->assertSee('Rekap surat')
            ->assertSee('Sedang dikerjakan')->assertSee('Februari 2027')
            ->assertDontSee('milik pegawai lain')->assertDontSee('data-todo-panel', false)
            ->assertDontSee($evidenceUrl);
        $this->assertStringContainsString('no-store', $desktop->headers->get('Cache-Control'));
        $this->get(route('todo-list.desktop', ['month' => '2026-12', 'widget' => 1]))
            ->assertOk()->assertSee('name="widget" value="1"', false)->assertSee('Sedang dikerjakan')
            ->assertDontSee('Jendela Mengambang')->assertDontSee('milik pegawai lain');
        $shortcut = $this->get(route('todo-list.desktop-shortcut'));
        $shortcut->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="Matriks Tugas PAPEDA.url"');
        $this->assertSame("[InternetShortcut]\r\nURL=" . route('todo-list.desktop') . "\r\n", $shortcut->getContent());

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

        $relatedTask = TodoTask::where('title', 'Rencana tanpa realisasi')->firstOrFail();
        $this->assertSame($december->todo_rhk_id, $relatedTask->todo_rhk_id);
        $this->put(route('todo-list.update', $december->id), $taskUpdate + ['rhk_drive_folder_url' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($relatedTask->rhk->drive_folder_url);
        $this->assertSame($legacyUrl, $december->fresh()->drive_url);
    }
}
