<?php

namespace Tests\Feature;

use App\Disposisi;
use App\Http\Controllers\DisposisiController;
use App\Jabatan;
use App\Role;
use App\Services\ActivityAuditService;
use App\Services\WhatsAppNotificationService;
use App\SuratMasuk;
use App\Unit;
use App\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class DisposisiMultiHakimTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('kode')->unique();
            $table->string('nama');
            $table->timestamps();
        });
        Schema::create('jabatans', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('kode')->unique();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->integer('level')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->unsignedBigInteger('jabatan_id')->nullable();
            $table->string('jabatan_keterangan')->nullable();
            $table->integer('hirarki')->nullable();
            $table->boolean('status_aktif_pegawai')->default(true);
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });
        Schema::create('user_jabatan_delegations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('jabatan_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('surat_masuks', function (Blueprint $table) {
            $table->id();
            $table->string('nomor_surat');
            $table->text('perihal');
            $table->string('status');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });
        Schema::create('disposisis', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('surat_masuk_id');
            $table->unsignedBigInteger('dari_user_id');
            $table->unsignedBigInteger('kepada_user_id');
            $table->unsignedBigInteger('dari_jabatan_id')->nullable();
            $table->unsignedBigInteger('kepada_jabatan_id')->nullable();
            $table->string('petunjuk')->nullable();
            $table->text('catatan')->nullable();
            $table->text('catatan_tindak_lanjut')->nullable();
            $table->string('tautan_tindak_lanjut')->nullable();
            $table->string('tipe');
            $table->string('status');
            $table->string('priority_level')->default('normal');
            $table->dateTime('target_tindak_lanjut_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('notification_sent_at')->nullable();
            $table->dateTime('reminder_whatsapp_sent_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Schema::dropIfExists('disposisis');
        Schema::dropIfExists('surat_masuks');
        Schema::dropIfExists('user_jabatan_delegations');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');
        Schema::dropIfExists('jabatans');
        Schema::dropIfExists('units');
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @dataProvider leaderDisposisiProvider
     */
    public function test_leader_can_dispose_to_multiple_high_judges_with_individual_notifications(string $leaderCode): void
    {
        $pimpinan = Unit::create(['kode' => 'PIMPINAN', 'nama' => 'Pimpinan']);
        $hakimUnit = Unit::create(['kode' => 'HAKIM_TINGGI', 'nama' => 'Hakim Tinggi']);
        $ketuaJabatan = Jabatan::create(['kode' => 'KPTA', 'nama' => 'Ketua PTA', 'level' => 1, 'unit_id' => $pimpinan->id]);
        $wakilJabatan = Jabatan::create(['kode' => 'WKPTA', 'nama' => 'Wakil Ketua PTA', 'level' => 1, 'unit_id' => $pimpinan->id]);
        Jabatan::create(['kode' => 'SEK', 'nama' => 'Sekretaris', 'level' => 2, 'unit_id' => $pimpinan->id]);
        $paniteraJabatan = Jabatan::create(['kode' => 'PAN', 'nama' => 'Panitera', 'level' => 2, 'unit_id' => $pimpinan->id]);

        $ketua = User::create([
            'name' => 'Ketua',
            'unit_id' => $pimpinan->id,
            'jabatan_id' => $ketuaJabatan->id,
            'status_aktif_pegawai' => true,
        ]);
        $wakil = User::create([
            'name' => 'Wakil Ketua',
            'unit_id' => $pimpinan->id,
            'jabatan_id' => $wakilJabatan->id,
            'status_aktif_pegawai' => true,
        ]);
        $panitera = User::create([
            'name' => 'Panitera',
            'unit_id' => $pimpinan->id,
            'jabatan_id' => $paniteraJabatan->id,
            'status_aktif_pegawai' => true,
        ]);
        $hakimSatu = User::create([
            'name' => 'Hakim Tinggi Satu',
            'unit_id' => $hakimUnit->id,
            'jabatan_keterangan' => 'Hakim Tinggi',
            'status_aktif_pegawai' => true,
        ]);
        $hakimDua = User::create([
            'name' => 'Hakim Tinggi Dua',
            'unit_id' => $hakimUnit->id,
            'jabatan_keterangan' => 'Hakim Tinggi',
            'status_aktif_pegawai' => true,
        ]);

        $leader = $leaderCode === 'KPTA' ? $ketua : $wakil;
        $leaderJabatan = $leaderCode === 'KPTA' ? $ketuaJabatan : $wakilJabatan;
        $sender = $leaderCode === 'KPTA' ? $panitera : $ketua;
        $senderJabatan = $leaderCode === 'KPTA' ? $paniteraJabatan : $ketuaJabatan;

        $surat = SuratMasuk::create([
            'nomor_surat' => '100/UND/VII/2026',
            'perihal' => 'Undangan pembinaan',
            'status' => 'didisposisi',
            'created_by' => $leader->id,
        ]);
        $incoming = Disposisi::create([
            'surat_masuk_id' => $surat->id,
            'dari_user_id' => $sender->id,
            'kepada_user_id' => $leader->id,
            'dari_jabatan_id' => $senderJabatan->id,
            'kepada_jabatan_id' => $leaderJabatan->id,
            'petunjuk' => 'Untuk diketahui',
            'tipe' => 'disposisi',
            'status' => 'pending',
            'priority_level' => 'normal',
        ]);

        $leader->setRelation('roles', collect());
        $leader->setRelation('jabatan', $leaderJabatan);
        $leader->setRelation('activeJabatanDelegations', collect());
        Auth::login($leader);

        $whatsApp = Mockery::mock(WhatsAppNotificationService::class);
        $whatsApp->shouldReceive('notifyDisposisi')
            ->twice()
            ->andReturn(true);
        $audit = Mockery::mock(ActivityAuditService::class);
        $audit->shouldReceive('log')
            ->twice()
            ->andReturnNull();

        $controller = new DisposisiController($whatsApp, $audit);
        $targetsResponse = $controller->getTargets(Request::create('/api/disposisi/targets', 'GET', [
            'tipe' => 'disposisi',
        ]));
        $targetIds = collect($targetsResponse->getData(true))->pluck('id')->map(function ($id) {
            return (int) $id;
        });

        $this->assertTrue($targetIds->contains($hakimSatu->id));
        $this->assertTrue($targetIds->contains($hakimDua->id));

        $request = Request::create('/disposisi', 'POST', [
            'surat_masuk_id' => $surat->id,
            'kepada_user_ids' => [$hakimSatu->id, $hakimDua->id],
            'tipe' => 'disposisi',
            'petunjuk' => 'Harap dihadiri/diwakili',
            'catatan' => 'Mohon menghadiri kegiatan.',
            'priority_level' => 'normal',
        ]);

        $response = $controller->store($request);

        $this->assertTrue($response->getData(true)['success']);
        $this->assertSame('ditindaklanjuti', $incoming->fresh()->status);
        $this->assertDatabaseHas('disposisis', [
            'surat_masuk_id' => $surat->id,
            'dari_user_id' => $leader->id,
            'kepada_user_id' => $hakimSatu->id,
            'dari_jabatan_id' => $leaderJabatan->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('disposisis', [
            'surat_masuk_id' => $surat->id,
            'dari_user_id' => $leader->id,
            'kepada_user_id' => $hakimDua->id,
            'dari_jabatan_id' => $leaderJabatan->id,
            'status' => 'pending',
        ]);
        $this->assertSame(
            2,
            Disposisi::where('surat_masuk_id', $surat->id)
                ->where('dari_user_id', $leader->id)
                ->count()
        );
    }

    public function leaderDisposisiProvider(): array
    {
        return [
            'ketua' => ['KPTA'],
            'wakil ketua' => ['WKPTA'],
        ];
    }

    public function test_weekly_reminder_counts_distinct_unresolved_letters_per_recipient(): void
    {
        $now = Carbon::parse('2026-12-07 10:00:00', 'Asia/Jayapura');
        Carbon::setTestNow($now);
        try {
            $turtPosition = Jabatan::create(['kode' => 'KASUBAG_TURT', 'nama' => 'Kasubag TURT']);
            $turt = User::create(['name' => 'Kasubag Uji', 'jabatan_id' => $turtPosition->id]);
            $officer = User::create(['name' => 'Pejabat Uji']);
            $operator = User::create(['name' => 'Operator Uji']);
            $operator->roles()->attach(Role::create(['name' => 'operator_surat_masuk']));

            $createLetter = function ($age, $status) use ($operator, $now) {
                $letter = SuratMasuk::create([
                    'nomor_surat' => 'UJI/' . SuratMasuk::count(), 'perihal' => 'Uji pengingat',
                    'status' => $status, 'created_by' => $operator->id,
                ]);
                $letter->forceFill(['created_at' => $now->copy()->subDays($age)])->save();

                return $letter;
            };
            $dispose = function (SuratMasuk $letter, User $from, User $to, string $status) {
                return $letter->disposisis()->create([
                    'dari_user_id' => $from->id, 'kepada_user_id' => $to->id, 'status' => $status, 'tipe' => 'disposisi',
                ]);
            };

            $createLetter(7, 'baru');
            $createLetter(14, 'baru');
            $createLetter(15, 'baru');
            $createLetter(1, 'selesai');

            $recent = $createLetter(2, 'didisposisi');
            $dispose($recent, $turt, $officer, 'pending');
            $dispose($recent, $turt, $officer, 'dibaca');
            $dispose($createLetter(9, 'didisposisi'), $turt, $officer, 'diproses');
            $dispose($createLetter(15, 'didisposisi'), $turt, $officer, 'pending');

            $forwarded = $createLetter(3, 'didisposisi');
            $dispose($forwarded, $turt, $officer, 'pending');
            $dispose($forwarded, $officer, $turt, 'ditindaklanjuti');

            $resolved = $createLetter(4, 'didisposisi');
            $dispose($resolved, $turt, $officer, 'pending');
            $dispose($resolved, $turt, $officer, 'ditindaklanjuti');

            $service = $this->partialMock(WhatsAppNotificationService::class);
            $received = [];
            $service->shouldReceive('send')->twice()->andReturnUsing(function ($phone, $message, $context) use (&$received) {
                $received[$context['target_user_id']] = $message;
                return true;
            });

            $route = route('surat-masuk.reminders.send');
            $this->actingAs($officer)->post($route)->assertForbidden();
            $this->actingAs($operator)->from(route('surat-masuk.index'))->post($route)
                ->assertRedirect(route('surat-masuk.index'));

            $this->assertEqualsCanonicalizing([$turt->id, $officer->id], array_keys($received));
            foreach ($received as $message) {
                $this->assertStringContainsString('7 hari terakhir: 1 surat', $message);
                $this->assertStringContainsString('7 hari sebelumnya: 1 surat', $message);
                $this->assertStringContainsString('Total: 2 surat', $message);
                $this->assertStringNotContainsString('Uji pengingat', $message);
            }
        } finally {
            Carbon::setTestNow();
        }
    }
}
