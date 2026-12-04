<?php

namespace Tests\Feature;

use App\Role;
use App\SuratMasuk;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PtaAnnouncementFeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('jabatan_id')->nullable();
            $table->boolean('status_aktif_pegawai')->default(true);
        });
        foreach (['roles', 'jabatans', 'klasifikasi_kodes', 'kategori_surats'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('kode')->nullable();
                $table->string('tipe')->nullable();
            });
        }
        Schema::create('role_user', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('user_jabatan_delegations', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('jabatan_id');
            $table->boolean('is_active');
        });
        require_once database_path('migrations/2024_01_01_000004_create_surat_masuks_table.php');
        require_once database_path('migrations/2026_12_04_000001_add_pta_publication_to_surat_masuks.php');
        (new \CreateSuratMasuksTable())->up();
        (new \AddPtaPublicationToSuratMasuks())->up();
        Schema::table('surat_masuks', function (Blueprint $table) {
            $table->unsignedBigInteger('kategori_surat_id')->nullable();
        });
        DB::table('users')->insert(['id' => 1]);
        DB::table('klasifikasi_kodes')->insert(['id' => 1, 'kode' => 'HM', 'tipe' => 'klasifikasi']);
        Storage::fake('public');
    }

    public function test_feed_requires_token_and_excludes_unselected_and_confidential_letters(): void
    {
        config(['services.pta.announcement_token' => 'test-only']);
        $url = route('pta.announcements.feed');
        $this->getJson($url)->assertStatus(401);
        $this->getJson($url, ['X-Papeda-Announcement-Token' => 'wrong'])->assertStatus(401);

        $public = $this->letter(['pengirim_badilag' => true, 'pta_announcement_at' => '2026-12-04 10:00:00']);
        $this->letter(['perihal' => 'Internal saja']);
        $this->letter(['perihal' => 'Rahasia', 'sifat' => 'rahasia', 'pta_announcement_at' => '2026-12-04 10:00:00']);
        $headers = ['X-Papeda-Announcement-Token' => 'test-only'];

        $this->getJson($url, $headers)->assertOk()->assertExactJson(['announcements' => [[
            'id' => $public->id, 'title' => 'Perihal umum', 'sender_type' => 'badilag',
            'published_at' => '2026-12-04T10:00:00+09:00',
        ]]]);
        $public->update(['pta_announcement_at' => null]);
        $this->getJson($url, $headers)->assertOk()->assertExactJson(['announcements' => []]);
    }

    public function test_store_pushes_only_marked_ordinary_letters_after_commit(): void
    {
        $pushUrl = 'https://pta.example.test/api/papeda/pengumuman';
        config(['services.pta.announcement_push_url' => $pushUrl, 'services.pta.announcement_push_token' => 'write-only']);
        $accepted = true;
        Http::fake(function ($request) use (&$accepted, $pushUrl) {
            $this->assertSame($pushUrl, $request->url());
            $this->assertSame('PUT', $request->method());
            $this->assertTrue($request->hasHeader('X-Papeda-Announcement-Token', 'write-only'));
            $this->assertSame(0, DB::transactionLevel());
            $letter = SuratMasuk::findOrFail($request['id']);
            $this->assertSame([
                'id' => $letter->id,
                'announcement' => [
                    'title' => 'Pengumuman Badilag',
                    'sender_type' => 'badilag',
                    'published_at' => $letter->pta_announcement_at->toIso8601String(),
                ],
            ], $request->data());

            return $accepted ? Http::response(['synced' => true]) : Http::response([], 503);
        });

        $user = User::findOrFail(1);
        $user->setRelation('roles', collect([new Role(['name' => 'super_admin'])]));
        $this->actingAs($user)->withoutMiddleware();

        $data = [
            'opsi_pengirim' => 'badilag', 'klasifikasi_kode_id' => 1, 'nomor_surat' => 'A/123',
            'tanggal_surat' => '2026-12-04', 'pengirim' => 'Badilag', 'perihal' => 'Pengumuman Badilag',
            'file' => UploadedFile::fake()->image('surat.png'), 'pta_announcement' => 1,
        ];
        $this->postJson(route('surat-masuk.store'), $data + ['sifat' => 'rahasia'])
            ->assertStatus(422)->assertJsonValidationErrors('pta_announcement');
        $this->assertSame(0, SuratMasuk::count());
        Http::assertNothingSent();

        $this->postJson(route('surat-masuk.store'), $data + ['sifat' => 'biasa'])
            ->assertOk()->assertJson(['success' => true, 'pta_synced' => true]);
        $letter = SuratMasuk::firstOrFail();
        $this->assertSame('badilag', $letter->jenis_pengirim);
        $this->assertNotNull($letter->pta_announcement_at);

        $accepted = false;
        $this->postJson(route('surat-masuk.store'), array_replace($data, [
            'sifat' => 'biasa', 'nomor_surat' => 'A/124', 'file' => UploadedFile::fake()->image('surat-baru.png'),
        ]))->assertOk()->assertJson(['success' => true, 'pta_synced' => false]);
        $this->assertNotNull(SuratMasuk::where('nomor_surat', 'A/124')->firstOrFail()->pta_announcement_at);

        $this->postJson(route('surat-masuk.store'), array_replace($data, [
            'sifat' => 'biasa', 'pta_announcement' => 0, 'nomor_surat' => 'A/125', 'file' => UploadedFile::fake()->image('internal.png'),
        ]))->assertOk()->assertJson(['success' => true, 'pta_synced' => null]);
        Http::assertSentCount(2);
    }

    private function letter(array $attributes): SuratMasuk
    {
        return SuratMasuk::create($attributes + [
            'nomor_surat' => 'Internal-1', 'opsi_pengirim' => 'mahkamah_agung', 'pengirim' => 'Pengirim internal',
            'perihal' => 'Perihal umum', 'tanggal_surat' => '2026-12-04', 'file_path' => 'surat-masuk/internal.pdf',
            'created_by' => 1,
        ]);
    }
}
